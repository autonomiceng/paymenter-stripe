<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Index;
use Paymenter\Extensions\Gateways\AeStripe\Cards\SavedNotices;

use App\Models\{BillingAgreement, Service, User};
use Illuminate\Support\Facades\{Auth, DB, Log};

/** A new recurring service takes the account Auto Pay card, retried until bound, noted while pending. */
final class Inheritance
{
    /** Failed binding tries after which a new service's inheritance stops and the customer is told to choose. */
    public const MAX_TRIES = 10;

    public function __construct(private SavedNotices $savedNotices) {}

    public function invalidatePendingAutoPay(Service $service): void
    {
        if (!$service->isDirty('user_id') && !$service->isDirty('billing_agreement_id')) return;
        // Serialize cancellation before SQL, using the same row order as inheritance.
        ExtensionLocks::user($service->getOriginal('user_id'), function () use ($service) {
            $ownerId = $service->getOriginal('user_id');
            User::where('id', $ownerId)->firstOrFail();
            $current = Service::where('id', $service->id)->lockForUpdate()->firstOrFail();
            if ($current->user_id != $ownerId) throw new \Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException('Service ownership changed. Refresh and try again.');
            $pending = Account::pendingAutoPay($service);
            if (!$pending) return;
            if ($service->isDirty('billing_agreement_id') || $pending->userId == $ownerId) {
                if (!Account::clearPendingAutoPayIf($pending)) {
                    throw new \Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException('Auto Pay setup changed. Refresh and try again.');
                }
            }
        });
    }

    // Persist with the new service, before checkout commits. No card lock or binding belongs here.
    // A pause or active bundled Stripe still records the work; binding waits until AE Stripe takes card payments again.
    public function applyNewServiceAutoPay(Service $service): void
    {
        if ($service->billing_agreement_id || $service->subscription_id
            || ($service->plan?->type ?? null) !== 'recurring' || $service->status === Service::STATUS_CANCELLED) return;
        $owner = User::where('id', $service->user_id)->firstOrFail();
        if (!$consent = Account::consented($owner)) return;
        $pending = new PendingRow((int) $service->id, (int) $owner->id, $consent->consentGeneration);
        Account::setPendingAutoPay($pending);
        DB::afterCommit(fn () => $this->finishAutoPayInheritance((int) $owner->id, (int) $service->id, $pending));
    }

    // The scheduled pass also covers a process lost between commit and its callback.
    public function retryAutoPayInheritance(): void
    {
        try { $this->savedNotices->pruneSavedMethodNotices(); } catch (\Throwable $e) { $this->savedNotices->noticeWarning('AeStripe notice cleanup will retry'); }
        Account::servicesPendingAutoPay()
            ->chunkById(100, function ($services) {
                foreach ($services as $service) {
                    $this->finishAutoPayInheritance((int) $service->user_id, (int) $service->id, Account::pendingAutoPay($service));
                }
            });
    }

    private function finishAutoPayInheritance(int $ownerId, int $serviceId, ?PendingRow $pending = null): void
    {
        if ($pending === null) return;
        try {
            Index::withSavedMethodBindingLock($ownerId, fn () => ExtensionLocks::user($ownerId, function () use ($ownerId, $serviceId, $pending) {
                $user = User::where('id', $ownerId)->first();
                $service = Service::where('id', $serviceId)->lockForUpdate()->first();
                if (!$service || $service->user_id != $ownerId) return;
                if (Account::pendingAutoPay($service) != $pending) return;
                // Cleanup can move this consent to a verified same-card survivor without renewing it.
                $consent = $user ? Account::consented($user) : null;
                if ($consent?->consentGeneration !== $pending->consentGeneration || $pending->userId != $ownerId
                    || $service->billing_agreement_id || $service->subscription_id || ($service->plan?->type ?? null) !== 'recurring'
                    || $service->status === Service::STATUS_CANCELLED) {
                    Account::clearPendingAutoPay($service);
                    return;
                }
                if ($pending->stopped() || !BundledGateway::takesPayments()) return;
                $agreement = BillingAgreement::where('id', $consent->cardId)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
                Index::assertSavedMethodBindable($user, $agreement);
                $service->update(['billing_agreement_id' => $agreement->id]);
                Account::clearPendingAutoPay($service);
            }));
        } catch (\Throwable $e) {
            if ($e instanceof \Paymenter\Extensions\Gateways\AeStripe\SavedMethodBusyException) return;
            try {
                if (!BundledGateway::takesPayments()) return;
                // Persist bounded retry state without the busy cache lock; user then service rows still serialize opt-out.
                ExtensionLocks::user($ownerId, function () use ($ownerId, $serviceId, $pending) {
                    User::where('id', $ownerId)->first();
                    $service = Service::where('id', $serviceId)->where('user_id', $ownerId)->lockForUpdate()->first();
                    if (!$service || !Account::countPendingAutoPayTry($pending)) return;
                    if ($pending->attempts + 1 === self::MAX_TRIES) Log::error('AeStripe Auto Pay binding stopped after 10 tries', ['service_id' => $serviceId]);
                });
            } catch (\Throwable $storageError) {
                // The original pending record is still eligible for the next scheduled pass.
                try { Log::warning('AeStripe Auto Pay binding will retry', ['service_id' => $serviceId, 'error' => get_class($storageError)]); } catch (\Throwable $ignored) {}
            }
        }
    }

    public function deliverAutoPayPendingNotice($component, $context = null): void
    {
        $services = [];
        if ($component instanceof \App\Livewire\Services\Show) $services = [$component->service];
        elseif ($component instanceof \App\Livewire\Invoices\Show && $component->invoice->user_id == Auth::id()) {
            foreach ($component->recurringServices()->get() as $item) if ($item->reference) $services[] = $item->reference;
        }
        $states = [];
        foreach ($services as $service) {
            $pending = Account::pendingAutoPay($service);
            if ($service->user_id != Auth::id() || $service->billing_agreement_id || $pending?->userId != Auth::id()
                || $service->subscription_id || $service->status === Service::STATUS_CANCELLED || ($service->plan?->type ?? null) !== 'recurring') continue;
            $state = $pending->stopped() ? 'stopped' : (!BundledGateway::takesPayments() ? 'paused' : 'pending');
            $states[$service->id] = [$state, $pending->consentGeneration];
        }
        ksort($states);
        $hash = hash('sha256', json_encode($states, JSON_THROW_ON_ERROR));
        $previous = function_exists('Livewire\\store') ? \Livewire\store($component)->get('aeStripePendingState') : null;
        $context?->addMemo('aeStripePendingState', $hash);
        if (!$states || $previous === $hash) return;
        $kinds = array_column(array_values($states), 0);
        $message = in_array('stopped', $kinds, true)
            ? 'Auto Pay could not be set up. Choose a payment method on the service, or pay invoices manually.'
            : (in_array('paused', $kinds, true)
                ? 'Auto Pay setup is paused. We will retry when card payments resume. You can still pay invoices manually.'
                : 'Auto Pay setup is pending. We will retry automatically. You can still pay invoices manually.');
        $component->notify($message, 'warning');
    }
}
