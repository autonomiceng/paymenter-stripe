<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\{Account, Enrollment};
use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Attempt;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Client, ErrorRead, Settings, Turn};
use Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException;

use App\Models\{BillingAgreement, Service, User};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException;
use Illuminate\Support\Facades\{DB, Log};

/** Removing a saved payment method and every saved copy of it from Stripe, resumed after a lost reply. */
final class Removal
{
    /** Whether Stripe answered the last removal with an error that ends the run. */
    private bool $stripeStopped = false;

    public function __construct(private Client $client) {}

    /** Both enrollment paths hold the saved-method lock until the user transaction and its callbacks finish. */
    public function afterReplacement(User $user, BillingAgreement $old, int $next): void
    {
        Index::markReplacement($user, $old, $next);
        if (DB::transactionLevel() === 1) DB::afterCommit(fn () => $this->finishReplacement($user, $old->external_reference));
    }

    public function retryReplacedCards(): void
    {
        if (!BundledGateway::takesPayments()) return;
        $this->stripeStopped = false;
        foreach (Turn::rows(Index::replacements()->orderBy('tried_at')->get()) as $row) {
            Index::replacements()->where('user_id', $row->user_id)->where('reference', $row->reference)->update(['tried_at' => time()]);
            try {
                Index::withSavedMethodBindingLock($row->user_id, fn () => $this->finishReplacement(User::findOrFail($row->user_id), $row->reference));
            } catch (SavedMethodRetryException $e) {
                // A save or removal already holds this customer's lock. The next run checks again.
            }
            if ($this->stripeStopped) break;
        }
    }

    /** Recheck under the user lock before asking Stripe. Paymenter normally deletes the clicked row after removal. */
    private function finishReplacement(User $user, string $reference): void
    {
        try {
            $pending = fn () => Index::replacements()->where('user_id', $user->id)->where('reference', $reference);
            $pair = ExtensionLocks::user($user->id, function () use ($user, $reference, $pending) {
                if (!$row = $pending()->first()) return null;
                $gateway = Settings::gatewayQuery()->firstOrFail();
                $owned = fn () => BillingAgreement::where('user_id', $user->id)->where('gateway_id', $gateway->id);
                $old = $owned()->where('external_reference', $reference)->first();
                $next = $owned()->where('id', $row->replaced_by)->first();
                $mine = $old && $row->gateway_id == $gateway->id && Customers::owns($user, $row->customer);
                // A started removal finishes even without the new card.
                if ($mine && $this->members($user, $reference)) return [$old, null];
                if (!$mine || !$next || Account::autoPayCharges($user, $old->id)
                    || Index::savedMethodUnavailable($user, $next->external_reference, $row->customer, $gateway)) {
                    $pending()->update(['replaced_by' => null]);
                    return null;
                }
                return [$old, $next];
            });
            if (!$pair) return;
            [$old, $next] = $pair;
            if (!$this->removeSavedMethodCopies($old, $next, plannedOnly: !$next)) return;
            ExtensionLocks::user($user->id, function () use ($old, $pending) {
                $old->delete();
                $pending()->update(['replaced_by' => null]);
            });
        } catch (\Throwable $e) {
            ErrorRead::report($e, 'replaced card removal');
        }
    }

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

    private function plan($user, string $clicked)
    {
        return DB::table('ae_stripe_card_removals')->where('user_id', $user->id)->where('clicked', $clicked);
    }

    private function members($user, string $clicked): array
    {
        return array_column([...$this->plan($user, $clicked)->get()], null, 'reference');
    }

