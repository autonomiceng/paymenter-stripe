<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, BillingAgreement, Gateway, Invoice, Notification, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\{DB, Http};

$run('retire-core-event', function ($invoice, $stripe) use ($gateway) {
    $gateway->boot(); legacyElementsIntent($gateway, $invoice);
    $invoice->status = 'cancelled'; Gateway::$enabled = false;
    DB::transaction(fn () => \Illuminate\Support\Facades\Event::$listeners[\App\Events\Invoice\Updated::class](new \App\Events\Invoice\Updated($invoice)));
    check($stripe->intents['pi_test1']->status === 'canceled', 'The core invoice event retires a form even while the gateway is disabled or bundled Stripe is present');
    Gateway::$enabled = true; $invoice->status = 'pending';
    ExtensionHelper::$payments['920:pi_oldbank'] = ['amount' => 20, 'status' => 'processing'];
    check(!$gateway->cancelInvoicePayments($invoice), 'Credit also waits for a legacy processing transaction without an attempt property');
});

$run('retire-forms', function ($invoice, $stripe) use ($gateway) {
    foreach (['requires_payment_method', 'requires_confirmation', 'requires_action', 'processing', 'requires_capture'] as $status) {
        legacyElementsIntent($gateway, $invoice);
        $intent = $stripe->intents[array_key_last($stripe->intents)]; $intent->status = $status;
        $invoice->status = 'cancelled';
        $gateway->retryChargeAttempts();
        $payable = in_array($status, ['requires_payment_method', 'requires_confirmation', 'requires_action']);
        check($intent->status === ($payable ? 'canceled' : $status), 'Invoice closure cancels a checkout-only ' . $status . ' form without cancelling in-flight money');
        if (!$payable) {
            check(!$gateway->cancelInvoicePayments($invoice), 'In-flight money prevents applying credit over the same payment');
            $intent->status = 'succeeded'; $intent->amount_received = 2000;
            $gateway->retryChargeAttempts();
            check($gateway->receiptReturnStatus($invoice, $intent->id, 'excess')['amount_minor'] === 2000
                && checkoutCommand($invoice) === null,
                'Closed ' . $status . ' success transfers whole-receipt ownership to the ledger and retires only the checkout attempt');
        }
        User::$row->props->values = []; $invoice->status = 'pending';
    }
    legacyElementsIntent($gateway, $invoice); $intent = $stripe->intents[array_key_last($stripe->intents)];
    check($gateway->cancelInvoicePayments($invoice) && $intent->status === 'canceled', 'Credit caller retires the form before entering the native credit transaction');
    DB::transaction(function () use ($invoice) {
        ExtensionHelper::$payments['920:credit'] = ['amount' => 5, 'status' => 'succeeded'];
    });
    $view = $gateway->pay($invoice, 15);
    check($view['data']['quote']->amount === 1500, 'A fresh form after partial credit uses only the remaining balance');
    $legacy = legacyElementsIntent($gateway, $invoice);
    ExtensionHelper::$payments['920:credit']['amount'] = 10;
    $gateway->retryChargeAttempts();
    check($stripe->intents[$legacy->id]->status === 'canceled', 'Recovery also retires an unchanged pending invoice after partial credit');
});

$run('retire-forms', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice);
    $intent = $stripe->intents['pi_test1'];
    $intent->status = 'unrecognized';
    check(!$gateway->cancelInvoicePayments($invoice) && $intent->status === 'unrecognized',
        'Zero received with an unknown status does not authorize cancellation');
    $intent->status = 'requires_payment_method';
    check($gateway->cancelInvoicePayments($invoice), 'A later verified answer lets retirement finish');
});

