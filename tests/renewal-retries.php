<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, Notification, Service, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\{DB, Http};
use function fakeStripeClock as time;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Payer, PaymentRequest, RenewalState};

// Match the fixed calendar used by now(), and release the clock after every case.
$runUnfrozen = $run;
$run = function ($name, $test) use ($runUnfrozen) {
    $runUnfrozen($name, function ($invoice, $stripe) use ($test) {
        $GLOBALS['fakeStripeTime'] = strtotime('2026-10-31');
        try { $test($invoice, $stripe); }
        finally { unset($GLOBALS['fakeStripeTime']); }
    });
};

$renewalFixture = function ($invoice, $stripe) {
    $GLOBALS['fakeConsole'] = true;
    $service = new Service;
    $service->subscription_id = null;
    $service->product->server = null;
    $service->plan->type = 'recurring';
    $service->billing_agreement_id = 4;
    $service->expires_at = $invoice->due_at = new DateTimeImmutable('2026-11-07');
    Service::$row = $service;
    $invoice->items = [(object) ['reference_type' => Service::class, 'reference_id' => $service->id]];
    $stripe->status = 'requires_payment_method';
    $stripe->beforeConfirm = fn ($intent) => $intent->last_payment_error = (object) ['code' => 'card_declined'];
    return $service;
};
$run('renewal-sending-opt-out', function ($invoice, $stripe) use ($gateway, $renewalFixture) {
    $service = $renewalFixture($invoice, $stripe);
    $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirm never reached Stripe');
    $gateway->charge($invoice, 20, new BillingAgreement);
    same('The interrupted renewal retains its sending payload', 'sent', (checkoutCommand($invoice)['state'] ?? null));
    $service->billing_agreement_id = null;
    $stripe->beforeConfirm = null;
    $stripe->status = 'succeeded';
    ageCheckoutSend($invoice);
    $gateway->retryChargeAttempts();
    check(!$stripe->charges && !$stripe->confirms && $stripe->intents['pi_test1']->status === 'canceled', 'Recovery cancels a claimed renewal debit after opt-out');
});
// Auto Pay is on for the account, and the first charge of its renewal was sent but never answered.
$choice = ['enabled' => true, 'agreement_id' => 4, 'consent' => true, 'version' => $gateway::AUTO_PAY_CONSENT];
$interruptedRenewal = function ($invoice, $stripe) use ($gateway, $renewalFixture, $choice) {
    $service = $renewalFixture($invoice, $stripe);
    foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
    unset($row);
    $gateway->saveAutoPayDefault(new \Illuminate\Http\Request($choice));
    $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirm never reached Stripe');
    $gateway->charge($invoice, 20, new BillingAgreement);
    same('The native reservation has an interrupted send', 'sent', (checkoutCommand($invoice)['state'] ?? null));
    return $service;
};
foreach (['off-on', 'unchanged', 'on-again'] as $mode) {
    $run('renewal-sending-consent-' . $mode, function ($invoice, $stripe) use ($gateway, $interruptedRenewal, $choice, $mode) {
        $service = $interruptedRenewal($invoice, $stripe);
        if ($mode === 'off-on') $gateway->saveAutoPayDefault(new \Illuminate\Http\Request(['enabled' => false]));
        if ($mode !== 'unchanged') $gateway->saveAutoPayDefault(new \Illuminate\Http\Request($choice));
        same('The same saved card is linked when recovery resumes', 4, $service->billing_agreement_id);
        same('Auto Pay coverage follows the reserved consent: ' . $mode, ($mode === 'unchanged'), $gateway->autoPayCoversInvoice($invoice));
        $stripe->beforeConfirm = null;
        $stripe->status = 'succeeded';
        ageCheckoutSend($invoice);
        $gateway->retryChargeAttempts();
        if ($mode === 'unchanged') {
            check(count($stripe->charges) === 1 && count($stripe->confirms) === 1, 'Unchanged consent permits one renewal debit');
        } else {
            check(!$stripe->charges && !$stripe->confirms && $stripe->intents['pi_test1']->status === 'canceled'
                && $invoice->status === 'pending' && !$gateway->invoicePaymentOpen($invoice),
                'A new Auto Pay consent cancels the old send and leaves the invoice payable: ' . $mode);
        }
    });
}
$run('renewal-coverage-held', function ($invoice, $stripe) use ($gateway, $interruptedRenewal) {
    $interruptedRenewal($invoice, $stripe);
    foreach (['funds', 'action', 'sent'] as $state) {
        seedCheckoutCommand($invoice, ['state' => $state]);
        same('A payment on its way, at the bank or unanswered is still covered: ' . $state, true, $gateway->autoPayCoversInvoice($invoice));
    }
    $stripe->failure = fn ($verb, $path) => $path === '/payment_intents/pi_test1' ? throw new RequestException(404) : null;
    $gateway->retryChargeAttempts();
    same('The retry job holds a payment Stripe cannot find', 'hold', checkoutCommand($invoice)['state']);
    same('Auto Pay does not cover an invoice whose payment staff must check', false, $gateway->autoPayCoversInvoice($invoice));
});
$run('renewal-coverage-paused', function ($invoice, $stripe) use ($gateway, $interruptedRenewal) {
    $interruptedRenewal($invoice, $stripe);
    $stripe->beforeConfirm = null;
    $stripe->status = 'succeeded';
    Gateway::$enabled = false;
    try {
        $gateway->retryChargeAttempts();
        check(!$stripe->charges && $invoice->status === 'pending', 'The retry job collects nothing while payments are paused');
        same('Auto Pay does not cover an invoice while payments are paused', false, $gateway->autoPayCoversInvoice($invoice));
    } finally { Gateway::$enabled = true; }
    same('Payments that resume cover the invoice again', true, $gateway->autoPayCoversInvoice($invoice));
});
$run('renewal-sending-service-relinked', function ($invoice, $stripe) use ($gateway, $renewalFixture) {
    $service = $renewalFixture($invoice, $stripe);
    // The model fake does not dispatch updating events; call the production pre-update handler.
    $serviceChange = new class extends Service {
        public function getOriginal($field) { return $this->$field; }
    };
    $serviceChange->dirty = ['billing_agreement_id'];
    $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirm never reached Stripe');
    $gateway->charge($invoice, 20, new BillingAgreement);
    same('The native reservation has an interrupted send', 'sent', (checkoutCommand($invoice)['state'] ?? null));
    invoke($gateway, 'invalidatePendingAutoPay', $serviceChange);
    $service->billing_agreement_id = null;
    invoke($gateway, 'invalidatePendingAutoPay', $serviceChange);
    $service->billing_agreement_id = 4;
    $stripe->beforeConfirm = null;
    $stripe->status = 'succeeded';
    $gateway->retryChargeAttempts();
    $gateway->retryChargeAttempts();
    check(count($stripe->charges) === 1 && count($stripe->confirms) === 1,
        'Clearing and selecting the same service card lets the old send charge the card the customer chose');
});
// The fake calendar starts on 2026-10-31.
$nextTry = function ($invoice) use ($gateway) {
    $invoice->setRelation('transactions', $invoice->transactions()->where('status', 'succeeded')->get()); // The fake loads no relation by itself.
    $at = $gateway->autoPayRetryAt($invoice);
    return $at === null ? null : date('Y-m-d', $at);
};
$dueRetry = function () {
    seedRenewalSchedule(\App\Models\Invoice::$rows[920], ['due_at' => time() - 1]);
};
// Initial failures may be delivered by native cron or consumed after the extension notifies.
$initialRefusal = function ($invoice) use ($gateway) {
    try { $gateway->charge($invoice, 20, new BillingAgreement); }
    catch (\App\Exceptions\DisplayException $e) {}
};
// The statement descriptor suffix of each PaymentIntent created after the first $from requests.
$suffixes = fn ($from, $field = 'statement_descriptor_suffix') => array_map(fn ($call) => $field === '3ds' ? $call[2]['payment_method_options']['card']['request_three_d_secure'] ?? null : $call[2][$field] ?? null,
    array_values(array_filter(array_slice(Http::$calls, $from), fn ($call) => $call[0] === 'post' && $call[1] === '/payment_intents')));
$savedService = Service::$row;
try {
    require __DIR__ . '/renewal-retries-refusals.php';
    require __DIR__ . '/renewal-retries-schedule.php';
    require __DIR__ . '/renewal-retries-domains-authority.php';
    $run('renewal-processing-uncertain', function ($invoice, $stripe) use ($gateway, $renewalFixture, $initialRefusal) {
        $renewalFixture($invoice, $stripe); $stripe->status = 'processing'; $stripe->beforeConfirm = null;
        $gateway->charge($invoice, 20, new BillingAgreement);
        $stripe->failure = fn ($verb, $path) => throw new ConnectionException('Cannot read Stripe');
        $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
        $attempt = checkoutCommand($invoice);
        check(count($stripe->confirms) === 1 && renewalSchedule($invoice)['state'] === RenewalState::Active && $attempt['state'] === 'funds',
            'Processing money and unreadable results stay in existing recovery, without arming a new debit');
    });
    require __DIR__ . '/renewal-retries-domains-sends.php';
} finally {
    $run = $runUnfrozen;
    Service::$row = $savedService;
    unset($GLOBALS['fakeToday']);
}
