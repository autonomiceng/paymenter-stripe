<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, BillingAgreement, Gateway, Invoice, Notification, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\{DB, Http};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Payer, PaymentRequest, RenewalState};

$run('sending-currency-changed', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirm never reached Stripe');
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $command = checkoutCommand($invoice);
    check($command['state'] === 'sent'
        && ($stripe->intents[$command['intent_id']]->currency ?? null) === 'usd', 'The command claimed a USD Confirm before the currency changed');
    [$stripe->beforeConfirm, $invoice->currency_code] = [null, 'eur'];
    $gateway->retryChargeAttempts();
    check(!$stripe->confirms && !$stripe->charges, 'Recovery never replays a USD send on an invoice now due in EUR at equal minor units');
});

$run('sending-amount-changed-after-read', function ($invoice, $stripe) use ($gateway) {
    $invoice->total = 100;
    $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirm never reached Stripe');
    paymentStops(fn () => $gateway->charge($invoice, 100, new BillingAgreement));
    $before = checkoutCommand($invoice);
    check($before['amount_minor'] === 10000 && $before['state'] === 'sent', 'The interrupted send retains its original 100.00 payload');
    $stripe->beforeConfirm = null;
    $handler = Http::$handler; $partial = false; $calls = count(Http::$calls);
    Http::$handler = function ($verb, $path, $data) use ($handler, &$partial) {
        if (!$partial && $verb === 'get' && $path === '/payment_methods/pm_test') {
            $partial = true;
            ExtensionHelper::$payments['920:manual_partial'] = ['amount' => 40, 'status' => 'succeeded', 'gateway' => 'Other'];
        }
        return $handler($verb, $path, $data);
    };
    $gateway->retryChargeAttempts();
    $after = checkoutCommand($invoice);
    check($partial && !$stripe->charges && !$stripe->confirms,
        'Recovery refuses the stored 100.00 after a 40.00 payment commits during its payment-method read');
    check($after['key'] === $before['key'] && $after['sent_at'] === $before['sent_at']
        && $after['request'] === $before['request'] && $after['state'] === 'sent',
        'The uncertain send keeps its idempotency key, immutable payload and recovery marker');
    check(!array_filter(array_slice(Http::$calls, $calls), fn ($call) => $call[0] === 'post' && str_starts_with($call[1], '/payment_intents/')),
        'The changed balance sends neither an update nor a confirmation');
});

$run('late-refusal-new-confirmation', function ($invoice, $stripe) use ($gateway) {
    $declined = false;
    $stripe->failure = function ($verb, $path) use ($stripe, $invoice, &$declined) {
        if ($verb === 'post' && str_ends_with($path, '/confirm')) {
            $declined = true;
            $stripe->intents['pi_test1']->last_payment_error = (object) ['code' => 'card_declined'];
            throw new RequestException(402, ['error' => ['code' => 'card_declined']]);
        }
        if ($declined && $verb === 'get' && $path === '/payment_intents/pi_test1') {
            $declined = false;
            seedCheckoutCommand($invoice, ['key' => 'checkout_newer', 'intent_id' => null, 'state' => 'prepared', 'step' => null] + checkoutCommand($invoice));
        }
    };
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $attempt = checkoutCommand($invoice);
    check($attempt['key'] === 'checkout_newer', 'A late refusal cannot clear a successor command or its recovery marker');
});

$run('recovery-refusal-new-confirmation', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_payment_method';
    $stripe->loseConfirm = true;
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $intent = $stripe->intents['pi_test1'];
    $intent->last_payment_error = (object) ['code' => 'card_declined'];
    $stripe->failure = function ($verb, $path) use ($stripe, $intent, $invoice) {
        if ($verb !== 'get' || $path !== '/payment_intents/pi_test1') return;
        $stripe->failure = null;
        seedCheckoutCommand($invoice, ['key' => 'checkout_newer', 'intent_id' => null, 'state' => 'prepared', 'step' => null] + checkoutCommand($invoice));
    };
    $gateway->retryChargeAttempts();
    $attempt = checkoutCommand($invoice);
    check($attempt['key'] === 'checkout_newer' && array_column(Notification::$rows, 'title') === ['Payment failed'] && count($stripe->confirms) === 1,
        'A cron refusal belongs to its own command and leaves a successor scheduled');
});

