<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, BillingAgreement, Invoice, Notification, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Http};
use Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Attempt;

$run('lost-confirm-authentication', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action';
    $stripe->loseConfirm = true;
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $gateway->retryChargeAttempts();
    $intent = $stripe->intents['pi_test1'];
    $intent->status = 'requires_confirmation';
    $stripe->status = 'succeeded';
    $gateway->retryChargeAttempts();
    same('Recovery leaves the second confirmation to the customer return', 1, count($stripe->confirms));
    $gateway->finishPayment(new Request(['payment_intent' => $intent->id, 'payment_intent_client_secret' => $intent->client_secret]));
    check(count($stripe->charges) === 1 && count($stripe->confirms) === 2 && $stripe->confirms[1][0] === $stripe->confirms[0][0] . '2'
        && isset(ExtensionHelper::$payments['920:' . $intent->id]),
        'Bank verification after a lost confirm response finishes with a new confirmation');
});

foreach (['requires_payment_method', 'requires_action', 'processing', 'partial'] as $state) {
    $run('new-card-old-form-'.$state, function ($invoice, $stripe) use ($gateway, $state) {
        $old = legacyElementsIntent($gateway, $invoice);
        $stripe->intents[$old->id]->status = $state === 'partial' ? 'requires_payment_method' : $state;
        if ($state === 'partial') $stripe->intents[$old->id]->amount_received = 100;
        // A partly funded payment goes to staff wherever it is read, Pay included.
        if ($state === 'partial') paymentStops(fn () => $gateway->pay($invoice, 20)); else $gateway->pay($invoice, 20);
        check(count($stripe->intents) === 1 && !$stripe->charges, 'Opening Pay leaves legacy money and intent unchanged');
        $result = submitElements($gateway, $invoice);
        if ($state === 'processing' || $state === 'partial') {
            check(count($stripe->intents) === 1 && !$stripe->confirms && $stripe->intents[$old->id]->status !== 'canceled',
                'Processing or partially funded forms block a replacement');
        } else {
            check($result['data']['status'] === 'succeeded' && $result['data']['intent'] !== $old->id
                && $stripe->intents[$old->id]->status === 'canceled' && count($stripe->charges) === 1,
                'Submit cancels an unfunded old form before a new debit');
        }
    });
}

foreach (['open', 'paid'] as $check) {
    $run('new-card-after-check-'.$check, function ($invoice, $stripe) use ($gateway, $check) {
        $stripe->status = 'requires_action';
        $first = $stripe->intents[submitElements($gateway, $invoice, ['confirmation_token' => 'ctoken_first'])['data']['intent']];
        $first->payment_method = 'pm_first';
        $form = $gateway->pay($invoice, 20)['data'];
        check(!isset($form['intent']) && $form['quote']->amount === 2000 && $first->status === 'requires_action',
            'New card offers a fresh quote and leaves the earlier bank check open until Pay');

        $stripe->status = 'succeeded';
        if ($check === 'paid') { // The original tab completed the bank check before the new Pay.
            $first->status = 'succeeded';
            $first->amount_received = $first->amount;
        }
        $result = submitElements($gateway, $invoice, ['confirmation_token' => 'ctoken_second', 'save' => true]);
        $paid = $stripe->intents[$result['data']['intent']];
        check(count(ExtensionHelper::$payments) === 1 && ExtensionHelper::$payments['920:'.$paid->id]['status'] === 'succeeded',
            'The invoice records one successful payment');
        if ($check === 'paid') {
            check($paid === $first && count($stripe->confirms) === 1 && !$stripe->charges && !isset(ExtensionHelper::$agreements['pm_first']),
                'The earlier success settles without a second debit or the new saving choice');
        } else {
            check($first->status === 'canceled' && count($stripe->charges) === 1 && $stripe->charges[0][0] === $paid->id
                && $stripe->confirms[1][1]['confirmation_token'] === 'ctoken_second' && $paid->metadata->ae_stripe_consent === '1'
                && isset(ExtensionHelper::$agreements[$paid->payment_method]) && !isset(ExtensionHelper::$agreements['pm_first']),
                'Pay cancels the open check, charges the second card once and saves only that card');
        }
    });
}

$run('new-card-decline', function ($invoice, $stripe) use ($gateway) {
    $stripe->strictElements = true;
    $stripe->beforeConfirm = function ($current) {
        $current->last_payment_error = (object) ['code' => 'card_declined', 'decline_code' => 'generic_decline'];
        $current->latest_charge = 'ch_declined';
        throw new RequestException(402, ['error' => ['type' => 'card_error', 'code' => 'card_declined']]);
    };
    $confirm = new Request(['invoice' => $invoice->id, 'currency' => $invoice->currency_code, 'amount' => 2000, 'confirmation_token' => 'ctoken_declined', 'save' => false]);
    $result = $gateway->confirmPayment($confirm);
    check($result['status'] === 409 && $result['data']['declined'] === true
        && $result['data']['message'] === 'Your bank declined this card. Try a different card, or contact your bank.'
        && (failedPaymentRowForKey('920:'.$result['data']['intent'])['status'] ?? null) === 'failed' && !$stripe->charges,
        'A new-card refusal reaches the bank decline path and records failure instead of a generic integration 409');
    same('The form keeps its known decline until cancellation', 'form_declined', checkoutCommand($invoice)['state']);
    // The decline this confirmation produced counts toward the card limits; a retry or reload that re-reads it does not.
    $reread = new Request(['intent' => $result['data']['intent'], 'amount' => 2000, 'save' => false]);
    $again = $gateway->confirmPayment($reread);
    same('A declined payment counts once, and re-reading it counts nothing', [true, true, null],
        [$again['data']['declined'] ?? null, $confirm->attributes->values['ae_stripe_card_failed'] ?? null, $reread->attributes->values['ae_stripe_card_failed'] ?? null]);

    // An old tab confirms the same intent again. A repeat of the first failure cannot answer that send or its cancellation.
    $intent = $stripe->intents[$result['data']['intent']];
    $failure = eventRequest($intent, type: 'payment_intent.payment_failed');
    $gateway->webhook($failure);
    $intent->status = 'requires_confirmation';
    $intent->last_payment_error = null;
    $gateway->confirmPayment($reread);
    $block = fn () => Attempt::paymentBlock(Attempt::find($invoice->user, $invoice));
    same('The later Confirm awaits its own answer', 'checking', $block());
    $gateway->webhook($failure);
    $afterConfirm = $block();

    $stripe->failure = fn ($verb, $path) => str_ends_with($path, '/cancel') ? throw new ConnectionException('Cancel timeout') : null;
    try { $gateway->cancelInvoicePayments($invoice); } catch (\Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException) {}
    same('The unanswered cancellation is durable', 'retiring', checkoutCommand($invoice)['state']);
    $gateway->webhook($failure);
    same('Redelivered failure leaves both the later Confirm and the cancellation checking', ['checking', 'checking'], [$afterConfirm, $block()]);

    $stripe->failure = null;
    $intent->status = 'requires_payment_method';
    $intent->last_payment_error = (object) ['code' => 'card_declined'];
    $gateway->confirmPayment($reread);
    same('Even a direct decline does not verify cancellation', 'checking', $block());
});

