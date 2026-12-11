<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Enrollment;
use Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Client, Settings};

use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, User};
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\{DB, Log};

/** Saving a card or Link account the customer agreed to keep: one saved copy each, with its consent receipt. */
final class Saving
{
    /**
     * Saving a card for later charges. v3: "Save this card" in the pay dialog, or Save card in the Add card dialog,
     * with no agreement sentence. v2 was the Add card sentence, v1 the earlier pay box and Add card line. Older
     * versions stay accepted so a form opened before an upgrade still saves.
     */
    public const ADDED = 'Payment method added.';
    public const SAVE_CONSENT = 'off_session_v3';
    public const SAVE_CONSENTS = ['off_session_v1', 'off_session_v2', self::SAVE_CONSENT];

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
            } catch (ConnectionException | RequestException $e) {
                // A provider outage must not hide methods or prevent turning Auto Pay off.
                Log::warning('AeStripe saved card identity read failed', ['agreement_id' => $agreement->id, 'error' => get_class($e)]);
            }
        }
        return $identities;
    }

    public function readSavedMethod(string $reference): ?object
    {
        try {
            return $this->client->request('get', '/payment_methods/' . $reference);
        } catch (RequestException $e) {
            if ($e->response->status() !== 404 || $e->response->json('error.code') !== 'resource_missing') throw $e;
            return null;
        }
    }

    /** A finished save's answer from its receipt, with no read of its incoming copy, which may be detached. Null while unfinished. */
    public function finishedSave($user, string $source, string $incomingId)
    {
        $receipt = Records::read($user, Records::receiptKey($source, $incomingId));
        return isset($receipt['reference']) ? $this->persistAgreement($user, (object) ['id' => $incomingId], ['source' => $source]) : null;
    }

    /** $autoPay: the paid PaymentIntent's metadata, whose Auto Pay consent turns Auto Pay on with the saved card. */
    public function persistAgreement($user, $method, array $consent = [], ?object $autoPay = null)
    {
        if (empty($method->id)) return false;
        // Serialize provider updates without holding a database owner lock across HTTP. Contention is retryable.
        $lock = Index::savedMethodLock((int) $user->id);
        try {
            // A second browser return waits for the first receipt, then returns the same saved result.
            $lock->block(5);
        } catch (LockTimeoutException $e) {
            throw new SavedMethodRetryException('Another saved payment method update is in progress. Try again.');
        }
        try {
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
        $key = Records::receiptKey($source, $incomingId);
        $reserved = $this->reserveSave($user, $gateway, $incomingId, $key, $consent);
        if (!$reserved) return false;
        [$customer, $rows, $receipt, $consent, $receipts] = $reserved;
        if (isset($receipt['reference'])) {
            // A finished save answers retries from its receipt, even after its incoming copy was detached. Retries never
            // roll a later expiry or acceptance back to this source's older values.
            $active = ExtensionLocks::user($user->id, function () use ($user, $gateway, $receipt) {
                User::where('id', $user->id)->firstOrFail();
                return BillingAgreement::where('external_reference', $receipt['reference'])->where('user_id', $user->id)->where('gateway_id', $gateway->id)->first();
            });
            if (!$active) throw new DisplayException('This payment method was removed. Add a new payment method.');
            if (Index::savedMethodUnavailable($user, $active->external_reference, $customer, $gateway)) throw new SavedMethodRetryException(Index::BINDING_RETRY);
            return $receipt['message'] ? ['message' => $receipt['message']] : true;
        }
        $method = $this->client->request('get', '/payment_methods/' . $incomingId);
        if (($method->customer ?? null) === null) {
            // An unfinished return from the previous release may refer to a duplicate it already detached.
            $legacy = Records::read($user, Records::reservationKey($incomingId));
            if (Records::reservedFor($legacy, $customer, $gateway)) {
                $retained = null;
                foreach ($rows as $row) if ($row->external_reference === ($legacy['kept'] ?? null)) $retained = $row;
                if (!$retained) throw new DisplayException('This payment method was removed. Add a new payment method.');
                $remote = $this->client->request('get', '/payment_methods/' . $retained->external_reference);
                if (($remote->customer ?? null) === $customer && ($identity = Details::savedMethodIdentity($method)) !== null
                    && Details::savedMethodIdentity($remote) === $identity) {
                    if (Index::savedMethodUnavailable($user, $retained->external_reference, $customer, $gateway)) throw new SavedMethodRetryException(Index::BINDING_RETRY);
                    return ['message' => 'This card is already saved. We updated its expiry to '
                        . substr($retained->expiry, 5, 2) . '/' . substr($retained->expiry, 0, 4) . '.'];
                }
            }
        }
        if (!Details::methodCustomerMatches($user, $method)) return false;
        $identity = Details::savedMethodIdentity($method);
        [$matches, $kept] = $this->saveCandidates($user, $gateway, $customer, $incomingId, $rows, $method, $identity);
        $data = Details::getPaymentDetails($method);
        $targets = $this->saveTargets($user, $gateway, $customer, $incomingId, $rows, $receipts, $matches, $identity);
        $updates = $this->refreshSavedCopies($user, $gateway, $customer, $incomingId, $method, $consent, $targets, $data);
        try {
            $saved = ExtensionLocks::user($user->id, fn () => $this->bindSave($user, $gateway, $customer, $incomingId, $rows, $key, $receipt,
                $consent, $method, $identity, $matches, $kept, $updates, $autoPay));
        } catch (UniqueConstraintViolationException $e) {
            // A duplicate may have been committed after this transaction's snapshot. Roll back first, then validate
            // from a fresh snapshot. Never update or acknowledge the row found only by the failed insert.
            if ($conflictRetried || DB::transactionLevel() > 0
                || !BillingAgreement::withTrashed()->where('external_reference', $incomingId)->first()) throw $e;
            return $this->persistSavedMethod($user, $method, $consent, $autoPay, true);
        }
        $this->detachSaveCopy($rows, $incomingId, $kept?->external_reference ?? $incomingId, $key);
        return $saved;
    }

    /** Reserves the save's consent receipt once and refuses a copy being removed; null when the user has no Stripe customer. */
    private function reserveSave($user, $gateway, string $incomingId, string $key, array $consent): ?array
    {
        // Current reads include saves committed after an earlier REPEATABLE READ snapshot.
        [$customer, $rows, $receipt, $receipts] = ExtensionLocks::user($user->id, function () use ($user, $gateway, $key) {
            User::where('id', $user->id)->firstOrFail();
            return [Customers::id($user),
                BillingAgreement::where('user_id', $user->id)->where('gateway_id', $gateway->id)->get(),
                Records::read($user, $key), Records::receipts($user)];
        });
        if (!$customer) return null;
        $consent = ExtensionLocks::user($user->id, function () use ($user, $key, $consent, $incomingId, &$receipt) {
            User::where('id', $user->id)->firstOrFail();
            if (!$receipt) {
                // The receipt row's id orders saves accepted in the same second.
                $receipt = ['incoming' => $incomingId, 'consent' => $consent + ['accepted_at' => time(), 'user_id' => $user->id]];
                $row = Records::write($user, $key, $receipt);
                $receipt['consent']['sequence'] = $row->id;
                $row->update(['value' => Records::encode($receipt)]);
            }
            if (($receipt['incoming'] ?? null) !== $incomingId) throw new DisplayException('This saved payment method changed. Add it again.');
            if ($receipt['removed'] ?? false) throw new DisplayException('This payment method was removed. Add a new payment method.');
            return $receipt['consent'];
        });
        if (Index::savedMethodIndex($user, $incomingId, $customer, $gateway)['removed'] ?? false) {
            throw new DisplayException('This payment method was removed. Add a new payment method.');
        }
        if (isset(Index::savedMethodIndex($user, $incomingId, $customer, $gateway)['removing'])) {
            throw new SavedMethodRetryException('This payment method is being removed. Retry the removal, or add the card again.');
        }
        return [$customer, $rows, $receipt, $consent, $receipts];
    }

    /** The user's rows that hold this card, newest first, and the one the save keeps; then checks them under the user lock. */
    private function saveCandidates($user, $gateway, $customer, string $incomingId, $rows, $method, ?string $identity): array
    {
        $remotes = [$incomingId => $method];
        $matches = [];
        foreach ($rows as $row) {
            if (($method->type ?? null) === 'link' && $row->type !== 'link') continue;
            // Local card types are display brands. Verify the actual Stripe identity for every brand.
            $known = Records::read($user, Records::methodKey($row->external_reference));
            // A fresh provider reference can replace a failed removal without reusing its uncertain copies.
            if (Records::scoped($known, $customer, $gateway) && (isset($known['removing']) || ($known['removed'] ?? false))) continue;
            if ($identity !== null && Records::scoped($known, $customer, $gateway)
                && ($known['identity'] ?? null) !== null && $known['identity'] !== $identity) continue;
            if ($row->external_reference !== $incomingId && $identity !== null) {
                try {
                    $remotes[$row->external_reference] = $this->client->request('get', '/payment_methods/' . $row->external_reference);
                } catch (RequestException $e) {
                    if ($e->response->status() !== 404 || $e->response->json('error.code') !== 'resource_missing') throw $e;
                    Log::warning('AeStripe saved card match skipped: method missing in Stripe', ['error' => get_class($e)]);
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
            if ($row?->trashed()) throw new DisplayException('This payment method was removed. Add a new payment method.');
            if (Index::savedMethodIndex($user, $reference, $customer, $gateway)['removed'] ?? false) {
                throw new DisplayException('This payment method was removed. Add a new payment method.');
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
    private function saveTargets($user, $gateway, $customer, string $incomingId, $rows, array $receipts, array $matches, ?string $identity): array
    {
        $targets = [$incomingId => null];
        foreach ($matches as $match) $targets[$match->external_reference] = $match;
        $localReferences = [];
        foreach ($rows as $row) $localReferences[$row->external_reference] = true;
        if ($identity !== null) foreach ($receipts as $stored) {
            $incoming = $stored['incoming'] ?? null;
            if (!$incoming || array_key_exists($incoming, $targets) || isset($localReferences[$incoming])
                || ($stored['removed'] ?? false) || !Records::savedBy($stored, $user)) continue;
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

    /** Updates every target copy at Stripe without the user lock; returns each copy's change, `older` when a later save recorded it. */
    private function refreshSavedCopies($user, $gateway, $customer, string $incomingId, $method, $consent, array $targets, array $data): array
    {
        $updates = [];
        foreach ($targets as $target => $row) {
            $latest = Records::read($user, Records::methodKey($target));
            $older = Records::scoped($latest, $customer, $gateway)
                && [($latest['consent']['accepted_at'] ?? 0), ($latest['consent']['sequence'] ?? 0)] > [$consent['accepted_at'], $consent['sequence']];
            $updates[$target] = ['older' => $older, 'data' => $older && $row
                ? ['name' => $row->name, 'type' => $row->type, 'expiry' => $row->expiry] : $data];
            $update = ['allow_redisplay' => 'always'];
            if (!$older && $target !== $incomingId && ($method->type ?? null) === 'card') {
                $update['card'] = ['exp_month' => $method->card->exp_month, 'exp_year' => $method->card->exp_year];
            }
            // Every retained copy can still be used by Auto Pay, a service or a Stripe subscription.
            // Update them all without holding the database owner lock.
            $this->client->request('post', '/payment_methods/' . $target, $update);
        }
        return $updates;
    }

    /** Under the user lock: binds the save to its kept row or a new one, records each copy's consent and finishes the receipt. */
    private function bindSave($user, $gateway, $customer, string $incomingId, $rows, string $key, array $receipt, $consent,
        $method, ?string $identity, array $matches, $kept, array $updates, ?object $autoPay)
    {
        $reference = $kept?->external_reference ?? $incomingId;
        $data = $updates[$reference]['data'];
        $message = $kept !== null ? (($method->type ?? null) === 'card'
            ? 'This card is already saved. We updated its expiry to ' . substr($data['expiry'], 5, 2) . '/' . substr($data['expiry'], 0, 4) . '.'
            : 'This Link account is already saved. We updated it.') : null;
        $this->checkSave($user, $gateway, $customer, $incomingId, $rows, array_keys($updates));
        $agreement = $kept;
        if (!$agreement) {
            $agreement = ExtensionHelper::makeBillingAgreement($user, 'AeStripe', $data['name'], $incomingId, $data['type'], $data['expiry']);
        }
        $local = $matches ?: [$agreement];
        foreach ($local as $row) {
            $change = $updates[$row->external_reference];
            if (!$change['older']) $row->update($change['data']);
        }
        foreach ($updates as $target => $change) {
            if ($change['older']) continue;
            Records::write($user, Records::methodKey($target), [
                'customer' => $customer, 'gateway_id' => $gateway->id, 'identity' => $identity,
                'consent' => $consent + ['accepted_at' => time(), 'user_id' => $user->id],
            ]);
        }
        Records::write($user, $key, $receipt + ['reference' => $reference, 'message' => $message]);
        // The card is saved with Auto Pay on, or neither; a finished save's retries return above and turn nothing on.
        if ($autoPay) Enrollment::enableFromPayment($user, $reference, $autoPay);
        return $message ? ['message' => $message] : true;
    }

    /** After the save commits: detaches this save's own new Stripe copy when the save bound to an older local row. */
    private function detachSaveCopy($rows, string $incomingId, string $reference, string $key): void
    {
        // This save's own new Stripe copy binds to an older local row, so no service, Auto Pay, consent, renewal or
        // payment attempt names it. Copies saved before saving detached stay attached for Stripe references.
        if ($reference === $incomingId) return;
        foreach ($rows as $row) if ($row->external_reference === $incomingId) return;
        try {
            // The card is bound to its local row: detach this save's copy, with a send key frozen by its receipt. A failed
            // or unknown answer leaves the copy attached with its receipt, and its removal finishes it.
            $this->client->request('post', '/payment_methods/' . $incomingId . '/detach', [], $key . '_detach');
        } catch (ConnectionException | RequestException $e) {
            Log::warning('AeStripe saved card copy detach failed', ['error' => get_class($e)]);
        }
    }

    public function setupBillingAgreement($setupIntent)
    {
        // Get setup intent with expanded data
        $setupIntent = $this->client->request('get', '/setup_intents/' . $setupIntent->id, [
            'expand' => ['latest_attempt'],
        ]);

        if (($setupIntent->metadata->is_billing_agreement ?? null) !== '1'
            || !in_array($setupIntent->metadata->ae_stripe_setup_consent ?? null, self::SAVE_CONSENTS, true)
            || empty($setupIntent->metadata->ae_stripe_setup_consent_at)
            || ($setupIntent->metadata->ae_stripe_setup_consent_user ?? null) != ($setupIntent->metadata->user_id ?? null)
            || $setupIntent->status !== 'succeeded') return false;
        $user = User::findOrFail($setupIntent->metadata->user_id);
        if (!Customers::owns($user, $setupIntent)) return false;

        // Get the actual payment method that will be used for future charges
        $actualPaymentMethod = $this->getActualPaymentMethod($setupIntent);

        return $this->persistAgreement($user, $actualPaymentMethod, ['source' => $setupIntent->id,
            'version' => $setupIntent->metadata->ae_stripe_setup_consent,
            'accepted_at' => (int) $setupIntent->metadata->ae_stripe_setup_consent_at, 'user_id' => $user->id]);
    }

    private function getActualPaymentMethod($setupIntent)
    {
        // Only its id: saving reads the method while its save is unfinished, and a finished save's copy may be detached.
        $latestAttempt = $setupIntent->latest_attempt;

        // Check if the payment method was converted to another type
        if ($latestAttempt && isset($latestAttempt->payment_method_details)) {
            $details = $latestAttempt->payment_method_details;

            if (in_array($details->type, ['ideal', 'bancontact', 'sofort'])) {
                // These payment methods can be converted to SEPA Direct Debit
                return (object) ['id' => $details->{$details->type}->generated_sepa_debit];
            }
        }

        // If no conversion, use the original payment method
        return (object) ['id' => $setupIntent->payment_method];
    }
}
