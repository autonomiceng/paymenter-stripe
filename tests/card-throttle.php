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
$consent = fn () => $send('POST', '/extensions/ae-stripe/setup-consent', ['intent' => $setup->id, 'consent' => true, 'version' => 'off_session_v3']);
$methods = ['pm_new' => nativeCard('pm_new')];
$cards = nativeMethodHandler($methods, $setup);
$GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($setup, $cards) {
    if ($verb === 'post' && $path === '/setup_intents/' . $setup->id) {
        foreach ($data['metadata'] as $key => $value) $setup->metadata->$key = $value;
        return $setup;
    }
    return $cards($verb, $path, $data);
};
// CardLimits::ACCOUNT_FAILURES_PER_HOUR, written out so the base revision fails on behaviour.
$failures = 5;
// A card Stripe declined on the last Add card attempt.
$declined = function () use ($setup) { $setup->last_setup_error = (object) ['type' => 'card_error', 'code' => 'card_declined']; };

// Card testing: one account keeps adding cards that Stripe declines. A frozen clock keeps Retry-After exact.
Illuminate\Support\Carbon::setTestNow(now());
$declined();
for ($attempt = 1; $attempt <= $failures; ++$attempt) {
    same("Failed Add card attempt $attempt is still answered", 200, $consent()->getStatusCode());
}
$refused = $consent();
same('The next Add card attempt is refused', 429, $refused->getStatusCode());
same('The refusal says when to try again', 3600, (int) $refused->headers->get('Retry-After'));
same('The card form shows when to try again', 'Too many card attempts. Try again in 60 minutes.', $refused->getData(true)['message'] ?? null);
Illuminate\Support\Carbon::setTestNow();

// A customer adds a card, fails once, fixes it and pays.
Cache::store('array')->flush();
$setup->last_setup_error = null;
same('Add card is answered', 200, $consent()->getStatusCode());
$declined();
same('Add card after one declined card is answered', 200, $consent()->getStatusCode());
[$setup->status, $setup->last_setup_error] = ['succeeded', null];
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
// Only the declined card counted: the customer has the rest of the hour's failures left.
$GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($setup) {
    if ($path === '/setup_intents/' . $setup->id && $verb === 'post') foreach ($data['metadata'] as $key => $value) $setup->metadata->$key = $value;
    return $setup;
};
[$setup->status, $setup->id] = ['requires_payment_method', 'seti_' . str_pad('throttle2', 24, '0')];
$declined();
for ($attempt = 2; $attempt <= $failures; ++$attempt) same("Later failed attempt $attempt is answered", 200, $consent()->getStatusCode());
same('The limit still stops the next failure', 429, $consent()->getStatusCode());

// A declined Pay counts once: after it, four failed Add card attempts are answered and the next is refused.
Cache::store('array')->flush();
$invoice = nativeInvoice(9991);
seedCheckoutCommand($invoice, ['key' => 'throttle_decline', 'intent_id' => 'pi_throttleDecline', 'amount_minor' => 2000, 'card' => 'pm_new',
    'by_customer' => true, 'state' => 'sent', 'step' => 1, 'sent_at' => time()]);
$refusedPay = clone $paid;
[$refusedPay->id, $refusedPay->status, $refusedPay->amount_received] = ['pi_throttleDecline', 'requires_payment_method', 0];
$refusedPay->last_payment_error = (object) ['code' => 'card_declined', 'decline_code' => 'insufficient_funds'];
$refusedPay->metadata = (object) ['invoice_id' => (string) $invoice->id, 'ae_stripe_gateway' => '1', 'ae_stripe_attempt' => 'throttle_decline'];
$addCard = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = fn ($verb, $path, $data) => $path === '/payment_intents/pi_throttleDecline' ? $refusedPay : $addCard($verb, $path, $data);
$pay = $send('POST', '/extensions/ae-stripe/confirm', ['intent' => 'pi_throttleDecline', 'amount' => 2000, 'save' => false]);
check($pay->getStatusCode() === 409 && ($pay->getData(true)['declined'] ?? false) === true, 'The declined payment is answered as declined: ' . $pay->getContent());
for ($attempt = 2; $attempt <= $failures; ++$attempt) same("Failed attempt $attempt after the declined payment is answered", 200, $consent()->getStatusCode());
same('The declined payment counted toward the limit', 429, $consent()->getStatusCode());