$run('refused-update-after-decline', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_payment_method';
    $stripe->beforeConfirm = fn ($intent) => $intent->last_payment_error = (object) ['code' => 'card_declined'];
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $applications = ExtensionHelper::$applications;
    $stripe->failure = function ($verb, $path) {
        if ($verb === 'post' && $path === '/payment_intents') throw new RequestException(400, ['error' => ['code' => 'amount_too_small']]);
    };
    $error = null;
    try { $gateway->charge($invoice, 20, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other'])); }
    catch (\App\Exceptions\DisplayException $e) { $error = $e; }
    $attempt = checkoutCommand($invoice);
    check($error && !$error instanceof \Paymenter\Extensions\Gateways\AeStripe\PaymentDeclinedException
        && $error->getMessage() === invoke($gateway, 'paymentFailureReason', invoke($gateway, 'ofPayment', (object) ['code' => 'amount_too_small']), $invoice) && ExtensionHelper::$applications === $applications
        && !isset($attempt['step']) && count($stripe->confirms) === 1,
        'A refused successor reports its own reason and never records the earlier decline again');
});

$run('accepted-currency', function ($invoice, $stripe) use ($gateway) {
    $accepted = clone $invoice;
    $invoice->currency_code = 'eur';
    $message = paymentStops(fn () => $gateway->chargeAccepted($accepted, 20, new BillingAgreement));
    check(str_contains($message, 'changed') && !$stripe->intents && !$stripe->confirms && !$stripe->charges,
        'An accepted USD quote cannot create or confirm EUR under the invoice lock');
});

$run('accepted-quote-overwritten', function ($invoice, $stripe) use ($gateway) {
    // Staff A accepted 14.99. Before A's confirmation takes the lock, the invoice is raised and staff B's
    // submission stores its own 20.00 quote on the shared attempt. A must not confirm B's amount.
    $invoice->total = 14.99;
    $hook = function () use (&$hook, $invoice) {
        if (!in_array('confirmAttempt', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
            DB::$beforeUserLock = $hook;
            return;
        }
        $invoice->total = 20;
    };
    DB::$beforeUserLock = $hook;
    $calls = count(Http::$calls);
    $message = '';
    try { $gateway->chargeAccepted(clone $invoice, '14.99', new BillingAgreement); }
    catch (\App\Exceptions\DisplayException $e) { $message = $e->getMessage(); }
    DB::$beforeUserLock = null;
    $updates = array_filter(array_slice(Http::$calls, $calls), fn ($call) => $call[0] === 'post' && preg_match('~/payment_intents/pi_[a-zA-Z0-9]+$~', $call[1]));
    check(str_contains($message, 'changed') && !$stripe->confirms && !$stripe->charges && !$updates,
        'A confirmation keeps its own accepted quote and refuses one another payment stored meanwhile');
});

foreach (['recover', 'expired', 'canceled', 'invalid-params'] as $replacement) {
    foreach (['eur', 'jpy'] as $currency) {
        $run('accepted-currency-'.$replacement.'-'.$currency, function ($invoice, $stripe) use ($gateway, $replacement, $currency) {
            $stripe->loseCreate = true;
            paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
            $attempt = checkoutCommand($invoice);
            if ($replacement === 'expired') $attempt['created_at'] = time() - 24 * 3600;
            if ($replacement === 'canceled') $stripe->intents['pi_test1']->status = 'canceled';
            if ($replacement === 'invalid-params') $attempt['request']['create']['automatic_payment_methods'] = ['enabled' => 'true'];
            seedCheckoutCommand($invoice, $attempt);
            $invoice->currency_code = $currency;
            $gateway->retryChargeAttempts();
            check(!$stripe->confirms && !$stripe->charges && count($stripe->intents) === ($replacement === 'expired' ? 2 : 1)
                && ($replacement !== 'expired' || $stripe->intents['pi_test2']->status === 'canceled'),
                'Recovery cannot replace or confirm a quote in another currency, including a different minor-unit scale');
            check(count(Notification::$rows) === 1 && str_contains(Notification::$rows[0]['body'], 'changed'),
                'Currency refusal gives the customer an invoice refresh action');
        });
    }
}

$run('replacement-lock', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice); $stripe->intents['pi_test1']->status = 'canceled'; $GLOBALS['fakeConsole'] = true;
    $stripe->failure = function ($verb, $path) {
        // The read is observed, then the old attempt is removed: the next lock is the replacement's.
        if ($verb === 'get' && $path === '/payment_intents/pi_test1') DB::$afterTransaction = function () {
            DB::$afterTransaction = function () {
                DB::$beforeUserLock = fn () => throw new \Illuminate\Database\QueryException('Lock wait timeout', 1205);
            };
        };
    };
    try { $gateway->charge($invoice, 20, new BillingAgreement); throw new RuntimeException('An unsaved replacement must surface its lock failure'); }
    catch (\Illuminate\Database\QueryException $e) { check(checkoutCommand($invoice) === null && !$stripe->charges, 'A prior round cannot claim a retry after its attempt was removed'); }
});