$run('retire-scan-generation', function ($invoice, $stripe) use ($gateway) {
    $stripe->failure = function ($verb, $path) {
        if ($verb === 'post' && str_ends_with($path, '/confirm')) throw new ConnectionException('Confirm interrupted');
    };
    submitElements($gateway, $invoice);
    $intent = $stripe->intents['pi_test1'];
    $initial = checkoutCommand($invoice);
    check($initial['state'] === 'sent', 'The interrupted confirmation leaves a sending claim');
    $stripe->failure = null;
    $calls = count(Http::$calls);
    check(!$gateway->cancelInvoicePayments($invoice) && $initial === checkoutCommand($invoice) && count(Http::$calls) === $calls,
        'A customer or staff cancel waits for the claimed Confirm without touching the payment');
    $invoice->status = 'cancelled';
    $gateway->retryChargeAttempts();
    check($stripe->intents[$intent->id]->status !== 'canceled',
        'A scanner cannot cancel a send whose answer may still come');

    // Another request claims a new send after the scan read the row.
    ageCheckoutSend($invoice);
    $scan = ['attempt' => (object) ($attempt = checkoutCommand($invoice)), 'schedule' => null, 'retire' => true];
    $attempt['step'] = 2;
    $attempt['sent_at'] = time();
    seedCheckoutCommand($invoice, $attempt);
    (new ReflectionProperty(\Paymenter\Extensions\Gateways\AeStripe\AeStripe::class, 'cancellation'))->getValue($gateway)->cancelInvoicePayments($invoice, scan: $scan);
    check($stripe->intents[$intent->id]->status !== 'canceled',
        'A scanner rechecks the sending claim under lock before cancelling');
    $gateway->retryChargeAttempts();
    check($stripe->intents[$intent->id]->status !== 'canceled', 'The replacement claim needs its own wait');
    ageCheckoutSend($invoice); $gateway->retryChargeAttempts();
    check($stripe->intents[$intent->id]->status === 'canceled', 'An older unfunded send remains eligible for retirement');
});

$run('retire-cancel-lost-binding', function ($invoice, $stripe) use ($gateway) {
    $intent = legacyElementsIntent($gateway, $invoice);
    $attempt = checkoutCommand($invoice);
    $stripe->failure = function ($verb, $path) use ($stripe, $intent) {
        if (!str_ends_with($path, '/cancel')) return;
        $stored = $stripe->intents[$intent->id];
        $stored->status = 'canceled';
        $stored->metadata = (object) ['invoice_id' => 921];
        throw new ConnectionException('Lost cancel reply');
    };
    $stripe->intents[$intent->id]->payment_method_types = ['card', 'klarna'];
    check(submitElements($gateway, $invoice)['status'] === 409, 'The lost cancel reply blocks replacement');
    $stripe->failure = null;
    submitElements($gateway, $invoice);
    check((checkoutCommand($invoice)['key'] ?? null) === $attempt['key'] && count($stripe->intents) === 1,
        'A canceled read for the wrong invoice after a lost reply cannot replace the checkout');
    $stripe->intents[$intent->id]->metadata = $intent->metadata;
    check(submitElements($gateway, $invoice)['data']['intent'] !== $intent->id,
        'A fresh verified cancellation allows the replacement after a lost reply');
});

$run('retire-outage', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice); $invoice->status = 'cancelled';
    $stripe->failure = fn ($verb, $path) => str_ends_with($path, '/cancel') ? throw new RequestException(503) : null;
    $gateway->retryChargeAttempts();
    check(checkoutCommand($invoice) !== null && $stripe->intents['pi_test1']->status !== 'canceled', 'A failed cancellation keeps its payment identity');
    $stripe->failure = null; Gateway::$enabled = false; $gateway->retryChargeAttempts();
    check($stripe->intents['pi_test1']->status === 'canceled' && !$stripe->charges, 'Recovery cancels the old form when Stripe access returns even with collection paused');
});

$run('retire-overlap', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice); $intent = $stripe->intents['pi_test1'];
    $stripe->failure = function ($verb, $path) use ($intent) {
        if (str_ends_with($path, '/cancel')) { $intent->status = 'processing'; throw new RequestException(400); }
    };
    check(!$gateway->cancelInvoicePayments($invoice) && $intent->status === 'processing', 'A confirmation completed during cancellation is kept for settlement');
});

$run('retire-lost-create', function ($invoice, $stripe) use ($gateway) {
    $stripe->loseCreate = true; submitElements($gateway, $invoice);
    $invoice->status = 'cancelled'; $gateway->retryChargeAttempts();
    check(count($stripe->intents) === 1 && !checkoutCommand($invoice) && !$stripe->confirms && $stripe->intents['pi_test1']->status !== 'canceled',
        'Closing an invoice ends a command with no recorded intent without a Stripe call: creation never confirms');
});

