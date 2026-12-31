<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: the card route limits (CardLimits.php) through the real routes, middleware and rate limiter.
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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

// Card testing: one account keeps adding cards that Stripe declines.
for ($attempt = 1; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "Declined Add card attempt $attempt is answered with Stripe's reason");
$refused = $addCard();
same('The next Add card attempt is refused', 429, $refused->getStatusCode());

// A Pay whose bank check failed, as Stripe reports it.
$invoice = nativeInvoice(9991);
seedCheckoutCommand($invoice, ['key' => 'throttle_decline', 'intent_id' => 'pi_throttleDecline', 'amount_minor' => 2000, 'card' => 'pm_new',
    'by_customer' => true, 'state' => 'sent', 'step' => 1, 'sent_at' => time()]);
$checkFailed = (object) ['id' => 'pi_throttleDecline', 'status' => 'requires_payment_method', 'customer' => 'cus_owner', 'currency' => 'usd',
    'amount' => 2000, 'amount_received' => 0, 'confirmation_method' => 'automatic', 'payment_method' => 'pm_new',
    'last_payment_error' => (object) ['code' => 'payment_intent_authentication_failure', 'type' => 'invalid_request_error'],
    'metadata' => (object) ['invoice_id' => (string) $invoice->id, 'ae_stripe_gateway' => '1', 'ae_stripe_attempt' => 'throttle_decline']];
$GLOBALS['stripeHandler'] = fn ($verb, $path, $data) => $path === '/payment_intents/pi_throttleDecline' ? $checkFailed : $addCardStripe($verb, $path, $data);

// A failed bank check on Pay happens in Stripe.js. Stripe reports it by webhook, and it counts once, however often delivered.
Cache::store('array')->flush();
// A listener that writes to customers can ask who started the payment, also when only the webhook reports its end.
$paying = [];
Illuminate\Support\Facades\Event::listen(App\Events\InvoiceTransaction\Created::class, function ($event) use (&$paying) {
    $paying[$event->invoiceTransaction->transaction_id] = Paymenter\Extensions\Gateways\AeStripe\AeStripe::startedByCustomer($event->invoiceTransaction);
});
$payReport = fn () => $gateway->webhook(eventRequest($checkFailed, type: 'payment_intent.payment_failed', id: 'evt_pay_check'))->getStatusCode();
same('Stripe\'s report of the failed Pay bank check, and its redelivery, are acknowledged', [200, 200], [$payReport(), $payReport()]);
same('The decline of a payment the customer started says so', ['pi_throttleDecline' => true], $paying);
$isPaying = fn (string $intentId) => Paymenter\Extensions\Gateways\AeStripe\AeStripe::startedByCustomer(
    new App\Models\InvoiceTransaction(['transaction_id' => $intentId]));
seedCheckoutCommand(nativeInvoice(9981), ['intent_id' => 'pi_automatic', 'agreement_id' => 1, 'by_customer' => false]);
seedCheckoutCommand(nativeInvoice(9982), ['intent_id' => 'pi_staff', 'agreement_id' => 1, 'by_customer' => true, 'request' => ['confirm' => ['off_session' => 'true']]]);
seedCheckoutCommand(nativeInvoice(9983), ['intent_id' => 'pi_savedCard', 'agreement_id' => 1, 'by_customer' => true, 'request' => ['confirm' => ['return_url' => '/return']]]);
same('An automatic charge and a staff charge have no customer on the page; a saved card they chose has', [false, false, true],
    array_map($isPaying, ['pi_automatic', 'pi_staff', 'pi_savedCard']));
same('After a declined form the customer can try the same payment again, so it is still theirs', true, $isPaying('pi_throttleDecline'));
Illuminate\Support\Facades\DB::table('ae_stripe_attempts')->whereIn('invoice_id', [9981, 9982, 9983])->delete();
for ($attempt = 2; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "Declined attempt $attempt after the failed Pay bank check is answered");
same('The failed Pay bank check counted toward the limit', 429, $addCard()->getStatusCode());

// A held payment uses Stripe's current status for settlement, but the event still reports a failed bank check.
Cache::store('array')->flush();
seedCheckoutCommand($invoice, ['state' => 'hold']);
$heldReport = fn () => $gateway->webhook(eventRequest($checkFailed, type: 'payment_intent.payment_failed', id: 'evt_held_check'))->getStatusCode();
$read = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = fn () => throw new StripeFixtureError(503);
same('A failed refresh defers the report', 503, $heldReport());
$GLOBALS['stripeHandler'] = $read;
same('A held bank check and its redelivery leave the payment paused', [200, 200, 'hold'],
    [$heldReport(), $heldReport(), checkoutCommand($invoice)['state']]);