$run('removed-recovery-card', function ($invoice, $stripe) use ($gateway) {
    foreach ([false, true] as $confirmation) {
        if ($confirmation) $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirm never arrived');
        else $stripe->dropCreate = true;
        paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
        ExtensionHelper::$agreements = []; $stripe->beforeConfirm = null;
        if ($confirmation) ageCheckoutSend($invoice);
        $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts(); $calls = count(Http::$calls); $gateway->retryChargeAttempts();
        $notice = end(Notification::$rows);
        check($notice && $notice['user_id'] === 7 && str_contains($notice['body'], 'removed') && !empty($notice['url']) && count(Http::$calls) === $calls && !$stripe->charges, 'A removed recovery card notifies the customer and stops polling');
        $invoice->id++; Invoice::$rows[$invoice->id] = $invoice;
        ExtensionHelper::$agreements = ['pm_test' => ['id' => 4, 'user_id' => 7, 'gateway_id' => 3]];
    }
});

$run('refusal-read-outage', function ($invoice, $stripe) use ($gateway) {
    $refused = false;
    $stripe->failure = function ($verb, $path) use (&$refused) {
        if (str_ends_with($path, '/confirm')) { $refused = true; throw new RequestException(400); }
        if ($refused && $verb === 'get') throw new ConnectionException('Cannot check actual outcome');
    };
    $GLOBALS['fakeConsole'] = true;
    same('A refusal whose status read fails stays pending in cron', true, $gateway->charge($invoice, 20, new BillingAgreement));
    $attempt = checkoutCommand($invoice);
    check(!empty($attempt['agreement_id']) && !ExtensionHelper::$payments, 'An unknown post-refusal read retains recovery and cannot record failure');
});

foreach (['recover', 'expired', 'canceled', 'invalid-params'] as $replacement) {
    $run('accepted-lost-create-'.$replacement, function ($invoice, $stripe) use ($gateway, $replacement) {
        $stripe->loseCreate = true;
        paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
        $attempt = checkoutCommand($invoice);
        if ($replacement === 'expired') $attempt['created_at'] = time() - 24 * 3600;
        if ($replacement === 'canceled') $stripe->intents['pi_test1']->status = 'canceled';
        if ($replacement === 'invalid-params') $attempt['request']['create']['automatic_payment_methods'] = ['enabled' => 'true'];
        seedCheckoutCommand($invoice, $attempt);
        $invoice->total = 25;
        $gateway->retryChargeAttempts();
        check(!$stripe->charges && !$stripe->confirms && !ExtensionHelper::$payments,
            'Lost creation followed by a raised invoice refuses without charging through '.$replacement.' recovery');
        check(count(Notification::$rows) === 1 && str_contains(Notification::$rows[0]['body'], 'amount due changed'),
            'Recovery explains that the accepted invoice amount changed');
    });
}

$run('accepted-canceled-at-confirm', function ($invoice, $stripe) use ($gateway) {
    $stripe->loseCreate = true; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement)); $gets = 0;
    $stripe->failure = function ($verb) use ($stripe, &$gets) { if ($verb === 'get' && ++$gets === 2) $stripe->intents['pi_test1']->status = 'canceled'; };
    $gateway->retryChargeAttempts();
    check(!$stripe->charges && !checkoutCommand($invoice) && count(Notification::$rows) === 1 && !empty(Notification::$rows[0]['url']),
        'Recovery that reads a valid quote payable, then canceled at Confirm, ends it with one linked notice and no charge');
});

$run('charge-accepted-amount', function ($invoice, $stripe) use ($gateway) {
    // The customer accepted 20.00, then the invoice was raised before the charge reached the payment lock.
    $invoice->total = 25;
    check(paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement)) === 'The amount due changed. Refresh the invoice before paying.'
        && $stripe->confirms === [] && $stripe->charges === [] && !ExtensionHelper::$payments, 'An accepted-amount charge refuses a balance other than the amount the customer accepted');
    $invoice->total = 20;
    check($gateway->chargeAccepted($invoice, 20, new BillingAgreement) === true && array_column($stripe->charges, 1) === [2000], 'The accepted amount still charges once');
});

$run('recovery-decline-body', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirm not sent');
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)); $stripe->beforeConfirm = null;
    $stripe->failure = function ($verb, $path) use ($stripe) {
        if (str_ends_with($path, '/confirm')) {
            $intent = $stripe->intents['pi_test1']; $intent->last_payment_error = (object) ['code' => 'card_declined'];
            throw new RequestException(402, ['error' => ['type' => 'card_error', 'payment_intent' => json_decode(json_encode($intent), true)]]);
        }
    };
    $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    check(count(Notification::$rows) === 1
        && (failedPaymentRow(920, 'pi_test1')['status'] ?? null) === 'failed' && !$stripe->confirms,
        'A recovery decline with a Stripe intent body records failure and tells the customer without another debit');
});