$run('retire-unsent-refusal', function ($invoice, $stripe) use ($gateway) {
    // An unauthorized renewal copied from an old record that never created an intent.
    $reason = 'Auto Pay stopped for this renewal. Open the invoice to pay the amount due.';
    seedCheckoutCommand($invoice, ['key' => 'checkout_unauthorized', 'state' => 'retiring', 'reason' => $reason]);
    $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    check(!checkoutCommand($invoice) && !$stripe->intents && array_column(Notification::$rows, 'body') === [$reason],
        'A retiring row with no intent ends and tells the customer its reason once');
});

$run('resolve-command-error', function () {
    require_once __DIR__ . '/../extension/AeStripe/ResolveChargeCommand.php';
    $rows = Gateway::$rows; Gateway::$rows = [];
    $reported = count($GLOBALS['reportedErrors'] ?? []);
    try {
        $command = new \Paymenter\Extensions\Gateways\AeStripe\ResolveChargeCommand;
        check($command->handle() === 1 && count($GLOBALS['reportedErrors'] ?? []) === $reported + 1
            && str_contains(implode(' ', $command->output), \RuntimeException::class)
            && !str_contains(implode(' ', $command->output), 'Missing row'),
            'An unexpected resolve-command failure is reported and identifies its class without printing its message');
    } finally { Gateway::$rows = $rows; }
});

$run('action-release', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $attempt = checkoutCommand($invoice);
    check($attempt['key'] . '_c' === end($stripe->confirms)[0], 'Authentication preserves the sent confirm key for a later missing-payment check');
    $stripe->failure = fn () => throw new RequestException(404);
    check(submitElements($gateway, $invoice)['status'] === 409, 'Submit keeps the missing intent pending');
    $gateway->retryChargeAttempts(); // The entry gate is read-only; recovery records the hold.
    $stripe->failure = null;
    $gateway->resolveChargeAttempt($invoice, null, 'Original account support evidence for this payment');
    check(checkoutCommand($invoice) === null && $stripe->intents[$attempt['intent_id']]->status === 'canceled',
        'Staff can cancel a held authentication before releasing it');
});

$run('paused-create-retired', function ($invoice, $stripe) use ($gateway) {
    Gateway::$enabled = false; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $paused = checkoutCommand($invoice);
    check($paused && !isset($paused['intent_id']) && !$stripe->intents, 'Paused Pay reserves a retry before it creates an intent');
    $invoice->status = 'cancelled'; $gateway->retryChargeAttempts();
    check(checkoutCommand($invoice) === null && !$stripe->intents, 'A paused command with no intent is retired once its invoice closes');
});

$run('late-processing-after-cancel', function ($invoice, $stripe) use ($gateway) {
    $intent = legacyElementsIntent($gateway, $invoice);
    $stale = clone $intent; $stale->status = 'processing';
    check($gateway->cancelInvoicePayments($invoice) && !checkoutCommand($invoice),
        'Verified cancellation retires the command without a transaction');
    $gateway->webhook(eventRequest($stale, type: 'payment_intent.processing'));
    check(!ExtensionHelper::$payments && !$gateway->invoicePaymentOpen($invoice),
        'Late Processing for a retired command cannot block credit or a new payment');
    check(submitElements($gateway, $invoice)['data']['status'] === 'succeeded' && count($stripe->charges) === 1,
        'The invoice can still be paid once');
});

