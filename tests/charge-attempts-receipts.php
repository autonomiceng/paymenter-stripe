<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, BillingAgreement, Invoice, Notification, User};
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{DB, Http};

foreach ([false, true] as $enclosing) {
    $run('partial-payment-snapshot-' . ($enclosing ? 'enclosing' : 'top-level'), function ($invoice, $stripe) use ($gateway, $enclosing) {
        $invoice->total = 100;
        DB::$trackPaymentSnapshot = true;
        DB::$paymentSnapshot = null;
        DB::$beforeInvoiceLock = function () {
            ExtensionHelper::$payments['920:manual_partial'] = ['amount' => 40, 'status' => 'succeeded', 'gateway' => 'Other'];
        };
        $balance = fn () => invoke($gateway, 'withPaymentLock', $invoice,
            fn ($user, $current) => invoke($gateway, 'paymentBalance', $current));
        try {
            $amount = $enclosing ? DB::transaction(function () use ($balance) {
                DB::$paymentSnapshot = [];
                return $balance();
            }) : $balance();
            check($amount === 6000, 'A concurrent 40.00 partial payment leaves 60.00 due on a 100.00 invoice');
            $gateway->charge($invoice, 100, new BillingAgreement);
            check(count($stripe->charges) === 1 && $stripe->charges[0][1] === 6000,
                'Confirmation charges only the remaining 60.00 after the partial payment: ' . json_encode($stripe->charges));
        } finally {
            DB::$trackPaymentSnapshot = false; DB::$paymentSnapshot = null; DB::$beforeInvoiceLock = null;
        }
    });
}

$run('partial-payment-owned-nesting', function ($invoice) use ($gateway) {
    $invoice->total = 100;
    DB::$driver = 'mariadb'; DB::$trackPaymentSnapshot = true;
    try {
        $amount = \Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks::transaction('user:7', function () use ($gateway, $invoice) {
            User::where('id', 7)->firstOrFail();
            ExtensionHelper::$payments['920:manual_partial'] = ['amount' => 40, 'status' => 'succeeded', 'gateway' => 'Other'];
            return invoke($gateway, 'withPaymentLock', $invoice,
                fn ($user, $current) => invoke($gateway, 'paymentBalance', $current));
        });
        check($amount === 6000, 'An owned transaction sees a partial payment committed after its first read');
    } finally {
        DB::$driver = 'sqlite'; DB::$trackPaymentSnapshot = false; DB::$paymentSnapshot = null;
    }
});

$run('retire-foreign-settlement', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice);
    $invoice->status = 'cancelled';
    $other = new Invoice($invoice->user); $other->id = 921; $other->status = 'cancelled';
    Invoice::$rows[$other->id] = $other;
    $intent = $stripe->intents['pi_test1'];
    $intent->status = 'succeeded'; $intent->amount_received = 2000;

    // Keep a closed return reserved for the other invoice, then encounter the conflicting binding.
    $intent->metadata->invoice_id = $other->id;
    $stripe->failure = fn ($verb, $path) => $path === '/refunds' ? throw new ConnectionException('Returns unavailable') : null;
    $gateway->webhook(eventRequest($intent));
    $intent->metadata->invoice_id = $invoice->id;
    check($gateway->receiptReturnStatus($other, $intent->id, 'excess')['amount_minor'] === 2000, 'The fixture reserves a return on the other invoice');

    foreach ([false, true] as $nativeSuccess) {
        if ($nativeSuccess) {
            DB::$tables['ae_stripe_receipt_entries'] = [];
            DB::$tables['ae_stripe_receipts'] = [];
            ExtensionHelper::addPayment($other, 'AeStripe', 20, null, $intent->id);
        }
        check(!$gateway->cancelInvoicePayments($invoice) && $gateway->invoicePaymentOpen($invoice)
            && !isset(ExtensionHelper::$payments['920:' . $intent->id]),
            'Only settlement on the retiring invoice can release its attempt');
    }
});

$run('retire-3ds-outage-late-money', function ($invoice, $stripe) use ($gateway) {
    $gateway->boot(); legacyElementsIntent($gateway, $invoice);
    $intent = $stripe->intents['pi_test1']; $intent->status = 'requires_action';
    $stripe->failure = fn ($verb, $path) => str_ends_with($path, '/cancel') ? throw new ConnectionException('Cancellation transport unavailable') : null;
    DB::transaction(function () use ($invoice) {
        $invoice->status = 'cancelled';
        \Illuminate\Support\Facades\Event::$listeners[\App\Events\Invoice\Updated::class](new \App\Events\Invoice\Updated($invoice));
    });
    check($invoice->status === 'cancelled' && $intent->status === 'requires_action', 'Closure commits during a cancellation outage while an old 3DS tab remains open');
    // Stripe.js can finish authentication directly, without another local confirmation call.
    $intent->status = 'succeeded'; $intent->amount_received = $intent->amount;
    $applications = ExtensionHelper::$applications;
    $gateway->webhook(eventRequest($intent)); $gateway->webhook(eventRequest($intent));
    $gateway->retryChargeAttempts();
    $calls = count(Http::$calls);
    $gateway->retryChargeAttempts();
    $return = $gateway->receiptReturnStatus($invoice, $intent->id, 'excess');
    check($invoice->status === 'cancelled' && count(ExtensionHelper::$payments) === 1 && ExtensionHelper::$applications === $applications + 1
        && ExtensionHelper::$payments['920:' . $intent->id]['refunded_amount'] === 20.0,
        'Late 3DS receipt and return post atomically as zero native funding while the closed invoice stays closed');
    check($return['state'] === 'refunded' && $return['amount_minor'] === $intent->amount_received && count($stripe->refunds) === 1,
        'Combined stale-form recovery returns the whole closed-invoice receipt once without a staff step');
    check(checkoutCommand($invoice) === null && count(Http::$calls) === $calls
        && $gateway->receiptReturnStatus($invoice, $intent->id, 'excess')['key'] === $return['key'],
        'Retiring the checkout attempt preserves its ledger allocation and another attempt sweep makes no Stripe request');
});

$run('overpay-alert', function ($invoice, $stripe) use ($gateway) {
    $invoice->total = 15;
    $intent = (object) ['id' => 'pi_extra', 'status' => 'succeeded', 'customer' => 'cus_owner', 'currency' => 'usd', 'amount' => 2000, 'amount_received' => 2000, 'metadata' => (object) ['invoice_id' => 920, 'ae_stripe_gateway' => '1']];
    $stripe->intents[$intent->id] = $intent;
    DB::transaction(function () use ($gateway, $intent, $stripe) { $gateway->webhook(eventRequest($intent)); check(!Notification::$rows && !$stripe->refunds, 'Overpay return waits for commit'); });
    $gateway->webhook(eventRequest($intent));
    check(count(Notification::$rows) === 1 && count(Audit::$rows) === 1, 'Overpayment on a pending invoice returns excess automatically with one customer notice');
});