$run('new-card-bank-check', function ($invoice, $stripe) use ($gateway) {
    // Stripe ran the bank check during the confirm, and it failed. Stripe reports it by webhook, which counts it.
    $stripe->strictElements = true;
    $stripe->beforeConfirm = function ($current) {
        $current->last_payment_error = (object) ['code' => 'payment_intent_authentication_failure'];
        throw new RequestException(402, ['error' => ['type' => 'card_error', 'code' => 'payment_intent_authentication_failure']]);
    };
    $confirm = new Request(['invoice' => $invoice->id, 'currency' => $invoice->currency_code, 'amount' => 2000, 'confirmation_token' => 'ctoken_check', 'save' => false]);
    same('A failed bank check during the confirm is answered as declined and left to the webhook to count', [true, null],
        [$gateway->confirmPayment($confirm)['data']['declined'] ?? null, $confirm->attributes->values['ae_stripe_card_failed'] ?? null]);
});

$run('elements-replacement-currency', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice);
    $stripe->intents['pi_test1']->status = 'canceled';
    ExtensionHelper::$payments['920:pi_test1'] = ['status' => 'failed', 'amount' => 20];
    $invoice->currency_code = 'eur';
    $result = submitElements($gateway, $invoice, ['currency' => 'usd']);
    check($result['status'] === 409 && !$stripe->confirms && !$stripe->charges,
        'An open USD Elements form cannot confirm a replacement in EUR at the same minor-unit amount');
});

foreach (['usd' => '20.00 USD', 'jpy' => '20 JPY', 'ugx' => '20 UGX', 'isk' => '20 ISK'] as $currency => $label) {
    $run('displayed-quote-'.$currency, function ($invoice, $stripe) use ($gateway, $currency, $label) {
        $invoice->currency_code = $currency;
        $stripe->status = 'requires_action';
        submitElements($gateway, $invoice, ['amount' => invoke($gateway, 'toMinorUnits', 20, $currency)]);
        $stale = clone $invoice; $stale->total = 99;
        $view = $gateway->pay($stale, 99);
        check(($view['data']['paymentAmount'] ?? null) === $label,
            'New card displays the current balance and currency despite a stale caller invoice');
    });
}

$run('return-secret', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $intent = $stripe->intents['pi_test1']; $intent->status = 'requires_confirmation'; $stripe->status = 'succeeded';
    $attempt = checkoutCommand($invoice);
    foreach ([null, 'wrong-secret'] as $secret) {
        $calls = count(Http::$calls);
        $result = $gateway->finishPayment(new Request(['payment_intent' => $intent->id, 'payment_intent_client_secret' => $secret]));
        check(is_array($result) && !empty($result['data']['invoiceUrl']) && !$stripe->charges
            && $intent->status === 'requires_confirmation' && !array_filter(array_slice(Http::$calls, $calls), fn ($call) => $call[0] !== 'get')
            && checkoutCommand($invoice) === $attempt,
            'A missing or wrong redirect secret shows a next step without changing the payment');
    }
    \App\Models\Gateway::$bundled = true;
    try { $result = $gateway->finishPayment(new Request(['payment_intent' => $intent->id, 'payment_intent_client_secret' => $intent->client_secret])); }
    finally { \App\Models\Gateway::$bundled = false; }
    check(($result['data']['message'] ?? null) === \Paymenter\Extensions\Gateways\AeStripe\Payments\Rules::PAUSED && !$stripe->charges
        && $intent->status === 'requires_confirmation', 'With bundled Stripe installed a bound return does not send the second confirmation');
    $gateway->finishPayment(new Request(['payment_intent' => $intent->id, 'payment_intent_client_secret' => $intent->client_secret]));
    check(count($stripe->charges) === 1 && isset(ExtensionHelper::$payments['920:' . $intent->id]), 'A bound bank return can finish its original manual payment');
});

$run('create-elements', function ($invoice, $stripe) use ($gateway) {
    $view = $gateway->pay($invoice, 20);
    check($view['data']['quote']->amount === 2000 && !$stripe->intents && !checkoutCommand($invoice),
        'Opening Elements quotes the balance without reserving a payment');
    $result = submitElements($gateway, $invoice);
    check($result['data']['status'] === 'succeeded' && count($stripe->charges) === 1
        && $stripe->intents[$result['data']['intent']]->confirmation_method === 'automatic',
        'Submit creates and confirms one automatic intent');
});

$run('elements-stale-second-tab', function ($invoice, $stripe) use ($gateway) {
    $gateway->pay($invoice, 20);
    $gateway->pay($invoice, 20);
    $blocked = null;
    $stripe->beforeConfirm = function ($intent) use ($gateway, $invoice, &$blocked) {
        $blocked = submitElements($gateway, $invoice, ['confirmation_token' => 'ctoken_b']);
        $intent->last_payment_error = (object) ['code' => 'card_declined'];
        throw new RequestException(402, ['error' => ['code' => 'card_declined']]);
    };
    $a = submitElements($gateway, $invoice, ['confirmation_token' => 'ctoken_a']);
    check($blocked['status'] === 409 && $a['data']['declined'] && count($stripe->intents) === 1 && !$stripe->charges,
        'Tab B waits while tab A sends and declines');
    $stripe->beforeConfirm = null;
    $b = submitElements($gateway, $invoice, ['confirmation_token' => 'ctoken_fresh']);
    check($b['data']['status'] === 'succeeded' && $b['data']['intent'] !== $a['data']['intent']
        && count($stripe->charges) === 1 && $stripe->confirms[0][1]['confirmation_token'] === 'ctoken_fresh',
        'The other tab can pay with a fresh token after the first decline');
});

