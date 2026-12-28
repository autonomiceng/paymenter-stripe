<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Renewal retries: when the next try is due, credit that covers it, and a send interrupted by a crash or a second tick.
// Loaded by tests/renewal-retries.php.
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, Notification, Service, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\{DB, Http};
use function fakeStripeClock as time;
use Paymenter\Extensions\Gateways\AeStripe\Contracts\AccountPolicy;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Payer, PaymentRequest, RenewalState};

$run('renewal-confirmation-claim', function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal) {
    $renewalFixture($invoice, $stripe);
    $initialRefusal($invoice);
    $dueRetry();
    $pending = $claimed = $reservedRetries = null;
    $writes = [];
    $stripe->beforeCreate = function () use ($gateway, $invoice, $stripe, &$pending, &$claimed, &$writes, &$reservedRetries) {
        $stripe->beforeCreate = null;
        $reservedRetries = renewalSchedule($invoice)['retries'];
        $compete = function () use (&$compete, $gateway, $invoice, &$pending, &$claimed, &$writes) {
            $attempt = checkoutCommand($invoice);
            if (DB::$locked || !isset($attempt['step'])) { DB::$afterTransaction = $compete; return; }
            $claimed = checkoutClaim($invoice)['key'];
            $calls = count(Http::$calls);
            $pending = $gateway->charge($invoice, 20, new BillingAgreement);
            $writes = array_filter(array_slice(Http::$calls, $calls), fn ($call) => $call[0] === 'post');
        };
        DB::$afterTransaction = $compete;
    };
    $gateway->retryChargeAttempts();
    check($pending === true && !$writes && $claimed && end($stripe->confirms)[0] === $claimed
        && count($stripe->confirms) === 2, 'The worker finishes its claimed retry with no Stripe writes by the console caller');
    check($reservedRetries === 1 && renewalSchedule($invoice)['retries'] === 1,
        'The retry counts once, when it is reserved');
});
$run('renewal-credit-contract', function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal) {
    $renewalFixture($invoice, $stripe); $initialRefusal($invoice);
    $original = renewalSchedule($invoice);
    check($gateway->cancelInvoicePayments($invoice), 'Credit retires the refused payable intent');
    DB::transaction(function () use ($invoice) {
        User::where('id', $invoice->user_id)->lockForUpdate()->firstOrFail();
        \App\Models\Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();
        ExtensionHelper::addPayment($invoice, null, 5, null, 'credit', isCreditTransaction: true);
    });
    check(renewalSchedule($invoice) === $original, 'Partial credit preserves the waiting schedule, count and cutoff');
    $dueRetry(); $stripe->status = 'succeeded'; $stripe->beforeConfirm = null;
    $gateway->retryChargeAttempts();
    check($stripe->charges === [['pi_test2', 1500, 'pm_test']], 'The due retry collects only the balance after contract-based partial credit');
});
$run('renewal-credit-before-retry-send', function ($invoice, $stripe) use ($gateway, $renewalFixture, $initialRefusal, $dueRetry) {
    $renewalFixture($invoice, $stripe); $initialRefusal($invoice); $dueRetry();
    $waiting = renewalSchedule($invoice);
    $retired = null;
    $stripe->beforeCreate = function () use ($gateway, $invoice, $stripe, &$retired) {
        $stripe->beforeCreate = null;
        $credit = function () use (&$credit, $gateway, $invoice, &$retired) {
            $attempt = checkoutCommand($invoice);
            if (DB::$locked || empty($attempt['intent_id'])) { DB::$afterTransaction = $credit; return; }
            $retired = $attempt['intent_id'];
            if (!$gateway->cancelInvoicePayments($invoice)) return;
            DB::transaction(function () use ($invoice) {
                User::where('id', $invoice->user_id)->lockForUpdate()->firstOrFail();
                \App\Models\Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();
                ExtensionHelper::addPayment($invoice, null, 5, null, 'credit', isCreditTransaction: true);
            });
        };
        DB::$afterTransaction = $credit;
    };
    $stripe->status = 'succeeded'; $stripe->beforeConfirm = null;
    $gateway->retryChargeAttempts();
    check($retired && $stripe->intents[$retired]->status === 'canceled' && count($stripe->confirms) === 1,
        'Partial credit retires the due intent before the worker sends it');
    check(renewalSchedule($invoice) === $waiting,
        'Retiring the unsent retry preserves its due time, cutoff and unspent slot');
    $gateway->retryChargeAttempts();
    check(count($stripe->confirms) === 2 && count($stripe->charges) === 1 && $stripe->charges[0][1] === 1500,
        'The rearmed worker retry collects only the remaining balance');
});
$run('renewal-full-credit-contract', function ($invoice, $stripe) use ($gateway, $renewalFixture, $initialRefusal) {
    $renewalFixture($invoice, $stripe); $initialRefusal($invoice);
    ExtensionHelper::$simulateNativeListeners = true;
    check($gateway->cancelInvoicePayments($invoice), 'Full credit safely retires the refused payable intent');
    check(!checkoutCommand($invoice) && Attempt::any(), 'A renewal without a live debit still blocks undo');
    DB::transaction(function () use ($invoice) {
        User::where('id', $invoice->user_id)->lockForUpdate()->firstOrFail();
        \App\Models\Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();
        ExtensionHelper::addPayment($invoice, null, 20, null, 'credit', isCreditTransaction: true);
    });
    ExtensionHelper::$simulateNativeListeners = false;
    $gateway->retryChargeAttempts();
    check(renewalSchedule($invoice) === null && count($stripe->confirms) === 1,
        'Full credit ends the retained renewal schedule without a new debit');
});
$run('renewal-paid-with-another-card', function ($invoice, $stripe) use ($gateway, $renewalFixture, $initialRefusal) {
    $renewalFixture($invoice, $stripe);
    $initialRefusal($invoice);
    $retryAt = renewalSchedule($invoice)['due_at'];
    $stripe->status = 'succeeded'; $stripe->beforeConfirm = null;
    $gateway->chargeAccepted($invoice, 20, BillingAgreement::where('id', 5)->firstOrFail());
    $GLOBALS['fakeStripeTime'] = $retryAt;
    $gateway->retryChargeAttempts();
    same('After the customer pays with another card the retry takes nothing', ['pm_other'], array_column($stripe->charges, 2));
});
$run('renewal-bank-payment-in-progress', function ($invoice, $stripe) use ($gateway, $renewalFixture, $initialRefusal) {
    $renewalFixture($invoice, $stripe);
    $initialRefusal($invoice);
    $waiting = renewalSchedule($invoice);
    ExtensionHelper::addProcessingPayment($invoice, 'AeStripe', 20, null, 'pi_bank');
    $GLOBALS['fakeStripeTime'] = $waiting['due_at'];
    $gateway->retryChargeAttempts();
    check(count($stripe->confirms) === 1 && renewalSchedule($invoice) === $waiting,
        'A bank payment still processing holds the due retry without spending it');
});
$run('renewal-native-cron-notice', function ($invoice, $stripe) use ($gateway, $renewalFixture, $initialRefusal) {
    $renewalFixture($invoice, $stripe);
    $cron = require __DIR__ . '/fixtures/native-cron-charge.php';
    \App\Helpers\NotificationHelper::$failures = 0;
    DB::transaction(fn () => $cron->run($invoice, (object) ['billingAgreement' => new BillingAgreement]));
    check(count(Notification::$rows) === 1 && \App\Helpers\NotificationHelper::$failures === 1,
        'The native cron catch sends no second notice for an already-notified renewal refusal');
    $invoice->status = 'cancelled';
    DB::transaction(fn () => $cron->run($invoice, (object) ['billingAgreement' => new BillingAgreement]));
    same('An unrelated exception keeps the native catch despite an older notified renewal refusal', 2, \App\Helpers\NotificationHelper::$failures);
    $invoice->status = 'pending';
    // A non-renewal failure still goes through that same native catch.
    DB::$tables['ae_stripe_attempts'] = DB::$tables['ae_stripe_renewals'] = []; $invoice->items = [];
    DB::transaction(fn () => $cron->run($invoice, (object) ['billingAgreement' => new BillingAgreement]));
    same('Unhandled failures keep the native cron notification path', 3, \App\Helpers\NotificationHelper::$failures);
});
$run('renewal-cadence-cap', function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal, $nextTry) {
    $renewalFixture($invoice, $stripe);
    $initialRefusal($invoice);
    $attempt = renewalSchedule($invoice);
    check(($attempt['state'] ?? null) === RenewalState::Waiting && $attempt['due_at'] >= time() + 48 * 3600 - 2,
        'A native renewal decline durably schedules a new debit after 48 hours');
    check(count(Notification::$rows) === 1 && str_contains(Notification::$rows[0]['url'], '920'),
        'A declined renewal gives the customer one invoice payment link');
    $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    same('Early ticks never repeat a definite refusal', 1, count($stripe->confirms));
    [$start, \App\Models\Gateway::$enabled] = [$GLOBALS['fakeStripeTime'], false];
    $GLOBALS['fakeStripeTime'] = $attempt['due_at'] + 60; $gateway->retryChargeAttempts();
    same('Once a paused try misses its time nothing is promised, and the retry still waits', [null, RenewalState::Waiting, 1],
        [$nextTry($invoice), renewalSchedule($invoice)['state'], count($stripe->confirms)]);
    [$GLOBALS['fakeStripeTime'], \App\Models\Gateway::$enabled] = [$start, true];
    for ($retry = 1; $retry <= 3; $retry++) {
        $dueRetry(); $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
        check(count($stripe->confirms) === $retry + 1 && count($stripe->intents) === $retry + 1,
            'Each due retry owns one new intent and one debit, including repeated ticks');
    }
    $dueRetry(); $gateway->retryChargeAttempts();
    check(count($stripe->confirms) === 4 && count(Notification::$rows) === 4,
        'Three retries is the cap and each refusal has one customer notice');
    same('After the last retry no next try is published', null, $nextTry($invoice));
});
$run('renewal-balance-crash', function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal) {
    $renewalFixture($invoice, $stripe);
    $initialRefusal($invoice);
    $dueRetry();
    ExtensionHelper::addPayment($invoice, null, 5, null, 'manual');
    $stripe->status = 'succeeded'; $stripe->beforeConfirm = null; $stripe->loseConfirm = true;
    $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    check(count($stripe->charges) === 1 && $stripe->charges[0][1] === 1500 && count($stripe->confirms) === 2,
        'A lost renewal retry response resumes that debit at the current balance without another debit');
    check(renewalSchedule($invoice) === null, 'Settled renewal stops its retry schedule');
});
foreach (['opt-out', 'agreement-change', 'cancelled', 'paid', 'cutoff', 'service-cancelled', 'new-calendar'] as $stop) {
    $run('renewal-stop-' . $stop, function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $stop, $initialRefusal, $nextTry) {
        $service = $renewalFixture($invoice, $stripe);
        $initialRefusal($invoice);
        foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = Gateway::where('extension', 'AeStripe')->firstOrFail()->id; // Auto Pay reads On.
        unset($row);
        same('A declined renewal publishes the day of its next try', '2026-11-02', $nextTry($invoice));
        same('Auto Pay covers a renewal it will try again', true, $gateway->autoPayCoversInvoice($invoice));
        Gateway::$enabled = false;
        same('Paused payments publish no next try', null, $nextTry($invoice));
        Gateway::$enabled = true;
        match ($stop) {
            'opt-out' => $service->billing_agreement_id = null,
            'agreement-change' => $service->billing_agreement_id = 5,
            'cancelled' => $invoice->status = 'cancelled',
            'paid' => ExtensionHelper::addPayment($invoice, null, 20, null, 'manual'),
            'cutoff' => $GLOBALS['fakeToday'] = '2026-11-07',
            'service-cancelled' => $service->cancellation = (object) [],
            'new-calendar' => $service->expires_at = new DateTimeImmutable('2026-12-07'),
        };
        same('A renewal the retry job would not charge publishes no next try: ' . $stop, null, $nextTry($invoice));
        check($gateway->autoPayCoversInvoice($invoice) !== true, 'Auto Pay does not cover a renewal the retry job would not charge: ' . $stop);
        $dueRetry();
        seedAutoPay(User::$row, 4);
        $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
        unset($GLOBALS['fakeToday']);
        same('Renewal retry stops on ' . $stop . ' despite an account default', 1, count($stripe->confirms));
    });
}
foreach (['missing' => [404, 'resource_missing'], 'outage' => [503, 'resource_missing']] as $case => [$status, $code]) {
    $run('renewal-card-' . $case, function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal, $case, $status, $code) {
        $renewalFixture($invoice, $stripe);
        $initialRefusal($invoice); $dueRetry();
        [$stripe->status, $stripe->beforeConfirm, $handler, $notices] = ['succeeded', null, Http::$handler, count(Notification::$rows)];
        Http::$handler = fn ($verb, $path, $data) => $path === '/payment_methods/pm_test'
            ? throw new RequestException($status, ['error' => ['code' => $code]]) : $handler($verb, $path, $data);
        $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
        $gone = $case === 'missing';
        same('Only a card Stripe says it does not have ends the unsent renewal payment and tells the customer once: ' . $case,
            $gone ? [RenewalState::Stopped, false, 'canceled', 1] : [RenewalState::Active, true, 'requires_payment_method', 0],
            [renewalSchedule($invoice)['state'], checkoutCommand($invoice) !== null, $stripe->intents['pi_test2']->status, count(Notification::$rows) - $notices]);
        Http::$handler = $handler;
        $gateway->retryChargeAttempts();
        same('A renewal payment Stripe could not check is charged once it can: ' . $case, $gone ? 0 : 1, count($stripe->charges));
    });
}
$run('renewal-reservation-crash-optout', function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal) {
    $service = $renewalFixture($invoice, $stripe);
    $initialRefusal($invoice); $dueRetry();
    $stripe->dropCreate = true;
    $gateway->retryChargeAttempts();
    $reserved = checkoutCommand($invoice);
    check(renewalSchedule($invoice)['retries'] === 1 && $reserved['agreement_id'] === 4 && empty($reserved['intent_id']),
        'A crash before retry creation retains one reserved instruction and its one counted retry');
    $service->billing_agreement_id = null;
    $stripe->status = 'succeeded'; $stripe->beforeConfirm = null;
    $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    check(count($stripe->confirms) === 1 && renewalSchedule($invoice)['state'] === RenewalState::Stopped,
        'Recovery rechecks service consent before confirming and stops the renewal after opt-out');
});
$run('renewal-overlapping-tick', function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal) {
    $renewalFixture($invoice, $stripe);
    $initialRefusal($invoice); $dueRetry();
    // A second tick runs after the first has committed the new reservation, before its HTTP creation.
    $stripe->beforeCreate = function () use ($gateway, $stripe) {
        $stripe->beforeCreate = null;
        $gateway->retryChargeAttempts();
    };
    $gateway->retryChargeAttempts();
    same('Overlapping ticks cannot turn one due retry into two declined debits', 2, count($stripe->confirms));
});
$run('renewal-hard-refusal', function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal) {
    $renewalFixture($invoice, $stripe);
    $stripe->beforeConfirm = fn ($intent) => $intent->last_payment_error = (object) ['code' => 'card_declined', 'decline_code' => 'stolen_card'];
    $initialRefusal($invoice); $dueRetry();
    $gateway->retryChargeAttempts();
    check(count($stripe->confirms) === 1 && count(Notification::$rows) === 1
        && $gateway->cancelInvoicePayments($invoice) && !$gateway->invoicePaymentOpen($invoice),
        'A hard card refusal stops automatic collection and gives the customer a payment link');
});
$run('renewal-customer-pay', function ($invoice, $stripe) use ($gateway, $renewalFixture, $initialRefusal, $suffixes) {
    $service = $renewalFixture($invoice, $stripe);
    $calls = count(Http::$calls);
    $initialRefusal($invoice);
    // What a hosting payment of 200.00 and of 200.01, a saved card's of 200.01, Auto Pay's and staff's of 200.01, and a domain order of 20.00 send.
    $asks = function (array $saved) use ($gateway, $invoice, $service) {
        $config = $gateway->config; $status = $service->status;
        $gateway->config = $saved + $config;
        $ask = function ($minor, $payer = Payer::Form, $by = 7) use ($gateway, $invoice) {
            Illuminate\Support\Facades\Auth::$id = $by;
            return invoke($gateway, 'newCommand', $invoice, new PaymentRequest($payer, agreementId: $payer === Payer::Form ? null : 4), 'cus_owner', $minor)['request']['payment_method_options']['card']['request_three_d_secure'] ?? '-';
        };
        try {
            $hosting = [$ask(20000), $ask(20001), $ask(20001, Payer::SavedCard), $ask(20001, Payer::Renewal), $ask(20001, Payer::Form, 99)];
            // The invoice's line now names a pending Domains service, as a registration's does.
            $service->product->server = (object) ['extension' => 'Domains']; $service->status = Service::STATUS_PENDING;
            return implode(' ', [...$hosting, $ask(2000), $ask(2000, Payer::SavedCard), $ask(2000, Payer::Renewal)]);
        } finally { $service->product->server = null; $service->status = $status; $gateway->config = $config; Illuminate\Support\Facades\Auth::$id = 7; }
    };
    foreach (['- any any - - any any -' => [[], ['stripe_3ds_when' => 'domain_and_large_payments', 'stripe_3ds_over' => '200']],
        'any any any - - any any -' => [['stripe_3ds_when' => 'every_payment'], ['stripe_3ds_over' => '100']],
        '- - - - - - - -' => [['stripe_3ds_when' => 'bank_decides']]] as $sent => $choices)
        foreach ($choices as $saved) same('Payments ask for 3D Secure as the setting says: ' . json_encode($saved), $sent, $asks($saved));
    $service->product->server = (object) ['extension' => 'Domains']; $service->status = Service::STATUS_PENDING;
    $GLOBALS['fakeConsole'] = false;
    $stripe->status = 'succeeded'; $stripe->beforeConfirm = null;
    check($gateway->charge($invoice, 20, new BillingAgreement) && count($stripe->charges) === 1,
        'An explicit customer Pay can pay immediately while the automatic renewal retry is waiting');
    same('A hosting charge has no statement descriptor suffix; one for a Domains service has DOMAIN', [null, 'DOMAIN'], $suffixes($calls));
    same('A domain purchase the customer pays asks for 3D Secure; an automatic charge does not', [null, 'any'], $suffixes($calls, '3ds'));
    same('The customer confirms a domain purchase present, so the bank can ask for its step; the automatic charge confirms off session', ['absent', 'present'], array_map(fn ($confirm) => isset($confirm[1]['off_session']) ? 'absent' : (isset($confirm[1]['return_url'], $confirm[1]['use_stripe_sdk']) ? 'present' : null), $stripe->confirms));
});

