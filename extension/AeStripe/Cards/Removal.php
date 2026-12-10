<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Enrollment;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;
use Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException;

use App\Models\{BillingAgreement, Gateway, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\Log;

/** Removing a saved payment method and every saved copy of it from Stripe, resumed after a lost reply. */
final class Removal
{
    public function __construct(private Client $client, private Saving $saving) {}

    public function cancelBillingAgreement(BillingAgreement $billingAgreement): bool
    {
        try {
            $lock = Index::savedMethodLock((int) $billingAgreement->user_id);
        } catch (SavedMethodRetryException $e) {
            return false;
        }
        if (!$lock->get()) return false;
        try {
            return $this->removeSavedMethodCopies($billingAgreement);
        } finally {
            $lock->release();
        }
    }

    private function removeSavedMethodCopies(BillingAgreement $agreement): bool
    {
        $gateway = Gateway::where('extension', 'AeStripe')->firstOrFail();
        $journalKey = 'ae_stripe_removal_' . $agreement->external_reference;
        $owner = User::where('id', $agreement->user_id)->firstOrFail();
        $previous = json_decode($owner->properties()->where('key', $journalKey)->first()?->value ?? 'null', true);
        if (($previous['gateway_id'] ?? null) == $gateway->id && ($previous['user_id'] ?? null) == $owner->id) {
            // Confirmed detach progress remains authorized even when a different planned row was reassigned.
            ExtensionLocks::transaction('user:' . $owner->id, fn () => $this->reconcileRemoval($owner, $gateway, $journalKey, $previous, $agreement->external_reference));
        }
        if (($previous['gateway_id'] ?? null) == $gateway->id && ($previous['user_id'] ?? null) == $owner->id
            && ($previous['customer'] ?? null) !== $owner->properties()->where('key', 'stripe_id')->first()?->value) {
            // A lost detach/progress response is resolved by a read, never by another owner's authorization.
            try {
                foreach ($previous['copies'] as $reference => $id) {
                    if (isset($previous['detached'][$reference])) continue;
                    $remote = $this->saving->readSavedMethod($reference);
                    if (!$remote || (($remote->id ?? null) === $reference && ($remote->customer ?? null) === null)) $previous['detached'][$reference] = true;
                }
            } catch (ConnectionException | RequestException $e) {
                Log::warning('AeStripe card removal will retry: Stripe method read failed', ['error' => get_class($e)]);
            }
            ExtensionLocks::transaction('user:' . $owner->id, fn () => $this->reconcileRemoval($owner, $gateway, $journalKey, $previous, ''));
            return false;
        }
        $snapshot = ExtensionLocks::transaction('user:' . $agreement->user_id, function () use ($agreement, $gateway) {
            $user = User::where('id', $agreement->user_id)->firstOrFail();
            $current = BillingAgreement::withTrashed()->where('external_reference', $agreement->external_reference)->first();
            if (!$current || $current->id != $agreement->id || $current->user_id != $user->id || $current->gateway_id != $gateway->id) return null;
            return [$user, $current, $user->properties()->where('key', 'stripe_id')->first()?->value,
                BillingAgreement::where('user_id', $user->id)->where('gateway_id', $gateway->id)->get(),
                $user->properties()->where('key', 'like', 'ae_stripe_saved_%')->get()];
        });
        if (!$snapshot) return false;
        [$user, $current, $customer, $rows, $receipts] = $snapshot;
        if (!$customer) return false;
        try {
            $method = $this->saving->readSavedMethod($current->external_reference);
            if (($method->customer ?? null) !== null && ($method->customer ?? null) !== $customer) return false;
            if ($method && ($method->id ?? null) !== $current->external_reference) return false;
            $identity = Details::savedMethodIdentity($method);
            // Only a server-verified, customer-scoped index can recover a missing method's identity.
            if (!$method) $identity = Index::savedMethodIndex($user, $current->external_reference, $customer, $gateway)['identity'] ?? null;
            $copies = [$current->external_reference => $method];
            $matched = [$current];
            if ($identity !== null) {
                foreach ($rows as $row) {
                    if ($row->external_reference === $current->external_reference) continue;
                    $remote = $this->saving->readSavedMethod($row->external_reference);
                    if (($remote->id ?? null) === $row->external_reference && in_array($remote->customer ?? null, [null, $customer], true)
                        && Details::savedMethodIdentity($remote) === $identity) {
                        $copies[$row->external_reference] = $remote;
                        $matched[] = $row;
                    }
                }
                // Hidden copies have no local row: saved before saving detached them, or their detach failed. Their receipts find them.
                foreach ($receipts as $property) {
                    $receipt = json_decode($property->value, true);
                    $incoming = $receipt['incoming'] ?? null;
                    if (!$incoming || array_key_exists($incoming, $copies)
                        || ($receipt['consent']['user_id'] ?? null) != $user->id) continue;
                    $known = Index::savedMethodIndex($user, $incoming, $customer, $gateway);
                    if (isset($known['identity']) && $known['identity'] !== $identity) continue;
                    $remote = $this->saving->readSavedMethod($incoming);
                    if (($remote->id ?? null) === $incoming && ($remote->customer ?? null) === $customer
                        && Details::savedMethodIdentity($remote) === $identity) $copies[$incoming] = $remote;
                }
            }
            // Resume receipt-only copies even after a previous detach lost its response or became a 404.
            if (($previous['customer'] ?? null) === $customer && ($previous['gateway_id'] ?? null) == $gateway->id) {
                foreach ($previous['copies'] as $reference => $id) {
                    if (array_key_exists($reference, $copies)) continue;
                    $remote = $this->saving->readSavedMethod($reference);
                    if ($remote && (($remote->id ?? null) !== $reference || !in_array($remote->customer ?? null, [null, $customer], true)
                        || Details::savedMethodIdentity($remote) !== $identity)) return false;
                    $copies[$reference] = $remote;
                    if ($id !== null) {
                        $row = BillingAgreement::withTrashed()->where('external_reference', $reference)->first();
                        if (!$row || $row->id != $id || $row->user_id != $user->id || $row->gateway_id != $gateway->id) return false;
                        $matched[] = $row;
                    }
                }
            }
            $journal = ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $gateway, $customer, $copies, $matched, $journalKey, $identity) {
                User::where('id', $user->id)->firstOrFail();
                if ($user->properties()->where('key', 'stripe_id')->first()?->value !== $customer) return false;
                foreach ($copies as $reference => $remote) {
                    $row = BillingAgreement::withTrashed()->where('external_reference', $reference)->first();
                    if ($row && ($row->user_id != $user->id || $row->gateway_id != $gateway->id)) return false;
                }
                foreach ($matched as $match) {
                    $row = BillingAgreement::withTrashed()->where('external_reference', $match->external_reference)->first();
                    if (!$row || $row->id != $match->id) return false;
                }
                $references = array_fill_keys(array_keys($copies), null);
                foreach ($matched as $match) $references[$match->external_reference] = $match->id;
                if (Index::savedMethodCopiesInUse($user, $references)) return false;
                $old = json_decode(PaymentLock::lockedUserProperty($user, $journalKey)?->value ?? 'null', true);
                $journal = ['user_id' => $user->id, 'gateway_id' => $gateway->id, 'customer' => $customer,
                    'identity' => $identity, 'copies' => [], 'detached' => []];
                if (($old['customer'] ?? null) === $customer && ($old['gateway_id'] ?? null) == $gateway->id) {
                    $journal['copies'] = $old['copies'];
                    $journal['detached'] = $old['detached'];
                }
                foreach ($copies as $reference => $remote) {
                    $journal['copies'][$reference] = null;
                    foreach ($matched as $match) if ($match->external_reference === $reference) $journal['copies'][$reference] = $match->id;
                    // A removal in progress cannot be undone by a delayed or differently sourced save.
                    $index = Index::savedMethodIndex($user, $reference, $customer, $gateway);
                    $user->properties()->updateOrCreate(['key' => 'ae_stripe_method_' . $reference], ['value' => json_encode(
                        array_replace($index, ['customer' => $customer, 'gateway_id' => $gateway->id, 'identity' => $identity, 'removing' => $journalKey]), JSON_THROW_ON_ERROR)]);
                }
                $user->properties()->updateOrCreate(['key' => $journalKey], ['value' => json_encode($journal, JSON_THROW_ON_ERROR)]);
                return $journal;
            });
            if (!$journal) return false;
            // Detach the visible method last. If any copy fails, keep the local rows and retry the same removal.
            $visible = $copies[$current->external_reference];
            unset($copies[$current->external_reference]);
            $copies[$current->external_reference] = $visible;
            foreach ($copies as $reference => $remote) {
                if (ExtensionLocks::transaction('user:' . $user->id, fn () => Index::savedMethodCopiesInUse($user, $journal['copies']))) return false;
                if (($remote->customer ?? null) === $customer) $this->client->request('post', '/payment_methods/' . $reference . '/detach');
                $journal['detached'][$reference] = true;
                ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $gateway, $customer, $reference, $journalKey, $journal) {
                    User::where('id', $user->id)->firstOrFail();
                    $index = Index::savedMethodIndex($user, $reference, $customer, $gateway);
                    unset($index['removing']);
                    $index['removed'] = true;
                    $user->properties()->updateOrCreate(['key' => 'ae_stripe_method_' . $reference], ['value' => json_encode($index, JSON_THROW_ON_ERROR)]);
                    $user->properties()->updateOrCreate(['key' => $journalKey], ['value' => json_encode($journal, JSON_THROW_ON_ERROR)]);
                });
            }
        } catch (ConnectionException | RequestException $e) {
            Log::warning('AeStripe card removal will retry: Stripe method read failed', ['error' => get_class($e)]);
            if (isset($journal) && is_array($journal)) ExtensionLocks::transaction('user:' . $user->id, fn () => $this->reconcileRemoval($user, $gateway, $journalKey, $journal, ''));
            return false;
        }
        $removed = ExtensionLocks::transaction('user:' . $user->id, fn () => $this->reconcileRemoval($user, $gateway, $journalKey, $journal, $current->external_reference));
        if ($removed && !$method && $identity === null) {
            $notice = ['type' => 'warning', 'message' => 'This payment method was already removed in Stripe. We removed it here, but other copies of this card may remain. Open a ticket to have them removed.'];
            \Illuminate\Support\Facades\Session::flash('notification', $notice);
            // Native removal runs after bootHasNotifications. Notify before Livewire collects dispatched events.
            if (function_exists('Livewire\\on')) app(\Livewire\EventBus::class)->before('dehydrate', static function ($component) use ($notice) {
                if (\Illuminate\Support\Facades\Session::get('notification') !== $notice || !method_exists($component, 'notify')) return;
                \Illuminate\Support\Facades\Session::forget('notification');
                $component->notify($notice['message'], $notice['type']);
            });
        }
        return $removed;
    }

    // The journal records the original authorization and proven provider outcomes, independently of stripe_id changes.
    private function reconcileRemoval($user, $gateway, string $key, array $journal, string $clicked): bool
    {
        User::where('id', $user->id)->firstOrFail();
        $valid = $user->properties()->where('key', 'stripe_id')->first()?->value === $journal['customer'];
        $owned = [];
        foreach ($journal['copies'] as $reference => $id) {
            if ($id === null) continue;
            $row = BillingAgreement::withTrashed()->where('external_reference', $reference)->first();
            if (!$row || $row->id != $id || $row->user_id != $user->id || $row->gateway_id != $gateway->id) {
                $valid = false;
                continue;
            }
            $owned[$reference] = $row;
        }
        foreach ($owned as $reference => $row) {
            if (!isset($journal['detached'][$reference])) continue;
            Enrollment::autoPayCardRemoved($user, (int) $row->id);
            // Leave core its normal clicked-row deletion only when final validation succeeds.
            if (($reference !== $clicked || !$valid) && !$row->trashed()) $row->delete();
        }
        foreach ($user->properties()->where('key', 'like', 'ae_stripe_saved_%')->get() as $property) {
            $receipt = json_decode($property->value, true);
            if (($receipt['consent']['user_id'] ?? null) != $user->id
                || (!isset($journal['detached'][$receipt['incoming'] ?? '']) && !isset($journal['detached'][$receipt['reference'] ?? '']))) continue;
            $receipt['removed'] = true;
            $user->properties()->updateOrCreate(['key' => $property->key], ['value' => json_encode($receipt, JSON_THROW_ON_ERROR)]);
        }
        $journal['complete'] = count($journal['copies']) === count($journal['detached']);
        $user->properties()->updateOrCreate(['key' => $key], ['value' => json_encode($journal, JSON_THROW_ON_ERROR)]);
        return $valid && $journal['complete'];
    }
}