$run('elements-repeat-decline', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = function ($intent) {
        $intent->last_payment_error = (object) ['code' => 'card_declined', 'decline_code' => 'insufficient_funds'];
        throw new RequestException(402, ['error' => ['code' => 'card_declined']]);
    };
    foreach (['ctoken_first', 'ctoken_second'] as $token) {
        $response = submitElements($gateway, $invoice, ['confirmation_token' => $token]);
        check($response['status'] === 409 && $response['data']['declined']
            && $response['data']['message'] === 'Insufficient funds. Try a different card, or contact your bank.',
            'The response keeps the bank refusal reason for each submitted card');
    }
    foreach ($stripe->intents as $failed) {
        $gateway->webhook(eventRequest($failed, type: 'payment_intent.payment_failed'));
        $gateway->webhook(eventRequest($failed, type: 'payment_intent.payment_failed'));
    }
    check(count($stripe->intents) === 2 && count(ExtensionHelper::$payments) === 2 && !$stripe->charges,
        'Each decline has one row keyed by its own intent after repeated webhooks');
});

$run('elements-authentication', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action';
    $stripe->beforeConfirm = function ($intent) { check(DB::transactionLevel() === 0 && !DB::$userLocked && $intent->amount === 2000, 'Elements confirmation HTTP runs outside every transaction with the claimed amount'); };
    $result = submitElements($gateway, $invoice);
    $id = $result['data']['intent'];
    check($result['data']['client_secret'] === $id . '_secret', 'Only an authentication response exposes the PaymentIntent secret');
    $gateway->pay($invoice, 20);
    same('Reopening checkout preserves a current automatic authentication attempt', 'requires_action', $stripe->intents[$id]->status);
    // Model an already-started authentication completing after an invoice change.
    // This boundary fixture does not execute or validate Stripe.js authentication.
    $invoice->total = 10; $stripe->intents[$id]->status = 'succeeded'; $stripe->intents[$id]->amount_received = 2000;
    $gateway->retryChargeAttempts();
    check(isset(ExtensionHelper::$payments['920:' . $id]), 'Status recovery settles completed authentication without a webhook or customer return');
    $gateway->confirmPayment(new Request(['intent' => $id, 'save' => false, 'amount' => 2000]));
    check(count($stripe->confirms) === 1 && ExtensionHelper::$payments['920:' . $id]['amount'] === 20.0
        && count(array_filter(Audit::$rows, fn ($row) => $row['event'] === 'ae_stripe_receipt_return')) === 1,
        'Automatic authentication is not reconfirmed; a later balance change reserves and attempts the excess return');
});

$run('elements-authentication-canceled', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action';
    $id = submitElements($gateway, $invoice)['data']['intent'];
    $stripe->intents[$id]->status = 'canceled'; $gateway->retryChargeAttempts();
    check(!Notification::$rows && !checkoutCommand($invoice) && !$stripe->charges, 'Recovery retires an Elements form canceled outside after 3DS without a notice');
});

$run('elements-failed-authentication', function ($invoice, $stripe) use ($gateway) {
    foreach (['webhook', 'unread', 'confirm', 'return'] as $contact) {
        $stripe->status = 'requires_action';
        $id = $contact === 'webhook' ? legacyElementsIntent($gateway, $invoice)->id : submitElements($gateway, $invoice)['data']['intent'];
        $intent = $stripe->intents[$id]; $intent->status = 'requires_payment_method';
        $intent->last_payment_error = (object) ['code' => 'payment_intent_authentication_failure'];
        if ($contact === 'return') {
            $gateway->finishPayment(new Request(['payment_intent' => $id]));
            same('An unbound bank return cannot change payment status', 'requires_payment_method', $intent->status);
            $gateway->finishPayment(new Request(['payment_intent' => $id, 'payment_intent_client_secret' => $intent->client_secret]));
        }
        if ($contact === 'webhook') {
            $stripe->failure = fn ($verb, $path) => $path === '/payment_intents/' . $id ? throw new ConnectionException('Cleanup read unavailable') : null;
            $gateway->webhook(eventRequest($intent, type: 'payment_intent.payment_failed'));
            check(failedPaymentRow($invoice->id, $id) && checkoutCommand($invoice)['intent_id'] === $id,
                'Failure webhook records the decline during a cleanup read outage and retains the intent');
            $stripe->failure = null;
        }
        if ($contact === 'unread') {
            $stripe->failure = function ($verb, $path) use ($intent) {
                if (!str_ends_with($path, '/cancel')) return;
                $intent->status = 'canceled';
                unset($intent->last_payment_error);
                throw new ConnectionException('Lost cancel response after the decline');
            };
            check(submitElements($gateway, $invoice)['status'] === 409 && failedPaymentRow($invoice->id, $id),
                'A lost cancel response does not lose the unread decline');
            $stripe->failure = null;
        }
        if (in_array($contact, ['confirm', 'webhook'], true)) {
            $response = $gateway->confirmPayment(new Request(['intent' => $id, 'save' => false, 'amount' => 2000]));
            check($response['status'] === 409 && $response['data']['declined']
                && $response['data']['message'] === 'Your bank did not confirm this payment. You were not charged. Try again or use a different card.'
                && failedPaymentRow($invoice->id, $id), 'A failed bank check reads as a decline and records one Failed row');
        }
        $stripe->status = 'succeeded';
        $result = submitElements($gateway, $invoice, ['confirmation_token' => 'ctoken_retry']);
        check($intent->status === 'canceled' && $result['data']['intent'] !== $id && $result['data']['status'] === 'succeeded'
            && failedPaymentRow($invoice->id, $id), 'A fresh token retires failed authentication and pays on its own intent after ' . $contact);
        $invoice->id++; Invoice::$rows[$invoice->id] = $invoice;
    }
});