$run('minimum', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice); $invoice->total = 0.25;
    $stripe->failure = function ($verb, $path) { if ($verb === 'post' && $path === '/payment_intents') throw new RequestException(400, ['error' => ['code' => 'amount_too_small']]); };
    $message = paymentStops(fn () => $gateway->charge($invoice, 0.25, new BillingAgreement));
    check(str_contains($message, 'minimum') && str_contains($message, 'ticket') && !str_contains($message, 'unavailable'), 'A below-minimum balance has a real reason and next step');
    $attempt = checkoutCommand($invoice);
    check($attempt === null, 'A permanent amount refusal cannot loop through recovery');
});

$run('recovery-decline', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirm not sent');
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)); $stripe->beforeConfirm = null;
    $stripe->failure = function ($verb, $path) use ($stripe) {
        if (!str_ends_with($path, '/confirm')) return;
        $stripe->intents['pi_test1']->latest_charge = 'ch_recovery_decline';
        throw new RequestException(402, ['error' => ['code' => 'card_declined']]);
    };
    $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    same('Recovery decline tells the customer once and gives staff no task', [$invoice->user_id], array_column(Notification::$rows, 'user_id'));
    same('Recovery records a definite decline for the native failed-payment notice', 'failed', (failedPaymentRow(920, 'pi_test1')['status'] ?? null));
    $firstDecline = clone $stripe->intents['pi_test1'];
    $stripe->failure = null;
    $stripe->beforeConfirm = fn () => throw new ConnectionException('Second confirm not sent');
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->beforeConfirm = null;
    $stripe->failure = function ($verb, $path) use ($stripe) {
        if (!str_ends_with($path, '/confirm')) return;
        $current = $stripe->intents['pi_test2'];
        $current->latest_charge = 'ch_second_decline';
        $current->last_payment_error = (object) ['code' => 'card_declined'];
        throw new RequestException(402, ['error' => ['code' => 'card_declined']]);
    };
    $gateway->retryChargeAttempts();
    $secondDecline = clone $stripe->intents['pi_test2'];
    $beforeReplay = [ExtensionHelper::$payments, Audit::$rows, Notification::$rows];
    foreach ([$firstDecline, $secondDecline, $firstDecline, $secondDecline] as $decline) {
        $gateway->webhook(eventRequest($decline, type: 'payment_intent.payment_failed'));
    }
    $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    check(count(ExtensionHelper::$payments) === 2
        && isset(ExtensionHelper::$payments['920:pi_test1'], ExtensionHelper::$payments['920:pi_test2'])
        && count(Notification::$rows) === 2
        && [ExtensionHelper::$payments, Audit::$rows, Notification::$rows] === $beforeReplay && !$stripe->charges,
        'Two distinct declined charges each retain one failed row and notice across replays of both identities');

    $stripe->failure = null;
    same('Recovery decline leaves the invoice payable', true, $gateway->charge($invoice, 20, new BillingAgreement));
});

$run('saved-decline-kept', function ($invoice, $stripe) use ($gateway) {
    $stripe->failure = function ($verb, $path) use ($stripe) {
        if (!str_ends_with($path, '/confirm')) return;
        $intent = $stripe->intents['pi_test1']; $intent->latest_charge = 'ch_refused';
        $intent->last_payment_error = (object) ['code' => 'card_declined', 'decline_code' => 'generic_decline'];
        throw new RequestException(402, ['error' => ['type' => 'card_error', 'code' => 'card_declined']]);
    };
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    same('A saved-card refusal records a Failed payment', 'failed', (failedPaymentRow(920, 'pi_test1')['status'] ?? null));
    $stripe->failure = null;
    check($gateway->charge($invoice, 20, new BillingAgreement) === true && count($stripe->intents) === 2, 'The next saved-card Pay gets its own intent');
    check((ExtensionHelper::$payments['920:pi_test1']['status'] ?? null) === 'failed' && (ExtensionHelper::$payments['920:pi_test2']['status'] ?? null) === 'succeeded',
        'A later payment keeps the earlier Failed attempt on the invoice');
});

$run('confirm-processing-refusal', function ($invoice, $stripe) use ($gateway) {
    $stripe->failure = function ($verb, $path) use ($stripe) {
        if (str_ends_with($path, '/confirm')) { $stripe->intents['pi_test1']->status = 'processing'; throw new RequestException(400, ['error' => ['code' => 'payment_intent_unexpected_state']]); }
    };
    check(str_contains(paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)), 'Payment processing'), 'A confirm refusal re-reads Stripe and shows its processing status');
    $attempt = checkoutCommand($invoice);
    same('Processing after confirm refusal remains polled as funds pending', 'funds', $attempt['state']);
});