for ($attempt = 2; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "A held bank check spent only one slot before attempt $attempt");
same('A held bank check also counts toward the limit', 429, $addCard()->getStatusCode());

// A failed bank check on Add card also happens in Stripe.js. Stripe reports it by setup_failed webhook, and it counts
// once, however often delivered.
Cache::store('array')->flush();
$setupCheck = clone $setup;
$setupCheck->metadata = clone $setup->metadata;
[$setupCheck->status, $setupCheck->last_setup_error] = ['requires_payment_method',
    (object) ['code' => 'setup_intent_authentication_failure', 'type' => 'invalid_request_error']];
$setupReport = fn () => $gateway->webhook(eventRequest($setupCheck, type: 'setup_intent.setup_failed', id: 'evt_setup_check'))->getStatusCode();
same('Stripe\'s report of the failed Add card bank check, and its redelivery, are acknowledged', [200, 200], [$setupReport(), $setupReport()]);
[$setup->status, $declines] = ['requires_payment_method', true];
for ($attempt = 2; $attempt <= $failures; ++$attempt) $declinedAnswer($addCard(), "Declined attempt $attempt after the failed Add card bank check is answered");
same('The failed Add card bank check counted toward the limit', 429, $addCard()->getStatusCode());

// Another payment is already at its bank check before the shop pause starts.
$inFlight = (object) ['id' => 'pi_inFlight', 'status' => 'processing', 'customer' => 'cus_owner', 'currency' => 'usd',
    'amount' => 2000, 'amount_received' => 0, 'confirmation_method' => 'automatic',
    'metadata' => (object) ['invoice_id' => (string) $invoice->id, 'ae_stripe_gateway' => '1', 'ae_stripe_attempt' => 'in_flight']];
seedCheckoutCommand($invoice, ['key' => 'in_flight', 'intent_id' => $inFlight->id, 'state' => 'action']);
$GLOBALS['stripeHandler'] = fn ($verb, $path, $data) => $path === '/payment_intents/' . $inFlight->id ? $inFlight : $addCardStripe($verb, $path, $data);

// Bank checks on other accounts plus a decline here reach the shop limit, without hitting this account's or network's.
Cache::store('array')->flush();
Carbon::setTestNow(now());
$beforeNotices = count(notices());
$reportCheck = fn (string $event) => $gateway->webhook(eventRequest($setupCheck, type: 'setup_intent.setup_failed', id: $event));
$paid = App\Models\User::forceCreate(['first_name' => 'Test', 'last_name' => 'Returning',
    'email' => 'returning@example.test', 'password' => 'synthetic']);
