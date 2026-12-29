<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Charge attempts: what payAccepted() answers a page that shows each payment's result. Loaded by tests/charge-attempts-payments-checkout.php.
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, BillingAgreement, Invoice, Notification, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Http};

// payAccepted() answers a page that shows each payment's result, so it never offers another payment for an outcome it does not know.
ExtensionHelper::$simulateNativeListeners = true;
$declined = fn () => throw new RequestException(402, ['error' => ['type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds']]);
foreach ([
    'paid' => [fn ($stripe) => null, 'paid', false, 1],
    'processing' => [fn ($stripe) => $stripe->status = 'processing', 'processing', false, 0],
    'declined' => [fn ($stripe) => $stripe->beforeConfirm = function ($intent) use ($declined) {
        $intent->last_payment_error = (object) ['code' => 'card_declined', 'decline_code' => 'insufficient_funds'];
        $declined();
    }, 'failed', true, 0],
    'changed amount' => [fn ($stripe, $invoice) => $invoice->total = 25, 'failed', true, 0],
    'bank check' => [fn ($stripe) => $stripe->status = 'requires_action', 'bank_check', true, 0],
    'lost answer' => [fn ($stripe) => $stripe->loseConfirm = true, 'checking', false, 1],
    'undecided' => [fn ($stripe) => $stripe->status = 'requires_confirmation', 'checking', false, 0],
    // An error nobody expected, once Stripe took the money.
    'error after the charge' => [fn ($stripe) => $stripe->failure = function ($verb, $path) use ($stripe) {
        if (!str_ends_with($path, '/confirm')) return;
        $stripe->charges[] = ['pi_test1', 2000, 'pm_test'];
        throw new \LogicException('Unexpected');
    }, 'checking', false, 1],
] as $case => [$arrange, $status, $reason, $charges]) {
    $run('pay-accepted-result', function ($invoice, $stripe) use ($gateway, $case, $arrange, $status, $reason, $charges) {
        $arrange($stripe, $invoice);
        $result = $gateway->payAccepted($invoice, 20, new BillingAgreement);
        same("Only this request's own confirmed payment supplies a charged amount: $case", $status === 'paid' ? 20.0 : null, $result['charged'] ?? null);
        same("One accepted payment tells its result: $case", [920, $status, $reason, $status === 'bank_check' ? 'pi_test1' : null, $charges],
            [$result['id'], $result['status'], isset($result['message']), $result['bank_check']['body']['intent'] ?? null, count($stripe->charges)]);
    });
}

// This bank asks for a check even on a small payment. With no customer present it refuses instead.
$bank = function ($intent, $params) {
    if (isset($params['off_session'])) {
        $intent->last_payment_error = (object) ['code' => 'authentication_required'];
        throw new RequestException(402, ['error' => ['code' => 'authentication_required']]);
    }
    check(isset($params['return_url']) && $params['use_stripe_sdk'] === 'true', 'The customer can open the bank check and return');
};

$run('pay-accepted-bank-check', function ($invoice, $stripe) use ($gateway, $bank) {
    $stripe->beforeConfirm = $bank;
    $stripe->status = 'requires_action';
    $card = new BillingAgreement;
    $first = $gateway->payAccepted($invoice, 20, $card);
    same('Pay all can open a bank check below the 3D Secure threshold', 'bank_check', $first['status']);
    check(!isset(checkoutCommand($invoice)['request']['create']['payment_method_options']['card']['request_three_d_secure']),
        'The customer can answer without asking Stripe to challenge every card');
    $stripe->intents['pi_test1']->status = 'requires_confirmation';
    $stripe->status = 'succeeded';
    $answer = $gateway->confirmPayment(new Request($first['bank_check']['body']));
    $next = new Invoice(User::$row); $next->id = 922; Invoice::$rows[922] = $next;
    try { $second = $gateway->payAccepted($next, 20, $card); }
    finally { unset(Invoice::$rows[922]); }
    same('Pay all finishes the check and pays the next invoice without a second check',
        ['paid', 'paid', [['pi_test1', 2000, 'pm_test'], ['pi_test2', 2000, 'pm_test']]],
        [$answer['data']['invoice_status'], $second['status'], $stripe->charges]);
});