$run('confirm-processing-402', function ($invoice, $stripe) use ($gateway) {
    $stripe->failure = function ($verb, $path) use ($stripe) {
        if (str_ends_with($path, '/confirm')) {
            $stale = clone $stripe->intents['pi_test1']; $stale->last_payment_error = (object) ['code' => 'card_declined'];
            $stripe->intents['pi_test1']->status = 'processing';
            throw new RequestException(402, ['error' => ['type' => 'card_error', 'payment_intent' => json_decode(json_encode($stale), true)]]);
        }
    };
    check(str_contains(paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)), 'Payment processing') && !ExtensionHelper::$payments,
        'A stale 402 body cannot override a fresh processing status or send a failure notice');
});

$run('pending-reasons', function ($invoice, $stripe) use ($gateway) {
    ExtensionHelper::$payments['920:pi_legacy'] = ['status' => 'processing', 'amount' => 20, 'gateway' => 'AeStripe'];
    check(str_contains(paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)), 'Payment processing'),
        'Pay beside a recorded processing transaction says the payment is processing');
    ExtensionHelper::$payments = [];
    seedRenewalSchedule($invoice, ['state' => RenewalState::Waiting, 'due_at' => $due = time() + 3 * 86400]);
    $stop = paymentStops(fn () => invoke($gateway, 'checkoutIntent', $invoice, new PaymentRequest(Payer::Renewal, 'cus_owner', 4)));
    // The retry date in any presentation: short or long month name, padded or unpadded day.
    check(str_contains($stop, 'Auto Pay') && str_contains($stop, date('M', $due)) && str_contains($stop, date('Y', $due))
        && preg_match('/\\b0?' . date('j', $due) . '\\b/', $stop) === 1,
        'A renewal waiting for its retry names Auto Pay and the date it charges');
    DB::$tables['ae_stripe_renewals'] = [];
    $GLOBALS['fakeConsole'] = true; $invoice->items = [(object) ['reference_type' => null, 'reference_id' => null]];
    check(str_starts_with(paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)), 'Auto Pay is charging this invoice.'),
        'Cron leaves a domain renewal invoice to Domains and says Auto Pay is charging it');
});

$run('lock-timeout', function ($invoice, $stripe) use ($gateway) {
    $GLOBALS['fakeConsole'] = true;
    DB::$beforeUserLock = fn () => throw new \Illuminate\Database\QueryException('Lock wait timeout', 1205);
    try { $gateway->charge($invoice, 20, new BillingAgreement); throw new RuntimeException('First lock must surface before any retry row exists'); }
    catch (\Illuminate\Database\QueryException $e) { check(!$stripe->intents && checkoutCommand($invoice) === null, 'First-lock failure surfaces without falsely claiming an automatic retry'); }
});

$run('lock-after-create', function ($invoice, $stripe) use ($gateway) {
    $GLOBALS['fakeConsole'] = true;
    $stripe->beforeCreate = function () { DB::$beforeUserLock = fn () => throw new \Illuminate\Database\QueryException('Lock wait timeout', 1205); };
    same('A reserved saved payment stays pending on lock contention', true, $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->beforeCreate = null; $gateway->retryChargeAttempts();
    same('Recovery resumes a saved instruction after its intent ID write was interrupted', 1, count($stripe->charges));
});

$run('lock-before-confirm', function ($invoice, $stripe) use ($gateway) {
    $GLOBALS['fakeConsole'] = true;
    $stripe->beforeCreate = function () { DB::$afterTransaction = function () { DB::$beforeUserLock = fn () => throw new \Illuminate\Database\QueryException('Deadlock', 1213); }; };
    same('An unsent saved confirmation stays pending on lock contention', true, $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->beforeCreate = null; $gateway->retryChargeAttempts();
    same('Recovery resumes the saved instruction before confirmation reservation', 1, count($stripe->charges));
});

foreach ([false, true] as $knownId) $run($knownId ? 'r3-stranded-known' : 'r3-stranded-create', function ($invoice, $stripe) use ($gateway, $knownId) {
    invoke($gateway, 'checkoutIntent', $invoice, new PaymentRequest(Payer::Retry, 'cus_owner', 4));
    if (!$knownId) seedCheckoutCommand($invoice, ['intent_id' => null]);
    $gateway->retryChargeAttempts();
    same('An older saved instruction stranded without retry:true resumes automatically', 1, count($stripe->charges));
});

$run('disabled-cron', function ($invoice, $stripe) use ($gateway) {
    $GLOBALS['fakeConsole'] = true; Gateway::$enabled = false;
    check($gateway->charge($invoice, 20, new BillingAgreement) === true && !$stripe->intents, 'A paused gateway sends no Stripe requests');
    Gateway::$enabled = true; $gateway->retryChargeAttempts();
    same('An instruction saved while paused resumes automatically when the gateway is enabled', 1, count($stripe->charges));
});

$run('database-after-confirm', function ($invoice, $stripe) use ($gateway) {
    $GLOBALS['fakeConsole'] = true;
    $stripe->beforeConfirm = function () { DB::$beforeUserLock = fn () => throw new \Illuminate\Database\QueryException('Lost connection', 2013); };
    check($gateway->charge($invoice, 20, new BillingAgreement) === true && count($stripe->charges) === 1, 'A database error after a landed confirm cannot reach cron as payment failed');
    $stripe->beforeConfirm = null; $gateway->retryChargeAttempts();
    check(count($stripe->charges) === 1 && (ExtensionHelper::$payments['920:pi_test1']['status'] ?? null) === 'succeeded', 'The committed confirmation is settled automatically after database recovery');
});

$run('decline-then-lock', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = function ($intent) { $intent->last_payment_error = (object) ['code' => 'card_declined']; $intent->latest_charge = 'ch_declined'; throw new RequestException(402, ['error' => ['code' => 'card_declined']]); };
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)); $stripe->beforeConfirm = null;
    $reads = 0;
    $stripe->failure = function ($verb, $path) use (&$reads) { if ($verb === 'get' && $path === '/payment_intents/pi_test1' && ++$reads === 1) DB::$afterTransaction = function () { DB::$beforeUserLock = fn () => throw new \Illuminate\Database\QueryException('Deadlock', 1213); }; };
    $GLOBALS['fakeConsole'] = true; $gateway->charge($invoice, 20, new BillingAgreement);
    $stripe->failure = null; $gateway->retryChargeAttempts();
    same('A new saved Pay interrupted before confirm still resumes after an earlier decline', 1, count($stripe->charges));
});