$paid->properties()->create(['key' => 'stripe_id', 'value' => 'cus_returning']);
$imported = App\Models\Invoice::forceCreate(['user_id' => $paid->id, 'currency_code' => 'USD', 'status' => 'paid', 'due_at' => now()]);
$imported->items()->create(['quantity' => 2, 'price' => 10, 'description' => 'Service']);
$setupCheck->metadata->user_id = (string) $paid->id;
$reportCheck('evt_returning');
foreach (range(1, 6) as $number) {
    $customer = App\Models\User::forceCreate(['first_name' => 'Test', 'last_name' => 'Card',
        'email' => "card$number@example.test", 'password' => 'synthetic']);
    $setupCheck->metadata->user_id = (string) $customer->id;
    for ($n = 1; $n <= ($number === 6 ? 4 : 5); ++$n) $reportCheck("evt_wave_{$number}_$n");
}
Carbon::setTestNow(now()->addMinutes(20));
$declinedAnswer($addCard(), 'The thirtieth failure is still answered');
$pay = fn ($input) => $send('POST', '/extensions/ae-stripe/confirm', $input + ['amount' => 2000, 'save' => false]);
$blocked = $addCard();
$newCard = $pay(['invoice' => $invoice->id, 'confirmation_token' => 'ctoken_new', 'currency' => 'usd']);
same('The shop limit stops Add card and Pay with a new card', [429, 429], [$blocked->getStatusCode(), $newCard->getStatusCode()]);
same('The wait ends one hour after the first failure', 40 * 60, (int) $blocked->headers->get('Retry-After'));
$paused = fn (): array => array_column(array_filter($gateway::needsStaff(), fn (array $row): bool => $row['code'] === 'new_cards_paused'), 'until');
same('Staff see the pause and when it ends', [now()->getTimestamp() + 40 * 60], $paused());
try {
    $gateway->createBillingAgreement($owner);
    throw new RuntimeException('Opening Add card during a wave must stop before setup');
} catch (App\Exceptions\DisplayException $e) {
    same('Opening also gives the card limit refusal', $blocked->getData(true)['message'], $e->getMessage());
}
$reportCheck('evt_wave_late');
same('Only one notice reaches gateway staff for the wave', [$staff->id], array_column(array_slice(notices(), $beforeNotices), 'user_id'));
auth()->login($paid);
config(['settings.mail_must_verify' => true]);
[$setup->metadata->user_id, $setup->customer] = [(string) $paid->id, 'cus_returning'];
$declinedAnswer($addCard(), 'A positive imported paid invoice exempts an unverified customer from both new limits');
$imported->items()->create(['quantity' => 1, 'price' => -20, 'description' => 'Discount']);
same('A paid invoice with lines totalling zero does not lift the pause', 429, $addCard()->getStatusCode());
$partial = $paid->invoices()->create(['currency_code' => 'USD', 'status' => 'pending', 'due_at' => now()]);
$partial->items()->create(['quantity' => 1, 'price' => 20, 'description' => 'Service']);
$partial->transactions()->create(['amount' => 5, 'transaction_id' => 'partial', 'status' => 'succeeded']);
$declinedAnswer($addCard(), 'A successful partial payment lifts the pause even with a balance due');
auth()->login($owner);
config(['settings.mail_must_verify' => false]);
[$setup->metadata->user_id, $setup->customer] = [(string) $owner->id, 'cus_owner'];
$continued = $pay(['intent' => $inFlight->id]);
same('Pay after a bank check can still report the payment in progress', [200, 'processing'],
    [$continued->getStatusCode(), $continued->getData(true)['status'] ?? null]);
Carbon::setTestNow(now()->addMinutes(40));
$declinedAnswer($addCard(), 'The shop reopens at the end of the hour');
Carbon::setTestNow();

// A form opened before verification became required must also stop at confirmation.
Cache::store('array')->flush();
config(['settings.mail_must_verify' => true]);
$before = count($GLOBALS['stripeCalls']);
$confirm = $addCard();
same('An unverified account goes to email verification before Stripe sees a confirmation',
    [409, route('verification.notice'), $before],
    [$confirm->getStatusCode(), $confirm->getData(true)['redirect'] ?? null, count($GLOBALS['stripeCalls'])]);
same('Opening Add card also redirects before creating a setup', [route('verification.notice'), $before],
    [$gateway->createBillingAgreement($owner), count($GLOBALS['stripeCalls'])]);
$service = nativeService();
$declinedAnswer($addCard(), 'An active service still permits a card update');
$service->update(['status' => 'suspended']);
$owner->markEmailAsVerified();
$declinedAnswer($addCard(), 'Verifying the email permits a card update');

// The customer's payment ends: a listener still learns whose it was, a later question does not.
seedCheckoutCommand(nativeInvoice(9984), ['key' => 'throttle_paid', 'intent_id' => 'pi_ended', 'amount_minor' => 2000, 'card' => 'pm_new',
    'by_customer' => true, 'state' => 'sent', 'step' => 1, 'sent_at' => time()]);
$ended = (object) ['id' => 'pi_ended', 'status' => 'succeeded', 'amount_received' => 2000, 'last_payment_error' => null,
    'metadata' => (object) ['invoice_id' => '9984', 'ae_stripe_gateway' => '1', 'ae_stripe_attempt' => 'throttle_paid']];
$ended = (object) ((array) $ended + (array) $checkFailed);
$GLOBALS['stripeHandler'] = fn ($verb, $path, $data) => $path === '/payment_intents/pi_ended' ? $ended : $addCardStripe($verb, $path, $data);
$gateway->webhook(eventRequest($ended));
same('A payment is the customer\'s while its success is saved, and no longer after that', [true, false], [$paying['pi_ended'] ?? null, $isPaying('pi_ended')]);
