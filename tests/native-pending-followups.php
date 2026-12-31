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
$intent = StripeHttp::withCharge($intent);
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
} elseif (str_starts_with($case, 'followup-webhook')) {
    // complete: a notice storage outage never fails the settled webhook, the notice recovers, and the resent webhook settles
    // nothing twice. save-failure: Stripe fails while the settled payment's card is saved, and the resent webhook finishes it.
    $key = $notice($token);
    $gateway = new Paymenter\Extensions\Gateways\AeStripe\AeStripe(['stripe_secret_key' => 'rk_test_fixture', 'stripe_webhook_secret' => 'whsec_fixture']);
    $body = json_encode(['api_version' => StripeRequest::API_VERSION, 'type' => 'payment_intent.succeeded', 'data' => ['object' => $intent]]);
    $at = time();
    $signature = 't=' . $at . ',v1=' . hash_hmac('sha256', $at . '.' . $body, 'whsec_fixture');
    $request = Illuminate\Http\Request::create('/', 'POST', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $signature], $body);
    if ($case === 'followup-webhook-save-failure') {
        $factory = Http::getFacadeRoot(); Http::swap(new Illuminate\Http\Client\Factory); Http::preventStrayRequests();
        Http::fake(function () use ($assert) { $assert(DB::transactionLevel() === 0, 'Failed saving HTTP is outside owner transactions.'); return Http::response(['error' => ['code' => 'api_error']], 503); });
        $failed = false;
        try { $gateway->webhook($request); } catch (Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException $e) { $failed = $e->error->status === 503; }
        $assert($failed, 'An actual transient saving failure remains retryable by the webhook sender.');
        Http::swap($factory);
        $assert($gateway->webhook($request)->getStatusCode() === 200 && App\Models\InvoiceTransaction::where('transaction_id', $intent->id)->where('status', 'succeeded')->count() === 1, 'Retried saving completes without another settlement.');
        $assert($stored($key)['state'] === 'ready', 'Recovered saving finishes the original tab destination.');
        echo "PASS: $checks pending follow-up checks ($case, $theme)\n"; return;
    }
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
} elseif (str_starts_with($case, 'followup-after-commit')) {
    $setDefault(); $armed = false; $armedOnce = false;
    // gateway: the gateway lookup fails; state: the service write fails after the order committed.
    $failure = substr($case, strlen('followup-after-commit-'));
    $injected = false;
    $cart = App\Models\Cart::create(['user_id' => $user->id, 'currency_code' => 'USD']);
    $cart->items()->create(['product_id' => $product->id, 'plan_id' => $plan->id, 'quantity' => 1, 'checkout_config' => [], 'config_options' => []]);
    request()->cookies->set('cart', $cart->ulid); Illuminate\Support\Once::flush();
    $page = Livewire::withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('tos', true);
    Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionCommitting::class, function () use (&$armed, &$armedOnce) {
        if (!$armedOnce && DB::transactionLevel() === 1 && App\Models\Order::exists()) $armed = $armedOnce = true;
    });
    DB::listen(function ($query) use (&$armed, &$injected, $failure, $user) {
        if (!$armed || $injected || !Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks::holdsUser($user->id)) return;
        $gatewayFault = str_starts_with($query->sql, 'select') && str_contains($query->sql, 'extensions') && in_array('AeStripe', $query->bindings, true);
        $stateFault = str_starts_with($query->sql, 'update "services"') && str_contains($query->sql, '"billing_agreement_id"');
        if ($failure === 'gateway' ? !$gatewayFault : !$stateFault) return;
        $injected = true;
        throw new RuntimeException('Synthetic after-commit ' . $failure . ' outage');
    });
    try { $page->call('checkout'); } catch (Throwable $e) { $assert(false, 'A committed checkout must contain all callback recovery failures.'); }
    $armed = false; $service = Service::firstOrFail();
    $assert($injected, 'The after-commit attempt reaches the selected failure.');
    $assert(App\Models\Order::count() === 1 && $pending($service) && $cart->items()->count() === 0, 'Committed order clears its cart and retains pending setup after callback outage.');
    Illuminate\Support\Once::flush();
    Livewire::withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('tos', true)->call('checkout');
    $assert(App\Models\Order::count() === 1, 'Resubmission of the cleared cart cannot duplicate an order.');
    invoke($gateway, 'retryAutoPayInheritance'); invoke($gateway, 'retryAutoPayInheritance');
    $assert($service->fresh()->billing_agreement_id === $old->id && !$pending($service), 'Later recovery completes the committed setup once.');
} elseif ($case === 'followup-staff-race') {
    $setDefault(); $service = $createWaiting(['expires_at' => now()->addWeek()]);
    $role = App\Models\Role::create(['name' => 'Staff', 'permissions' => ['*']]);
    $user->update(['role_id' => $role->id]); $user->unsetRelation('role');
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    $page = Livewire::test(App\Admin\Resources\ServiceResource\Pages\EditService::class, ['record' => $service->id]);
    $otherGateway = App\Models\Gateway::create(['name' => 'Other', 'extension' => 'Other', 'type' => 'gateway', 'enabled' => true]);
    $selected = App\Models\BillingAgreement::create(['user_id' => $user->id, 'gateway_id' => $otherGateway->id, 'name' => 'Other method', 'type' => 'card', 'external_reference' => 'foreign']);
    $field = $page->instance()->form->getComponentByStatePath('billing_agreement_id');
    $action = array_values(array_filter($field->getHintActions(), fn ($a) => $a->getName() === 'aeStripeAutoPayOff'))[0];
    // The real editor action was loaded before a second staff save committed a new choice.
    DB::table('services')->where('id', $service->id)->update(['billing_agreement_id' => $selected->id]);
    $status = 200;
    try { $action->evaluate($action->getActionFunction(), ['livewire' => $page->instance()]); }
    catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { $status = $e->getStatusCode(); }
    $assert($status === 409 && $service->fresh()->billing_agreement_id === $selected->id, 'Staff opt-out preserves a concurrent other-gateway selection and requests refresh: ' . json_encode([$status, $service->fresh()->billing_agreement_id]));
} elseif (in_array($case, ['followup-contention', 'followup-malformed', 'followup-transfer', 'followup-transfer-rollback'], true) || str_starts_with($case, 'followup-ineligible-')) {
    // Pending work the scheduler rechecks: a busy save lock, a service that stopped qualifying, a row naming another owner,
    // and an ownership change that rolls back or fails after its first write.
    $setDefault(); $service = $createWaiting();
    $assert($pending($service), 'Fixture has pending work.');
    if ($case === 'followup-contention') {
        $lock = Illuminate\Support\Facades\Cache::lock('ae-stripe-save-method-' . $user->id, 600); $lock->get();
        try { invoke($gateway, 'retryAutoPayInheritance'); } finally { $lock->release(); }
        $assert($service->fresh()->billing_agreement_id === $old->id, 'The scheduler can link while the cache lock is busy.');
    } elseif (str_starts_with($case, 'followup-ineligible-')) {
        $change = substr($case, strlen('followup-ineligible-'));
        if ($change === 'off') $gateway->saveAutoPayDefault(Illuminate\Http\Request::create('/', 'POST', ['enabled' => false]));
        elseif ($change === 'removed') $old->delete();
        elseif ($change === 'cancelled') $service->update(['status' => Service::STATUS_CANCELLED]);
        else $service->update(['plan_id' => $product->plans()->create(['name' => 'Once', 'type' => 'one-time'])->id]);
        $invoice->items()->first()->update(['reference_type' => Service::class, 'reference_id' => $service->id]);
        invoke($gateway, 'retryAutoPayInheritance');
        foreach ([App\Livewire\Services\Show::class => ['service' => $service->fresh()], App\Livewire\Invoices\Show::class => ['invoice' => $invoice->fresh()]] as $class => $parameters) {
            $assert(!$delivered(Livewire::test($class, $parameters)), 'Ineligible services show no setup warning.');
        }
        $assert(!$pending($service) && !$service->fresh()->billing_agreement_id, 'A request is retired when the service no longer qualifies.');
    } elseif ($case === 'followup-malformed') {
        $healthy = $createWaiting();
        $invoice->items()->first()->update(['reference_type' => Service::class, 'reference_id' => $service->id]);
        $invoice->items()->create(['quantity' => 1, 'price' => 20, 'description' => 'Healthy service', 'reference_type' => Service::class, 'reference_id' => $healthy->id]);
        // A typed row cannot be malformed; the one invalid row it can hold names another owner.
        DB::table('ae_stripe_auto_pay_pending')->where('service_id', $service->id)->update(['user_id' => App\Models\User::create(['email' => 'other@example.com', 'password' => 'synthetic'])->id]);
        try { $page = Livewire::test(App\Livewire\Services\Show::class, ['service' => $service->fresh()]); }
        catch (Throwable $e) { $assert(false, 'Invalid pending work must not break customer pages.'); }
        $assert(!$delivered($page), 'Invalid pending work produces no misleading pending instruction.');
        $page = Livewire::test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
        $assert(count($delivered($page)) === 1, 'Invalid pending work cannot hide a healthy invoice service.');
        // Measure just the notice hook on the same invoice with three and then thirty recurring services.
        $reads = [];
        for ($n = 3; $n <= 30; ++$n) {
            $invoice->items()->create(['quantity' => 1, 'price' => 20, 'description' => 'Waiting service',
                'reference_type' => Service::class, 'reference_id' => $createWaiting()->id]);
            if ($n !== 3 && $n !== 30) continue;
            DB::flushQueryLog(); DB::enableQueryLog();
            try {
                $invoke('deliverAutoPayPendingNotice', $page->instance());
                $reads[$n] = count(DB::getQueryLog());
            } finally { DB::disableQueryLog(); }
        }
        $assert($reads[3] === $reads[30], 'Pending notice reads stay constant as services grow: ' . json_encode($reads));
        invoke($gateway, 'retryAutoPayInheritance');
        $assert($service->fresh()->billing_agreement_id === null && $healthy->fresh()->billing_agreement_id === $old->id, 'Invalid pending work never authorizes binding; healthy work still completes.');
    } else {
        $otherUser = App\Models\User::create(['email' => 'other@example.com', 'password' => 'synthetic']);
        if ($case === 'followup-transfer-rollback') {
            try { DB::transaction(function () use ($service, $otherUser) { $service->update(['user_id' => $otherUser->id]); throw new RuntimeException('Rollback'); }); } catch (RuntimeException $e) {}
            $assert($service->fresh()->user_id === $user->id && $pending($service), 'Rolled-back transfer preserves original owner and pending work together.');
            invoke($gateway, 'retryAutoPayInheritance'); $assert($service->fresh()->billing_agreement_id === $old->id, 'Original consent remains usable after rollback.');
        } else {
            $interrupted = false;
            DB::listen(function ($query) use (&$interrupted) {
                if ($interrupted || !str_starts_with($query->sql, 'update "services"') || !str_contains($query->sql, '"user_id"')) return;
                $interrupted = true; throw new RuntimeException('Synthetic interruption after owner SQL');
            });
            try { $service->update(['user_id' => $otherUser->id]); } catch (RuntimeException $e) {}
            $service->refresh()->update(['user_id' => $user->id]); invoke($gateway, 'retryAutoPayInheritance');
            $assert($interrupted && $service->fresh()->billing_agreement_id === null, 'Interrupted ownership round trip cannot revive old work.');
        }
    }
} elseif ($case === 'final-transfer-race' || $case === 'final-transfer-order') {
    $setDefault(); $service = $createWaiting();
    $otherUser = App\Models\User::create(['email' => 'other@example.com', 'password' => 'synthetic']);
    $fired = false; $order = [];
    DB::listen(function ($query) use (&$fired, &$order, $case, $service) {
        if (str_starts_with($query->sql, 'select * from "users"')) $order[] = 'user';
        if (str_starts_with($query->sql, 'select * from "services"')) $order[] = 'service';
        if ($fired || !str_starts_with($query->sql, 'select * from "ae_stripe_auto_pay_pending"')) return;
        $order[] = 'pending'; $fired = true;
        if ($case === 'final-transfer-race') DB::table('ae_stripe_auto_pay_pending')->where('service_id', $service->id)->update(['consent_generation' => 1]);
    });
    $refused = false;
    try { $service->update(['user_id' => $otherUser->id]); } catch (Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException $e) { $refused = true; }
    if ($case === 'final-transfer-race') {
        $assert($fired && $refused && $service->fresh()->user_id === $user->id, 'A missed pending cancellation refuses the ownership write.');
        $service->refresh()->update(['user_id' => $otherUser->id]);
    } else $assert(array_slice($order, 0, 3) === ['user', 'service', 'pending'], 'Transfer invalidation locks user then service then pending work.');
    $service->refresh()->update(['user_id' => $user->id]); invoke($gateway, 'retryAutoPayInheritance');
    $assert($service->fresh()->billing_agreement_id === null && !$pending($service), 'A retry race cannot restore old pending consent after an ownership round trip.');
} elseif ($case === 'followup-queue-outage-503') {
    // Stripe answers 503 for two days: a consented save one try from its cap keeps its count and waits, the queue does
    // not fan out, and the restored provider finishes the original save.
    [$error, $requests, $clock] = [503, [], Illuminate\Support\Carbon::getTestNow()];
    Http::swap(new Illuminate\Http\Client\Factory); Http::preventStrayRequests();
    Http::fake(function ($request) use (&$requests, &$error, $intent, $methods) {
        $path = parse_url($request->url(), PHP_URL_PATH); $requests[] = $path;
        if (str_starts_with($path, '/v1/payment_intents/')) {
            if (str_ends_with($path, '/' . $intent->id)) return Http::response((array) $intent);
            return $error === 'restored' ? Http::response(array_replace((array) $intent, ['id' => basename($path)]))
                : Http::response(['error' => ['code' => 'resource_missing']], $error);
        }
        foreach ($methods as $id => $copy) if ($path === '/v1/payment_methods/' . $id . '/detach') return Http::response(['customer' => null] + $copy);
        foreach ($methods as $id => $remote) if ($path === '/v1/payment_methods/' . $id) return Http::response($remote);
        throw new RuntimeException('Unexpected fixture HTTP: ' . $path);
    });
    $first = $notice(str_repeat('a', 32), ['intent_id' => 'pi_missing', 'attempts' => 19]);
    $key = $notice($token);
    try {
        $invoke('retrySavedMethodNotices');
        $assert(count($requests) === 1 && $stored($key)['state'] === 'pending', 'Global access/outage failure backs off without fanning out across the queue.');
        for ($i = 0; $i < 22; ++$i) {
            $state = $stored($first);
            $assert($state['state'] === 'pending' && $state['attempts'] === 19 && $state['retry_at'] > now()->timestamp, 'Provider outages preserve the near-cap attempt count and pending confirmation.');
            Illuminate\Support\Carbon::setTestNow(now()->addHours(2)); $invoke('retrySavedMethodNotices');
        }
        $error = 'restored'; Illuminate\Support\Carbon::setTestNow(now()->addHours(2)); $invoke('retrySavedMethodNotices');
        $assert($stored($first)['state'] === 'ready' && $stored($key)['state'] === 'ready', 'Restored provider access completes a near-cap consented save.');
    } finally { Illuminate\Support\Carbon::setTestNow($clock); }
} elseif ($case === 'followup-retention') {
    $receipt = seedCardSave($user, $intent->payment_method, ['source' => $intent->id]);
    foreach (['pending', 'ready', 'shown'] as $index => $state) {
        $notice(str_repeat((string) ($index + 1), 32), ['state' => $state, 'created_at' => now()->subDays(31)->timestamp, 'message' => 'Saved.', 'incoming' => $intent->payment_method]);
    }
    $live = $notice($token, ['created_at' => now()->subDays(29)->timestamp]);
    $invoke('pruneSavedMethodNotices');
    $assert((bool) DB::table('ae_stripe_card_saves')->where('id', $receipt)->value('notice_consumed'), 'Pruning preserves payment/consent receipts and prevents replay revival.');
    $assert(DB::table('ae_stripe_card_notices')->count() === 1 && $stored($live) !== null, 'Retention removes abandoned pending and ready notices while preserving recoverable work.');
    // A subscription that pays the service retires its pending Auto Pay request before a card is bound.
    $setDefault(); $service = $createWaiting();
    $assert($pending($service), 'Fixture has pending work.');
    $service->update(['subscription_id' => 'sub_existing']);
    $invoke('retryAutoPayInheritance');
    $assert(!$pending($service) && $service->fresh()->billing_agreement_id === null, 'A service a subscription pays gets no Auto Pay card.');
} else throw new RuntimeException('Unknown follow-up case');
echo "PASS: $checks pending follow-up checks ($case, $theme)\n";