foreach ([['staff', 'missing-funds'], ['invoice', 'wrong-customer'], ['invoice', 'zero']] as [$path, $shape]) {
    $run($path . '-cancel-' . $shape, function ($invoice, $stripe) use ($gateway, $path, $shape) {
        legacyElementsIntent($gateway, $invoice);
        $attempt = checkoutCommand($invoice);
        if ($path === 'staff') seedCheckoutCommand($invoice, ['state' => 'hold', 'reason' => 'Stripe lookup failed']);
        $handler = Http::$handler;
        $claimed = null;
        Http::$handler = function ($verb, $url, $data) use ($invoice, $handler, $shape, &$claimed) {
            $reply = $handler($verb, $url, $data);
            if (!str_ends_with($url, '/cancel')) return $reply;
            $claimed = checkoutCommand($invoice);
            if ($shape === 'missing-funds') unset($reply->amount_received);
            if ($shape === 'wrong-customer') $reply->customer .= '_other';
            return $reply;
        };
        $proof = 'Original account support evidence for this payment';
        $before = [Audit::$rows, Notification::$rows, ExtensionHelper::$payments];
        if ($path === 'staff') {
            try { $gateway->resolveChargeAttempt($invoice, null, $proof); $released = true; }
            catch (\App\Exceptions\DisplayException $e) { $released = false; }
        } else $released = $gateway->cancelInvoicePayments($invoice);
        check($claimed !== null, "$path requested a fresh cancellation for $shape");
        check($released === ($shape === 'zero'), "$path accepted only the bound cancellation with explicit zero funds: $shape");
        if ($shape !== 'zero') {
            $audits = Audit::$rows;
            if ($path === 'staff') {
                $claim = array_pop($audits);
                check($claim['event'] === 'ae_stripe_attempt_cancel_requested' && $claim['user_id'] === User::$row->id
                    && $claim['new_values']['attempt_key'] === $attempt['key'], 'An unanswered cancellation still names its requester');
            }
            check(checkoutCommand($invoice) === $claimed && [$audits, Notification::$rows, ExtensionHelper::$payments] === $before,
                'An invalid cancel reply leaves the claim intact and records no outcome');
            if ($path === 'staff' && $shape === 'missing-funds') {
                $heldIntent = $stripe->intents[$attempt['intent_id']];
                unset($heldIntent->amount_received);
                $gateway->retryChargeAttempts();
                $held = checkoutCommand($invoice);
                check($held['state'] === 'hold' && $held['key'] === $attempt['key']
                    && $held['intent_id'] === $heldIntent->id && count($stripe->intents) === 1,
                    'Recovery keeps the same held attempt when the cancellation still has no received amount');
                $pending = submitElements($gateway, $invoice)['status'] === 409;
                check($pending && count($stripe->intents) === 1 && !$stripe->confirms && !$stripe->charges,
                    'Pay stays pending without replacing or confirming the held intent');
                check(!array_filter(Audit::$rows, fn ($row) => $row['event'] === 'ae_stripe_attempt_resolved'),
                    'Recovery and Pay record no resolution for an unverified cancellation');
                $heldIntent->amount_received = 0;
                $gateway->retryChargeAttempts();
                check(checkoutCommand($invoice) === null && count($stripe->intents) === 1,
                    'Recovery clears the old attempt once Stripe reports an explicit zero');
            }
        } else {
            check(checkoutCommand($invoice) === null, 'A verified cancellation closes the held attempt');
            if ($path === 'staff') {
                $resolved = array_values(array_filter(Audit::$rows, fn ($row) => $row['event'] === 'ae_stripe_attempt_resolved'));
                check(count($resolved) === 1 && $resolved[0]['new_values']['payment_intent_id'] === $attempt['intent_id']
                    && $resolved[0]['new_values']['evidence'] === $proof, 'Staff release audits the original identity and evidence');
            }
        }
    });
}

$run('missing-release-money', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'processing'; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->failure = fn ($verb, $path) => $verb === 'get' && $path === '/payment_intents/pi_test1' ? throw new RequestException(404) : null;
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $gateway->retryChargeAttempts(); // The entry gate is read-only; recovery records the hold.
    rejects(fn () => $gateway->resolveChargeAttempt($invoice, null, 'Support case in the original account says no charge'),
        'Stripe cannot find this payment. Restore access to its original Stripe account before releasing it.');
    check(checkoutCommand($invoice) !== null, 'A missing ID cannot release an observed debit that may still hold money');
    ExtensionHelper::$payments['920:pi_test1'] = ['status' => 'processing', 'amount' => 20, 'gateway' => 'AeStripe'];
    rejects(fn () => $gateway->resolveChargeAttempt($invoice, null, 'Support case in the original account says no charge'),
        'This payment may still hold money. Restore access to its Stripe account and account for the funds first.');
});

$run('missing-refused-success', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice); $intent = $stripe->intents['pi_test1'];
    $intent->status = 'succeeded'; $intent->amount_received = 2000; $intent->customer = 'cus_other';
    $gateway->webhook(eventRequest($intent));
    $stripe->failure = fn ($verb, $path) => $verb === 'get' && $path === '/payment_intents/pi_test1' ? throw new RequestException(404) : null;
    rejects(fn () => $gateway->resolveChargeAttempt($invoice, null, 'Original account support evidence says no charge'),
        'This payment may still hold money. Restore access to its Stripe account and account for the funds first.');
    Audit::$rows = [];
    rejects(fn () => $gateway->resolveChargeAttempt($invoice, null, 'Original account support evidence says no charge'),
        'This payment may still hold money. Restore access to its Stripe account and account for the funds first.');
    check(checkoutCommand($invoice) !== null, 'The payment review still protects funds after the audit is pruned');
});

