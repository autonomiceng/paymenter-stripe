<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

/** What Paymenter's console runs for this extension: each owner's retry on its schedule, and the commands. */
final class Console
{
    public static function register(Subscriptions\Schedules $schedules, AutoPay\Inheritance $inheritance, Payments\Charges $charges,
        Cards\AfterPayment $afterPayment, Receipts\Returns $returns, Payments\Fees $fees): void
    {
        // Each deletion owns its provider guard. Recovery must also run on file-cache installations.
        app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $schedules->retrySubscriptionCancellations())
            ->name('ae-stripe:subscription-cancellations')->everyFiveMinutes());
        app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $inheritance->retryAutoPayInheritance())
            ->name('ae-stripe:auto-pay-inheritance')->everyMinute()->onOneServer()->withoutOverlapping(5));
        app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(function () use ($charges, $afterPayment) {
            $charges->retryChargeAttempts();
            $afterPayment->retrySavedMethodNotices();
        })
            ->name('ae-stripe:charge-attempts')->everyFiveMinutes()->onOneServer()->withoutOverlapping(60));
        app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $returns->retryReceiptReturns())
            ->name('ae-stripe:receipt-returns')->everyFiveMinutes()->onOneServer()->withoutOverlapping(60));
        app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $fees->retryPaymentFees())
            ->name('ae-stripe:payment-fees')->hourly()->onOneServer()->withoutOverlapping(55));
        \Illuminate\Console\Application::starting(function ($artisan) {
            $artisan->resolve(ResolveChargeCommand::class);
            $artisan->resolve(DeduplicateCardsCommand::class);
            $artisan->resolve(AdoptBundledCommand::class);
        });
    }
}