$dueGateway = new ($gateway::class)(['auto_pay_timing' => 'due'] + $gateway->config);
$fiveDays = new ($gateway::class)(['auto_pay_retry_days' => '5'] + $gateway->config);
$run('renewal-issue-spacing', function ($invoice, $stripe) use ($fiveDays, $gateway, $renewalFixture) {
    $renewalFixture($invoice, $stripe);
    try { $fiveDays->charge($invoice, 20, new BillingAgreement); }
    catch (\App\Exceptions\DisplayException $e) {}
    same('Collection at issue waits five days after a refusal', time() + 5 * 86400, $gateway->autoPayRetryAt($invoice));
    $GLOBALS['fakeBindings'][AccountPolicy::class] = (new class implements AccountPolicy {
        public function oneTimeOnly(User $user): bool { return true; }
    })::class;
    same('A one-time-only account is promised no retry', null, $gateway->autoPayRetryAt($invoice));
    unset($GLOBALS['fakeBindings'][AccountPolicy::class]);
    $GLOBALS['fakeStripeTime'] += 5 * 86400;
    $gateway->retryChargeAttempts();
    same('The next interval would cross the original due day', [2, RenewalState::Stopped],
        [count($stripe->confirms), renewalSchedule($invoice)['state']]);
});
$run('renewal-old-spacing', function ($invoice, $stripe) use ($fiveDays, $renewalFixture, $initialRefusal) {
    $renewalFixture($invoice, $stripe);
    $initialRefusal($invoice);
    $schedule = renewalSchedule($invoice);
    unset($schedule['authority']['retry_days']);
    seedRenewalSchedule($invoice, ['authority' => $schedule['authority']]);
    $GLOBALS['fakeStripeTime'] = $schedule['due_at'];
    $fiveDays->retryChargeAttempts();
    same('A schedule saved before the setting keeps two days', time() + 2 * 86400, $fiveDays->autoPayRetryAt($invoice));
});
$fiveDaysDue = new ($gateway::class)(['auto_pay_timing' => 'due'] + $fiveDays->config);
$run('renewal-collect-on-due-date', function ($invoice, $stripe) use ($gateway, $fiveDaysDue, $renewalFixture) {
    $renewalFixture($invoice, $stripe);
    $GLOBALS['fakeConfig']['settings.cronjob_order_suspend'] = 21;
    try {
        $fiveDaysDue->charge($invoice, 20, new BillingAgreement);
        $fiveDaysDue->charge($invoice, 20, new BillingAgreement);
        $due = strtotime('2026-11-07 09:00');
        same('Three five-day intervals leave the last day to collect', strtotime('2026-11-23'), renewalSchedule($invoice)['authority']['stop_at']);
        same('The plan for hosting names all four days', ['2026-11-07', '2026-11-12', '2026-11-17', '2026-11-22'],
            $fiveDaysDue->autoPayTryDays($invoice->due_at, renewalSchedule($invoice)['authority']['stop_at']));
        $GLOBALS['fakeStripeTime'] = $due - 1;
        $gateway->retryChargeAttempts();
        check(!$stripe->intents && !$gateway->autoPayRetryAt($invoice)
            && $gateway->autoPayFirstCharge($invoice)['first_at'] === $due, 'The first charge waits until due even after a setting change');
        for ($i = 0; $i < 4; ++$i) {
            $at = $due + 5 * $i * 86400;
            same('Changing settings leaves each scheduled charge in place', $at, renewalSchedule($invoice)['due_at']);
            $GLOBALS['fakeStripeTime'] = $at;
            $gateway->retryChargeAttempts();
            $gateway->retryChargeAttempts();
            check(count($stripe->confirms) === $i + 1 && renewalSchedule($invoice)['retries'] === $i,
                'Each due charge counts once and the first takes no retry');
        }
        same('Three hosting retries exhaust the schedule', RenewalState::Stopped, renewalSchedule($invoice)['state']);
    } finally { unset($GLOBALS['fakeConfig']['settings.cronjob_order_suspend']); }
});
$run('renewal-before-suspension', function ($invoice, $stripe) use ($fiveDaysDue, $renewalFixture) {
    $renewalFixture($invoice, $stripe);
    $fiveDaysDue->charge($invoice, 20, new BillingAgreement);
    same('The plan stops at the planned suspension', ['2026-11-07'],
        $fiveDaysDue->autoPayTryDays($invoice->due_at, renewalSchedule($invoice)['authority']['stop_at']));
    $GLOBALS['fakeStripeTime'] = renewalSchedule($invoice)['due_at'];
    $fiveDaysDue->retryChargeAttempts();
    same('A retry after the planned suspension is never scheduled', [1, RenewalState::Stopped],
        [count($stripe->confirms), renewalSchedule($invoice)['state']]);
});
foreach (['card', 'date', 'currency', 'increase', 'settled', 'term', 'late'] as $change) {
    $run('renewal-due-changed-' . $change, function ($invoice, $stripe) use ($dueGateway, $renewalFixture, $change) {
        $service = $renewalFixture($invoice, $stripe);
        $dueGateway->charge($invoice, 20, new BillingAgreement);
        $GLOBALS['fakeStripeTime'] = renewalSchedule($invoice)['due_at'];
        match ($change) {
            'card' => $service->billing_agreement_id = null,
            'date' => $invoice->due_at = $invoice->due_at->modify('+1 day'),
            'currency' => $invoice->currency_code = 'CAD',
            'increase' => $invoice->total = 25,
            'settled' => $invoice->status = 'paid',
            'term' => $service->expires_at = $service->expires_at->modify('+1 day'),
            'late' => $GLOBALS['fakeStripeTime'] += 7 * 86400,
        };
        $dueGateway->retryChargeAttempts();
        check(!$stripe->intents && !$dueGateway->autoPayFirstCharge($invoice), 'Changed renewal cannot debit the card: ' . $change);
    });
}

