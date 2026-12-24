<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Rules;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Enrollment;
use Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Client, ErrorRead, Settings};

use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, User};
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException;
use Illuminate\Support\Facades\{DB, Log};

/** Saving a card or Link account the customer agreed to keep: one saved copy each, with its consent receipt. */
final class Saving
{
    public const ADDED = 'Payment method added.';
    private const REMOVED = 'This payment method was removed. Add a new payment method.';
    private const EXPIRY_UPDATED = 'This card is already saved. We updated its expiry to %s/%s.';
    /** Saving a card for later charges: "Save this card" in the pay dialog, or Save card in the Add card dialog. */
    public const SAVE_CONSENT = 'off_session_v3';

    public function __construct(private Client $client) {}

    /** Read-only identities for retained agreements, scoped to this customer and gateway. */
    public function savedMethodIdentities($user, iterable $agreements): array
    {
        $gateway = Settings::gatewayQuery()->firstOrFail();
        $customer = Customers::id($user);
        $identities = [];
        if (!$customer) return $identities;
        foreach ($agreements as $agreement) {
            if ($agreement->user_id != $user->id || $agreement->gateway_id != $gateway->id || $agreement->trashed()) continue;
            try {
                $method = $this->client->request('get', '/payment_methods/' . $agreement->external_reference);
                if (($method->id ?? null) === $agreement->external_reference && ($method->customer ?? null) === $customer && ($identity = Details::savedMethodIdentity($method))) {
                    $identities[$agreement->id] = $identity;
                }
            } catch (RequestException $e) {
                // A provider outage must not hide methods or prevent turning Auto Pay off.
                Log::warning('AeStripe saved card identity read failed', ['agreement_id' => $agreement->id, 'error' => get_class($e)]);
            }
        }
        return $identities;
    }

    /** Asks Stripe whether this user's live agreement can still be charged. Reads only; docs/saved-cards.md names the contract. */
    public function checkSavedCard($user, BillingAgreement $agreement): SavedCardCheck
    {
        $gateway = Settings::gatewayQuery()->first();
        $customer = Customers::id($user);
        $reference = $agreement->external_reference;
        if (!$gateway || !$customer || !$reference || $agreement->user_id != $user->id || $agreement->gateway_id != $gateway->id
            || $agreement->trashed()) return SavedCardCheck::Unknown;
        try {
            return $this->readSavedCard($reference, $customer);
        } catch (RequestException $e) {
            ErrorRead::report($e, 'saved card check', ['agreement_id' => $agreement->id]);
            return SavedCardCheck::Unknown;
        }
    }

    /** What Stripe says now about the card $reference, which should belong to $customer. No answer throws. */
    public function readSavedCard(string $reference, ?string $customer): SavedCardCheck
    {
        $method = $this->readSavedMethod($reference);
        return $method ? SavedCardCheck::ofReply($method, $reference, $customer) : SavedCardCheck::Gone;
    }

    /** The method as Stripe returns it, or null when Stripe says it has none. */
    public function readSavedMethod(string $reference): ?object
    {
        try {
            return $this->client->request('get', '/payment_methods/' . $reference);
        } catch (RequestException $e) {
            if (!$e->error->missing()) throw $e;
            return null;
        }
    }

    /** The card network changed a saved card: stores what Stripe holds now, so adding it again finds this row. Bindings stay. */
    public function refreshSavedCard(string $reference): void
    {
        $gateway = Settings::gatewayQuery()->first();
        $saved = fn () => $gateway ? BillingAgreement::where('gateway_id', $gateway->id)->where('external_reference', $reference)->first() : null;
        if (!$owner = $saved()?->user_id) return;
        // Read and stored under the lock of every save, removal and cleanup. While one runs this throws, and Stripe sends the event again.
        Index::withSavedMethodBindingLock((int) $owner, function () use ($gateway, $saved, $owner, $reference) {
            $agreement = $saved();
            $method = $agreement ? $this->readSavedMethod($reference) : null;
            $user = User::where('id', $owner)->first();
            if (($method->type ?? null) !== 'card' || !Customers::owns($user, $method)) return;
            ExtensionLocks::user($user->id, function () use ($user, $gateway, $agreement, $method) {
                $agreement->update(Details::getPaymentDetails($method));
                Index::identify($user, $method->id, $method->customer, $gateway, Details::savedMethodIdentity($method));
            });
        });
    }