    /** $plannedOnly finishes a started removal. A copy of the same card saved since then stays. */
    private function removeSavedMethodCopies(BillingAgreement $agreement, ?BillingAgreement $replacement = null, bool $plannedOnly = false): bool
    {
        $gateway = Settings::gatewayQuery()->firstOrFail();
        $clicked = $agreement->external_reference;
        $user = User::where('id', $agreement->user_id)->firstOrFail();
        $previous = $this->members($user, $clicked);
        $resume = ($previous[$clicked]->gateway_id ?? null) == $gateway->id;
        if ($resume) $this->reconcileRemoval($user, $gateway, $clicked);
        try {
            if ($resume && !Customers::owns($user, $previous[$clicked]->customer)) {
                // A changed customer can verify a lost reply but cannot authorize another detach.
                foreach ($previous as $reference => $member) {
                    if ($member->detached) continue;
                    $remote = $this->client->readSavedMethod($reference);
                    if (!$remote || (($remote->id ?? null) === $reference && ($remote->customer ?? null) === null)) {
                        $this->confirm($user, $gateway, $member->customer, $clicked, $reference, false);
                    }
                }
                $this->reconcileRemoval($user, $gateway, $clicked);
                return false;
            }
            $snapshot = ExtensionLocks::user($user->id, function () use ($user, $agreement, $gateway, $clicked) {
                $current = BillingAgreement::withTrashed()->where('external_reference', $clicked)->first();
                if (!$current || $current->id != $agreement->id || $current->user_id != $user->id || $current->gateway_id != $gateway->id) return null;
                return [Customers::id($user), BillingAgreement::where('user_id', $user->id)->where('gateway_id', $gateway->id)->get(),
                    Saves::incoming($user, includeRetired: true)];
            });
            if (!$snapshot || !$snapshot[0]) return false;
            [$customer, $rows, $incoming] = $plannedOnly ? [$snapshot[0], [], []] : $snapshot;
            if ($resume && ($previous[$clicked]->customer !== $customer || $previous[$clicked]->agreement_id != $agreement->id)) return false;
            $found = $this->removalCopies($user, $gateway, $customer, $agreement, $rows, $incoming, $resume ? $previous : [], $replacement);
            if (!$found) return false;
            [$method, $identity, $references, $attached] = $found;
            if ($plannedOnly && ExtensionLocks::user($user->id, fn () => $this->inUse($user, array_intersect_key($references, $attached)))) {
                // Staff chose the card for a service since. A copy Stripe already detached still counts as removed.
                foreach (array_diff_key($references, $attached) as $reference => $id) $this->confirm($user, $gateway, $customer, $clicked, $reference, true);
                $this->reconcileRemoval($user, $gateway, $clicked);
                $this->endPlan($user, $clicked);
                return false;
            }
            $planned = ExtensionLocks::user($user->id, fn () => $this->planRemoval($user, $gateway, $customer, $clicked, $references, $identity, $previous, $replacement));
            if (!$planned) return false;
            // Discovery puts the clicked method last so a partial failure leaves it available for retry.
            foreach ($references as $reference => $id) {
                if (isset($attached[$reference])) {
                    $ready = ExtensionLocks::user($user->id, fn () => Customers::owns($user, $customer) && !Attempt::sending($user, $references));
                    if (!$ready) {
                        $this->reconcileRemoval($user, $gateway, $clicked);
                        return false;
                    }
                    $this->client->request('post', '/payment_methods/' . $reference . '/detach');
                }
                $this->confirm($user, $gateway, $customer, $clicked, $reference, true);
            }
        } catch (RequestException $e) {
            $this->stripeStopped = $e->error->stopsRun();
            Log::warning('AeStripe card removal will retry: Stripe method read failed', ['error' => get_class($e)]);
            if ($resume || !empty($planned)) $this->reconcileRemoval($user, $gateway, $clicked);
            return false;
        }
        $removed = $this->reconcileRemoval($user, $gateway, $clicked);
        if (!$replacement && !$plannedOnly && $removed && !$method && $identity === null) {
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

    /** Return the original agreement ids and which references still need a detach. */
    private function removalCopies($user, $gateway, $customer, $agreement, $rows, array $incoming, array $previous, ?BillingAgreement $replacement): ?array
    {
        $clicked = $agreement->external_reference;
        $method = $this->client->readSavedMethod($clicked);
        if ($method && (($method->id ?? null) !== $clicked || !in_array($method->customer ?? null, [null, $customer], true))) return null;
        $identity = $method ? Details::savedMethodIdentity($method) : (Index::savedMethodIndex($user, $clicked, $customer, $gateway)['identity'] ?? null);
        $references = $attached = [];
        $local = array_column([...$rows], 'id', 'external_reference');
        // Previous members still need verification even when hidden or now missing at Stripe.
        $candidates = $identity === null ? [] : $local + array_fill_keys($incoming, null);
        $candidates += array_column($previous, 'agreement_id', 'reference');
        if ($replacement) $candidates[$replacement->external_reference] = $replacement->id;
        unset($candidates[$clicked]);
        foreach ($candidates as $reference => $id) {
            if (!$id && !isset($previous[$reference])) {
                $known = Index::savedMethodIndex($user, $reference, $customer, $gateway);
                if (isset($known['identity']) && $known['identity'] !== $identity) continue;
            }
            $remote = $this->client->readSavedMethod($reference);
            if ($replacement && $reference === $replacement->external_reference) {
                // A replacement no longer attached to this customer cannot stand in for the old card.
                $check = $remote ? SavedCardCheck::ofReply($remote, $reference, $customer) : SavedCardCheck::Gone;
                if ($check === SavedCardCheck::Gone) {
                    ExtensionLocks::user($user->id, fn () => Index::replacements()->where('user_id', $user->id)
                        ->where('reference', $clicked)->update(['replaced_by' => null]));
                }
                if ($check !== SavedCardCheck::Usable) return null;
                if ($identity === null) continue;
            }
            $matches = ($remote->id ?? null) === $reference && in_array($remote->customer ?? null, [null, $customer], true)
                && Details::savedMethodIdentity($remote) === $identity;
            if (isset($previous[$reference])) {
                if ($remote && !$matches) return null;
                $id = $previous[$reference]->agreement_id;
            } elseif (!$matches || (!$id && !isset($remote->customer))) continue;
            $references[$reference] = $id;
            if (isset($remote->customer)) $attached[$reference] = true;
        }
        $references[$clicked] = $agreement->id;
        if (isset($method->customer)) $attached[$clicked] = true;
        return [$method, $identity, $references, $attached];
    }

    /** Publish all members and method blockers together, preserving each original id and outcome on retry. */
    private function planRemoval($user, $gateway, $customer, string $clicked, array $references, ?string $identity, array $previous, ?BillingAgreement $replacement): bool
    {
        if (!Customers::owns($user, $customer) || $this->members($user, $clicked) != $previous || Attempt::sending($user, $references)) return false;
        foreach ($references as $reference => $id) {
            $row = BillingAgreement::withTrashed()->where('external_reference', $reference)->first();
            if ($row?->id != $id || ($row && ($row->user_id != $user->id || $row->gateway_id != $gateway->id))) return false;
        }
        if ($replacement) {
            // Removal covers every verified copy. Never detach the replacement or another card still in use.
            $pending = Index::replacements()->where('user_id', $user->id)->where('reference', $clicked);
            if ($pending->first()?->replaced_by != $replacement->id) return false;
            if (in_array($replacement->id, $references) || $this->inUse($user, $references)) {
                $pending->update(['replaced_by' => null]);
                return false;
            }
        }
        if ($previous && $previous[$clicked]->gateway_id != $gateway->id) {
            $this->plan($user, $clicked)->delete();
            $previous = [];
        }
        foreach ($references as $reference => $id) {
            if (!isset($previous[$reference])) {
                DB::table('ae_stripe_card_removals')->insert(['user_id' => $user->id, 'clicked' => $clicked, 'reference' => $reference,
                    'customer' => $customer, 'gateway_id' => $gateway->id, 'agreement_id' => $id]);
            }
            Index::replace($user, $reference, $customer, $gateway, $identity, null, $clicked);
        }
        return true;
    }

    /** Under the user lock: Auto Pay or a service that is not cancelled pays with one of these agreements. */
    private function inUse(User $user, array $references): bool
    {
        $ids = array_filter(array_values($references));
        return in_array(Account::autoPayCard($user), $ids)
            || Service::whereIn('billing_agreement_id', $ids)->whereNot('status', Service::STATUS_CANCELLED)->exists();
    }

    /** The cards Stripe still holds stay saved and can be charged again. */
    private function endPlan(User $user, string $clicked): void
    {
        ExtensionLocks::user($user->id, function () use ($user, $clicked) {
            $this->plan($user, $clicked)->delete();
            Index::release($user, $clicked);
        });
    }

    private function confirm($user, $gateway, string $customer, string $clicked, string $reference, bool $updateMethod): void
    {
        ExtensionLocks::user($user->id, function () use ($user, $gateway, $customer, $clicked, $reference, $updateMethod) {
            $this->plan($user, $clicked)->where('reference', $reference)->where('customer', $customer)
                ->where('gateway_id', $gateway->id)->update(['detached' => true]);
            if ($updateMethod) Index::removed($user, $reference, $customer, $gateway, $clicked);
        });
    }

    private function reconcileRemoval($user, $gateway, string $clicked): bool
    {
        return ExtensionLocks::user($user->id, function () use ($user, $gateway, $clicked) {
            $members = $this->members($user, $clicked);
            if (($members[$clicked]->gateway_id ?? null) != $gateway->id) return false;
            $valid = Customers::owns($user, $members[$clicked]->customer);
            $owned = [];
            foreach ($members as $reference => $member) {
                if ($member->agreement_id === null) continue;
                $row = BillingAgreement::withTrashed()->where('external_reference', $reference)->first();
                if (!$row || $row->id != $member->agreement_id || $row->user_id != $user->id || $row->gateway_id != $gateway->id) {
                    $valid = false;
                } elseif ($member->detached) $owned[$reference] = $row;
            }
            foreach ($owned as $reference => $row) {
                Enrollment::autoPayCardRemoved($user, (int) $row->id);
                // Leave core its normal clicked-row deletion only when final validation succeeds.
                if (($reference !== $clicked || !$valid) && !$row->trashed()) $row->delete();
            }
            $confirmed = array_keys(array_filter($members, fn ($member) => $member->detached));
            Saves::retire($user, $confirmed);
            return $valid && count($confirmed) === count($members);
        });
    }
}