// A billing calendar in Los Angeles puts the invoice's due day a week before the term end.
$chargeByCalendar = function ($gateway, $invoice, $stripe) use ($renewalFixture) {
    $service = $renewalFixture($invoice, $stripe);
    $service->expires_at = $invoice->due_at->modify('+7 days');
    $binding = \Paymenter\Extensions\Gateways\AeStripe\Contracts\RenewalCalendar::class;
    $calendar = new class implements \Paymenter\Extensions\Gateways\AeStripe\Contracts\RenewalCalendar {
        public function timeZone($invoice): string { return 'America/Los_Angeles'; }
        public function dueDay($service): ?string { return $service->expires_at->modify('-7 days')->format('Y-m-d'); }
    };
    $GLOBALS['fakeBindings'][$binding] = $calendar::class;
    try { $gateway->charge($invoice, 20, new BillingAgreement); }
    catch (\App\Exceptions\DisplayException) {}
    finally { unset($GLOBALS['fakeBindings'][$binding]); }
};
$sevenDays = new ($gateway::class)(['auto_pay_retry_days' => '7'] + $gateway->config);
foreach (['before' => 2, 'at' => 1] as $when => $confirms) {
    $run('renewal-issue-cutoff-zone-' . $when, function ($invoice, $stripe) use ($sevenDays, $chargeByCalendar, $when, $confirms) {
        $chargeByCalendar($sevenDays, $invoice, $stripe);
        $cutoff = strtotime('2026-11-07 08:00 UTC');
        same('A retry fits before the due day starts in the calendar zone', time() + 7 * 86400, $sevenDays->autoPayRetryAt($invoice));
        $GLOBALS['fakeStripeTime'] = $when === 'before' ? $cutoff - 1 : $cutoff;
        $sevenDays->retryChargeAttempts();
        same('The retry job stops when the due day starts there: ' . $when, $confirms, count($stripe->confirms));
    });
}