$run('intent-swap', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice); $intent = $stripe->intents['pi_test1']; $intent->amount_received = 500;
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $other = clone $intent; $other->id = 'pi_other'; $other->amount_received = 0; $other->status = 'canceled'; $stripe->intents['pi_other'] = $other;
    try { $gateway->resolveChargeAttempt($invoice, 'pi_other'); }
    catch (\App\Exceptions\DisplayException $e) { check(str_contains($e->getMessage(), 'held payment'), 'Staff cannot hide held money by swapping identities'); return; }
    check(false, 'Staff cannot replace a held payment with an unrelated canceled intent');
});

$run('unknown-debit-release', function ($invoice, $stripe) use ($gateway) {
    $stripe->loseConfirm = true; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->failure = fn ($verb, $path) => $verb === 'get' && $path === '/payment_intents/pi_test1' ? throw new RequestException(404) : null;
    check(submitElements($gateway, $invoice)['status'] === 409, 'Submit keeps the missing intent pending');
    $gateway->retryChargeAttempts(); // The entry gate is read-only; recovery records the hold.
    paymentStops(fn () => $gateway->resolveChargeAttempt($invoice, null, 'Support says no charge'));
    check(checkoutCommand($invoice) !== null, 'Free text plus 404 cannot release an unknown sent debit');
    paymentStops(fn () => $gateway->resolveChargeAttempt($invoice, null, 'Old account request log checked', '', 'confirm_wrong'));
    check(checkoutCommand($invoice) !== null, 'A different checked confirm key cannot release the held payment');
});

$run('checked-confirm-release', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirm did not reach Stripe');
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->failure = fn ($verb, $path) => $verb === 'get' && $path === '/payment_intents/pi_test1' ? throw new RequestException(404) : null;
    check(submitElements($gateway, $invoice)['status'] === 409, 'Submit keeps the missing intent pending');
    $gateway->retryChargeAttempts(); // The entry gate is read-only; recovery records the hold.
    $attempt = checkoutCommand($invoice);
    $proof = 'Original account request log confirms this key never reached Stripe';
    paymentStops(fn () => $gateway->resolveChargeAttempt($invoice, null, $proof, '', $attempt['key'] . '_c'));
    check(checkoutCommand($invoice) === $attempt, 'A matching checked key and a 404 keep a known intent held');
    $stripe->failure = null;
    $gateway->resolveChargeAttempt($invoice, null, $proof, '', $attempt['key'] . '_c');
    check(checkoutCommand($invoice) === null && array_values(array_filter(Audit::$rows, fn ($a) => $a['event'] === 'ae_stripe_attempt_resolved'))[0]['new_values']['checked_confirm_key'] === $attempt['key'] . '_c', 'No-charge resolution audits the exact confirm key staff checked in the original account');
    $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    $notice = end(Notification::$rows);
    check(!$stripe->charges && $notice['user_id'] === 7 && $notice['title'] === 'Payment not completed' && !empty($notice['url']), 'A staff release ends the renewal without re-debiting and tells the customer how to pay');
});

$run('accounted-funds', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice); $intent = $stripe->intents['pi_test1']; $intent->amount_received = 500;
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    rejects(fn () => $gateway->resolveChargeAttempt($invoice, null, '', 'Refund or credit checked by staff'),
        'A final payment and a verified refund or account credit for the full amount are required.');
    $intent->status = 'canceled';
    $intent->latest_charge = 'ch_returned';
    $stripe->refunds['return'] = (object) ['id' => 're_verified', 'payment_intent' => $intent->id, 'charge' => 'ch_returned',
        'amount' => 500, 'currency' => 'usd', 'status' => 'succeeded'];
    $handler = Http::$handler;
    Http::$handler = function ($verb, $url, $data) use ($handler, $intent) {
        if (str_ends_with($url, '/charges/ch_returned')) return (object) ['id' => 'ch_returned', 'payment_intent' => $intent->id,
            'amount_captured' => 500, 'amount_refunded' => 500, 'paid' => true, 'disputed' => false, 'currency' => 'usd'];
        if (str_ends_with($url, '/disputes')) return (object) ['data' => [], 'has_more' => false];
        return $handler($verb, $url, $data);
    };
    $gateway->resolveChargeAttempt($invoice, null, '', 'Stripe refund re_verified accounts for the received funds');
    Http::$handler = $handler;
    Audit::$rows = [];
    $intent->status = 'succeeded';
    $gateway->webhook(eventRequest($intent));
    check(!ExtensionHelper::$payments, 'A late delivery cannot apply funds staff already refunded or credited');
    check($gateway->charge($invoice, 20, new BillingAgreement) === true && count($stripe->charges) === 1,
        'Staff can release accounted final funds through an audited action, then the unpaid invoice can be paid');
});