$run('database-commit-after-confirm', function ($invoice, $stripe) use ($gateway) {
    $GLOBALS['fakeConsole'] = true;
    $stripe->beforeConfirm = function () { DB::$afterTransaction = fn () => throw new \PDOException('Server has gone away', 2006); };
    same('A lost database commit response after confirm cannot reach cron as payment failed', true, $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->beforeConfirm = null; $gateway->retryChargeAttempts();
    check(count($stripe->charges) === 1 && (ExtensionHelper::$payments['920:pi_test1']['status'] ?? null) === 'succeeded', 'Recovery settles the known payment after a lost database commit response');
});

$run('decline-then-timeout', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = function ($intent) { $intent->last_payment_error = (object) ['code' => 'card_declined']; $intent->latest_charge = 'ch_declined'; throw new RequestException(402, ['error' => ['code' => 'card_declined']]); };
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->beforeConfirm = fn () => throw new ConnectionException('New confirm did not arrive');
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    check(isset($stripe->intents['pi_test2']) && !empty($stripe->intents['pi_test1']->last_payment_error), 'The next Pay gets its own intent and leaves the decline on the first');
    $stripe->beforeConfirm = null; $gateway->retryChargeAttempts();
    check(count($stripe->charges) === 1 && count(Notification::$rows) === 1, 'An earlier failed row cannot cancel recovery of a later unknown confirmation');
});

$run('decline-then-update-timeout', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = function ($intent) { $intent->last_payment_error = (object) ['code' => 'card_declined']; $intent->latest_charge = 'ch_declined'; throw new RequestException(402, ['error' => ['code' => 'card_declined']]); };
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)); $stripe->beforeConfirm = null;
    $once = true;
    $stripe->failure = function ($verb, $path) use (&$once) { if ($once && $verb === 'post' && $path === '/payment_intents') { $once = false; throw new ConnectionException('Create did not arrive'); } };
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->failure = null; $gateway->retryChargeAttempts();
    check(count($stripe->charges) === 1 && count(Notification::$rows) === 1, 'An earlier intent\'s error cannot send a false recovery decline for its successor');
});

$run('new-unknown-decline', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = function ($intent) { $intent->last_payment_error = (object) ['code' => 'card_declined']; $intent->latest_charge = 'ch_failed'; throw new ConnectionException('Decline response lost'); };
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->beforeConfirm = null; $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    check(!$stripe->charges && count(Notification::$rows) === 1 && (failedPaymentRow(920, 'pi_test1')['status'] ?? null) === 'failed', 'A definite failure after an unknown confirm never retries a failed saved debit');
});

$run('lost-response', function ($invoice, $stripe) use ($gateway) {
    $stripe->loseConfirm = true;
    $message = paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $attempt = checkoutCommand($invoice); $attempt['created_at'] -= 90000;
    seedCheckoutCommand($invoice, $attempt);
    $before = count($stripe->confirms);
    same('Lost confirmation recovers by intent ID before a webhook', true, $gateway->charge($invoice, 20, new BillingAgreement));
    check(count($stripe->intents) === 1 && count($stripe->charges) === 1 && count($stripe->confirms) === 1 && $before === 1,
        'Second Pay before webhook makes one intent and one confirmation key with no replay');
    check(!str_contains(strtolower($message), 'try again'), 'Lost result does not invite another payment');
});