    /** A finished save's answer from its receipt, with no read of its incoming copy, which may be detached. Null while unfinished. */
    public function finishedSave($user, string $source, string $incomingId)
    {
        return Saves::find($user, $source, $incomingId)?->kept ? $this->persistAgreement($user, (object) ['id' => $incomingId], ['source' => $source]) : null;
    }

    /** $autoPay: the paid PaymentIntent's metadata, whose Auto Pay consent turns Auto Pay on with the saved card. */
    public function persistAgreement($user, $method, array $consent = [], ?object $autoPay = null)
    {
        if (empty($method->id)) return false;
        // A bundled Stripe gateway saves the same card from its own webhook, so none is saved here while one is installed.
        if (!BundledGateway::takesPayments()) throw new DisplayException(Rules::PAUSED);
        // Serialize provider updates without holding a database owner lock across HTTP. Contention is retryable.
        $lock = Index::savedMethodLock((int) $user->id);
        try {
            // A second browser return waits for the first receipt, then returns the same saved result.
            $lock->block(5);
        } catch (LockTimeoutException $e) {
            throw new SavedMethodRetryException('Another saved payment method update is in progress. Try again.');
        }
        try {
            if (Rules::oneTimeOnly($user)) $this->refuseSave($user, $method->id, $consent);
            return $this->persistSavedMethod($user, $method, $consent, $autoPay);
        } finally {
            $lock->release();
        }
    }

    private function persistSavedMethod($user, $method, array $consent, ?object $autoPay = null, bool $conflictRetried = false)
    {
        $gateway = Settings::gatewayQuery()->firstOrFail();
        $incomingId = $method->id;
        $source = $consent['source'] ?? $incomingId;
        $reserved = ExtensionLocks::user($user->id, fn () => $this->reserveSave($user, $gateway, $incomingId, $source, $consent));
        if (!$reserved) return false;
        [$customer, $rows, $save, $incomingReferences] = $reserved;
        if ($save->kept !== null) return $save->message === null ? true : ['message' => $save->message];

        $method = $this->client->request('get', '/payment_methods/' . $incomingId);
        if (!Details::methodCustomerMatches($user, $method)) return false;
        $identity = Details::savedMethodIdentity($method);
        [$matches, $kept] = $this->saveCandidates($user, $gateway, $customer, $incomingId, $rows, $method, $identity);
        $targets = $this->saveTargets($user, $gateway, $customer, $incomingId, $rows, $incomingReferences, $matches, $identity);
        $updates = $this->refreshSavedCopies($user, $gateway, $customer, $save, $method, $targets);
        try {
            $saved = ExtensionLocks::user($user->id, fn () => $this->bindSave($user, $gateway, $customer, $rows, $save,
                $method, $identity, $kept, $updates, $autoPay));
            // The account became one-time-only while Stripe was checked: its new copy goes the way a refused save does.
            if ($saved === null) $this->refuseSave($user, $incomingId, $consent);
        } catch (UniqueConstraintViolationException $e) {
            // A duplicate may have been committed after this transaction's snapshot. Roll back first, then validate
            // from a fresh snapshot. Never update or acknowledge the row found only by the failed insert.
            if ($conflictRetried || DB::transactionLevel() > 0
                || !BillingAgreement::withTrashed()->where('external_reference', $incomingId)->first()) throw $e;
            return $this->persistSavedMethod($user, $method, $consent, $autoPay, true);
        }
        $this->detachSaveCopy($rows, $save, $kept?->external_reference ?? $incomingId);
        return $saved;
    }