$run('decline-read-unknown-funds', function ($invoice, $stripe) use ($gateway) {
    $id = 'pi_test1';
    $stripe->beforeConfirm = function ($intent) {
        unset($intent->amount_received);
        $intent->last_payment_error = (object) ['code' => 'card_declined'];
        throw new RequestException(402, ['error' => ['code' => 'card_declined']]);
    };
    $result = submitElements($gateway, $invoice, ['confirmation_token' => 'ctoken_unread']);
    $attempt = checkoutCommand($invoice);
    check($result['status'] === 409 && !$result['data']['declined'] && $attempt['intent_id'] === $id && $attempt['step'] === 1
        && !failedPaymentRow(920, $id) && !$stripe->charges,
        'A confirmation error reread missing received funds leaves the original claim pending');
});

$run('changed-customer', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice); User::$row->props->customer = 'cus_new';
    $handler = Http::$handler;
    Http::$handler = fn ($verb, $path, $data) => $path === '/customers/cus_new' ? ['id' => 'cus_new'] : $handler($verb, $path, $data);
    $stripe->status = 'requires_action';
    $result = submitElements($gateway, $invoice);
    check($stripe->intents[$result['data']['intent']]->customer === 'cus_new' && $stripe->intents['pi_test1']->status === 'canceled',
        'Submit retires an untouched intent after the Stripe customer changed');
    check(!$stripe->charges && count($stripe->intents) === 2, 'Customer repair cancels before replacement and authentication takes no money');
});

$run('return-outage', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice); $stripe->failure = fn () => throw new ConnectionException('Outage');
    $result = $gateway->finishPayment(new Request(['payment_intent' => 'pi_test1', 'invoice' => 920]));
    check($result['name'] === 'gateways.ae-stripe::payment-return' && str_contains($result['data']['message'], 'check'), 'A return-page outage shows a message and a link back to the invoice');
});

$run('stale-create', function ($invoice, $stripe) use ($gateway) {
    $stripe->loseCreate = true;
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $invoice->total = 15;
    $gateway->pay($invoice, 20);
    check($stripe->charges === [], 'Opening checkout after a lost response never starts a charge');
    $gateway->charge($invoice, 20, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other']));
    check(count($stripe->charges) === 1 && $stripe->charges[0][1] === 1500 && $stripe->charges[0][2] === 'pm_other',
        'Lost create uses current balance and current card rather than frozen confirmation data');
    $creates = array_values(array_filter(Http::$calls, fn ($call) => $call[1] === '/payment_intents' && isset($call[2]['confirmation_method'])));
    check(!isset(end($creates)[2]['confirm']), 'Creation cannot take money');
});

$run('stale-never-created', function ($invoice, $stripe) use ($gateway) {
    $stripe->dropCreate = true; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $invoice->total = 15; $gateway->pay($invoice, 20);
    check(!$stripe->charges, 'A stale replay whose first request never reached Stripe cannot charge merely by opening checkout');
    $gateway->charge($invoice, 20, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other']));
    check($stripe->charges[0][1] === 1500 && $stripe->charges[0][2] === 'pm_other', 'Only the current balance and selected card are confirmed after a never-sent create');
});

$run('stale-confirm', function ($invoice, $stripe) use ($gateway) {
    $once = true;
    $stripe->beforeConfirm = function () use (&$once) { if ($once) { $once = false; throw new ConnectionException('Confirm never arrived'); } };
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $invoice->total = 11; paymentStops(fn () => $gateway->pay($invoice, 20));
    check(!$stripe->charges, 'Opening checkout never replays an uncertain confirmation');
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other'])));
    check(!$stripe->charges, 'A competing Pay waits on the uncertain send');
    ageCheckoutSend($invoice); $gateway->retryChargeAttempts();
    $gateway->charge($invoice, 20, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other']));
    check(count($stripe->charges) === 1 && $stripe->intents['pi_test1']->status === 'canceled' && $stripe->charges[0][1] === 1100 && $stripe->charges[0][2] === 'pm_other', 'Confirm recovery reads the known intent and checks the new balance and card');
});

$run('elements-keeps-own-quote', function ($invoice, $stripe) use ($gateway) {
    $a = $gateway->pay($invoice, 20)['data'];
    $invoice->total = 25;
    $gateway->pay($invoice, 25);
    check(!$stripe->intents, 'Opening either quoted tab creates no intent');
    $response = $gateway->confirmPayment(new Request(['invoice' => $invoice->id, 'amount' => $a['quote']->amount,
        'currency' => $a['quote']->currency, 'confirmation_token' => 'ctoken_stale', 'save' => false]));
    check($response['status'] === 409 && !$stripe->intents && !$stripe->confirms && !$stripe->charges,
        'A second tab cannot authorize the higher balance for the first tab');
});

$run('old-tab', function ($invoice, $stripe) use ($gateway) {
    $gateway->pay($invoice, 20); $invoice->total = 10;
    check(!str_contains(file_get_contents(__DIR__ . '/../extension/AeStripe/resources/views/pay.blade.php'), '$intent->client_secret'), 'Rendering checkout never exposes its PaymentIntent client secret');
    $result = submitElements($gateway, $invoice);
    check($result['status'] === 409 && $stripe->charges === [], 'Old checkout must refresh the changed amount before confirmation');
});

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
    $stripe->beforeConfirm = $bank;
    try {
        same('A staff charge stays off session and reports the refusal',
            'Your bank did not confirm this payment. You were not charged. Try again or use a different card.',
            paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement)));
    } finally { Auth::$id = 7; }
});