$run('between-locks', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeCreate = function () use ($invoice) { $invoice->total = 12; };
    $stripe->beforeConfirm = function ($intent) { check(DB::transactionLevel() === 0 && !DB::$userLocked && $intent->amount === 1200, 'Confirmation HTTP runs outside every transaction with the rechecked balance'); };
    check(paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)) && !$stripe->charges && $stripe->intents['pi_test1']->status === 'canceled',
        'A balance change between creation and confirmation stops the frozen send');
    $stripe->beforeCreate = null; $gateway->charge($invoice, 20, new BillingAgreement);
    same('Balance changes between creation and confirmation cannot overcharge', 1200, $stripe->charges[0][1]);
});

$run('refusal', function ($invoice, $stripe) use ($gateway) {
    $stripe->failure = function ($verb, $path) { if ($path === '/payment_intents') throw new RequestException(400, ['error' => ['message' => 'The currency provided is not supported']]); };
    check(paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)) === "This card can't be charged in usd. Use another payment method.", 'Currency refusal retains the base message');
    $GLOBALS['fakeConsole'] = true;
    try { $result = $gateway->charge($invoice, 20, new BillingAgreement); }
    catch (\App\Exceptions\DisplayException $e) { $result = $e; }
    $notices = Notification::$rows;
    $audit = array_values(array_filter(Audit::$rows, fn ($row) => $row['event'] === 'ae_stripe_payment_refused'));
    check($result === false && count($notices) === 1 && $notices[0]['user_id'] === $invoice->user_id
        && $notices[0]['url'] === route('invoices.show', $invoice) && count($audit) === 1
        && $audit[0]['auditable_id'] === $invoice->id && !checkoutCommand($invoice)
        && !$stripe->intents && !$stripe->confirms,
        'A definite console Create refusal returns false with one linked notice and no live command');
    $GLOBALS['fakeConsole'] = false;
    $stripe->failure = null;
    same('Definite refusal cannot wedge another card or a repaired setup', true, $gateway->charge($invoice, 20, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other'])));
});

$run('confirm-refusal', function ($invoice, $stripe) use ($gateway) {
    $stripe->failure = function ($verb, $path) use ($stripe) {
        if (!str_ends_with($path, '/confirm')) return;
        $stripe->intents['pi_test1']->latest_charge = 'ch_recovery_decline';
        throw new RequestException(402, ['error' => ['code' => 'card_declined']]);
    };
    check(paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)) === 'Your bank declined this card. Try a different card, or contact your bank.', 'Definite 402 without an intent gives the real refusal');
    $stripe->failure = null;
    check($gateway->charge($invoice, 20, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other'])) === true && count($stripe->intents) === 2,
        'A different card pays with its own intent, without a permanent hold');
});

$run('cron', function ($invoice, $stripe) use ($gateway) {
    $GLOBALS['fakeConsole'] = true; $stripe->status = 'processing';
    same('Cron does not email payment failed for a processing bank debit', true, $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->failure = fn () => throw new ConnectionException('Stripe outage');
    same('Cron does not email payment failed for a possibly landed charge', true, $gateway->charge($invoice, 20, new BillingAgreement));
    $GLOBALS['fakeConsole'] = false;
});

$run('recovery', function ($invoice, $stripe) use ($gateway) {
    $stripe->loseConfirm = true; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $gateway->retryChargeAttempts();
    check(isset(ExtensionHelper::$payments['920:pi_test1']) && count($stripe->charges) === 1, 'Scheduled recovery settles a lost confirmation without customer input');
});

foreach (['pending', 'cancelled'] as $status) $run('refused-read-batch-' . $status, function ($invoice, $stripe) use ($gateway, $status) {
    legacyElementsIntent($gateway, $invoice); $other = clone $invoice; $other->id = 921; Invoice::$rows[921] = $other;
    legacyElementsIntent($gateway, $other);
    $invoice->status = $status; $reads = [];
    $stripe->failure = function ($verb, $path) use (&$reads) {
        if ($verb === 'get') $reads[$path] = true;
        if ($verb === 'get' && $path === '/payment_intents/pi_test1') throw new RequestException(400);
    };
    $gateway->retryChargeAttempts();
    same("An error about one $status invoice's payment leaves the next customer their turn", ['/payment_intents/pi_test1', '/payment_intents/pi_test2'], array_keys($reads));
});

$run('outage-batch', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice); $other = clone $invoice; $other->id = 921; Invoice::$rows[921] = $other;
    legacyElementsIntent($gateway, $other);
    $lookups = 0;
    $stripe->failure = function ($verb, $path) use (&$lookups) {
        if ($verb === 'get' && str_starts_with($path, '/payment_intents/')) { ++$lookups; throw new ConnectionException('Outage'); }
    };
    $gateway->retryChargeAttempts();
    check($lookups === 1 && !Notification::$rows && !$stripe->charges, 'An outage stops the recovery batch after one failed lookup without creating staff holds');
    $GLOBALS['fakeConsole'] = true; $confirms = 0; Gateway::$enabled = false;
    foreach ([920, 921] as $id) $gateway->charge(Invoice::$rows[$id], 20, new BillingAgreement); // Paused saved-card commands.
    Gateway::$enabled = true;
    $stripe->failure = function ($verb, $path) use (&$confirms) {
        if (str_ends_with($path, '/confirm')) { ++$confirms; throw new ConnectionException('Outage'); }
    };
    $gateway->retryChargeAttempts();
    check($confirms === 1 && !$stripe->charges, 'Console pending handling still stops the worker after one failed confirmation');
});