    /**
     * A one-time-only account keeps no card, even from a payment or setup started before the rule. The receipt names the
     * copy Stripe attached until its detach, which detachCopy keys, retires it. A failed detach throws a retry, so the
     * webhook, the saved notice recovery or the next return finishes it. A card a local row holds is left to its removal.
     */
    private function refuseSave($user, string $incomingId, array $consent): never
    {
        $source = $consent['source'] ?? $incomingId;
        $save = ExtensionLocks::user($user->id, function () use ($user, $incomingId, $source, $consent) {
            User::where('id', $user->id)->firstOrFail();
            if (BillingAgreement::withTrashed()->where('external_reference', $incomingId)->exists()) return null;
            return Saves::reserve($user, $source, $incomingId, $consent);
        });
        if ($save && $save->kept === null && !$save->retired) {
            try {
                $method = $this->readSavedMethod($incomingId);
                if (isset($method->customer) && Customers::owns($user, $method)) $this->detachCopy($source, $incomingId);
            } catch (RequestException $e) {
                Log::warning('AeStripe refused card detach will retry', ['error' => get_class($e)]);
                throw new SavedMethodRetryException(Rules::ONE_TIME_ONLY);
            }
            ExtensionLocks::user($user->id, fn () => Saves::retire($user, [$incomingId]));
        }
        throw new DisplayException(Rules::ONE_TIME_ONLY);
    }

    /** Under the user lock, reserve consent before HTTP or validate a finished save for replay. */
    private function reserveSave($user, $gateway, string $incoming, string $source, array $consent): ?array
    {
        User::where('id', $user->id)->firstOrFail();
        if (!$customer = Customers::id($user)) return null;
        $save = Saves::reserve($user, $source, $incoming, $consent);
        $index = Index::savedMethodIndex($user, $incoming, $customer, $gateway);
        if ($save->retired || ($index['removed'] ?? false)) throw new DisplayException(self::REMOVED);
        if (isset($index['removing'])) throw new SavedMethodRetryException('This payment method is being removed. Retry the removal, or add the card again.');
        $rows = BillingAgreement::where('user_id', $user->id)->where('gateway_id', $gateway->id)->get();
        if ($save->kept !== null) {
            foreach ($rows as $row) if ($row->external_reference === $save->kept) {
                if (Index::savedMethodUnavailable($user, $save->kept, $customer, $gateway)) throw new SavedMethodRetryException(Index::BINDING_RETRY);
                return [$customer, $rows, $save, []];
            }
            throw new DisplayException(self::REMOVED);
        }
        return [$customer, $rows, $save, Saves::incoming($user)];
    }

    /** The user's rows that hold this card, newest first, and the one the save keeps; then checks them under the user lock. */
    private function saveCandidates($user, $gateway, $customer, string $incomingId, $rows, $method, ?string $identity): array
    {
        $remotes = [$incomingId => $method];
        $matches = [];
        foreach ($rows as $row) {
            if (($method->type ?? null) === 'link' && $row->type !== 'link') continue;
            // Local card types are display brands. Verify the actual Stripe identity for every brand.
            $known = Index::savedMethodIndex($user, $row->external_reference, $customer, $gateway);
            if (isset($known['removing']) || ($known['removed'] ?? false)) continue;
            if ($identity !== null && isset($known['identity']) && $known['identity'] !== $identity) continue;
            if ($row->external_reference !== $incomingId && $identity !== null) {
                if (!$remotes[$row->external_reference] = $this->readSavedMethod($row->external_reference)) {
                    Log::warning('AeStripe saved card match skipped: method missing in Stripe', ['error' => RequestException::class]);
                    continue;
                }
            }
            $remote = $remotes[$row->external_reference] ?? null;
            if ($remote && ($remote->id ?? null) === $row->external_reference && ($remote->customer ?? null) === $customer
                && ($row->external_reference === $incomingId || ($identity !== null && Details::savedMethodIdentity($remote) === $identity))) $matches[] = $row;
        }
        usort($matches, fn ($a, $b) => strcmp((string) $b->created_at, (string) $a->created_at) ?: $b->id <=> $a->id);
        // Reserved attached copies still need expiry refresh, but cannot be the saved selection.
        $selectable = array_values(array_filter($matches, fn ($row) => !Index::savedMethodUnavailable($user, $row->external_reference, $customer, $gateway)));
        $kept = $selectable[0] ?? null;
        if (!$kept && Index::savedMethodUnavailable($user, $incomingId, $customer, $gateway)) throw new SavedMethodRetryException(Index::BINDING_RETRY);
        ExtensionLocks::user($user->id, fn () => $this->checkSave($user, $gateway, $customer, $incomingId, $rows));
        return [$matches, $kept];
    }