$run('recover-customer-confirm', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = function ($intent, $params) use (&$first) {
        $first = [end(Http::$calls)[3]['Idempotency-Key'], $params];
        throw new ConnectionException('No confirmation answer');
    };
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->beforeConfirm = null;
    ageCheckoutSend($invoice);
    $gateway->retryChargeAttempts();
    check(isset($first[1]['use_stripe_sdk']) && count($stripe->charges) === 1, 'Recovery finishes one customer charge');
    same('Recovery replays the exact customer Confirm with its key', $first, array_slice($stripe->confirms[0], 0, 2));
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

/** A Livewire page that records the scripts a Pay's response runs in it. */
function payPage(): object
{
    return \Livewire\Livewire::$component = new class { public array $js = []; public function js($expression) { $this->js[] = $expression; } };
}

$run('saved-card-authentication-retry', function ($invoice, $stripe) use ($gateway) {
    $page = payPage();
    $card = new BillingAgreement(['ulid' => '01CARD']);
    try {
        $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, $card));
        same('A second saved-card Pay during authentication opens the bank check again', 'Your bank needs you to confirm this payment.',
            paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, $card)));
        check(count($stripe->intents) === 1 && count($stripe->confirms) === 1 && count($page->js) === 2
            && str_contains($page->js[1], '"secret":"pi_test1_secret"') && str_contains($page->js[1], '"intent":"pi_test1"') && str_contains($page->js[1], '"card":"01CARD"'),
            'The page that sent each Pay gets the bank check of the one payment, which is sent once, beside the card that paid');
        // Core turns the refusal into a toast. The bank's prompt asks instead, so the page hook drops it from that Pay only.
        $toast = fn ($message) => new \Livewire\Features\SupportEvents\Event('notify', [['message' => $message, 'type' => 'error']]);
        $toasts = [];
        foreach (['bank check' => $page, 'other page' => new \stdClass] as $name => $component) {
            \Livewire\store($component)->set('dispatched', [$toast('Your bank needs you to confirm this payment.'), $toast('Other')]);
            \Paymenter\Extensions\Gateways\AeStripe\Payments\Checkout::withoutBankCheckToast($component);
            $toasts[$name] = array_map(fn ($event) => $event->serialize()['params'][0]['message'], \Livewire\store($component)->get('dispatched'));
        }
        same('The Pay that opens the bank check sends no toast of it', ['bank check' => ['Other'],
            'other page' => ['Your bank needs you to confirm this payment.', 'Other']], $toasts);
    } finally { \Livewire\Livewire::$component = null; }
    $stripe->status = 'succeeded';
    $result = submitElements($gateway, $invoice);
    check($result['data']['status'] === 'succeeded' && $stripe->intents['pi_test1']->status === 'canceled'
        && $stripe->charges === [[$result['data']['intent'], 2000, null]] && $stripe->intents[$result['data']['intent']]->payment_method === 'pm_paid',
        'The card form cancels the saved card waiting on its bank and charges the card typed into it');
});

$run('saved-card-authentication-staff', function ($invoice, $stripe) use ($gateway) {
    $page = payPage();
    try {
        $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
        \Illuminate\Support\Facades\Auth::$id = 99;
        foreach ([new BillingAgreement, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other'])] as $card) {
            same('Staff paying with a saved card wait for the customer\'s open bank check',
                'We are checking the earlier payment. Refresh the invoice for its status.', paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, $card)));
        }
        check(count($page->js) === 1 && count($stripe->intents) === 1 && $stripe->intents['pi_test1']->status === 'requires_action' && count($stripe->confirms) === 1,
            'Staff never receive the customer\'s bank check, and never cancel it');
    } finally { \Illuminate\Support\Facades\Auth::$id = 7; \Livewire\Livewire::$component = null; }
});

$run('saved-card-authentication-auto-pay', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action';
    // Pay and turn on Auto Pay answers in JSON, so its refusal opens no bank check.
    paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement, false,
        \Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account::autoPayIntentConsent($invoice->user, true)));
    $page = payPage();
    try { paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement)); }
    finally { \Livewire\Livewire::$component = null; }
    $plain = $stripe->intents['pi_test2'] ?? null;
    check($stripe->intents['pi_test1']->status === 'canceled' && $plain && ($plain->metadata->ae_stripe_auto_pay ?? '') === '' && count($page->js) === 1
        && str_contains($page->js[0], '"intent":"pi_test2"') && str_contains($page->js[0], '"auto_pay":false'),
        'A plain Pay after a refused Pay and turn on Auto Pay is its own payment, and its bank check sends no Auto Pay opt-in');
});

/**
 * Turn on and pay whose first payment the bank asks to confirm: returns its bank check, then runs $then with a resend
 * that names the checked payment (the theme's continuation), over the invoice and a second open invoice.
 */
function turnOnBankCheck($gateway, $invoice, $stripe, callable $then): void
{
    foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = \App\Models\Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
    unset($row);
    $service = \App\Models\Service::$row; \App\Models\Service::$row = null; // Auto Pay is off, with no service paying by card.
    $second = new Invoice(User::$row); $second->id = 922; Invoice::$rows[922] = $second;
    $turnOn = fn (?string $intent = null) => $gateway->turnOnAutoPayAndPay($invoice->user, new BillingAgreement(['ulid' => '01CARD']),
        [[$invoice, '20.00'], [$second, '20.00']], \Paymenter\Extensions\Gateways\AeStripe\AeStripe::AUTO_PAY_CONSENT, $intent);
    $stripe->status = 'requires_action';
    $check = $turnOn()['invoices'][0]['bank_check'] ?? [];
    same('Pay and turn on Auto Pay gives its customer the bank check of its payment, with its Auto Pay choice',
        ['pi_test1_secret', '01CARD', 'pi_test1', true], [$check['secret'] ?? null, $check['card'] ?? null, $check['body']['intent'] ?? null, $check['body']['auto_pay'] ?? null]);
    try { $then($turnOn, $second); }
    finally { \App\Models\Service::$row = $service; unset(Invoice::$rows[922]); }
}

$run('turn-on-and-pay-bank-check', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn, $second) use ($gateway, $stripe) {
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'succeeded';
    $again = $turnOn('pi_test1');
    check($again['enabled'] && $stripe->charges === [['pi_test1', 2000, 'pm_test'], ['pi_test2', 2000, 'pm_test']]
        && ($gateway->autoPayDefault(User::$row)['agreement_id'] ?? null) === 4,
        'After the check passes, its continuation pays that payment once, turns Auto Pay on and pays the next invoice: ' . json_encode($again));
}));

