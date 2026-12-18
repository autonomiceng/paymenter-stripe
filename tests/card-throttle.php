<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: the card route limits (CardLimits.php) through the real routes, middleware and rate limiter.
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

// Saving a card locks through a shared cache store. The limiter keeps the array store it was given at boot.
nativeSharedCache();
// Paymenter's session token check is not under test; the owner is signed in by the harness.
app()->instance(App\Http\Middleware\ResolveUserSession::class, new class { public function handle($request, $next) { return $next($request); } });
// The gateway added its routes after the router indexed names.
Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
$kernel = app(Illuminate\Contracts\Http\Kernel::class);
$send = function (string $method, string $path, array $input) use ($kernel) {
    $get = $method === 'GET';
    $request = Request::create($path, $method, $get ? $input : [], server: ['REMOTE_ADDR' => '203.0.113.7',
        'HTTP_ACCEPT' => $get ? 'text/html' : 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $get ? null : json_encode($input));
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    return $response;
};
$setup = nativeSetupIntent('throttle');
$setup->status = 'requires_payment_method';
$addCard = fn () => $send('POST', '/extensions/ae-stripe/setup-confirm', ['intent' => $setup->id, 'confirmation_token' => 'ctoken_throttle',
    'consent' => true, 'version' => 'off_session_v3']);
$methods = ['pm_new' => nativeCard('pm_new')];
$cards = nativeMethodHandler($methods, $setup);
// Whether Stripe declines the card the next Add card confirms, or asks for a bank check.
[$declines, $bankCheck] = [true, false];
$addCardStripe = function ($verb, $path, $data) use ($setup, $cards, &$declines, &$bankCheck) {
    if ($verb === 'post' && $path === '/setup_intents/' . $setup->id) {
        foreach ($data['metadata'] as $key => $value) $setup->metadata->$key = $value;
        return $setup;
    }
    if ($path === '/setup_intents/' . $setup->id . '/confirm') {
        // Stripe names each confirmation as the setup's latest attempt, and returns the setup with a card error.
        $setup->latest_attempt = 'setatt_' . bin2hex(random_bytes(6));
        if ($declines) throw new StripeFixtureError(402, ['error' => ['type' => 'card_error', 'code' => 'card_declined',
            'message' => 'Your card was declined.', 'setup_intent' => $setup]]);
        $setup->status = $bankCheck ? 'requires_action' : 'succeeded';
        $setup->client_secret = $setup->id . '_secret_fixture';
        return $setup;
    }
    return $cards($verb, $path, $data);
};
$GLOBALS['stripeHandler'] = $addCardStripe;
// CardLimits::ACCOUNT_FAILURES_PER_HOUR, written out so the base revision fails on behaviour.
$failures = 5;
$declinedAnswer = function ($response, string $label) {
    same($label, [409, 'Your card was declined.'], [$response->getStatusCode(), $response->getData(true)['message'] ?? null]);
};

// Card testing: one account keeps adding cards that Stripe declines. A frozen clock keeps Retry-After exact.
Illuminate\Support\Carbon::setTestNow(now());
for ($attempt = 1; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "Declined Add card attempt $attempt is answered with Stripe's reason");
$refused = $addCard();
same('The next Add card attempt is refused', 429, $refused->getStatusCode());
same('The refusal says when to try again', 3600, (int) $refused->headers->get('Retry-After'));
same('The card form shows when to try again', 'Too many card attempts. Try again in 60 minutes.', $refused->getData(true)['message'] ?? null);
Illuminate\Support\Carbon::setTestNow();

// A customer's card is declined once, and the Add card return for that setup is opened again. Then they fix the card and pay.
Cache::store('array')->flush();
$declinedAnswer($addCard(), 'The declined card is answered');
same('The Add card return for the declined setup is answered', 302, $send('GET', '/extensions/ae-stripe/setup-agreement', ['setup_intent' => $setup->id])->getStatusCode());
$declines = false;
same('The fixed card is confirmed with no client secret', ['status' => 'succeeded', 'client_secret' => null], $addCard()->getData(true));
$added = $send('GET', '/extensions/ae-stripe/setup-agreement', ['setup_intent' => $setup->id]);
check(parse_url($added->headers->get('Location'), PHP_URL_PATH) === '/account/payment-methods' && session('notification.type') === 'success'
    && isset(agreements()['pm_new']), 'The fixed card is saved');
$invoice = nativeInvoice(9990);
seedCheckoutCommand($invoice, ['key' => 'throttle_pay', 'intent_id' => 'pi_throttle', 'amount_minor' => 2000, 'card' => 'pm_new',
    'by_customer' => true, 'state' => 'sent', 'step' => 1, 'sent_at' => time()]);
$paid = (object) ['id' => 'pi_throttle', 'status' => 'succeeded', 'customer' => 'cus_owner', 'currency' => 'usd', 'amount' => 2000,
    'amount_received' => 2000, 'confirmation_method' => 'automatic', 'payment_method' => 'pm_new',
    'metadata' => (object) ['invoice_id' => (string) $invoice->id, 'ae_stripe_gateway' => '1', 'ae_stripe_attempt' => 'throttle_pay']];
$GLOBALS['stripeHandler'] = fn ($verb, $path, $data) => $path === '/payment_intents/pi_throttle' ? $paid : $cards($verb, $path, $data);
$pay = $send('POST', '/extensions/ae-stripe/confirm', ['intent' => 'pi_throttle', 'amount' => 2000, 'save' => false]);
same('The payment goes through', 'succeeded', $pay->getData(true)['status'] ?? $pay->getContent());
// Only the declined card counted, once: the customer has the rest of the hour's failures left.
$GLOBALS['stripeHandler'] = $addCardStripe;
[$setup->status, $declines] = ['requires_payment_method', true];
for ($attempt = 2; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "Later declined attempt $attempt is answered");
same('The limit still stops the next failure', 429, $addCard()->getStatusCode());

// A declined Pay counts once: after it, four failed Add card attempts are answered and the next is refused.
Cache::store('array')->flush();
$invoice = nativeInvoice(9991);
seedCheckoutCommand($invoice, ['key' => 'throttle_decline', 'intent_id' => 'pi_throttleDecline', 'amount_minor' => 2000, 'card' => 'pm_new',
    'by_customer' => true, 'state' => 'sent', 'step' => 1, 'sent_at' => time()]);
$refusedPay = clone $paid;
[$refusedPay->id, $refusedPay->status, $refusedPay->amount_received] = ['pi_throttleDecline', 'requires_payment_method', 0];
$refusedPay->last_payment_error = (object) ['code' => 'card_declined', 'decline_code' => 'insufficient_funds'];
$refusedPay->metadata = (object) ['invoice_id' => (string) $invoice->id, 'ae_stripe_gateway' => '1', 'ae_stripe_attempt' => 'throttle_decline'];
$GLOBALS['stripeHandler'] = fn ($verb, $path, $data) => $path === '/payment_intents/pi_throttleDecline' ? $refusedPay : $addCardStripe($verb, $path, $data);
$pay = $send('POST', '/extensions/ae-stripe/confirm', ['intent' => 'pi_throttleDecline', 'amount' => 2000, 'save' => false]);
check($pay->getStatusCode() === 409 && ($pay->getData(true)['declined'] ?? false) === true, 'The declined payment is answered as declined: ' . $pay->getContent());
for ($attempt = 2; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "Declined attempt $attempt after the declined payment is answered");
same('The declined payment counted toward the limit', 429, $addCard()->getStatusCode());

// A failed bank check happens in Stripe.js. Stripe reports it, and the declined card, by webhook; the bank check counts once.
Cache::store('array')->flush();
$GLOBALS['stripeHandler'] = $addCardStripe;
[$setup->status, $declines] = ['requires_payment_method', true];
$declinedAnswer($addCard(), 'A declined card is answered');
$declined = clone $setup;
[$declines, $bankCheck] = [false, true];
same('A card that needs a bank check gets the client secret', ['status' => 'requires_action', 'client_secret' => $setup->id . '_secret_fixture'],
    $addCard()->getData(true));
$setup->status = 'requires_payment_method';
$failed = clone $setup;
$report = fn (object $object) => $gateway->webhook(eventRequest($object, type: 'setup_intent.setup_failed'))->getStatusCode();
same('Stripe\'s report of the declined card, and two of the failed bank check, are acknowledged', [200, 200, 200],
    [$report($declined), $report($failed), $report($failed)]);
$bankCheck = false;
same('The customer adds a card again at once', ['status' => 'succeeded', 'client_secret' => null], $addCard()->getData(true));
// The declined card and the failed bank check counted once each: three more failures are answered, then the limit refuses.
[$setup->status, $declines] = ['requires_payment_method', true];
for ($attempt = 3; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "Declined attempt $attempt after the failed bank check is answered");
same('The failed bank check counted toward the limit', 429, $addCard()->getStatusCode());