$run('annual-renewal-credit-and-zone', function ($invoice, $stripe) use ($dueGateway, $chargeByCalendar) {
    $chargeByCalendar($dueGateway, $invoice, $stripe);
    $due = strtotime('2026-11-07 17:00 UTC');
    same('The customer zone at the due day survives the daylight saving change', $due, renewalSchedule($invoice)['due_at']);
    DB::transaction(function () use ($invoice) {
        User::where('id', $invoice->user_id)->lockForUpdate()->firstOrFail();
        \App\Models\Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();
        ExtensionHelper::addPayment($invoice, null, 5, null, 'credit', isCreditTransaction: true);
    });
    $GLOBALS['fakeStripeTime'] = $due;
    $stripe->status = 'succeeded'; $stripe->beforeConfirm = null;
    $dueGateway->retryChargeAttempts();
    check($stripe->charges === [['pi_test1', 1500, 'pm_test']], 'First debit collects the balance after partial credit');
});

$run('renewal-debit-after-part-payment', function ($invoice, $stripe) use ($dueGateway, $renewalFixture) {
    $renewalFixture($invoice, $stripe);
    $dueGateway->charge($invoice, 20, new BillingAgreement);
    DB::transaction(function () use ($invoice) {
        User::where('id', $invoice->user_id)->lockForUpdate()->firstOrFail();
        \App\Models\Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();
        ExtensionHelper::addPayment($invoice, null, 8, null, 'partial', isCreditTransaction: true);
    });
    $invoice->total += 5; // Native total includes active debit notes.
    $GLOBALS['fakeStripeTime'] = renewalSchedule($invoice)['due_at'];
    $dueGateway->retryChargeAttempts();
    check(!$stripe->intents && renewalSchedule($invoice)['state'] === RenewalState::Stopped,
        'A debit note stops collection even when a payment kept the balance below the original amount');
});
$run('renewal-first-charge-missed', function ($invoice, $stripe) use ($dueGateway, $renewalFixture) {
    $renewalFixture($invoice, $stripe);
    $dueGateway->charge($invoice, 20, new BillingAgreement);
    $GLOBALS['fakeStripeTime'] = renewalSchedule($invoice)['due_at'] + 7 * 86400;
    Gateway::$enabled = false;
    try {
        $dueGateway->retryChargeAttempts();
        same('A first charge missed during a pause alerts invoice staff', [99], array_column(Notification::$rows, 'user_id'));
    } finally { Gateway::$enabled = true; }
    $dueGateway->retryChargeAttempts();
    check(!$stripe->intents && !$dueGateway->autoPayFirstCharge($invoice) && count(Notification::$rows) === 1
        && !$dueGateway->invoicePaymentOpen($invoice), 'Recovery sends no second alert, promises no charge and leaves Pay available');
});
foreach (['create', 'confirm'] as $lost) {
    $run('renewal-first-charge-missed-after-' . $lost, function ($invoice, $stripe) use ($dueGateway, $renewalFixture, $lost) {
        $renewalFixture($invoice, $stripe);
        $dueGateway->charge($invoice, 20, new BillingAgreement);
        $GLOBALS['fakeStripeTime'] = renewalSchedule($invoice)['due_at'];
        $outage = fn () => throw new ConnectionException('No answer from Stripe');
        if ($lost === 'create') $stripe->beforeCreate = $outage;
        else $stripe->beforeConfirm = $outage;
        $dueGateway->retryChargeAttempts();
        check(checkoutCommand($invoice) && !Notification::$rows, 'The first charge is reserved and nobody is told yet');
        $stripe->beforeCreate = $stripe->beforeConfirm = null;
        $GLOBALS['fakeStripeTime'] += 7 * 86400;
        $dueGateway->retryChargeAttempts();
        $dueGateway->retryChargeAttempts();
        same('A reserved first charge that missed its window alerts invoice staff once', 1,
            count(array_filter(Notification::$rows, fn ($row) => $row['user_id'] === 99)));
        check(!$stripe->charges && !$stripe->confirms && !checkoutCommand($invoice) && end($stripe->intents)->status === 'canceled'
            && renewalSchedule($invoice)['state'] === RenewalState::Stopped, 'Its payment is canceled at Stripe and Auto Pay stops');
    });
}

$run('renewal-catch-up-display', function ($invoice, $stripe) use ($dueGateway, $renewalFixture) {
    $renewalFixture($invoice, $stripe);
    $dueGateway->charge($invoice, 20, new BillingAgreement);
    $GLOBALS['fakeStripeTime'] = strtotime('2026-11-08 00:00');
    same('A missed first charge cannot be promised for yesterday', null, $dueGateway->autoPayFirstCharge($invoice));
    same('The read leaves catch-up to the worker', RenewalState::Waiting, renewalSchedule($invoice)['state']);
});