    /** Under the user lock, before any provider writes: validates globally unique references, including removed or foreign rows. */
    private function checkSave($user, $gateway, $customer, string $incomingId, $rows, array $references = []): void
    {
        User::where('id', $user->id)->firstOrFail();
        abort_unless(Customers::owns($user, $customer), 409);
        foreach (array_unique([$incomingId, ...$references]) as $reference) {
            // The owner lock precedes the first plain read in each validation transaction. Resolve the id without
            // locking a missing reference's gap, then lock only an existing row and recheck its current identity.
            $id = BillingAgreement::withTrashed()->where('external_reference', $reference)->first()?->id;
            $row = $id ? BillingAgreement::withTrashed()->where('id', $id)->where('external_reference', $reference)->first() : null;
            if ($id && !$row) throw new SavedMethodRetryException(Index::CHANGED_RETRY);
            if ($row && ($row->user_id != $user->id || $row->gateway_id != $gateway->id)) {
                throw new DisplayException('This payment method can\'t be used on this account. Add a new payment method.');
            }
            if ($row?->trashed()) throw new DisplayException(self::REMOVED);
            if (Index::savedMethodIndex($user, $reference, $customer, $gateway)['removed'] ?? false) {
                throw new DisplayException(self::REMOVED);
            }
        }
        $current = [];
        foreach (BillingAgreement::where('user_id', $user->id)->where('gateway_id', $gateway->id)->get() as $candidate) {
            $row = BillingAgreement::where('id', $candidate->id)->where('external_reference', $candidate->external_reference)->first();
            if (!$row || $row->user_id != $user->id || $row->gateway_id != $gateway->id) {
                throw new SavedMethodRetryException(Index::CHANGED_RETRY);
            }
            $current[] = $row;
        }
        $references = static function ($items) {
            $result = [];
            foreach ($items as $item) $result[$item->id] = $item->external_reference;
            ksort($result);
            return $result;
        };
        if ($references($current) !== $references($rows)) throw new SavedMethodRetryException(Index::CHANGED_RETRY);
    }

    /** Every Stripe copy the save updates: its own, the matched rows' and hidden ones only a receipt names; checked under the user lock. */
    private function saveTargets($user, $gateway, $customer, string $incomingId, $rows, array $incomingReferences, array $matches, ?string $identity): array
    {
        $targets = [$incomingId => null];
        foreach ($matches as $match) $targets[$match->external_reference] = $match;
        $localReferences = [];
        foreach ($rows as $row) $localReferences[$row->external_reference] = true;
        if ($identity !== null) foreach ($incomingReferences as $incoming) {
            if (array_key_exists($incoming, $targets) || isset($localReferences[$incoming])) continue;
            $known = Index::savedMethodIndex($user, $incoming, $customer, $gateway);
            if (isset($known['removing'])) continue;
            if (isset($known['identity']) && $known['identity'] !== $identity) continue;
            $remote = $this->readSavedMethod($incoming);
            if (($remote->id ?? null) === $incoming && ($remote->customer ?? null) === $customer
                && Details::savedMethodIdentity($remote) === $identity) $targets[$incoming] = null;
        }
        $references = array_keys($targets);
        ExtensionLocks::user($user->id, fn () => $this->checkSave($user, $gateway, $customer, $incomingId, $rows, $references));
        return $targets;
    }

    /** Refresh redisplay on every attached copy. Only the newest acceptance can change each copy's expiry. */
    private function refreshSavedCopies($user, $gateway, $customer, $save, $method, array $targets): array
    {
        $methods = Index::methods($user, array_keys($targets), $customer, $gateway);
        $times = Saves::acceptanceTimes($user, array_filter(array_column($methods, 'save_id')));
        $updates = [];
        foreach ($targets as $target => $row) {
            $id = $methods[$target]->save_id ?? null;
            $older = isset($times[$id]) && [$times[$id], $id] > [$save->accepted_at, $save->id];
            // Recheck ownership of every target at bind, even when a later save protects its expiry.
            $updates[$target] = compact('row', 'older');
            $update = ['allow_redisplay' => 'always'];
            if (!$older && $target !== $save->incoming && ($method->type ?? null) === 'card') {
                $update['card'] = ['exp_month' => $method->card->exp_month, 'exp_year' => $method->card->exp_year];
            }
            // Every retained copy can still be used by Auto Pay, a service or a Stripe subscription.
            // Update them all without holding the database owner lock.
            $this->client->request('post', '/payment_methods/' . $target, $update);
        }
        return $updates;
    }