foreach (['passed' => ['requires_confirmation', 'succeeded'], 'left open' => ['requires_action', 'requires_action']] as $case => [$checked, $status]) {
    $run('turn-on-and-pay-later-bank-check', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn, $second) use ($gateway, $stripe, $case, $checked, $status) {
        $stripe->intents['pi_test1']->status = 'requires_confirmation';
        $stripe->beforeConfirm = fn ($intent) => $stripe->status = $intent->id === 'pi_test1' ? 'succeeded' : 'requires_action';
        $again = $turnOn('pi_test1');
        $consent = autoPayRow(User::$row);
        $check = $again['invoices'][1]['bank_check']['body'] ?? [];
        same('A later invoice gives its customer its own bank check, with no Auto Pay choice',
            [true, 922, 'pi_test2', false, false], [$again['enabled'], $check['invoice'] ?? null, $check['intent'] ?? null, $check['save'] ?? null, $check['auto_pay'] ?? null]);
        $stripe->beforeConfirm = null; $stripe->intents['pi_test2']->status = $checked; $stripe->status = 'succeeded';
        $answer = $gateway->confirmPayment(new Request($check));
        $first = ['pi_test1', 2000, 'pm_test'];
        same("A later bank check $case moves that payment alone", [$status, $status === 'succeeded' ? [$first, ['pi_test2', 2000, 'pm_test']] : [$first]], [$answer['data']['status'] ?? null, $stripe->charges]);
        same("A later bank check $case leaves the saved Auto Pay consent as it is", $consent, autoPayRow(User::$row));
        if ($status === 'succeeded') return;
        $gateway->charge($second, 20, new BillingAgreement);
        same('An invoice whose bank check was left open can still be paid, once', ['canceled', [$first, ['pi_test3', 2000, 'pm_test']]], [$stripe->intents['pi_test2']->status, $stripe->charges]);
    }));
}

$run('turn-on-and-pay-bank-check-settled', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn) use ($gateway, $invoice, $stripe) {
    // The checked payment settles first, here through the confirm route, which turns Auto Pay on with its consent.
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'succeeded';
    $gateway->confirmPayment(new Request(['intent' => 'pi_test1', 'amount' => 2000, 'save' => false, 'auto_pay' => true]));
    $again = $turnOn('pi_test1');
    check($again['enabled'] && count($again['invoices']) === 2 && !isset($again['invoices'][1]['message'])
        && $stripe->charges === [['pi_test1', 2000, 'pm_test'], ['pi_test2', 2000, 'pm_test']],
        'A continuation after its payment settled still pays the other invoices: ' . json_encode($again));
}));

$run('turn-on-and-pay-bank-check-pending', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn) use ($gateway, $stripe) {
    // The owed Confirm comes back undecided: the payment is still in flight, not through.
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'requires_confirmation';
    $again = $turnOn('pi_test1');
    check(!$again['enabled'] && $again['invoices'] === [['id' => 920, 'status' => 'checking']] && $gateway->autoPayDefault(User::$row) === null
        && $again['message'] === 'Checking payment. Auto Pay turns on once it goes through.',
        'A continuation whose Confirm is undecided reports the payment as being checked: ' . json_encode($again));
}));

$run('turn-on-and-pay-bank-check-processing', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn) use ($gateway, $stripe) {
    // The owed Confirm comes back processing: funds are on the way.
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'processing';
    $again = $turnOn('pi_test1');
    check(!$again['enabled'] && $again['invoices'] === [['id' => 920, 'status' => 'processing']] && $gateway->autoPayDefault(User::$row) === null
        && $again['message'] === 'Payment processing. Auto Pay turns on once it goes through.',
        'A continuation whose Confirm is processing reports the payment as processing: ' . json_encode($again));
}));

$run('turn-on-and-pay-bank-check-off', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn) use ($gateway, $invoice, $stripe) {
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'succeeded';
    \Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account::nextAutoPayGeneration($invoice->user); // Off, after the consent.
    $again = $turnOn('pi_test1');
    check(!$again['enabled'] && $gateway->autoPayDefault(User::$row) === null && $stripe->charges === [['pi_test1', 2000, 'pm_test']]
        && str_contains($again['message'] ?? '', 'Auto Pay did not turn on'),
        'A continuation after Off pays only the checked payment and leaves Auto Pay off: ' . json_encode($again));
}));

$run('turn-on-and-pay-bank-check-settled-off', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn) use ($gateway, $invoice, $stripe) {
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'succeeded';
    $gateway->confirmPayment(new Request(['intent' => 'pi_test1', 'amount' => 2000, 'save' => false, 'auto_pay' => true]));
    $gateway->turnOffAutoPay($invoice->user); // Off after the checked payment turned it on.
    $again = $turnOn('pi_test1');
    check(!$again['enabled'] && $gateway->autoPayDefault(User::$row) === null && $stripe->charges === [['pi_test1', 2000, 'pm_test']]
        && str_contains($again['message'] ?? '', 'Auto Pay did not turn on'),
        'A continuation after its payment settled and Auto Pay was turned off keeps the payment and leaves Auto Pay off: ' . json_encode($again));
}));

$run('turn-on-and-pay-bank-check-replaced', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn) use ($gateway, $invoice, $stripe) {
    $page = payPage(); // A plain Pay replaces the checked payment with its own bank check.
    try { paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement)); }
    finally { \Livewire\Livewire::$component = null; }
    $confirms = count($stripe->confirms);
    $again = $turnOn('pi_test1');
    check(($again['message'] ?? null) === \Paymenter\Extensions\Gateways\AeStripe\Payments\Rules::NOT_COMPLETED && !$again['enabled']
        && count($stripe->intents) === 2 && $stripe->intents['pi_test2']->status === 'requires_action' && count($stripe->confirms) === $confirms,
        'A continuation of a replaced payment refuses and leaves the current payment alone: ' . json_encode($again));
}));

// Pay with the same card while its bank check is open resumes it only as the same payment (Commands::samePay).
foreach (['amount' => [1000, 'usd'], 'currency' => [2000, 'eur']] as $mismatch => [$amount, $currency]) {
    $run('saved-card-authentication-stale-' . $mismatch, function ($invoice, $stripe) use ($gateway, $amount, $currency, $mismatch) {
        $page = payPage();
        try {
            $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
            same("A Pay quoting another $mismatch than the one due is refused", 'The amount due changed. Refresh the invoice before paying.',
                paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement, $amount, false, $currency)));
        } finally { \Livewire\Livewire::$component = null; }
        check(count($stripe->intents) === 1 && $stripe->intents['pi_test1']->status === 'requires_action' && count($page->js) === 1,
            'A stale quote neither opens the bank check nor cancels it');
    });
}

