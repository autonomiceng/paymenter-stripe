<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native SQL, model events, staff actions and Livewire rendering need the existing in-memory fixture.
use App\Models\Service;
use Illuminate\Support\Facades\{DB, Http};
use Livewire\Livewire;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

$invoke = fn ($method, ...$args) => invoke($gateway, $method, ...$args);
$intent = json_decode(json_encode(['id' => 'pi_followup', 'status' => 'succeeded', 'created' => now()->timestamp, 'customer' => 'cus_fixture', 'payment_method' => 'pm_new',
    'currency' => 'usd', 'amount' => 2000, 'amount_received' => 2000, 'payment_method_options' => ['card' => ['setup_future_usage' => 'off_session']],
    'metadata' => ['invoice_id' => $invoice->id, 'ae_stripe_gateway' => '1', 'ae_stripe_consent' => '1', 'ae_stripe_consent_version' => 'off_session_v3', 'ae_stripe_consent_at' => '1794071700']]));
$notice = fn ($token, $changes = []) => DB::table('ae_stripe_card_notices')->insertGetId($changes + ['token' => $token, 'user_id' => $user->id,
    'invoice_id' => $invoice->id, 'intent_id' => $intent->id, 'created_at' => now()->timestamp, 'state' => 'pending']);
$stored = fn ($id) => ($row = DB::table('ae_stripe_card_notices')->find($id)) ? (array) $row : null;
Http::swap(new Illuminate\Http\Client\Factory); Http::preventStrayRequests();
Http::fake(function ($request) use ($intent, $methods, $assert) {
    $assert(DB::transactionLevel() === 0, 'Changed notice HTTP stays outside owner transactions.');
    $path = parse_url($request->url(), PHP_URL_PATH);
    if (str_starts_with($path, '/v1/payment_intents/')) {
        return str_ends_with($path, '/' . $intent->id) ? Http::response((array) $intent) : Http::response(['error' => ['code' => 'resource_missing']], 404);
    }
    foreach ($methods as $id => $copy) if ($path === '/v1/payment_methods/' . $id . '/detach') return Http::response(['customer' => null] + $copy);
    foreach ($methods as $id => $remote) if ($path === '/v1/payment_methods/' . $id) return Http::response($remote);
    throw new RuntimeException('Unexpected fixture HTTP: ' . $path);
});
$token = str_repeat('b', 32);
if ($case === 'final-render-pcre') {
    // Exercise the real invoice render hook: a callback-only unit cannot prove checkout survives.
    require __DIR__ . '/native-render-failure.php';
    $key = $notice($token); $rendered = null;
    app(\Livewire\EventBus::class)->after('render', function ($component) use (&$rendered) {
        if (!$component instanceof App\Livewire\Invoices\Show) return;
        return function ($html) use (&$rendered) { $rendered = $html; };
    });
    $failure = null;
    try { Livewire::withQueryParams(['saved_notice' => $token])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]); }
    catch (Throwable $e) { $failure = $e; }
    $assert(Paymenter\Extensions\Gateways\AeStripe\Cards\RenderFailure::$hits === 1, 'The extension notice injection actually received the PCRE null result.');
    $assert(!$failure && is_string($rendered) && str_contains($rendered, 'wire:id') && str_contains($rendered, 'showPayModal'), 'A failed notice injection preserves the unpaid invoice and checkout controls.');
    $assert(Http::recorded()->isEmpty() && $invoice->fresh()->status === 'pending' && $stored($key)['state'] === 'pending', 'Render failure neither charges nor consumes the saved-card confirmation.');
} elseif ($case === 'followup-webhook-complete') {
    // A notice storage outage never fails the settled webhook, the notice recovers, and the resent webhook settles nothing twice.
    $key = $notice($token);
    $gateway = new Paymenter\Extensions\Gateways\AeStripe\AeStripe(['stripe_secret_key' => 'rk_test_fixture', 'stripe_webhook_secret' => 'whsec_fixture']);
    $body = json_encode(['api_version' => StripeRequest::API_VERSION, 'type' => 'payment_intent.succeeded', 'data' => ['object' => $intent]]);
    $at = time();
    $signature = 't=' . $at . ',v1=' . hash_hmac('sha256', $at . '.' . $body, 'whsec_fixture');
    $request = Illuminate\Http\Request::create('/', 'POST', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $signature], $body);
    $armed = true;
    DB::listen(function ($query) use (&$armed) {
        if ($armed && str_contains($query->sql, '"ae_stripe_card_notices"')) throw new RuntimeException('Synthetic notice storage outage');
    });
    try { $response = $gateway->webhook($request); } catch (Throwable $e) { $assert(false, 'Notice-only storage failures must not fail a settled webhook.'); }
    $assert($response->getStatusCode() === 200, 'Settled webhook acknowledges notice-only outage.');
    $armed = false;
    invoke($gateway, 'retrySavedMethodNotices');
    $assert(($stored($key)['state'] ?? null) === 'ready', 'The original notice recovers after storage returns.');
    $assert($gateway->webhook($request)->getStatusCode() === 200 && App\Models\InvoiceTransaction::where('transaction_id', $intent->id)->where('status', 'succeeded')->count() === 1, 'Duplicate webhook never duplicates settlement.');
} elseif ($case === 'followup-after-commit-gateway') {
    // A gateway read fails after the order commits: the cart is cleared once, a resubmission adds no order, and the setup
    // completes later.
    $setDefault(); $armed = false; $armedOnce = false; $injected = false;
    $cart = App\Models\Cart::create(['user_id' => $user->id, 'currency_code' => 'USD']);
    $cart->items()->create(['product_id' => $product->id, 'plan_id' => $plan->id, 'quantity' => 1, 'checkout_config' => [], 'config_options' => []]);
    request()->cookies->set('cart', $cart->ulid); Illuminate\Support\Once::flush();
    $page = Livewire::withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('tos', true);
    Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionCommitting::class, function () use (&$armed, &$armedOnce) {
        if (!$armedOnce && DB::transactionLevel() === 1 && App\Models\Order::exists()) $armed = $armedOnce = true;
    });
    DB::listen(function ($query) use (&$armed, &$injected, $user) {
        if (!$armed || $injected || !Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks::holdsUser($user->id)) return;
        if (!str_starts_with($query->sql, 'select') || !str_contains($query->sql, 'extensions') || !in_array('AeStripe', $query->bindings, true)) return;
        $injected = true;
        throw new RuntimeException('Synthetic after-commit gateway outage');
    });
    try { $page->call('checkout'); } catch (Throwable $e) { $assert(false, 'A committed checkout must contain all callback recovery failures.'); }
    $armed = false; $service = Service::firstOrFail();
    $assert($injected, 'The after-commit attempt reaches the gateway failure.');
    $assert(App\Models\Order::count() === 1 && $pending($service) && $cart->items()->count() === 0, 'Committed order clears its cart and retains pending setup after callback outage.');
    Illuminate\Support\Once::flush();
    Livewire::withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('tos', true)->call('checkout');
    $assert(App\Models\Order::count() === 1, 'Resubmission of the cleared cart cannot duplicate an order.');
    invoke($gateway, 'retryAutoPayInheritance'); invoke($gateway, 'retryAutoPayInheritance');
    $assert($service->fresh()->billing_agreement_id === $old->id && !$pending($service), 'Later recovery completes the committed setup once.');
} elseif ($case === 'followup-retention') {
    $receipt = seedCardSave($user, $intent->payment_method, ['source' => $intent->id]);
    foreach (['pending', 'ready', 'shown'] as $index => $state) {
        $notice(str_repeat((string) ($index + 1), 32), ['state' => $state, 'created_at' => now()->subDays(31)->timestamp, 'message' => 'Saved.', 'incoming' => $intent->payment_method]);
    }
    $live = $notice($token, ['created_at' => now()->subDays(29)->timestamp]);
    $invoke('pruneSavedMethodNotices');
    $assert((bool) DB::table('ae_stripe_card_saves')->where('id', $receipt)->value('notice_consumed'), 'Pruning preserves payment/consent receipts and prevents replay revival.');
    $assert(DB::table('ae_stripe_card_notices')->count() === 1 && $stored($live) !== null, 'Retention removes abandoned pending and ready notices while preserving recoverable work.');
} elseif ($case === 'followup-ineligible') {
    // A subscription that pays the service retires its pending Auto Pay request before a card is bound.
    $setDefault(); $service = $createWaiting();
    $assert($pending($service), 'Fixture has pending work.');
    $service->update(['subscription_id' => 'sub_existing']);
    $invoke('retryAutoPayInheritance');
    $assert(!$pending($service) && $service->fresh()->billing_agreement_id === null, 'A service a subscription pays gets no Auto Pay card.');
} else throw new RuntimeException('Unknown follow-up case');
echo "PASS: $checks pending follow-up checks ($case, $theme)\n";
