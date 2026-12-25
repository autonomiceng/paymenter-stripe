<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Domains renewal retries after cutover: what a send may still do once it reached Stripe. Loaded by tests/renewal-retries.php.
use App\Models\{BillingAgreement, Gateway, Notification, Service, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\{DB, Http};
use function fakeStripeClock as time;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Payer, PaymentRequest, RenewalState};

$run('renewal-domains-after-cutover', function ($invoice, $stripe) use ($gateway, $cutoverFixture, $dueRetry, $suffixes) {
    $cutoverFixture($invoice, $stripe);
    $calls = count(Http::$calls);
    try {
        $blocked = false;
        try { $gateway->charge($invoice, 20, new BillingAgreement); }
        catch (\Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException) { $blocked = true; }
        check($blocked && !$stripe->intents,
            'The previous scheduler entry point cannot initiate a retained renewal after the cutover');
        $stripe->beforeCreate = function () use ($gateway, $invoice, $stripe) {
            $stripe->beforeCreate = null;
            check(!$invoice->transactions()->get()->rows && $gateway->chargeDomainsRenewal($invoice),
                'A committed reservation blocks competing dispatch and is visible before any native transaction');
        };
        check($gateway->chargeDomainsRenewal($invoice) && count($stripe->confirms) === 1,
            'A temporary refusal leaves one shared attempt waiting for its scheduled retry');
        same('A Domains renewal, whose one line names no service, is charged with the DOMAIN suffix', ['DOMAIN'], $suffixes($calls));
        $dueRetry();
        $stripe->status = 'processing';
        $stripe->beforeConfirm = null;
        $gateway->retryChargeAttempts();
        check($gateway->invoicePaymentOpen($invoice) && count($stripe->confirms) === 2,
            'The due retry uses the same scheduler and reports its processing debit as pending');
        $attempt = checkoutCommand($invoice);
        $intent = $stripe->intents[$attempt['intent_id']];
        $intent->status = 'succeeded';
        $intent->amount_received = $intent->amount;
        $gateway->webhook(eventRequest($intent));
        check(!$gateway->chargeDomainsRenewal($invoice) && count($stripe->confirms) === 2,
            'Settlement ends the open debit and prevents a fresh first debit');
    } finally { TestDomainsAutoPay::$context = null; }
});
$run('renewal-domains-dispatch-cannot-cancel-send', function ($invoice, $stripe) use ($gateway, $cutoverFixture) {
    $cutoverFixture($invoice, $stripe);
    $workerClaim = $calls = null;
    $scan = function () use (&$scan, $gateway, $invoice, &$workerClaim, &$calls) {
        if (DB::$locked || empty(checkoutCommand($invoice)['agreement_id'])) { DB::$afterTransaction = $scan; return; }
        $interrupt = function () use (&$interrupt, $invoice) {
            if (DB::$locked || (checkoutCommand($invoice)['state'] ?? null) !== 'sent') {
                DB::$afterTransaction = $interrupt;
                return;
            }
            throw new \PDOException('Worker interrupted after claiming the send');
        };
        DB::$afterTransaction = $interrupt;
        $gateway->retryChargeAttempts();
        $workerClaim = checkoutCommand($invoice);
        TestDomainsAutoPay::$ownerOn = false;
        $calls = count(Http::$calls);
    };
    DB::$afterTransaction = $scan;
    try {
        $pending = $gateway->chargeDomainsRenewal($invoice);
        check(($workerClaim['state'] ?? null) === 'sent' && !$stripe->confirms,
            'The worker claims the send before the initial Domains dispatch resumes');
        $writes = array_filter(array_slice(Http::$calls, $calls), fn ($call) => $call[0] === 'post');
        check($pending === true && !$writes && checkoutCommand($invoice) === $workerClaim,
            'The resumed Domains dispatch leaves the revoked sending claim pending without a Stripe write');
    } finally {
        DB::$afterTransaction = null;
        TestDomainsAutoPay::$context = null;
        TestDomainsAutoPay::$ownerOn = true;
    }
});
$run('renewal-domains-revoked-after-send', function ($invoice, $stripe) use ($gateway, $cutoverFixture) {
    $cutoverFixture($invoice, $stripe);
    try {
        $stripe->beforeConfirm = null;
        $stripe->failure = function ($verb, $path) {
            if ($verb === 'post' && str_ends_with($path, '/confirm')) throw new ConnectionException('Confirm interrupted');
        };
        check($gateway->chargeDomainsRenewal($invoice), 'An interrupted first confirmation leaves the renewal open');
        $stripe->failure = null;
        TestDomainsAutoPay::$ownerOn = false;
        $notices = count(Notification::$rows);
        $calls = count(Http::$calls);
        $gateway->retryChargeAttempts();
        $writes = array_filter(array_slice(Http::$calls, $calls), fn ($call) => $call[0] === 'post');
        check(!$writes && $stripe->intents['pi_test1']->status !== 'canceled',
            'The first scan after revocation leaves the recent send alone');
        ageCheckoutSend($invoice); $gateway->retryChargeAttempts();
        $writes = array_filter(array_slice(Http::$calls, $calls), fn ($call) => $call[0] === 'post');
        $attempt = renewalSchedule($invoice);
        check(array_column($writes, 1) === ['/payment_intents/pi_test1/cancel']
            && $stripe->intents['pi_test1']->status === 'canceled' && !$stripe->confirms && count(Notification::$rows) === $notices + 1
            && ($attempt === null || $attempt['state'] === RenewalState::Stopped) && !$gateway->invoicePaymentOpen($invoice),
            'A revocation after an interrupted send cancels the unfunded payment, stops the renewal and tells the customer');
    } finally { TestDomainsAutoPay::$context = null; TestDomainsAutoPay::$ownerOn = true; }
});
$run('renewal-revoked-cancel-unknown-funds', function ($invoice, $stripe) use ($gateway, $cutoverFixture) {
    $cutoverFixture($invoice, $stripe);
    try {
        $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirm interrupted');
        $gateway->chargeDomainsRenewal($invoice);
        TestDomainsAutoPay::$ownerOn = false;
        ageCheckoutSend($invoice);
        $handler = Http::$handler;
        Http::$handler = function ($verb, $path, $data) use ($handler, $stripe) {
            $answer = $handler($verb, $path, $data);
            if (str_ends_with($path, '/cancel')) {
                unset($answer->amount_received, $stripe->intents[$answer->id]->amount_received);
            }
            return $answer;
        };
        $refusals = fn () => count(array_filter(Notification::$rows, fn ($row) => $row['user_id'] === $invoice->user_id));
        $notices = $refusals();
        $command = checkoutClaim($invoice);
        $gateway->retryChargeAttempts();
        $gateway->retryChargeAttempts();
        check(checkoutClaim($invoice) === $command
            && $refusals() === $notices && !$stripe->charges,
            'Cancellation with an unknown received amount keeps the revoked renewal open without a refusal');
        $stripe->intents[array_key_first($stripe->intents)]->amount_received = 0;
        $gateway->retryChargeAttempts();
        check(!$gateway->invoicePaymentOpen($invoice) && $refusals() === $notices + 1,
            'A verified fresh cancellation ends the revoked renewal and sends its refusal once');
    } finally { TestDomainsAutoPay::$context = null; TestDomainsAutoPay::$ownerOn = true; }
});
$run('renewal-domains-retired-customer-checkout', function ($invoice, $stripe) use ($gateway, $cutoverFixture) {
    $cutoverFixture($invoice, $stripe);
    try {
        check($gateway->chargeDomainsRenewal($invoice), 'A temporary refusal leaves the first payment open for retirement');
        $stripe->status = 'requires_action';
        same('A customer submission starts its own authentication', 'requires_action', submitElements($gateway, $invoice)['data']['status']);
        check(checkoutCommand($invoice)['agreement_id'] === null && renewalSchedule($invoice)['agreement_id'] === 4,
            'A one-time checkout leaves the stopped renewal bound to its original agreement');
        check($gateway->invoicePaymentOpen($invoice), 'The one-time checkout can still collect');
        check($gateway->cancelInvoicePayments($invoice), 'The one-time checkout can be retired without collecting');
        $gateway->retryChargeAttempts();
        check(!$gateway->invoicePaymentOpen($invoice) && !$gateway->chargeDomainsRenewal($invoice) && count($stripe->confirms) === 2,
            'Retiring the one-time checkout ends the renewal without restarting Auto Pay');
    } finally { TestDomainsAutoPay::$context = null; }
});
$run('renewal-domains-rotated-refusal', function ($invoice, $stripe) use ($gateway, $cutoverFixture) {
    $cutoverFixture($invoice, $stripe);
    try {
        $stripe->dropCreate = true;
        check($gateway->chargeDomainsRenewal($invoice), 'An interrupted first creation leaves the payment open for recovery');
        $before = checkoutCommand($invoice);
        seedCheckoutCommand($invoice, ['created_at' => time() - 24 * 3600]);
        $sent = null;
        $stripe->failure = function ($verb, $path) use (&$sent) {
            if ($verb !== 'post' || !str_ends_with($path, '/confirm')) return;
            $sent = end(\Illuminate\Support\Facades\Http::$calls)[3]['Idempotency-Key'];
            throw new RequestException(400, ['error' => ['code' => 'amount_too_small']]);
        };
        $gateway->retryChargeAttempts();
        $after = end($stripe->intents)->metadata->ae_stripe_attempt; // The ended command's key, as Stripe holds it.
        check($after !== $before['key'] && $sent === $after . '_c'
            && array_column(DB::$tables['ae_stripe_outbox'], 'source') === [$after],
            'A definite refusal after rotation sends one notice for the confirmation that reached Stripe');
    } finally { TestDomainsAutoPay::$context = null; }
});