$run('cancel-retry', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice); $invoice->total = 10;
    $keys = []; $failedKey = null;
    $stripe->failure = function ($verb, $path) use (&$keys, &$failedKey) {
        if (!str_ends_with($path, '/cancel')) return;
        $key = end(Http::$calls)[3]['Idempotency-Key'] ?? null; $keys[] = $key;
        if (count($keys) === 1) { $failedKey = $key; throw new RequestException(503); }
        if ($key && $key === $failedKey) throw new RequestException(503); // Stripe replays the cached failure.
    };
    check(submitElements($gateway, $invoice, ['amount' => 1000])['status'] === 409, 'A cancel error leaves the earlier intent reserved');
    $stripe->status = 'requires_action';
    $result = submitElements($gateway, $invoice, ['amount' => 1000]);
    check($stripe->intents[$result['data']['intent']]->amount === 1000 && $stripe->intents['pi_test1']->status === 'canceled'
        && count($keys) === 2 && is_string($keys[0]) && $keys[0] !== '' && is_string($keys[1]) && $keys[1] !== ''
        && $keys[0] !== $keys[1] && !$stripe->charges, 'A failed cancellation is retried without replaying a cached failure or charging');
});

$run('known-missing', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action';
    $id = submitElements($gateway, $invoice)['data']['intent'];
    $stripe->failure = fn ($verb, $path) => $verb === 'get' && $path === '/payment_intents/' . $id ? throw new RequestException(404) : null;
    $handler = Http::$handler;
    $customerCalls = 0;
    Http::$handler = function ($verb, $path, $data) use ($handler, &$customerCalls) {
        if (str_starts_with($path, '/customers')) {
            ++$customerCalls;
            return $verb === 'get' ? ['id' => 'cus_owner', 'deleted' => true] : ['id' => 'cus_replacement'];
        }
        return $handler($verb, $path, $data);
    };
    $snapshot = fn () => [$invoice->user->props->customer, $invoice->user->props->values, Audit::$rows, Notification::$rows, DB::$tables['ae_stripe_outbox']];
    $before = $snapshot();
    paymentStops(fn () => $gateway->pay($invoice, 20));
    $openUnchanged = $snapshot() === $before && $customerCalls === 0;
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    check($openUnchanged && $snapshot() === $before && $customerCalls === 0,
        'Elements open and known-ID lookup refusal leave the customer, command and notices untouched');
    Http::$handler = $handler;
    $gateway->retryChargeAttempts();
    check(count(Notification::$rows) === 1, 'Recovery of a known-ID 404 alerts staff to restore the original Stripe account');
    $stripe->failure = null; $gateway->retryChargeAttempts();
    check(!$stripe->charges && checkoutCommand($invoice)['state'] === 'hold', 'Restored access keeps the known-ID hold for its verified staff exit');
    $gateway->resolveChargeAttempt($invoice, null, 'Original account restored and checked');
    $stripe->status = 'succeeded';
    $gateway->charge($invoice, 20, new BillingAgreement);
    check(count($stripe->charges) === 1 && $stripe->intents[$id]->status === 'canceled', 'The staff exit retires the held form before native Pay');
});

$run('retire-forms', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice);
    $intent = $stripe->intents['pi_test1'];
    $intent->status = 'requires_action';
    seedCheckoutCommand($invoice, ['state' => 'action', 'sent_at' => time() - 21500, 'step' => 1]);
    $gateway->retryChargeAttempts();
    check(checkoutCommand($invoice)['state'] === 'action', 'An open bank check gets six hours');
    seedCheckoutCommand($invoice, ['sent_at' => time() - 21601]);
    $gateway->retryChargeAttempts();
    check($intent->status === 'canceled' && checkoutCommand($invoice) === null && $invoice->status === 'pending',
        'The worker verifies and retires an abandoned form even while the bill is still owed');
});