$run('saved-card-authentication-balance-changed', function ($invoice, $stripe) use ($gateway) {
    $page = payPage();
    try {
        $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
        $invoice->total = 25;
        paymentStops(fn () => $gateway->chargeAccepted($invoice, 25, new BillingAgreement));
    } finally { \Livewire\Livewire::$component = null; }
    check($stripe->intents['pi_test1']->status === 'canceled' && ($stripe->intents['pi_test2']->amount ?? null) === 2500
        && count($page->js) === 2 && str_contains($page->js[1], '"intent":"pi_test2"'),
        'After the balance changes, the same card replaces its bank check with one for the balance due');
});

$run('saved-card-authentication-consent-generation', function ($invoice, $stripe) use ($gateway) {
    $account = \Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account::class;
    $stripe->status = 'requires_action';
    paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement, false, $account::autoPayIntentConsent($invoice->user, true)));
    $account::nextAutoPayGeneration($invoice->user); // Auto Pay turned off after that consent.
    paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement, false, $account::autoPayIntentConsent($invoice->user, true)));
    check($stripe->intents['pi_test1']->status === 'canceled' && ($stripe->intents['pi_test2']->metadata->ae_stripe_auto_pay_gen ?? null) === '1',
        'Fresh Auto Pay consent replaces a payment whose consent an Off made stale');
});

$run('saved-card-authentication-retiring', function ($invoice, $stripe) use ($gateway) {
    $page = payPage();
    try {
        $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
        seedCheckoutCommand($invoice, ['state' => 'retiring']); // A cancel committed here before Stripe answered.
        paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
    } finally { \Livewire\Livewire::$component = null; }
    check($stripe->intents['pi_test1']->status === 'canceled' && count($page->js) === 2 && str_contains($page->js[1], '"intent":"pi_test2"'),
        'A retiring bank check finishes its cancel, and the Pay opens a check of its own');
});

/** A saved-card Pay whose bank check passed, while its request to the panel was lost: Stripe asks for the Confirm again. */
function passedBankCheck($gateway, $invoice, $stripe): void
{
    $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'succeeded';
}

$run('saved-card-authentication-lost-confirm', function ($invoice, $stripe) use ($gateway) {
    passedBankCheck($gateway, $invoice, $stripe);
    same('Pay with the same card finishes a bank check that passed', true, $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
    check(count($stripe->intents) === 1 && count($stripe->confirms) === 2 && $stripe->confirms[1][0] === $stripe->confirms[0][0] . '2'
        && $stripe->charges === [['pi_test1', 2000, 'pm_test']], 'Its second Confirm pays the authenticated payment once');
});

foreach (['form', 'other-card'] as $by) {
    $run('saved-card-authentication-lost-confirm-'.$by, function ($invoice, $stripe) use ($gateway, $by) {
        passedBankCheck($gateway, $invoice, $stripe);
        if ($by === 'form') {
            check(isset($gateway->pay($invoice, 20)['data']['quote']), 'The card form opens beside a bank check that passed');
            $paid = submitElements($gateway, $invoice)['data']['intent'] ?? null;
        } else {
            $gateway->chargeAccepted($invoice, 20, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other']));
            $paid = 'pi_test2';
        }
        check($stripe->intents['pi_test1']->status === 'canceled' && $stripe->charges === [[$paid, 2000, $by === 'form' ? null : 'pm_other']],
            'Another Pay cancels a bank check that passed and charges its own card once');
    });
}

$run('authentication', function ($invoice, $stripe) use ($gateway) {
    $once = true;
    $stripe->failure = function ($verb, $path) use ($stripe, &$once) {
        if (str_ends_with($path, '/confirm') && $once) {
            $once = false; $intent = $stripe->intents['pi_test1']; $intent->status = 'requires_action';
            throw new RequestException(402, ['error' => ['type' => 'card_error', 'payment_intent' => json_decode(json_encode($intent), true)]]);
        }
    };
    $message = paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    check(str_contains($message, 'needs you to confirm this payment'), '402 action-required explains authentication rather than a decline');
    $view = $gateway->pay($invoice, 20);
    check(!isset($view['data']['intent']) && isset($view['data']['quote']) && count($stripe->intents) === 1, 'The card form beside a saved card waiting on its bank takes a new card');
    $stripe->intents['pi_test1']->status = 'requires_confirmation';
    $result = $gateway->confirmPayment(new Request(['intent' => 'pi_test1', 'save' => false, 'amount' => 2000]));
    check($result['data']['status'] === 'succeeded' && count($stripe->charges) === 1, 'After 3DS the server rechecks and confirms the same intent');
});

$run('redirect', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action';
    $result = submitElements($gateway, $invoice);
    $intent = $stripe->intents[$result['data']['intent']];
    $intent->status = 'succeeded'; $intent->amount_received = $intent->amount;
    $gateway->finishPayment(new Request(['payment_intent' => $intent->id]));
    check(!ExtensionHelper::$payments, 'A read-only successful return leaves settlement to the webhook or recovery');
    $gateway->webhook(eventRequest($intent));
    check(isset(ExtensionHelper::$payments['920:' . $intent->id]), 'The webhook settles a payment after an unbound read-only return');
    check(str_contains($gateway->finishPayment(new Request(['payment_intent' => $intent->id, 'payment_intent_client_secret' => $intent->client_secret])), 'checkPayment=true')
        && count($stripe->confirms) === 1, 'An automatic redirect reads settlement without confirming again');
});

$run('elements-confirm-refusal-cancel', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = fn () => throw new RequestException(400, ['error' => ['code' => 'confirmation_token_expired']]);
    $stripe->failure = fn ($verb, $path) => str_ends_with($path, '/cancel') ? throw new ConnectionException('Cancel reply unavailable') : null;
    $result = submitElements($gateway, $invoice);
    $id = $result['data']['intent'];
    check($result['status'] === 409 && !$result['data']['declined']
        && $result['data']['message'] === 'Stripe refused this payment. Choose another payment method or open a ticket.',
        'Definite Confirm refusal stays visible during a cancellation outage');
    check((checkoutCommand($invoice)['intent_id'] ?? null) === $id && !$stripe->confirms && !$stripe->charges,
        'Definite Elements Confirm refusal keeps the command until verified cancellation');
    $stripe->failure = $stripe->beforeConfirm = null;
    $fresh = submitElements($gateway, $invoice, ['confirmation_token' => 'ctoken_fresh']);
    check($stripe->intents[$id]->status === 'canceled' && $fresh['data']['intent'] !== $id
        && $fresh['data']['status'] === 'succeeded' && count($stripe->charges) === 1,
        'A fresh token pays only after verified retirement');
});

