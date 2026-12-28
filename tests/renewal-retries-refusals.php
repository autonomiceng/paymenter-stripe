<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Renewal retries: a refused automatic charge, its notices and a customer who pays instead. Loaded by tests/renewal-retries.php.
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, Notification, Service, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\{DB, Http};
use function fakeStripeClock as time;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Payer, PaymentRequest, RenewalState};

$run('renewal-scan-skips-blocked-send', function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal) {
    $blocked = new \App\Models\Invoice(User::$row);
    $blocked->id = 921;
    \App\Models\Invoice::$rows[921] = $blocked;
    $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirm interrupted');
    try { $gateway->charge($blocked, 20, new BillingAgreement); }
    catch (\Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) {}
    $id = checkoutCommand($blocked)['intent_id'];

    $renewalFixture($invoice, $stripe);
    $initialRefusal($invoice);
    $dueRetry();
    $stripe->status = 'succeeded';
    $stripe->beforeConfirm = null;
    $reads = 0;
    $stripe->failure = function ($verb, $path) use ($blocked, $id, &$reads) {
        if ($verb !== 'get' || $path !== '/payment_intents/' . $id || ++$reads !== 2) return;
        seedCheckoutCommand($blocked, ['state' => 'retiring']);
    };
    try {
        $gateway->retryChargeAttempts();
        check($reads === 2 && checkoutCommand($blocked)['state'] === 'retiring' && array_column($stripe->charges, 1) === [2000]
            && isset(ExtensionHelper::$payments[$invoice->id . ':' . $stripe->charges[0][0]]),
            'A blocked first send leaves the due renewal in the same scan free to charge');
    } finally { unset(\App\Models\Invoice::$rows[921]); }
});
// A due renewal must not wait behind customers who opened checkout forms but never paid.
$run('active-before-idle', function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal) {
    for ($id = 921; $id <= 1021; ++$id) {
        $idle = clone $invoice;
        $idle->id = $id;
        \App\Models\Invoice::$rows[$id] = $idle;
        legacyElementsIntent($gateway, $idle);
    }
    try {
        $renewalFixture($invoice, $stripe);
        $initialRefusal($invoice);
        $dueRetry();
        $stripe->status = 'succeeded';
        $stripe->beforeConfirm = null;
        $gateway->retryChargeAttempts();
        check(array_column($stripe->charges, 1) === [2000] && count($stripe->confirms) === 2,
            'The first scan sends the due renewal behind 101 idle forms');
    } finally {
        for ($id = 921; $id <= 1021; ++$id) unset(\App\Models\Invoice::$rows[$id]);
    }
});
$run('renewal-failure-webhook-unknown-funds', function ($invoice, $stripe) use ($gateway, $renewalFixture) {
    $renewalFixture($invoice, $stripe);
    $stripe->loseConfirm = true;
    $gateway->charge($invoice, 20, new BillingAgreement);
    $sent = checkoutCommand($invoice);
    $retries = renewalSchedule($invoice)['retries'];
    $intent = $stripe->intents[$sent['intent_id']];
    unset($intent->amount_received);
    $gateway->webhook(eventRequest($intent, type: 'payment_intent.payment_failed'));
    $pending = checkoutCommand($invoice);
    check(($sent['state'] ?? null) === 'sent' && $pending === $sent
        && !failedPaymentRow($invoice->id, $intent->id),
        'A failure webhook missing received funds preserves the sending claim and renewal schedule');

    $intent->amount_received = 0;
    $gateway->retryChargeAttempts();
    $after = renewalSchedule($invoice);
    check(($after['state'] ?? null) === RenewalState::Waiting && !checkoutClaim($invoice)
        && ($after['retries'] ?? null) === $retries
        && failedPaymentRow($invoice->id, $intent->id) && count($stripe->confirms) === 1 && !$stripe->charges,
        'Recovery records the decline on an explicit zero and schedules the retry without another debit');
});
$run('renewal-refusal-notices', function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal, $nextTry) {
    $renewalFixture($invoice, $stripe);
    $stripe->beforeConfirm = fn ($intent) => $intent->last_payment_error = (object) ['code' => 'card_declined', 'decline_code' => 'insufficient_funds'];
    $initialRefusal($invoice);
    same('The initial renewal decline gives the customer one notice, for its Failed payment', ['Payment failed'], array_column(Notification::$rows, 'title'));
    $dueRetry();
    $gateway->retryChargeAttempts();
    $keys = array_map(fn ($intent) => $intent->metadata->ae_stripe_attempt, $stripe->intents);
    check(count(array_unique($keys)) === 2 && count($stripe->intents) === 2,
        'A scheduled renewal retry reserves a new checkout attempt and Stripe payment');
    same('Two scheduled renewal declines with the same reason send two notices', 2, count(Notification::$rows));
    $GLOBALS['fakeStripeTime'] += 86400;
    $gateway->webhook(eventRequest($stripe->intents['pi_test2'], type: 'payment_intent.payment_failed'));
    same('A replayed decline a day later leaves the next try on its day', '2026-11-02', $nextTry($invoice));
    $gateway->retryChargeAttempts();
    $gateway->retryChargeAttempts();
    check(count(Notification::$rows) === 2 && count($stripe->confirms) === 2 && !$stripe->charges,
        'Replaying a scheduled renewal decline sends no extra notice and cannot confirm another debit');
});
foreach ([
    'block' => ['generic_decline', 'try_again_later', ['type' => 'blocked', 'risk_level' => 'highest'], 'high_risk'],
    'charge-advice' => ['generic_decline', 'try_again_later', ['advice_code' => 'do_not_try_again'], 'do_not_try_again'],
    'error-advice' => ['generic_decline', 'do_not_try_again', ['advice_code' => 'try_again_later'], 'do_not_try_again'],
    'check-cvc' => ['incorrect_cvc', 'confirm_card_data', [], 'incorrect_cvc'],
    'check-details' => ['generic_decline', null, ['advice_code' => 'confirm_card_data'], 'confirm_card_data'],
] as $case => [$decline, $advice, $outcome, $reason]) {
    $run('renewal-' . $case, function ($invoice, $stripe) use ($gateway, $renewalFixture, $initialRefusal, $dueRetry, $case, $decline, $advice, $outcome, $reason) {
        $renewalFixture($invoice, $stripe);
        $stripe->beforeConfirm = fn ($intent) => $intent->last_payment_error = (object) [
            'code' => 'card_declined', 'decline_code' => $decline, 'advice_code' => $advice,
        ];
        $handler = Http::$handler;
        Http::$handler = fn ($verb, $path, $data) => $path === '/charges/ch_test1'
            ? ['id' => 'ch_test1', 'outcome' => $outcome] : $handler($verb, $path, $data);
        $initialRefusal($invoice);
        $dueRetry();
        $gateway->retryChargeAttempts();
        same('The staff reason and Auto Pay agree on ' . $case, [$reason, 1, 1],
            [DB::$tables['ae_stripe_transaction_methods'][crc32('920:pi_test1')]['staff_failure'], count($stripe->confirms), count(Notification::$rows)]);
    });
}
$run('renewal-late-block', function ($invoice, $stripe) use ($gateway, $renewalFixture, $initialRefusal, $dueRetry) {
    $renewalFixture($invoice, $stripe);
    $stripe->failure = function ($verb, $path) {
        if (str_starts_with($path, '/charges/')) throw new ConnectionException('Charge unavailable');
    };
    $initialRefusal($invoice);
    $dueRetry();
    $gateway->retryChargeAttempts();
    $handler = Http::$handler;
    Http::$handler = fn ($verb, $path, $data) => str_starts_with($path, '/charges/')
        ? ['id' => substr($path, 9), 'outcome' => ['type' => 'blocked']] : $handler($verb, $path, $data);
    $deliver = fn ($intent) => $gateway->webhook(eventRequest($intent, type: 'payment_intent.payment_failed'));
    $deliver($stripe->intents['pi_test1']);
    check($gateway->autoPayRetryAt($invoice) !== null && count(Notification::$rows) === 2,
        'A block on the previous payment leaves the new retry alone');
    $deliver($stripe->intents['pi_test2']);
    $deliver($stripe->intents['pi_test2']);
    $dueRetry();
    $gateway->retryChargeAttempts();
    same('A late block stops the matching retry and tells the customer and staff once',
        [RenewalState::Stopped, 2, [7, 99]],
        [renewalSchedule($invoice)['state'], count($stripe->confirms), array_column(array_slice(Notification::$rows, 2), 'user_id')]);
    $detail = invoke($gateway, 'staffFailureWords', 'blocked')['detail'];
    check(Notification::$rows[3]['body'] === $detail && !str_contains(Notification::$rows[2]['body'], $detail),
        'Only staff receive the block detail in the notice');
});
// A declined renewal due today or earlier: one native attempt, never an automatic retry.
foreach (['2026-10-31', '2026-10-30'] as $date) {
    $run('renewal-overdue-once-' . $date, function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $date) {
        $service = $renewalFixture($invoice, $stripe);
        $service->expires_at = $invoice->due_at = new DateTimeImmutable($date);
        $stripe->status = 'requires_payment_method';
        $cron = require __DIR__ . '/fixtures/native-cron-charge.php';
        \App\Helpers\NotificationHelper::$failures = 0;
        DB::transaction(fn () => $cron->run($invoice, (object) ['billingAgreement' => new BillingAgreement]));
        check(count($stripe->confirms) === 1 && !$stripe->charges, 'A renewal due today or earlier gets its one native debit attempt: ' . $date);
        $dueRetry();
        $gateway->retryChargeAttempts();
        $gateway->retryChargeAttempts();
        same('An overdue renewal never starts an automatic retry', 1, count($stripe->confirms));
        check(count(Notification::$rows) === 1 && \App\Helpers\NotificationHelper::$failures === 1,
            'An overdue refusal gets exactly one linked notice, and the native cron catch adds none');
    });
}
foreach (['opted-out', 'authorized'] as $mode) {
    $run('renewal-expired-create-' . $mode, function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal, $mode) {
        $service = $renewalFixture($invoice, $stripe);
        $initialRefusal($invoice);
        $dueRetry();
        $stripe->dropCreate = true;
        $gateway->retryChargeAttempts();
        $attempt = checkoutCommand($invoice);
        $oldKey = $attempt['key'];
        $attempt['created_at'] = time() - 24 * 3600;
        $expectedRenewal = renewalSchedule($invoice);
        seedCheckoutCommand($invoice, $attempt);
        if ($mode === 'opted-out') $service->billing_agreement_id = null;
        $stripe->dropCreate = true;
        $gateway->retryChargeAttempts(); // Crash again, after rotation commits.
        $rotated = checkoutCommand($invoice);
        check($rotated['key'] !== $oldKey && renewalSchedule($invoice) === $expectedRenewal,
            'An interrupted creation rotation durably preserves automatic authority and the original retry count');
        $stripe->status = 'succeeded';
        $stripe->beforeConfirm = function () use ($expectedRenewal, $invoice) {
            check(renewalSchedule($invoice) === $expectedRenewal,
                'The sending claim for an expired creation keeps its one counted retry, authority and cutoff');
        };
        $gateway->retryChargeAttempts();
        if ($mode === 'authorized') {
            check(count($stripe->charges) === 1 && count($stripe->confirms) === 2,
                'An authorized expired creation resumes one scheduled renewal retry');
        } else {
            check(!$stripe->charges && count($stripe->confirms) === 1,
                'Expired automatic creation cannot charge with ' . $mode . ' renewal authority');
        }
    });
}
$run('renewal-refusal-customer-takeover', function ($invoice, $stripe) use ($gateway, $renewalFixture, $initialRefusal) {
    $renewalFixture($invoice, $stripe);
    $stripe->status = 'requires_action';
    $stripe->beforeConfirm = null;
    $initialRefusal($invoice);
    $confirmation = null;
    $takeover = function () use (&$takeover, &$confirmation, $gateway, $invoice, $stripe) {
        $attempt = checkoutCommand($invoice);
        if (DB::$locked || (renewalSchedule($invoice)['state'] ?? null) !== RenewalState::Waiting) {
            DB::$afterTransaction = $takeover;
            return;
        }
        $GLOBALS['fakeConsole'] = false;
        $stripe->beforeConfirm = fn () => throw new ConnectionException('Customer confirmation reserved; reply lost');
        // Keep the deferred refusal callback queued until the customer's reservation commits.
        DB::transaction(function () use ($gateway, $invoice, &$confirmation) {
            try { $gateway->charge($invoice, 20, new BillingAgreement); }
            catch (\Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) {}
            $confirmation = checkoutClaim($invoice);
        });
        $stripe->beforeConfirm = null;
    };
    DB::$afterTransaction = $takeover;
    $intent = $stripe->intents['pi_test1'];
    $intent->status = 'requires_payment_method';
    $intent->last_payment_error = (object) ['code' => 'card_declined'];
    $gateway->webhook(eventRequest($intent, type: 'payment_intent.payment_failed'));
    $attempt = checkoutCommand($invoice);
    check($confirmation && checkoutClaim($invoice) === $confirmation && $attempt['agreement_id'] === 4,
        'A renewal refusal cannot erase a later customer Pay confirmation');
});
foreach (['result', 'http-402'] as $path) {
    $run('renewal-refusal-lock-' . $path, function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal, $path) {
        $renewalFixture($invoice, $stripe);
        $initialRefusal($invoice);
        $dueRetry();
        $stripe->beforeConfirm = function ($intent) use ($gateway, $invoice, $stripe) {
            $stripe->beforeConfirm = null;
            $intent->last_payment_error = (object) ['code' => 'card_declined', 'advice_code' => 'do_not_try_again'];
            $compete = function () use (&$compete, $gateway, $invoice) {
                if (DB::$locked) {
                    DB::$afterTransaction = $compete;
                    return;
                }
                try { $gateway->charge($invoice, 20, new BillingAgreement); }
                catch (\App\Exceptions\DisplayException $e) {}
            };
            DB::$afterTransaction = $compete;
        };
        if ($path === 'http-402') {
            $handler = \Illuminate\Support\Facades\Http::$handler;
            \Illuminate\Support\Facades\Http::$handler = function ($verb, $url, $data) use ($handler) {
                $result = $handler($verb, $url, $data);
                if (str_ends_with($url, '/confirm')) throw new RequestException(402, ['error' => ['code' => 'card_declined']]);
                return $result;
            };
        }
        $gateway->retryChargeAttempts();
        same('A ' . $path . ' refusal commits no-retry state before a competing automatic caller can confirm', 2, count($stripe->confirms));
    });
}
foreach (['result', 'http-402'] as $path) {
    $run('renewal-final-refusal-crash-' . $path, function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $initialRefusal, $path) {
        $renewalFixture($invoice, $stripe);
        $initialRefusal($invoice);
        for ($retry = 1; $retry <= 2; ++$retry) {
            $dueRetry();
            $gateway->retryChargeAttempts();
        }
        $dueRetry();
        $stripe->beforeConfirm = fn ($intent) => $intent->last_payment_error = (object) [
            'code' => 'card_declined', 'advice_code' => 'do_not_try_again',
        ];
        $handler = \Illuminate\Support\Facades\Http::$handler;
        \Illuminate\Support\Facades\Http::$handler = function ($verb, $url, $data) use ($handler, $path) {
            $result = $handler($verb, $url, $data);
            if (str_ends_with($url, '/confirm')) {
                // Stripe has refused; fail the next local schedule write, rolling back the HTTP transaction.
                \AttemptQuery::$beforeRenewalWrite = function () {
                    \AttemptQuery::$beforeRenewalWrite = null;
                    throw new \PDOException('Connection lost before refusal commit');
                };
                if ($path === 'http-402') throw new RequestException(402, ['error' => ['code' => 'card_declined']]);
            }
            return $result;
        };
        $gateway->retryChargeAttempts();
        $claimed = checkoutCommand($invoice);
        check(count($stripe->confirms) === 4 && renewalSchedule($invoice)['retries'] === 3
            && renewalSchedule($invoice)['state'] === RenewalState::Active && $claimed['step'] === 1,
            'A failed final-refusal commit preserves the fourth confirmation claim for ' . $path);
        \Illuminate\Support\Facades\Http::$handler = $handler;
        $stripe->status = 'succeeded';
        $stripe->beforeConfirm = null;
        $notices = count(Notification::$rows);
        $calls = count(Http::$calls);
        $pending = $gateway->charge($invoice, 20, new BillingAgreement);
        $writes = array_filter(array_slice(Http::$calls, $calls), fn ($call) => $call[0] === 'post');
        check($pending === true && !$writes && checkoutCommand($invoice) === $claimed,
            'A competing console call leaves the final refusal for the worker without a Stripe write for ' . $path);
        $gateway->retryChargeAttempts();
        $gateway->retryChargeAttempts();
        $stopped = renewalSchedule($invoice);
        check(count($stripe->confirms) === 4 && count(array_unique(array_column($stripe->confirms, 0))) === 4
            && !$stripe->charges && count(Notification::$rows) === $notices + 1
            && $stopped['state'] === RenewalState::Stopped && $stopped['retries'] === 3
            && !checkoutClaim($invoice),
            'The worker records the fourth refusal and gives the customer one notice for ' . $path);
        $GLOBALS['fakeConsole'] = false;
        $view = $gateway->pay($invoice, 20);
        $after = renewalSchedule($invoice);
        check($view['data']['quote']->amount === 2000 && $after['state'] === RenewalState::Stopped
            && $after['retries'] === 3 && $after['cutoff'] === $stopped['cutoff'],
            'Manual Pay stays open without erasing the exhausted renewal budget for ' . $path);
    });
}