$run('staff-bank-refusal', function ($invoice, $stripe) use ($gateway, $bank) {
    Auth::$id = 99;
    $stripe->beforeConfirm = function ($intent, $params) use ($bank, &$offSession) {
        $offSession = $params['off_session'] ?? null;
        $bank($intent, $params);
    };
    try { paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)); }
    finally { Auth::$id = 7; }
    same('Staff confirm off session and the bank refusal takes no money', ['true', []], [$offSession, $stripe->charges]);
});

$run('recover-customer-confirm', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = function ($intent, $params) use (&$first) {
        $first = [end(Http::$calls)[3]['Idempotency-Key'], $params];
        throw new ConnectionException('No confirmation answer');
    };
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->beforeConfirm = function () use ($gateway, $invoice) {
        check(!$gateway->cancelInvoicePayments($invoice) && checkoutCommand($invoice)['state'] === 'sent',
            'Recovery protects the Confirm again while waiting on the same key');
    };
    ageCheckoutSend($invoice);
    $gateway->retryChargeAttempts();
    check(isset($first[1]['use_stripe_sdk']) && count($stripe->charges) === 1, 'Recovery finishes one customer charge');
    same('Recovery replays the exact customer Confirm with its key', $first, array_slice($stripe->confirms[0], 0, 2));
});

$run('recover-customer-confirm', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = fn () => throw new ConnectionException('No confirmation answer');
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    seedCheckoutCommand($invoice, ['created_at' => time() - 86400]);
    ageCheckoutSend($invoice);
    $stripe->beforeConfirm = null;
    $gateway->retryChargeAttempts();
    check(!$stripe->charges && $stripe->intents['pi_test1']->status === 'canceled' && checkoutCommand($invoice) === null,
        'Repeatedly losing the answer cannot keep an unused saved-card Confirm alive beyond its key window');
});

$run('recover-first-confirm', function ($invoice, $stripe) use ($gateway) {
    $stripe->loseCreate = true;
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $gateway->retryChargeAttempts();
    same('Recovery sends an unclaimed Confirm off session', ['payment_method' => 'pm_test', 'off_session' => 'true'], $stripe->confirms[0][1]);
});

$run('pay-accepted-twice', function ($invoice, $stripe) use ($gateway) {
    // A second tab pays the same invoice while the first tab's Confirm is at Stripe.
    $second = null;
    $stripe->beforeConfirm = function () use (&$second, $gateway, $invoice, $stripe) {
        $stripe->beforeConfirm = null;
        $second = $gateway->payAccepted($invoice, 20, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other']));
    };
    $first = $gateway->payAccepted($invoice, 20, new BillingAgreement);
    same('Two tabs at once charge the invoice once', ['paid', 'checking', [['pi_test1', 2000, 'pm_test']]], [$first['status'], $second['status'] ?? null, $stripe->charges]);
});

$run('pay-accepted-lost-then-again', function ($invoice, $stripe) use ($gateway) {
    $stripe->loseConfirm = true;
    $lost = $gateway->payAccepted($invoice, 20, new BillingAgreement);
    $again = $gateway->payAccepted($invoice, 20, new BillingAgreement);
    same('A press after a lost answer finds that payment and charges nothing more', ['checking', 'paid', null, 1], [$lost['status'], $again['status'], $again['charged'] ?? null, count($stripe->charges)]);
    $invoice->status = 'paid';
    same('A press on a paid invoice says so', ['paid', 1], [$gateway->payAccepted($invoice, 20, new BillingAgreement)['status'], count($stripe->charges)]);
});

$run('pay-accepted-cancelled', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = function () use ($invoice) { $invoice->status = 'cancelled'; };
    $result = $gateway->payAccepted($invoice, 20, new BillingAgreement);
    same('A receipt due back on a cancelled invoice cannot count as paid', ['cancelled', null], [$result['status'], $result['charged'] ?? null]);
});
ExtensionHelper::$simulateNativeListeners = false;