$run('elements-lost-confirm-recovery', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirmation never reached Stripe');
    $response = submitElements($gateway, $invoice);
    $command = checkoutCommand($invoice);
    $intent = $stripe->intents[$command['intent_id']];
    check($response['status'] === 409 && !$stripe->charges && $intent->status === 'requires_payment_method',
        'An interrupted Elements send leaves an unfunded intent for recovery');
    $stripe->beforeConfirm = null;
    $cancelKeys = [];
    $stripe->failure = function ($verb, $path) use ($intent, &$cancelKeys) {
        if (!str_ends_with($path, '/cancel')) return;
        $cancelKeys[] = end(Http::$calls)[3]['Idempotency-Key'];
        if (count($cancelKeys) === 1) throw new ConnectionException('Cancel never reached Stripe');
    };
    $gateway->retryChargeAttempts();
    check(!$cancelKeys && !$stripe->confirms, 'The first scan gives the send time and never replays the token');
    ageCheckoutSend($invoice); $gateway->retryChargeAttempts();
    check(count($cancelKeys) === 1 && checkoutCommand($invoice)['intent_id'] === $intent->id
        && $intent->status === 'requires_payment_method', 'A timed-out cancel keeps the command reserved');
    $gateway->retryChargeAttempts();
    check(count($cancelKeys) === 2 && !checkoutCommand($invoice)
        && $intent->status === 'canceled' && !$stripe->confirms && !$stripe->charges,
        'Recovery releases only after a verified cancel');
    check(submitElements($gateway, $invoice, ['confirmation_token' => 'ctoken_fresh'])['data']['status'] === 'succeeded'
        && count($stripe->charges) === 1, 'A fresh token can pay after recovery retires the stuck send');
});

$run('bank-verification', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $gateway->retryChargeAttempts();
    check(checkoutCommand($invoice) !== null, 'Manual bank authentication keeps automatic recovery');
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'succeeded';
    $gateway->finishPayment(new Request(['payment_intent' => 'pi_test1'])); $gateway->retryChargeAttempts();
    check(!$stripe->charges, 'Recovery and an unbound return leave the second confirmation to the customer');
    $stripe->beforeConfirm = function ($intent, $params) { check(!isset($params['confirmation_token']), 'Async bank verification does not replay a consumed token'); };
    $gateway->finishPayment(new Request(['payment_intent' => 'pi_test1', 'payment_intent_client_secret' => 'pi_test1_secret']));
    check(count($stripe->charges) === 1 && isset(ExtensionHelper::$payments['920:pi_test1']), 'Bank verification finishes through the observed return\'s own confirmation');
});

$run('observed-customer-changed', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action'; submitElements($gateway, $invoice);
    $before = checkoutCommand($invoice);
    User::$row->props->customer = 'cus_new';
    $handler = Http::$handler;
    Http::$handler = fn ($verb, $path, $data) => $path === '/customers/cus_new' ? ['id' => 'cus_new'] : $handler($verb, $path, $data);
    $calls = count(Http::$calls); $pending = false;
    try { $gateway->pay($invoice, 20); } catch (PaymentPendingException $e) { $pending = true; }
    check($pending && checkoutCommand($invoice) === $before
        && !array_filter(array_slice(Http::$calls, $calls), fn ($call) => $call[1] === '/customer_sessions'),
        'Pay refuses an observed intent for the earlier customer before creating a new customer session');
});

$run('observed-native-new-tab', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    [$stripe->intents['pi_test1']->status, $stripe->status] = ['requires_confirmation', 'succeeded'];
    check(isset($gateway->pay($invoice, 20)['data']['quote']) && count($stripe->confirms) === 1, 'A new tab\'s card form opens beside a passed bank check and sends nothing');
    $gateway->finishPayment(new Request(['payment_intent' => 'pi_test1', 'payment_intent_client_secret' => 'pi_test1_secret']));
    check(count($stripe->confirms) === 2 && count($stripe->charges) === 1, 'The bank return then sends the second Confirm once');
});

$run('authentication-removed-card', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    unset(ExtensionHelper::$agreements['pm_test']); $stripe->intents['pi_test1']->status = 'requires_confirmation';
    $result = $gateway->confirmPayment(new Request(['intent' => 'pi_test1', 'save' => false, 'amount' => 2000]));
    check($result['status'] === 409 && str_contains($result['data']['message'], 'removed') && !$stripe->charges,
        'Authentication cannot revive a saved card removed before reconfirmation');
    $gateway->retryChargeAttempts(); $stripe->status = 'succeeded';
    check($stripe->intents['pi_test1']->status === 'canceled' && !checkoutCommand($invoice)
        && $gateway->charge($invoice, 20, new BillingAgreement(['id' => 5])) && count($stripe->charges) === 1,
        'Recovery retires the removed card and permits a different saved card');
});

foreach (['amount', 'currency'] as $change) $run('redirect-' . $change, function ($invoice, $stripe) use ($gateway, $change) {
    $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->intents['pi_test1']->status = 'requires_confirmation';
    if ($change === 'amount') $invoice->total = 30; else $invoice->currency_code = 'eur';
    $gateway->pay($invoice, $invoice->total); $stripe->status = 'succeeded'; // Another tab's card form, which sends nothing.
    check(str_contains($gateway->finishPayment(new Request(['payment_intent' => 'pi_test1', 'payment_intent_client_secret' => $stripe->intents['pi_test1']->client_secret]))['data']['message'], 'amount due changed')
        && !$stripe->charges, 'A bank redirect preserves the authorized quote even if another tab updated the invoice');
    $gateway->retryChargeAttempts();
    check($stripe->intents['pi_test1']->status === 'canceled' && !checkoutCommand($invoice)
        && $gateway->charge($invoice, $invoice->total, new BillingAgreement) && count($stripe->charges) === 1,
        'Recovery releases the stale quote before a fresh Pay');
});
