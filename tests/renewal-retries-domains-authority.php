<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Domains renewal retries: the published authority and cutoff a send needs. Loaded by tests/renewal-retries.php.
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, Notification, Service, User};
use Illuminate\Support\Facades\{DB, Http};
use function fakeStripeClock as time;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Payer, PaymentRequest, RenewalState};

$domainsFixture = function ($invoice, $stripe) use ($renewalFixture) {
    require_once __DIR__ . '/fixtures/domains-autopay.php';
    $service = $renewalFixture($invoice, $stripe);
    $invoice->items = [(object) ['reference_type' => null, 'reference_id' => null]];
    TestDomainsAutoPay::$context = ['service_id' => $service->id, 'agreement_id' => 4,
        'operation_id' => 81, 'operation_key' => 'renewal-fixture', 'generation' => 2, 'cutoff' => time() + 7 * 86400];
};
$run('renewal-domains-missing-authorization', function ($invoice, $stripe) use ($gateway, $domainsFixture) {
    $domainsFixture($invoice, $stripe);
    TestDomainsAutoPay::bind(false);
    $errors = count($GLOBALS['reportedErrors'] ?? []);
    try {
        check(!$gateway->chargeDomainsRenewal($invoice), 'Missing published authority cannot start dispatch');
        try { $gateway->charge($invoice, 20, new BillingAgreement); }
        catch (\App\Exceptions\DisplayException) {}
        check(!$stripe->intents && !checkoutCommand($invoice)
            && \Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal::context($invoice) === null,
            'Missing published authority refuses legacy dispatch and its fallback before reserving or contacting Stripe');
        $reported = array_slice($GLOBALS['reportedErrors'] ?? [], $errors);
        check($reported && $reported[0] instanceof LogicException,
            'A missing Domains authority is reported to staff, unlike a Domains denial');
        $unavailable = fn () => count(array_filter(array_slice($GLOBALS['reportedErrors'] ?? [], $errors),
            fn ($e) => $e instanceof LogicException && str_contains($e->getMessage(), 'Install or restore the Domains release')));
        same('Repeated lookups report the missing authority once, with its fix', 1, $unavailable());
        // The limit lives in the shared cache for one hour, not the process: a later scheduler run within the hour stays quiet.
        $cache = \Illuminate\Support\Facades\Cache::class;
        same('The missing authority report limit is shared across processes for one hour', $cache::$clock + 3600, ($cache::$expiresAt['ae-stripe-domains-authority-unavailable'] ?? null));
        $cache::$clock += 3599;
        \Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal::context($invoice);
        same('A scheduler run before the hour ends stays quiet', 1, $unavailable());
        $cache::$clock += 1;
        \Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal::context($invoice);
        same('The missing authority is reported again once the hour expires', 2, $unavailable());
        \Illuminate\Support\Facades\Cache::$addFails = new \RuntimeException('cache unavailable');
        check(\Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal::context($invoice) === null && $unavailable() === 3,
            'A cache error still reports the missing authority, and the lookup returns null');
    } finally { TestDomainsAutoPay::$context = null; \Illuminate\Support\Facades\Cache::$addFails = null; }
});
$cutoverFixture = function ($invoice, $stripe) use ($domainsFixture) {
    $domainsFixture($invoice, $stripe);
    TestDomainsAutoPay::bind();
};
$run('renewal-domains-revoked', function ($invoice, $stripe) use ($gateway, $cutoverFixture, $dueRetry, $nextTry) {
    $cutoverFixture($invoice, $stripe);
    TestDomainsAutoPay::$ownerOn = true; TestDomainsAutoPay::$checks = 0;
    ExtensionHelper::$agreements['pm_test']['gateway_id'] = Gateway::where('extension', 'AeStripe')->firstOrFail()->id; // Auto Pay reads On.
    try {
        $gateway->chargeDomainsRenewal($invoice);
        $attempt = renewalSchedule($invoice);
        check(($attempt['authority']['domains'] ?? null) === TestDomainsAutoPay::$context
            && $attempt['state'] === RenewalState::Waiting, 'A Domains decline freezes retained authority and schedules the shared retry');
        TestDomainsAutoPay::$planned = true;
        same('A declined domain renewal publishes the day of its next try', '2026-11-02', $nextTry($invoice));
        same('Auto Pay covers a domain renewal it will try again', true, $gateway->autoPayCoversInvoice($invoice));
        TestDomainsAutoPay::$unavailable = true;
        same('An answer Domains could not give is no refusal', ['2026-11-02', true], [$nextTry($invoice), $gateway->autoPayCoversInvoice($invoice)]);
        [TestDomainsAutoPay::$unavailable, TestDomainsAutoPay::$ownerOn] = [false, false];
        same('With Auto-renew off at Domains no next try is published', null, $nextTry($invoice));
        same('With Auto-renew off at Domains Auto Pay no longer covers the waiting renewal', false, $gateway->autoPayCoversInvoice($invoice));
        [TestDomainsAutoPay::$ownerOn, TestDomainsAutoPay::$planned] = [true, false];
        $dueRetry();
        $stripe->beforeCreate = function () { TestDomainsAutoPay::$ownerOn = false; };
        $errors = count($GLOBALS['reportedErrors'] ?? []);
        $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
        $attempt = renewalSchedule($invoice);
        check(TestDomainsAutoPay::$checks >= 2 && count($stripe->confirms) === 1 && !$stripe->charges
            && !empty($attempt['state']), 'Owner Auto-renew Off after the frozen context blocks retry confirmation and retains the attempt');
        same('A Domains denial is an answer, not a reported failure', $errors, count($GLOBALS['reportedErrors'] ?? []));
    } finally { TestDomainsAutoPay::$context = null; TestDomainsAutoPay::$ownerOn = true; }
});
foreach (['native', 'domains'] as $kind) {
    $run('renewal-decline-after-card-switch-' . $kind, function ($invoice, $stripe) use ($gateway, $renewalFixture, $cutoverFixture, $initialRefusal, $kind) {
        $kind === 'native' ? $renewalFixture($invoice, $stripe) : $cutoverFixture($invoice, $stripe);
        // The customer picks another card for the service while the charge on the old card is in flight.
        $stripe->beforeConfirm = function ($intent) {
            Service::$row->billing_agreement_id = 5;
            $intent->last_payment_error = (object) ['code' => 'card_declined'];
        };
        try {
            $kind === 'native' ? $initialRefusal($invoice) : $gateway->chargeDomainsRenewal($invoice);
            check((renewalSchedule($invoice)['state'] ?? null) === RenewalState::Stopped && count(Notification::$rows) === 1
                && $gateway->autoPayRetryAt($invoice) === null,
                'A decline after a card switch stops the renewal, sends one notice and publishes no next try: ' . $kind);
        } finally { TestDomainsAutoPay::$context = null; }
    });
}
$run('renewal-domains-agreement-cleared', function ($invoice, $stripe) use ($gateway, $cutoverFixture, $dueRetry) {
    $cutoverFixture($invoice, $stripe);
    $service = Service::$row;
    try {
        $gateway->chargeDomainsRenewal($invoice); $dueRetry();
        $stripe->beforeCreate = function () use ($service) {
            $service->billing_agreement_id = null; // Customer clears Auto Pay after the context was frozen.
            DB::$modelLocks = [];
        };
        $gateway->retryChargeAttempts();
        check(in_array(Service::class, DB::$modelLocks, true) && count($stripe->confirms) === 1 && !$stripe->charges,
            'A locking current service read refuses a cleared Domains agreement before retry confirm');
    } finally { TestDomainsAutoPay::$context = null; }
});
$run('renewal-domains-context-unavailable', function ($invoice, $stripe) use ($gateway, $cutoverFixture, $dueRetry) {
    $cutoverFixture($invoice, $stripe);
    try {
        $gateway->chargeDomainsRenewal($invoice); $dueRetry();
        $waiting = renewalSchedule($invoice);
        $context = TestDomainsAutoPay::$context; TestDomainsAutoPay::$context = null;
        $gateway->retryChargeAttempts();
        $after = renewalSchedule($invoice);
        check($after === $waiting && $after['state'] === RenewalState::Waiting && $after['retries'] === 0 && count($stripe->confirms) === 1,
            'A null Domains context preserves the waiting schedule and retry budget without a debit');
        TestDomainsAutoPay::$context = $context;
        $notices = count(Notification::$rows);
        $stripe->beforeCreate = function () { TestDomainsAutoPay::$unavailable = true; };
        $gateway->retryChargeAttempts();
        $active = checkoutCommand($invoice);
        check(renewalSchedule($invoice)['state'] === RenewalState::Active && $active && count($stripe->confirms) === 1
            && count(Notification::$rows) === $notices, 'An unavailable final authority check keeps the admitted retry and sends no refusal');
        $stripe->beforeCreate = null;
        TestDomainsAutoPay::$unavailable = false;
        $gateway->retryChargeAttempts();
        $after = renewalSchedule($invoice);
        check(count($stripe->confirms) === 2 && $after['retries'] === 1,
            'A deferred Domains retry resumes when current consent becomes readable');
    } finally { TestDomainsAutoPay::$context = null; TestDomainsAutoPay::$unavailable = false; }
});
$run('renewal-domains-confirm-db-failure', function ($invoice, $stripe) use ($gateway, $cutoverFixture, $dueRetry) {
    $cutoverFixture($invoice, $stripe);
    $errors = count($GLOBALS['reportedErrors'] ?? []);
    try {
        $gateway->chargeDomainsRenewal($invoice); $dueRetry();
        $notices = count(Notification::$rows);
        $stripe->beforeCreate = function () {
            DB::$beforeServiceLock = fn () => throw new \Illuminate\Database\QueryException('Temporary service read failure');
        };
        $gateway->retryChargeAttempts();
        $attempt = checkoutCommand($invoice);
        check(count($stripe->confirms) === 1 && !$stripe->charges && !isset($attempt['step'])
            && count(Notification::$rows) === $notices && count($GLOBALS['reportedErrors'] ?? []) === $errors + 1,
            'A failed Domains service read defers confirmation, reports the error and sends no consent refusal notice');
    } finally { DB::$beforeServiceLock = null; TestDomainsAutoPay::$context = null; }
});
$run('renewal-domains-confirm-cutoff', function ($invoice, $stripe) use ($gateway, $cutoverFixture, $dueRetry) {
    $cutoverFixture($invoice, $stripe);
    try {
        $gateway->chargeDomainsRenewal($invoice); $dueRetry();
        $stripe->beforeCreate = function () { $GLOBALS['fakeStripeTime'] = TestDomainsAutoPay::$context['cutoff'] + 1; };
        $gateway->retryChargeAttempts();
        $attempt = checkoutCommand($invoice);
        check(count($stripe->confirms) === 1 && !$stripe->charges && !empty(renewalSchedule($invoice)['authority']['domains']),
            'A Domains retry reserved before cutoff cannot confirm after time passes its frozen cutoff');
    } finally { unset($GLOBALS['fakeStripeTime']); TestDomainsAutoPay::$context = null; }
});

$run('renewal-domains-due', function ($invoice, $stripe) use ($fiveDays, $domainsFixture, $dueGateway) {
    $domainsFixture($invoice, $stripe);
    TestDomainsAutoPay::bind();
    $timing = $dueGateway->autoPayTiming($invoice);
    TestDomainsAutoPay::$context['timing'] = $timing;
    TestDomainsAutoPay::$context['cutoff'] = $timing['first_at'] + 5 * 86400;
    $fiveDays->chargeDomainsRenewal($invoice);
    $fiveDays->chargeDomainsRenewal($invoice);
    check(!$stripe->intents && renewalSchedule($invoice)['due_at'] === $timing['first_at'], 'Domains keeps its issue-time timing after a setting change');
    $GLOBALS['fakeStripeTime'] = $timing['first_at'];
    $fiveDays->retryChargeAttempts();
    same('A temporary domain refusal grants one retry two days later', time() + 2 * 86400, renewalSchedule($invoice)['due_at']);
    $GLOBALS['fakeStripeTime'] += 2 * 86400;
    $fiveDays->retryChargeAttempts();
    same('A second refusal ends domain collection', RenewalState::Stopped, renewalSchedule($invoice)['state']);
    same('Only one domain retry', 2, count($stripe->confirms));
});