    /** Bind verified copies and finish the save in the same user transaction as the agreement; null on a one-time-only account. */
    private function bindSave($user, $gateway, $customer, $rows, $save, $method, ?string $identity, $kept, array $updates, ?object $autoPay)
    {
        // The user row read here, under the user lock, so the policy sees a closure committed while Stripe was checked.
        if (Rules::oneTimeOnly(User::where('id', $user->id)->firstOrFail())) return null;
        $reference = $kept?->external_reference ?? $save->incoming;
        $data = Details::getPaymentDetails($method);
        $expiry = $kept && $updates[$reference]['older'] ? $kept->expiry : $data['expiry'];
        $message = $kept !== null ? (($method->type ?? null) === 'card'
            ? sprintf(self::EXPIRY_UPDATED, substr($expiry, 5, 2), substr($expiry, 0, 4))
            : 'This Link account is already saved. We updated it.') : null;
        $this->checkSave($user, $gateway, $customer, $save->incoming, $rows, array_keys($updates));
        if (!$kept) ExtensionHelper::makeBillingAgreement($user, 'AeStripe', $data['name'], $reference, $data['type'], $data['expiry']);
        foreach ($updates as $target => $change) {
            if ($change['older']) continue;
            $change['row']?->update($data);
            Index::replace($user, $target, $customer, $gateway, $identity, $save->id);
        }
        Saves::finish($user, $save, $reference, $message);
        // The card is saved with Auto Pay on, or neither; a finished save's retries return above and turn nothing on.
        if ($autoPay) Enrollment::enableFromPayment($user, $reference, $autoPay);
        return $message ? ['message' => $message] : true;
    }

    /** After the save commits: detaches this save's own new Stripe copy when the save bound to an older local row. */
    private function detachSaveCopy($rows, $save, string $reference): void
    {
        $incomingId = $save->incoming;
        // This save's own new Stripe copy binds to an older local row, so no service, Auto Pay, consent, renewal or
        // payment attempt names it.
        if ($reference === $incomingId) return;
        foreach ($rows as $row) if ($row->external_reference === $incomingId) return;
        try {
            // The card is bound to its local row: detach this save's copy. A failed or unknown answer leaves the copy
            // attached with its receipt, and its removal finishes it.
            $this->detachCopy($save->source, $incomingId);
        } catch (RequestException $e) {
            Log::warning('AeStripe saved card copy detach failed', ['error' => get_class($e)]);
        }
    }

    /** Detaches the copy a save's receipt names, with a send key frozen by that receipt. */
    private function detachCopy(string $source, string $incoming): void
    {
        $this->client->request('post', '/payment_methods/' . $incoming . '/detach', [],
            sprintf('ae_stripe_saved_%s_detach', hash('sha256', $source . ':' . $incoming)));
    }

    public function setupBillingAgreement($setupIntent)
    {
        $setupIntent = $this->client->request('get', '/setup_intents/' . $setupIntent->id);

        if (($setupIntent->metadata->is_billing_agreement ?? null) !== '1'
            || ($setupIntent->metadata->ae_stripe_setup_consent ?? null) !== self::SAVE_CONSENT
            || empty($setupIntent->metadata->ae_stripe_setup_consent_at)
            || ($setupIntent->metadata->ae_stripe_setup_consent_user ?? null) != ($setupIntent->metadata->user_id ?? null)
            || $setupIntent->status !== 'succeeded') return false;
        $user = User::findOrFail($setupIntent->metadata->user_id);
        if (!Customers::owns($user, $setupIntent)) return false;
        // Only its id: saving reads the method while its save is unfinished, and a finished save's copy may be detached.
        return $this->persistAgreement($user, (object) ['id' => $setupIntent->payment_method], ['source' => $setupIntent->id,
            'version' => $setupIntent->metadata->ae_stripe_setup_consent,
            'accepted_at' => (int) $setupIntent->metadata->ae_stripe_setup_consent_at, 'user_id' => $user->id]);
    }
}
