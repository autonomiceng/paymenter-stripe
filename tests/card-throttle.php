<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: the card route limits (CardLimits.php) through the real routes, middleware and rate limiter.
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

// Saving a card locks through a shared cache store. The limiter keeps the array store it was given at boot.
nativeSharedCache();
$nativeGateway->settings()->create(['key' => 'stripe_secret_key', 'value' => 'fake-secret', 'encrypted' => true]);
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
[$declines, $bankCheck, $declineCode] = [true, false, 'card_declined'];
$addCardStripe = function ($verb, $path, $data) use ($setup, $cards, &$declines, &$bankCheck, &$declineCode) {
    if ($verb === 'post' && $path === '/setup_intents/' . $setup->id) {
        foreach ($data['metadata'] as $key => $value) $setup->metadata->$key = $value;
        return $setup;
    }
    if ($path === '/setup_intents/' . $setup->id . '/confirm') {
        // Stripe names each confirmation as the setup's latest attempt, and returns the setup with a card error.
        $setup->latest_attempt = 'setatt_' . bin2hex(random_bytes(6));
        if ($declines) throw new StripeFixtureError(402, ['error' => ['type' => 'card_error', 'code' => $declineCode,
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
// The return reads the setup twice. Either read can fail; the customer still lands on Payment methods, and the next return saves.
foreach ([1, 2] as $failing) {
    $reads = 0;
    $GLOBALS['stripeHandler'] = function ($verb, ...$rest) use (&$reads, $failing, $addCardStripe) {
        return $verb === 'get' && ++$reads === $failing ? throw new StripeFixtureError(503) : $addCardStripe($verb, ...$rest);
    };
    $unread = $send('GET', '/extensions/ae-stripe/setup-agreement', ['setup_intent' => $setup->id]);
    same("An Add card return whose Stripe read $failing fails goes to Payment methods and saves nothing", ['/account/payment-methods', 'danger', false],
        [parse_url($unread->headers->get('Location') ?? '', PHP_URL_PATH), session('notification.type'), isset(agreements()['pm_new'])]);
}
$GLOBALS['stripeHandler'] = $addCardStripe;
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

// A retry or reload re-reads a payment Stripe already declined. Its own confirmation counted the decline
// (charge-attempts-payments-checkout.php), so the re-read counts nothing: five failed Add card attempts are answered.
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
check($pay->getStatusCode() === 409 && ($pay->getData(true)['declined'] ?? false) === true, 'The re-read payment is answered as declined: ' . $pay->getContent());
for ($attempt = 1; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "Declined attempt $attempt after the re-read payment is answered");
same('The limit stops the next failure', 429, $addCard()->getStatusCode());

// A failed bank check on Pay happens in Stripe.js. Stripe reports it by webhook, and it counts once, however often delivered.
Cache::store('array')->flush();
$checkFailed = clone $refusedPay;
$checkFailed->last_payment_error = (object) ['code' => 'payment_intent_authentication_failure', 'type' => 'invalid_request_error'];
$payReport = fn () => $gateway->webhook(eventRequest($checkFailed, type: 'payment_intent.payment_failed', id: 'evt_pay_check'))->getStatusCode();
same('Stripe\'s report of the failed Pay bank check, and its redelivery, are acknowledged', [200, 200], [$payReport(), $payReport()]);
for ($attempt = 2; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "Declined attempt $attempt after the failed Pay bank check is answered");
same('The failed Pay bank check counted toward the limit', 429, $addCard()->getStatusCode());

// Stripe reports every failed setup by webhook. setup-confirm counts the declines it sees; the webhook counts only a
// failed bank check, which happens in Stripe.js, and only on an AE Stripe setup.
Cache::store('array')->flush();
$GLOBALS['stripeHandler'] = $addCardStripe;
[$setup->status, $declines] = ['requires_payment_method', true];
$declinedAnswer($addCard(), 'A declined card is answered');
// Stripe's setup_failed payloads, as captured on a test account: the decline and the failed bank check.
$reported = function (string $code) use ($setup) {
    $failed = clone $setup;
    [$failed->status, $failed->last_setup_error] = ['requires_payment_method', (object) ['code' => $code,
        'type' => $code === 'card_declined' ? 'card_error' : 'invalid_request_error']];
    return $failed;
};
$declined = $reported('card_declined');
[$declines, $bankCheck] = [false, true];
same('A card that needs a bank check gets the client secret', ['status' => 'requires_action', 'client_secret' => $setup->id . '_secret_fixture'],
    $addCard()->getData(true));
$failed = $reported('setup_intent_authentication_failure');
// A bundled Stripe setup, reported after a Move, carries no AE Stripe marker.
$bundled = clone $failed;
[$bundled->latest_attempt, $bundled->metadata] = ['setatt_bundled', (object) array_diff_key((array) $failed->metadata, ['ae_stripe_gateway' => true])];
$report = fn (object $object, string $event) => $gateway->webhook(eventRequest($object, type: 'setup_intent.setup_failed', id: $event))->getStatusCode();
// Stripe redelivers the bank check's event, and a second failed bank check has its own event.
same('Stripe\'s reports of the declined card, the failed bank check twice, a bundled Stripe setup and a second failed bank check are acknowledged',
    [200, 200, 200, 200, 200], [$report($declined, 'evt_declined'), $report($failed, 'evt_check'), $report($failed, 'evt_check'),
    $report($bundled, 'evt_bundled'), $report($failed, 'evt_check_again')]);
[$setup->status, $bankCheck] = ['requires_payment_method', false];
same('The customer adds a card again at once', ['status' => 'succeeded', 'client_secret' => null], $addCard()->getData(true));
// The decline and each failed bank check counted once: two more failures are answered, then the limit refuses.
[$setup->status, $declines] = ['requires_payment_method', true];
for ($attempt = 4; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "Declined attempt $attempt after the failed bank checks is answered");
same('The failed bank checks counted toward the limit', 429, $addCard()->getStatusCode());

// Stripe retries a report for days. A late report of a decline setup-confirm counted, after that hour, counts nothing.
Cache::store('array')->flush();
Illuminate\Support\Carbon::setTestNow(now());
$declinedAnswer($addCard(), 'A declined card is answered');
Illuminate\Support\Carbon::setTestNow(now()->addMinutes(61));
same('The late report of the decline is acknowledged', 200, $report($reported('card_declined'), 'evt_late'));
for ($attempt = 1; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "Declined attempt $attempt after the late report is answered");
Illuminate\Support\Carbon::setTestNow();

// Stripe can run the bank check during the server confirm. Its failure comes back from setup-confirm and by webhook,
// and counts once: the webhook counts failed bank checks, setup-confirm counts declines.
Cache::store('array')->flush();
[$setup->status, $declines, $declineCode] = ['requires_payment_method', true, 'setup_intent_authentication_failure'];
same('A bank check that fails during the server confirm is answered as refused', 409, $addCard()->getStatusCode());
same('Stripe\'s report of that failed bank check is acknowledged', 200, $report($reported('setup_intent_authentication_failure'), 'evt_server_check'));
$declineCode = 'card_declined';
for ($attempt = 2; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "Declined attempt $attempt after the server bank check is answered");
same('The server bank check counted once toward the limit', 429, $addCard()->getStatusCode());
