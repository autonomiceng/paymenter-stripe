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
    foreach (['2026-10-31', '2026-10-30'] as $date) {
        foreach (['succeeded', 'requires_payment_method'] as $status) {
            $run('renewal-overdue-once-' . $date . '-' . $status, function ($invoice, $stripe) use ($gateway, $renewalFixture, $dueRetry, $date, $status) {
                $service = $renewalFixture($invoice, $stripe);
                $service->expires_at = $invoice->due_at = new DateTimeImmutable($date);
                $stripe->status = $status;
                if ($status === 'succeeded') $stripe->beforeConfirm = null;
                $cron = require __DIR__ . '/fixtures/native-cron-charge.php';
                \App\Helpers\NotificationHelper::$failures = 0;
                DB::transaction(fn () => $cron->run($invoice, (object) ['billingAgreement' => new BillingAgreement]));
                check(count($stripe->confirms) === 1 && count($stripe->charges) === ($status === 'succeeded' ? 1 : 0),
                    'A renewal due today or earlier gets its one native debit attempt: ' . $date . '/' . $status);
                if ($status === 'requires_payment_method') $dueRetry();
                $gateway->retryChargeAttempts();
                $gateway->retryChargeAttempts();
                same('An overdue renewal never starts an automatic retry', 1, count($stripe->confirms));
                check(count(Notification::$rows) === ($status === 'succeeded' ? 0 : 1)
                    && \App\Helpers\NotificationHelper::$failures === count(Notification::$rows),
                    'An overdue refusal gets exactly one linked notice, and the native cron catch adds none');
            });
        }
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
        ExtensionHelper::$payments['920:credit'] = ['amount' => 5, 'status' => 'succeeded'];
        $stripe->status = 'succeeded'; $stripe->beforeConfirm = null; $stripe->loseConfirm = true;
        $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
        check(count($stripe->charges) === 1 && $stripe->charges[0][1] === 1500 && count($stripe->confirms) === 2,
            'A lost renewal retry response resumes that debit at the current balance without another debit');
        check(renewalSchedule($invoice) === null, 'Settled renewal stops its retry schedule');
    });
    foreach (['opt-out', 'agreement-change', 'account-default-only', 'cancelled', 'paid', 'cutoff', 'service-cancelled', 'new-calendar'] as $stop) {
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
                'opt-out', 'account-default-only' => $service->billing_agreement_id = null,
                'agreement-change' => $service->billing_agreement_id = 5,
                'cancelled' => $invoice->status = 'cancelled',
                'paid' => ExtensionHelper::$payments['920:credit'] = ['amount' => 20, 'status' => 'succeeded'],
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
    foreach (['missing' => [404, 'resource_missing'], 'bare 404' => [404, null], 'outage' => [503, 'resource_missing']] as $case => [$status, $code]) {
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
                return isset(invoke($gateway, 'newCommand', $invoice, new PaymentRequest($payer, agreementId: $payer === Payer::Form ? null : 4), 'cus_owner', $minor)['request']['payment_method_options']['card']['request_three_d_secure']) ? 'any' : '-';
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
    $run('renewal-processing-uncertain', function ($invoice, $stripe) use ($gateway, $renewalFixture, $initialRefusal) {
        $renewalFixture($invoice, $stripe); $stripe->status = 'processing'; $stripe->beforeConfirm = null;
        $gateway->charge($invoice, 20, new BillingAgreement);
        $stripe->failure = fn ($verb, $path) => throw new ConnectionException('Cannot read Stripe');
        $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
        $attempt = checkoutCommand($invoice);
        check(count($stripe->confirms) === 1 && renewalSchedule($invoice)['state'] === RenewalState::Active && $attempt['state'] === 'funds',
            'Processing money and unreadable results stay in existing recovery, without arming a new debit');
    });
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
} finally {
    $run = $runUnfrozen;
    Service::$row = $savedService;
    unset($GLOBALS['fakeToday']);
}
