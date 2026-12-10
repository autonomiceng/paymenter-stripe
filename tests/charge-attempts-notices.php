<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, BillingAgreement, Invoice, Notification, Properties, User};
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\{DB, Http};

$run('recovery-refusal-saved-retry', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_payment_method';
    $stripe->beforeConfirm = fn ($intent) => $intent->last_payment_error = (object) ['code' => 'card_declined'];
    $key = null;
    foreach ([new BillingAgreement, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other'])] as $index => $agreement) {
        $stripe->loseConfirm = true;
        paymentStops(fn () => $gateway->charge($invoice, 20, $agreement));
        $attempt = checkoutCommand($invoice);
        check($attempt['key'] !== $key && $attempt['intent_id'] === 'pi_test' . ($index + 1),
            'A saved-card Pay after a decline gets its own command and Stripe payment');
        $key = $attempt['key'];
        $gateway->retryChargeAttempts();
        check(count(Notification::$rows) === $index + 1
            && Notification::$rows[$index]['title'] === 'Payment not completed'
            && Notification::$rows[$index]['user_id'] === 7
            && !empty(Notification::$rows[$index]['url']),
            'Recovered decline ' . ($index + 1) . ' on the same checkout attempt sends its own linked customer notice');
        $gateway->webhook(eventRequest($stripe->intents['pi_test' . ($index + 1)], type: 'payment_intent.payment_failed'));
        $gateway->retryChargeAttempts();
        check(count(Notification::$rows) === $index + 1 && !checkoutCommand($invoice),
            'Replayed decline and recovery deliver only one notice for that decline, which ended its command');
    }
    check(Notification::$rows[0]['body'] === Notification::$rows[1]['body']
        && count(array_filter(Audit::$rows, fn ($audit) => $audit['event'] === 'ae_stripe_payment_refused')) === 2
        && count($stripe->confirms) === 2 && !$stripe->charges,
        'Identical refusal text has two durable notices for two confirmations without a debit replay');
});

$run('recovery-refusals', function ($invoice, $stripe) use ($gateway) {
    $stripe->loseCreate = true; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->failure = fn ($verb, $path) => $path === '/payment_intents' ? throw new RequestException(400) : null;
    Notification::$fail = true; $gateway->retryChargeAttempts();
    $notice = checkoutCommand($invoice);
    check(!$notice && !Notification::$rows && count(pendingOutbox()) === 1, 'A failed refusal notice keeps its pending audit without a saved debit instruction');
    Notification::$fail = false;
    dueOutbox();
    unset($audit);
    $stripe->failure = null; $calls = count(Http::$calls);
    $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    check(count(Notification::$rows) === 1 && Notification::$rows[0]['user_id'] === 7 && !empty(Notification::$rows[0]['url']) && checkoutCommand($invoice) === null && !$stripe->charges && count(Http::$calls) === $calls, 'A later pass delivers the refused-create notice once, removes its reminder and never re-debits');
    $stripe->failure = null; legacyElementsIntent($gateway, $invoice);
    $GLOBALS['fakeConsole'] = true;
    $other = new Invoice(User::$row); $other->id = 921; Invoice::$rows[921] = $other;
    $allowed = new User(new Properties('')); $allowed->id = 99; $allowed->role_id = 1;
    $allowed->permissions = ['admin.gateways.viewAny', 'admin.gateways.update'];
    $noList = clone $allowed; $noList->id = 98; $noList->permissions = ['admin.gateways.update'];
    $noUpdate = clone $allowed; $noUpdate->id = 97; $noUpdate->permissions = ['admin.gateways.viewAny'];
    User::$noticeStaff = [$noList, $noUpdate, $allowed];
    try {
        $stripe->failure = fn () => throw new RequestException(401);
        check($gateway->charge($other, 20, new BillingAgreement) === true && checkoutCommand($other) !== null, 'A bad API key keeps a cron instruction pending');
        $stripe->failure = fn () => throw new RequestException(403);
        $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
        $staff = array_filter(Notification::$rows, fn ($notice) => $notice['user_id'] !== 7);
        check(array_column($staff, 'user_id') === [99], 'Persistent refused reads alert only staff who can open the gateway edit destination');
    } finally { User::$noticeStaff = null; }
    $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    check(count(array_filter(Notification::$rows, fn ($notice) => $notice['user_id'] !== 7)) === 1, 'The same key refusal on another invoice does not add staff alerts');
    $stripe->failure = null; $gateway->retryChargeAttempts();
    check(count($stripe->charges) === 1, 'Fixing the key resumes the unsent renewal once');
});

$run('recovery-refusals-without-access', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice);
    $staff = new User(new Properties('')); $staff->id = 98; $staff->role_id = 1;
    $staff->permissions = ['admin.gateways.update'];
    User::$noticeStaff = [$staff]; $GLOBALS['fakeConsole'] = true;
    try {
        $stripe->failure = fn () => throw new RequestException(401);
        $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
        check(!Notification::$rows && Audit::$rows && !pendingOutbox(), 'No authorized staff means no recipient entries, while the refusal audit survives');
        $staff->permissions[] = 'admin.gateways.viewAny';
        $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
        check(array_column(Notification::$rows, 'user_id') === [98] && !$stripe->charges,
            'Restoring staff access delivers one authorized warning without sending a charge');
    } finally { User::$noticeStaff = null; }
});

$run('refused-alert', function ($invoice, $stripe) use ($gateway) {
    $intent = (object) ['id' => 'pi_refused', 'customer' => 'cus_foreign', 'status' => 'succeeded', 'amount' => 2000, 'amount_received' => 2000, 'currency' => 'usd', 'metadata' => (object) ['invoice_id' => 920, 'ae_stripe_gateway' => '1']];
    DB::transaction(function () use ($gateway, $intent) { $gateway->webhook(eventRequest($intent)); check(!Notification::$rows, 'Refused success alert waits for commit'); });
    $gateway->webhook(eventRequest($intent));
    check(count(Notification::$rows) === 1 && isset(Notification::$rows[0]['url']) && !ExtensionHelper::$payments, 'Refused success alerts staff once with an invoice link and no money movement');
});

$run('notification-failure', function ($invoice, $stripe) use ($gateway) {
    $GLOBALS['fakeConsole'] = true;
    $stripe->beforeConfirm = function () use ($invoice) { $invoice->status = 'paid'; Notification::$fail = true; };
    check($gateway->charge($invoice, 20, new BillingAgreement) === true && isset(ExtensionHelper::$payments['920:pi_test1']),
        'Inbox failure after committed settlement cannot send cron payment-failed email');
    Notification::$fail = false;
    dueOutbox();
    unset($audit);
    invoke($gateway, 'retryReceiptReturns');
    $gateway->retryChargeAttempts();
    check(count(Notification::$rows) === 1 && count($stripe->refunds) === 1, 'Scheduled recovery retries the failed return notice without repeating its refund');
});
