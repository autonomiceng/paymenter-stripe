<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Charge attempts: the return from a bank's authentication or redirect, and a confirmation whose answer was lost.
// Loaded by tests/charge-attempts-payments-checkout.php.
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, BillingAgreement, Invoice, Notification, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Http};
use Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException;

$run('authentication', function ($invoice, $stripe) use ($gateway) {
    $once = true;
    $stripe->failure = function ($verb, $path) use ($stripe, &$once) {
        if (str_ends_with($path, '/confirm') && $once) {
            $once = false; $intent = $stripe->intents['pi_test1']; $intent->status = 'requires_action';
            throw new RequestException(402, ['error' => ['type' => 'card_error', 'payment_intent' => json_decode(json_encode($intent), true)]]);
        }
    };
    $message = paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    check($message !== '' && checkoutCommand($invoice)['state'] === 'action' && !$stripe->charges, 'A 402 bank check leaves the payment open');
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
        && !empty($result['data']['message']) && !$stripe->charges,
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