$run('decimal-charge', function ($invoice, $stripe) use ($gateway) {
    $invoice->total = '19.99'; $gateway->charge($invoice, '19.99', new BillingAgreement);
    same('Saved-card confirmation preserves decimal invoice cents', 1999, $stripe->charges[0][1]);
});

$run('overlap', function ($invoice, $stripe) use ($gateway) {
    $entered = false; $calls = count(Http::$calls);
    $stripe->beforeCreate = function () use (&$entered, $gateway, $invoice, $stripe) {
        check(!DB::$locked && checkoutCommand($invoice) !== null, 'Attempt reservation commits before creation HTTP');
        if (!$entered) { $entered = true; $stripe->status = 'requires_action'; submitElements($gateway, $invoice); }
    };
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $creates = array_values(array_filter(array_slice(Http::$calls, $calls), fn ($call) => $call[1] === '/payment_intents'));
    check(!$stripe->charges && $stripe->intents['pi_test1']->status === 'canceled' && $creates[0][3]['Idempotency-Key'] === $creates[1][3]['Idempotency-Key']
        && checkoutCommand($invoice)['agreement_id'] === null, 'Overlapping checkout shares the create key, retires the unsent saved-card command, and that request gets pending');
});

$run('expired-create', function ($invoice, $stripe) use ($gateway) {
    $stripe->loseCreate = true; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $attempt = checkoutCommand($invoice); $attempt['created_at'] -= 90000;
    seedCheckoutCommand($invoice, $attempt); $invoice->total = 9;
    $gateway->retryChargeAttempts();
    check(!$stripe->charges && !checkoutCommand($invoice) && count(Notification::$rows) === 1,
        'An expired creation keeps its frozen amount: a changed balance ends it with one notice, without staff holds');
    $gateway->charge($invoice, 9, new BillingAgreement);
    check(count($stripe->charges) === 1 && $stripe->charges[0][1] === 900, 'The next Pay uses the new balance');
});

$run('conflict', function ($invoice, $stripe) use ($gateway) {
    $once = true;
    $stripe->failure = function ($verb, $path) use (&$once) { if (str_ends_with($path, '/confirm') && $once) { $once = false; throw new RequestException(409); } };
    $message = paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $gateway->retryChargeAttempts();
    check(str_contains($message, 'automatically') && count($stripe->intents) === 1 && count($stripe->charges) === 1,
        '409 keeps the known intent and gives an automatic recovery path');
});

$run('confirm-lookup-outage', function ($invoice, $stripe) use ($gateway) {
    invoke($gateway, 'checkoutIntent', $invoice, new PaymentRequest(Payer::Retry, 'cus_owner', 4));
    $gets = 0; $GLOBALS['fakeConsole'] = true;
    $stripe->failure = function ($verb, $path) use (&$gets) {
        if ($verb === 'get' && $path === '/payment_intents/pi_test1' && ++$gets === 2) throw new RequestException(403);
    };
    same('A refused confirmation lookup cannot trigger cron payment-failed mail', true, $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->failure = null; $gateway->retryChargeAttempts();
    check(count($stripe->charges) === 1 && count($stripe->intents) === 1, 'Recovery resumes the known intent after lookup access is restored');
});

$run('removed-card', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeCreate = function () { ExtensionHelper::$agreements = []; };
    check(str_contains(paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)), 'removed') && !$stripe->charges,
        'A card removed between creation and confirmation cannot be charged');
});

$run('webhook-identity', function ($invoice, $stripe) use ($gateway) {
    $stripe->loseCreate = true; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $attempt = checkoutCommand($invoice);
    $intent = $stripe->intents['pi_test1']; $intent->status = 'processing';
    $gateway->webhook(eventRequest($intent, type: 'payment_intent.processing'));
    $stored = checkoutCommand($invoice);
    check($stored['intent_id'] === 'pi_test1' && $stored['key'] === $attempt['key'], 'Matching webhook metadata fills a lost creation identity');
});
