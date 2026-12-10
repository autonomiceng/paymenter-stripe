<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Enrollment;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;

use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, User};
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
    public const SAVE_CONSENT = 'off_session_v3';
    public const SAVE_CONSENTS = ['off_session_v1', 'off_session_v2', self::SAVE_CONSENT];

    public function __construct(private Client $client) {}

    /** Read-only identities for retained agreements, scoped to this customer and gateway. */
    public function savedMethodIdentities($user, iterable $agreements): array
    {
        $gateway = Gateway::where('extension', 'AeStripe')->firstOrFail();
        $customer = $user->properties()->where('key', 'stripe_id')->first()?->value;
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
                Log::warning('ae_stripe_method_identity_read_failed', ['agreement_id' => $agreement->id, 'error' => get_class($e)]);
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
        $receipt = json_decode($user->properties()->where('key', self::receiptKey($source, $incomingId))->first()?->value ?? 'null', true);
        return isset($receipt['reference']) ? $this->persistAgreement($user, (object) ['id' => $incomingId], ['source' => $source]) : null;
    }

    private static function receiptKey(string $source, string $incomingId): string { return 'ae_stripe_saved_' . hash('sha256', $source . ':' . $incomingId); }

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
        $gateway = Gateway::where('extension', 'AeStripe')->firstOrFail();
        $incomingId = $method->id;
        $source = $consent['source'] ?? $incomingId;
        $key = self::receiptKey($source, $incomingId);
        // Current reads include saves committed after an earlier REPEATABLE READ snapshot.
        [$customer, $rows, $receipt, $receipts] = ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $gateway, $key) {
            User::where('id', $user->id)->firstOrFail();
            return [$user->properties()->where('key', 'stripe_id')->first()?->value,
                BillingAgreement::where('user_id', $user->id)->where('gateway_id', $gateway->id)->get(),
                json_decode($user->properties()->where('key', $key)->first()?->value ?? 'null', true),
                $user->properties()->where('key', 'like', 'ae_stripe_saved_%')->get()];
        });
        if (!$customer) return false;
        $consent = ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $key, $consent, $incomingId, &$receipt) {
            User::where('id', $user->id)->firstOrFail();
            if (!$receipt) {
                $sequenceKey = 'ae_stripe_save_sequence';
                $sequence = 1 + (int) (PaymentLock::lockedUserProperty($user, $sequenceKey)?->value ?? 0);
                $user->properties()->updateOrCreate(['key' => $sequenceKey], ['value' => (string) $sequence]);
                $receipt = ['incoming' => $incomingId, 'consent' => $consent + ['accepted_at' => time(), 'user_id' => $user->id, 'sequence' => $sequence]];
                $user->properties()->updateOrCreate(['key' => $key], ['value' => json_encode($receipt, JSON_THROW_ON_ERROR)]);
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
        if (isset($receipt['reference'])) {
            // A finished save answers retries from its receipt, even after its incoming copy was detached. Retries never
            // roll a later expiry or acceptance back to this source's older values.
            $active = ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $gateway, $receipt) {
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
            $legacy = json_decode($user->properties()->where('key', 'ae_stripe_duplicate_' . $incomingId)->first()?->value ?? 'null');
            if (($legacy->customer ?? null) === $customer && ($legacy->gateway ?? null) == $gateway->id) {
                $retained = null;
                foreach ($rows as $row) if ($row->external_reference === ($legacy->kept ?? null)) $retained = $row;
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
        $remotes = [$incomingId => $method];
        $matches = [];
        foreach ($rows as $row) {
            if (($method->type ?? null) === 'link' && $row->type !== 'link') continue;
            // Local card types are display brands. Verify the actual Stripe identity for every brand.
            $known = json_decode($user->properties()->where('key', 'ae_stripe_method_' . $row->external_reference)->first()?->value ?? 'null', true);
            // A fresh provider reference can replace a failed removal without reusing its uncertain copies.
            if (($known['customer'] ?? null) === $customer && ($known['gateway_id'] ?? null) == $gateway->id
                && (isset($known['removing']) || ($known['removed'] ?? false))) continue;
            if ($identity !== null && ($known['customer'] ?? null) === $customer && ($known['gateway_id'] ?? null) == $gateway->id
                && ($known['identity'] ?? null) !== null && $known['identity'] !== $identity) continue;
            if ($row->external_reference !== $incomingId && $identity !== null) {
                try {
                    $remotes[$row->external_reference] = $this->client->request('get', '/payment_methods/' . $row->external_reference);
                } catch (RequestException $e) {
                    if ($e->response->status() !== 404 || $e->response->json('error.code') !== 'resource_missing') throw $e;
                    Log::warning('ae_stripe_duplicate_candidate_missing', ['error' => get_class($e)]);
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
        // Validate globally unique references before any provider writes, including removed or foreign rows.
        $validate = function (bool $checkRows = true, array $references = []) use ($user, $gateway, $customer, $incomingId, $rows) {
            foreach (array_unique([$incomingId, ...$references]) as $reference) {
                // The owner lock precedes the first plain read in each validation transaction. Resolve the id without
                // locking a missing reference's gap, then lock only an existing row and recheck its current identity.
                $id = BillingAgreement::withTrashed()->where('external_reference', $reference)->first()?->id;
                $row = $id ? BillingAgreement::withTrashed()->where('id', $id)->where('external_reference', $reference)->first() : null;
                if ($id && !$row) throw new SavedMethodRetryException('Saved payment methods changed. Try again.');
                if ($row && ($row->user_id != $user->id || $row->gateway_id != $gateway->id)) {
                    throw new DisplayException('This payment method can\'t be used on this account. Add a new payment method.');
                }
                if ($row?->trashed()) throw new DisplayException('This payment method was removed. Add a new payment method.');
                if (Index::savedMethodIndex($user, $reference, $customer, $gateway)['removed'] ?? false) {
                    throw new DisplayException('This payment method was removed. Add a new payment method.');
                }
            }
            if (!$checkRows) return;
            $current = [];
            foreach (BillingAgreement::where('user_id', $user->id)->where('gateway_id', $gateway->id)->get() as $candidate) {
                $row = BillingAgreement::where('id', $candidate->id)->where('external_reference', $candidate->external_reference)->first();
                if (!$row || $row->user_id != $user->id || $row->gateway_id != $gateway->id) {
                    throw new SavedMethodRetryException('Saved payment methods changed. Try again.');
                }
                $current[] = $row;
            }
            $references = static function ($items) {
                $result = [];
                foreach ($items as $item) $result[$item->id] = $item->external_reference;
                ksort($result);
                return $result;
            };
            if ($references($current) !== $references($rows)) throw new SavedMethodRetryException('Saved payment methods changed. Try again.');
        };
        ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $customer, $validate) {
            User::where('id', $user->id)->firstOrFail();
            abort_unless($user->properties()->where('key', 'stripe_id')->first()?->value === $customer, 409);
            $validate();
        });
        $data = Details::getPaymentDetails($method);
        $duplicate = $kept !== null;
        $reference = $kept?->external_reference ?? $incomingId;
        $targets = [$incomingId => null];
        foreach ($matches as $match) $targets[$match->external_reference] = $match;
        $localReferences = [];
        foreach ($rows as $row) $localReferences[$row->external_reference] = true;
        // This save's own new Stripe copy binds to an older local row, so no service, Auto Pay, consent, renewal or
        // payment attempt names it. Copies saved before saving detached stay attached for Stripe references.
        $detach = $reference !== $incomingId && !isset($localReferences[$incomingId]);
        if ($identity !== null) foreach ($receipts as $property) {
            $stored = json_decode($property->value, true);
            $incoming = $stored['incoming'] ?? null;
            if (!$incoming || array_key_exists($incoming, $targets) || isset($localReferences[$incoming])
                || ($stored['removed'] ?? false) || ($stored['consent']['user_id'] ?? null) != $user->id) continue;
            $known = Index::savedMethodIndex($user, $incoming, $customer, $gateway);
            if (isset($known['removing'])) continue;
            if (isset($known['identity']) && $known['identity'] !== $identity) continue;
            $remote = $this->readSavedMethod($incoming);
            if (($remote->id ?? null) === $incoming && ($remote->customer ?? null) === $customer
                && Details::savedMethodIdentity($remote) === $identity) $targets[$incoming] = null;
        }
        $references = array_keys($targets);
        ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $customer, $validate, $references) {
            User::where('id', $user->id)->firstOrFail();
            abort_unless($user->properties()->where('key', 'stripe_id')->first()?->value === $customer, 409);
            $validate(true, $references);
        });
        $updates = [];
        foreach ($targets as $target => $row) {
            $latest = json_decode($user->properties()->where('key', 'ae_stripe_method_' . $target)->first()?->value ?? 'null', true);
            $older = ($latest['customer'] ?? null) === $customer && ($latest['gateway_id'] ?? null) == $gateway->id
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
        $data = $updates[$reference]['data'];
        $message = $duplicate ? (($method->type ?? null) === 'card'
            ? 'This card is already saved. We updated its expiry to ' . substr($data['expiry'], 5, 2) . '/' . substr($data['expiry'], 0, 4) . '.'
            : 'This Link account is already saved. We updated it.') : null;
        try { $saved = ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $gateway, $customer, $incomingId, $reference, $kept, $rows, $data, $identity, $consent, $key, $message, $validate, $updates, $matches, $receipt, $references, $autoPay) {
            User::where('id', $user->id)->firstOrFail();
            abort_unless($user->properties()->where('key', 'stripe_id')->first()?->value === $customer, 409);
            $validate(true, $references);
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
                $user->properties()->updateOrCreate(['key' => 'ae_stripe_method_' . $target], ['value' => json_encode([
                    'customer' => $customer, 'gateway_id' => $gateway->id, 'identity' => $identity,
                    'consent' => $consent + ['accepted_at' => time(), 'user_id' => $user->id],
                ], JSON_THROW_ON_ERROR)]);
            }
            $user->properties()->updateOrCreate(['key' => $key], ['value' => json_encode($receipt + ['reference' => $reference, 'message' => $message], JSON_THROW_ON_ERROR)]);
            // The card is saved with Auto Pay on, or neither; a finished save's retries return above and turn nothing on.
            if ($autoPay) Enrollment::enableFromPayment($user, $reference, $autoPay);
            return $message ? ['message' => $message] : true;
        }); } catch (UniqueConstraintViolationException $e) {
            // A duplicate may have been committed after this transaction's snapshot. Roll back first, then validate
            // from a fresh snapshot. Never update or acknowledge the row found only by the failed insert.
            if ($conflictRetried || DB::transactionLevel() > 0
                || !BillingAgreement::withTrashed()->where('external_reference', $incomingId)->first()) throw $e;
            return $this->persistSavedMethod($user, $method, $consent, $autoPay, true);
        }
        try {
            // The card is bound to its local row: detach this save's copy, with a send key frozen by its receipt. A failed
            // or unknown answer leaves the copy attached with its receipt, and its removal finishes it.
            if ($detach) $this->client->request('post', '/payment_methods/' . $incomingId . '/detach', [], $key . '_detach');
        } catch (ConnectionException | RequestException $e) {
            Log::warning('ae_stripe_saved_copy_detach_failed', ['error' => get_class($e)]);
        }
        return $saved;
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
        $customer = $user->properties()->where('key', 'stripe_id')->first()?->value;
        if (!$customer || ($setupIntent->customer ?? null) !== $customer) return false;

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
