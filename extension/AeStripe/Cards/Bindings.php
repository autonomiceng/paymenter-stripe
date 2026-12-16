<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException;
use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Rules;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;

use App\Models\{BillingAgreement, Invoice, Service, User};
use Illuminate\Support\Facades\Auth;

/** Setting or clearing the saved method a service pays with, from the customer pages and the staff service form. */
final class Bindings
{
    public static function configureStaffAutoPay(): void
    {
        if (!class_exists(\Filament\Forms\Components\Select::class)) return;
        \Filament\Forms\Components\Select::configureUsing(function ($field) {
            if ($field->getName() !== 'billing_agreement_id') return;
            // An already empty select cannot distinguish None from an unrelated staff save.
            $field->hintAction(\Filament\Actions\Action::make('aeStripeAutoPayOff')->label('Turn off Auto Pay')
                ->visible(fn ($livewire) => $livewire instanceof \App\Admin\Resources\ServiceResource\Pages\EditService
                    && !$livewire->getRecord()->subscription_id
                    && (Account::pendingAutoPay($livewire->getRecord()) !== null
                        || $livewire->getRecord()->billingAgreement?->gateway?->extension === 'AeStripe'))
                ->action(function ($livewire) {
                    $record = $livewire->getRecord();
                    \Illuminate\Support\Facades\Gate::authorize('update', $record);
                    ExtensionLocks::user($record->user_id, function () use ($record) {
                        User::where('id', $record->user_id)->firstOrFail();
                        $service = Service::where('id', $record->id)->where('user_id', $record->user_id)->lockForUpdate()->firstOrFail();
                        abort_if((bool) $service->subscription_id, 409, 'This service pays through a Stripe subscription, so Auto Pay cannot change here. Change its card on the subscription in Stripe.');
                        $current = $service->billingAgreement;
                        abort_if($current && $current->gateway?->extension !== 'AeStripe', 409, 'The payment method changed. Refresh this service and try again.');
                        Account::clearPendingAutoPay($service);
                        $service->update(['billing_agreement_id' => null]);
                    });
                    $livewire->data['billing_agreement_id'] = null;
                    \Filament\Notifications\Notification::make()->title('Auto Pay is off for this service.')->success()->send();
                }));
        });
    }

    // Replace native binding writes only for this gateway; payment execution stays in the native handler.
    public static function bindNativeSavedMethod($component, string $method, callable $returnEarly): void
    {
        if ($component instanceof \App\Livewire\Services\Show && $method === 'clearBillingAgreement'
            && Account::pendingAutoPay($component->service) !== null) {
            ExtensionLocks::user(Auth::id(), function () use ($component) {
                User::where('id', Auth::id())->firstOrFail();
                $service = Service::where('id', $component->service->id)->where('user_id', Auth::id())->lockForUpdate()->firstOrFail();
                Account::clearPendingAutoPay($service);
                $service->update(['billing_agreement_id' => null]);
                $component->service = $service;
                $component->selectedMethod = null;
            });
            $returnEarly();
            return;
        }
        $servicePage = $component instanceof \App\Livewire\Services\Show && $method === 'updateBillingAgreement';
        $invoicePage = $component instanceof \App\Livewire\Invoices\Show && $method === 'processPayment'
            && $component->setAsDefault && $component->invoice->status === 'pending';
        if (!$servicePage && !$invoicePage) return;
        $gateway = Settings::gatewayQuery()->firstOrFail();
        $agreement = BillingAgreement::where('ulid', $component->selectedMethod)->where('user_id', Auth::id())->where('gateway_id', $gateway->id)->first();
        if (!$agreement) return;
        try {
            Index::withSavedMethodBindingLock((int) Auth::id(), function () use ($component, $agreement, $gateway, $servicePage) {
                ExtensionLocks::user(Auth::id(), function () use ($component, $agreement, $gateway, $servicePage) {
                    $user = User::where('id', Auth::id())->firstOrFail();
                    $current = BillingAgreement::where('id', $agreement->id)->where('user_id', $user->id)->where('gateway_id', $gateway->id)->lockForUpdate()->first();
                    if (!$current) throw new SavedMethodRetryException(Index::BINDING_RETRY);
                    if (!BundledGateway::takesPayments()) throw new SavedMethodRetryException(Rules::PAUSED);
                    if (Rules::oneTimeOnly($user)) throw new SavedMethodRetryException(Rules::ONE_TIME_ONLY);
                    Index::assertSavedMethodBindable($user, $current);
                    if ($servicePage) {
                        $service = Service::where('id', $component->service->id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
                        if ($service->subscription_id) throw new SavedMethodRetryException('This service pays through a Stripe subscription, so its payment method cannot change here. Open a ticket to change it.');
                        $service->update(['billing_agreement_id' => $current->id]);
                        Account::clearPendingAutoPay($service);
                        $component->service = $service;
                        $component->showBillingAgreement = false;
                        return;
                    }
                    $invoice = Invoice::where('id', $component->invoice->id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
                    abort_unless($invoice->status === 'pending', 409);
                    $count = 0;
                    foreach ($component->recurringServices()->get() as $item) {
                        $service = Service::where('id', $item->reference_id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
                        if ($service->subscription_id) continue;
                        $service->update(['billing_agreement_id' => $current->id]);
                        Account::clearPendingAutoPay($service);
                        ++$count;
                    }
                    if ($count) $component->notify('Your services now renew with this payment method.', 'success');
                    $component->setAsDefault = false;
                });
            });
            if ($servicePage) $returnEarly();
        } catch (SavedMethodRetryException $e) {
            $component->notify($e->getMessage(), 'warning');
            $returnEarly();
        }
    }
}
