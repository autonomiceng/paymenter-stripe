<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native events, checkout transactions and Livewire actions cannot be established by the offline model fakes.
use App\Models\{BillingAgreement, Category, Invoice, Order, Product, Service};
use Illuminate\Support\Facades\{Cache, DB, Http};
use Livewire\Livewire;

$case = getenv('PAY_CHECKOUT_NATIVE');
$category = Category::create(['slug' => 'checkout-fixture', 'name' => 'Fixture']);
$product = Product::create(['category_id' => $category->id, 'name' => 'Fixture', 'slug' => 'checkout-fixture']);
$plan = $product->plans()->create(['name' => 'Monthly', 'type' => 'recurring', 'billing_unit' => 'month', 'billing_period' => 1]);
$plan->prices()->create(['currency_code' => 'USD', 'price' => 20]);
$old = BillingAgreement::create(['user_id' => $user->id, 'gateway_id' => $native->id, 'name' => 'Visa **** 4242', 'type' => 'visa', 'expiry' => '2030-06-30', 'external_reference' => 'pm_old']);
$setDefault = fn () => seedAutoPay($user, $old->id);
$create = fn ($extra = []) => Service::create($extra + ['user_id' => $user->id, 'product_id' => $product->id, 'plan_id' => $plan->id,
    'price' => 20, 'currency_code' => 'USD', 'quantity' => 1, 'status' => 'active']);
$delivered = fn ($page) => array_values(array_filter($page->effects['dispatches'] ?? [], fn ($e) => $e['name'] === 'notify'));
$pending = fn ($service) => DB::table('ae_stripe_auto_pay_pending')->where('service_id', $service->id)->exists();
$whilePaused = function (callable $work) use ($native) {
    $native->update(['enabled' => false]);
    try { return DB::transaction($work); } finally { $native->update(['enabled' => true]); }
};
$createWaiting = fn ($extra = []) => $whilePaused(fn () => $create($extra));
if (str_starts_with($case, 'followup-') || str_starts_with($case, 'final-')) { require __DIR__ . '/native-pending-followups.php'; return; }
if (str_starts_with($case, 'polish-')) { require __DIR__ . '/native-pending-polish.php'; return; }
if (in_array($case, ['transaction', 'checkout', 'pending-removing'], true)) {
    $setDefault();
    if ($case === 'transaction') {
        $service = DB::transaction(function () use ($create, $assert, $pending) {
            $service = $create();
            $assert($service->fresh()->billing_agreement_id === null, 'Inheritance never binds inside the order transaction.');
            $assert($pending($service), 'Pending inheritance is committed with the service.');
            return $service;
        });
        $assert($service->fresh()->billing_agreement_id === $old->id && !$pending($service), 'The after-commit attempt binds and clears pending work.');
        try { DB::transaction(function () use ($create) { $create(); throw new RuntimeException('Rollback fixture'); }); } catch (RuntimeException $e) {}
        $assert(Service::count() === 1, 'Rolled-back checkout leaves neither service nor pending binding.');
    } else {
        $lock = Cache::lock('ae-stripe-save-method-' . $user->id, 600); $lock->get();
        try {
            if ($case === 'checkout') {
                $cart = App\Models\Cart::create(['user_id' => $user->id, 'currency_code' => 'USD']);
                $cart->items()->create(['product_id' => $product->id, 'plan_id' => $plan->id, 'quantity' => 1, 'checkout_config' => [], 'config_options' => []]);
                request()->cookies->set('cart', $cart->ulid); Illuminate\Support\Once::flush();
                $page = Livewire::withCookies(['cart' => $cart->ulid])->test(App\Livewire\Cart::class)->set('tos', true)->call('checkout');
                $assert(Order::count() === 1 && Service::count() === 1, 'The real checkout commits the order while the saved-card lock is busy: ' . json_encode($delivered($page)));
                $service = Service::firstOrFail();
                $assert($service->billing_agreement_id === $old->id && !$pending($service), 'Checkout links the account card despite the busy cache lock.');
            } else {
                seedCardMethod($user, $old->external_reference, $methods[$old->external_reference]['customer'], $native->id,
                    ['removing' => $old->external_reference]);
                $service = DB::transaction(fn () => $create());
                $assert($pending($service) && !$service->fresh()->billing_agreement_id, 'An order commits while the account card is being removed.');
            }
        } finally { $lock->release(); }
        if ($case === 'pending-removing') {
            invoke($gateway, 'autoPayCardRemoved', $user, $old->id);
            invoke($gateway, 'retryAutoPayInheritance');
            $assert(!$pending($service) && !$service->fresh()->billing_agreement_id, 'Confirmed removal retires the request.');
        }
    }
} elseif ($case === 'pending-survivor') {
    $new = BillingAgreement::create(['user_id' => $user->id, 'gateway_id' => $native->id, 'name' => 'Visa **** 4242', 'type' => 'visa', 'expiry' => '2030-06-30', 'external_reference' => 'pm_new']);
    seedAutoPay($user, $new->id);
    $methods['pm_new']['customer'] = null;
    seedReservation($user, 'pm_new', 'cus_fixture', $native->id, 'pm_old');
    $service = DB::transaction(fn () => $create());
    $assert($pending($service) && !$service->fresh()->billing_agreement_id, 'The reserved card waits for reconciliation.');
    $assert($gateway->deduplicateCards(true, fn ($line) => null) === 0, 'Interrupted cleanup moves the same consent to its verified survivor.');
    invoke($gateway, 'retryAutoPayInheritance');
    $assert($service->fresh()->billing_agreement_id === $old->id && !$pending($service), 'Pending inheritance follows the verified survivor without losing the original consent.');
} elseif ($case === 'pending-reserved') {
    $setDefault();
    seedReservation($user, 'pm_old', 'cus_fixture', $native->id, 'pm_other');
    $service = DB::transaction(fn () => $create());
    invoke($gateway, 'retryAutoPayInheritance');
    $assert($pending($service) && $service->fresh()->billing_agreement_id === null, 'A reserved card leaves inheritance pending even after the cache lock is free.');
    DB::table('ae_stripe_card_reservations')->where('user_id', $user->id)->where('reference', 'pm_old')->delete();
    invoke($gateway, 'retryAutoPayInheritance');
    $assert(!$pending($service) && $service->fresh()->billing_agreement_id === $old->id, 'Resolved reservation lets pending inheritance finish.');
} elseif (str_starts_with($case, 'paused-create-')) {
    // A service ordered during a pause or while bundled Stripe is installed, even disabled, waits for AE Stripe card payments.
    $missing = preg_match('/-(noconsent|nocard)$/', $case, $match) ? $match[1] : null;
    if ($missing !== 'noconsent') $setDefault();
    if ($missing === 'nocard') $old->delete();
    $bundled = str_contains($case, 'bundled') ? App\Models\Gateway::create(['name' => 'Stripe', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => false]) : null;
    $pause = fn () => $bundled ? $bundled->restore() : $native->update(['enabled' => false]);
    $resume = fn () => $bundled ? $bundled->delete() : $native->update(['enabled' => true]);
    $binds = 0;
    Service::updated(function ($service) use (&$binds) { if ($service->wasChanged('billing_agreement_id') && $service->billing_agreement_id) ++$binds; });
    $notices = fn ($page) => array_filter($delivered($page), fn ($e) => str_contains($e['params'][0]['message'] ?? '', 'Auto Pay setup'));
    $pause();
    $service = DB::transaction(fn () => $create());
    invoke($gateway, 'retryAutoPayInheritance'); invoke($gateway, 'retryAutoPayInheritance');
    $assert($service->fresh()->billing_agreement_id === null, 'Nothing is linked while card payments are paused.');
    if ($missing) {
        $assert(!$pending($service), 'Without consent or a card no pending setup is recorded.');
        $resume(); invoke($gateway, 'retryAutoPayInheritance');
        $assert($service->fresh()->billing_agreement_id === null && $binds === 0, 'Resume links nothing without consent or a card.');
    } else {
        $assert($pending($service), 'A service ordered while paused keeps pending Auto Pay setup.');
        $invoice->items()->first()->update(['reference_type' => Service::class, 'reference_id' => $service->id]);
        foreach ([Livewire::test(App\Livewire\Services\Show::class, ['service' => $service->fresh()]), Livewire::test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()])] as $page) {
            $shown = array_values($notices($page));
            $assert(count($shown) === 1 && $shown[0]['params'][0]['type'] === 'warning', 'Service and invoice each warn once about paused setup.');
        }
        $resume();
        invoke($gateway, 'retryAutoPayInheritance'); invoke($gateway, 'retryAutoPayInheritance');
        $assert($service->fresh()->billing_agreement_id === $old->id && !$pending($service) && $binds === 1, 'Resume links the service exactly once: ' . $binds);
        $assert(!$notices(Livewire::test(App\Livewire\Services\Show::class, ['service' => $service->fresh()])), 'The notice ends once Auto Pay is linked.');
        $pause(); invoke($gateway, 'retryAutoPayInheritance'); $resume();
        invoke($gateway, 'retryAutoPayInheritance'); invoke($gateway, 'retryAutoPayInheritance');
        $assert($service->fresh()->billing_agreement_id === $old->id && $binds === 1, 'A repeated resume does not link again.');
    }
    $assert(Http::recorded()->isEmpty() && App\Models\InvoiceTransaction::count() === 0, 'Linking makes no provider request and no charge.');
} elseif (str_starts_with($case, 'pending-')) {
    $setDefault();
    $service = $createWaiting();
    $assert($pending($service), 'The fixture has durable pending work.');
    if ($case === 'pending-off') $gateway->saveAutoPayDefault(Illuminate\Http\Request::create('/', 'POST', ['enabled' => false]));
    elseif ($case === 'pending-removed') $old->delete();
    elseif ($case === 'pending-clear') Livewire::test(App\Livewire\Services\Show::class, ['service' => $service->fresh()])->call('clearBillingAgreement');
    elseif ($case === 'pending-subscription') $service->update(['subscription_id' => 'sub_existing']);
    elseif ($case === 'pending-owner') { $otherUser = App\Models\User::create(['email' => 'other@example.com', 'password' => 'synthetic']); $service->update(['user_id' => $otherUser->id]); }
    else throw new RuntimeException('Unknown pending case');
    if (in_array($case, ['pending-off', 'pending-clear'], true)) $assert(!$pending($service), 'Explicit opt-out cancels pending work before any worker runs.');
    invoke($gateway, 'retryAutoPayInheritance');
    $assert($service->fresh()->billing_agreement_id === null && !$pending($service), 'Pending retry never overrides later consent, ownership, removal, subscription or service opt-out.');
} elseif ($case === 'removal-partial') {
    $service = $create(['billing_agreement_id' => $old->id]);
    $setDefault();
    $new = BillingAgreement::create(['user_id' => $user->id, 'gateway_id' => $native->id, 'name' => 'Visa **** 4242', 'type' => 'visa', 'expiry' => '2030-06-30', 'external_reference' => 'pm_new']);
    Http::swap(new Illuminate\Http\Client\Factory); Http::preventStrayRequests();
    Http::fake(function ($request) use (&$methods, $assert) {
        $assert(DB::transactionLevel() === 0, 'Native removal HTTP stays outside transactions.');
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/v1/payment_methods/pm_new/detach') return Http::response(['error' => ['code' => 'api_error']], 503);
        foreach ($methods as $id => &$method) {
            if ($path === '/v1/payment_methods/' . $id . '/detach') $method['customer'] = null;
            elseif ($path !== '/v1/payment_methods/' . $id) continue;
            return Http::response($method);
        }
        throw new RuntimeException('Unexpected native removal request.');
    });
    $assert(!$gateway->cancelBillingAgreement($new), 'Native partial removal retains failure.');
    $assert($old->fresh()->trashed() && !$new->fresh()->trashed() && $service->fresh()->billing_agreement_id === null,
        'Native partial failure reconciles the detached copy and its real service link.');
    $assert($gateway->autoPayDefault($user) === null, 'Native partial failure clears the detached account default.');
} elseif ($case === 'subscription' || $case === 'invoice-success') {
    $service = $create($case === 'subscription' ? ['subscription_id' => 'sub_existing'] : []);
    $invoice->items()->first()->update(['reference_type' => Service::class, 'reference_id' => $service->id]);
    if ($case === 'subscription') {
        $page = Livewire::test(App\Livewire\Services\Show::class, ['service' => $service->fresh()])->set('selectedMethod', $old->ulid)->call('updateBillingAgreement');
        $assert($service->fresh()->billing_agreement_id === null, 'A Stripe-subscription service rejects a local-only card selection.');
        $assert((bool) array_filter($delivered($page), fn ($e) => str_contains($e['params'][0]['message'] ?? '', 'subscription')), 'Subscription selection explains its separate billing method.');
    }
    // A real native action must reach payment exactly once; fake the extension debit boundary only.
    $payments = 0;
    Http::swap(new Illuminate\Http\Client\Factory); Http::preventStrayRequests();
    Http::fake(function ($request) use (&$payments) {
        if (str_ends_with($request->url(), '/payment_intents')) { ++$payments; return Http::response(['error' => ['message' => 'Synthetic payment continuation']], 503); }
        throw new RuntimeException('Unexpected native invoice request: ' . parse_url($request->url(), PHP_URL_PATH));
    });
    $page = Livewire::test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()])->set('selectedMethod', $old->ulid)->set('setAsDefault', true)->call('processPayment');
    $assert($service->fresh()->billing_agreement_id === ($case === 'subscription' ? null : $old->id), 'Invoice default selection binds only ordinary recurring services.');
    $assert($payments === 1, 'Native invoice payment continues exactly once after default selection.');
    $assert((bool) DB::table('ae_stripe_attempts')->where('invoice_id', $invoice->id)->value('by_customer'), 'Invoice Pay records a customer payment even when setting a default.');
    $page->assertSet('setAsDefault', false);
} elseif (str_starts_with($case, 'notice-')) {
    $intent = json_decode(json_encode(['id' => 'pi_notice', 'customer' => 'cus_fixture', 'payment_method' => 'pm_new',
        'payment_method_options' => ['card' => ['setup_future_usage' => 'off_session']],
        'metadata' => ['invoice_id' => $invoice->id, 'ae_stripe_gateway' => '1', 'ae_stripe_consent' => '1', 'ae_stripe_consent_version' => 'off_session_v3', 'ae_stripe_consent_at' => '1794071700']]));
    $token = invoke($gateway, 'saveConsentedMethod', $intent, str_repeat('a', 32));
    $sessionSnapshot = session()->all();
    if ($case === 'notice-tab') {
        request()->query->remove('saved_notice');
        $poll = Livewire::test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
        $assert(!$delivered($poll), 'Another tab polling the same invoice cannot consume checkout confirmation.');
    }
    request()->query->set('saved_notice', $token ?? str_repeat('a', 32));
    if ($case === 'notice-failure') {
        $broken = new class extends App\Livewire\Invoices\Show {
            public function notify($message, $type = 'success', $redirect = false) { throw new RuntimeException('Synthetic delivery failure'); }
        };
        $broken->invoice = $invoice;
        try { invoke($gateway, 'deliverSavedMethodNotice', $broken); throw new RuntimeException('Expected delivery failure'); }
        catch (RuntimeException $e) { $assert($e->getMessage() === 'Synthetic delivery failure', 'Notice delivery failure is observable.'); }
        $assert(DB::table('ae_stripe_card_notices')->where('token', $token)->value('state') === 'ready', 'Failed delivery rolls back its claim so the same tab can retry.');
    }
    if ($case === 'notice-guards') {
        $account = Livewire::test(App\Livewire\Client\PaymentMethods::class);
        $assert(!$delivered($account), 'A non-invoice component leaves checkout confirmation pending.');
        $foreign = new Invoice(['user_id' => 999, 'currency_code' => 'USD', 'due_at' => now()->addWeek(), 'status' => 'pending']);
        // Invoke only the guard so native invoice routing does not reject ownership before it runs.
        $component = new App\Livewire\Invoices\Show; $component->invoice = $foreign;
        invoke($gateway, 'deliverSavedMethodNotice', $component);
        $original = DB::table('ae_stripe_card_notices')->first();
        $assert($original?->state === 'ready', 'Foreign invoice delivery does not consume the intended notice.');
        DB::table('ae_stripe_card_notices')->where('id', $original->id)->update(['user_id' => 999]);
        $page = Livewire::withQueryParams(['saved_notice' => $token ?? str_repeat('a', 32)])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
        $assert(!$delivered($page) && DB::table('ae_stripe_card_notices')->find($original->id)->state === 'ready', 'A mismatched notice user cannot receive confirmation.');
        DB::table('ae_stripe_card_notices')->where('id', $original->id)->update(['user_id' => $original->user_id]);
    }
    $page = Livewire::withQueryParams(['saved_notice' => $token ?? str_repeat('a', 32)])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
    $assert(count($delivered($page)) === 1, 'The checkout destination claims and delivers its confirmation.');
    session()->replace($sessionSnapshot);
    $page = Livewire::withQueryParams(['saved_notice' => $token ?? str_repeat('a', 32)])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
    $assert(!$delivered($page), 'Two requests with the same loaded session cannot deliver one notice twice.');
    invoke($gateway, 'saveConsentedMethod', $intent, $token);
    $page = Livewire::withQueryParams(['saved_notice' => $token ?? str_repeat('a', 32)])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
    $assert(!$delivered($page), 'Repeated confirmation with the same checkout token cannot restore a consumed notice.');
} elseif (str_starts_with($case, 'restricted-')) {
    // A host's AccountPolicy limits the account to one-time payments: on, each fresh save, setup, Auto Pay on and saved-card
    // charge is refused with its words before any Stripe request; off, none of them is. restricted-late closes the account
    // mid-save in the user row, which a host policy may read.
    $on = !in_array($case, ['restricted-off', 'restricted-late'], true);
    app()->instance(Paymenter\Extensions\Gateways\AeStripe\Contracts\AccountPolicy::class, new class(function ($user) use (&$on) { return $on || $user->last_name === 'Closed'; }) implements Paymenter\Extensions\Gateways\AeStripe\Contracts\AccountPolicy {
        public function __construct(private Closure $on) {}
        public function oneTimeOnly(App\Models\User $user): bool { return ($this->on)($user); }
    });
    $rules = Paymenter\Extensions\Gateways\AeStripe\Payments\Rules::class;
    $post = fn ($input) => Illuminate\Http\Request::create('/', 'POST', $input, server: ['HTTP_ACCEPT' => 'application/json']);
    $refusal = function (callable $act) {
        try { $result = $act(); } catch (Throwable $e) { return $e->getMessage(); }
        return is_array($result) ? $result['message'] ?? null : ($result instanceof Illuminate\Http\JsonResponse ? $result->getData(true)['message'] ?? null : null);
    };
    if (in_array($case, ['restricted-on', 'restricted-off'], true)) {
        $consent = $gateway->autoPayConsent()['version'];
        $words = [
            [$rules::ONE_TIME_ONLY, fn () => $gateway->createBillingAgreement($user)],
            [$rules::ONE_TIME_ONLY, fn () => $gateway->confirmSetup($post(['intent' => $setupId, 'confirmation_token' => 'ctoken_fixture', 'consent' => true, 'version' => 'off_session_v3']))],
            [$rules::ONE_TIME_PAYMENT, fn () => $gateway->confirmPayment($post(['invoice' => $invoice->id, 'confirmation_token' => 'ctoken_fixture',
                'amount' => 2000, 'currency' => 'usd', 'save' => true]))],
            [$rules::ONE_TIME_PAYMENT, fn () => $gateway->chargeAccepted($invoice, 20, $old)],
            [$rules::ONE_TIME_ONLY, fn () => $gateway->turnOnAutoPayAndPay($user, $old, [[$invoice, '20']], $consent)],
            [$rules::ONE_TIME_ONLY, fn () => $gateway->saveAutoPayDefault($post(['enabled' => true, 'agreement_id' => $old->id, 'consent' => true, 'version' => $consent]))],
        ];
        $assert(invoke($gateway, 'autoPayOffered', $user) === !$on, 'The pay dialog offers Auto Pay only with the policy off.');
        foreach ($words as $index => [$expected, $act]) {
            $message = $refusal($act);
            $assert($on ? $message === $expected : $message !== $expected, "Policy refusal $index: " . $message);
        }
        $assert(Http::recorded()->isEmpty() === $on, 'Refusals come before any Stripe request.');
        $gateway->setupAgreement(Illuminate\Http\Request::create('/', 'GET', ['setup_intent' => $setupId]));
        // pm_new is the same card as pm_old, so a save keeps pm_old with the new expiry.
        $assert(DB::table('ae_stripe_card_saves')->whereNotNull('kept')->exists() === !$on && session('notification.type') === ($on ? 'danger' : 'success'),
            'An Add card return saves the card only with the policy off.');
        $assert(($gateway->autoPayDefault($user) === null) === $on, 'Auto Pay turns on only with the policy off.');
    } elseif ($case === 'restricted-renewal') {
        // A waiting renewal retry is automatic, so the policy stops it before Stripe; a customer's saved-card payment sent
        // earlier on another invoice still posts once through recovery.
        $service = $create(['billing_agreement_id' => $old->id, 'expires_at' => $invoice->due_at]);
        $invoice->items()->first()->update(['reference_type' => Service::class, 'reference_id' => $service->id]);
        seedRenewalSchedule($invoice, ['state' => Paymenter\Extensions\Gateways\AeStripe\Payments\RenewalState::Waiting, 'due_at' => time() - 60,
            'retries' => 0, 'cutoff' => $invoice->due_at->format('Y-m-d'), 'agreement_id' => $old->id,
            'authority' => ['services' => [$service->id], 'generation' => $gateway->autoPayGeneration($user)]]);
        $started = ['id' => 'pi_started', 'status' => 'succeeded', 'customer' => 'cus_fixture', 'payment_method' => 'pm_old', 'confirmation_method' => 'manual',
            'currency' => 'usd', 'amount' => 2000, 'amount_received' => 2000, 'metadata' => ['invoice_id' => $other->id, 'ae_stripe_gateway' => '1', 'ae_stripe_attempt' => 'checkout_started']];
        seedCheckoutCommand($other, ['key' => 'checkout_started', 'intent_id' => 'pi_started', 'agreement_id' => $old->id, 'card' => 'pm_old',
            'amount_minor' => 2000, 'by_customer' => true, 'state' => 'sent', 'step' => 1, 'sent_at' => time() - 700]);
        $sent = [];
        Http::swap(new Illuminate\Http\Client\Factory); Http::preventStrayRequests();
        Http::fake(function ($request) use (&$sent, $started) {
            $sent[] = $request->method() . ' ' . parse_url($request->url(), PHP_URL_PATH);
            return end($sent) === 'GET /v1/payment_intents/pi_started' ? Http::response($started) : Http::response(['error' => ['code' => 'api_error']], 503);
        });
        $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
        $assert(!in_array('POST /v1/payment_intents', $sent, true) && !checkoutCommand($invoice), 'The automatic renewal sends Stripe nothing: ' . json_encode($sent));
        $assert(App\Models\InvoiceTransaction::where('transaction_id', 'pi_started')->where('status', 'succeeded')->count() === 1, 'The payment the customer started posts once.');
    } else {
        // A bank check and an Add card form started before the policy finish after it: the payment settles, and neither keeps a card.
        // restricted-late: the policy takes effect while Stripe checks the new card, so the locked agreement write refuses it.
        $intent = json_decode(json_encode(['id' => 'pi_restricted', 'status' => 'succeeded', 'created' => now()->timestamp, 'customer' => 'cus_fixture',
            'payment_method' => 'pm_pay', 'currency' => 'usd', 'amount' => 2000, 'amount_received' => 2000, 'payment_method_options' => ['card' => ['setup_future_usage' => 'off_session']],
            'metadata' => ['invoice_id' => $invoice->id, 'ae_stripe_gateway' => '1', 'ae_stripe_consent' => '1', 'ae_stripe_consent_version' => 'off_session_v3',
                'ae_stripe_consent_at' => '1794071700'] + invoke($gateway, 'autoPayIntentConsent', $user, true)]));
        $methods['pm_pay'] = ['id' => 'pm_pay'] + $methods['pm_new'];
        $detachDown = true;
        Http::swap(new Illuminate\Http\Client\Factory); Http::preventStrayRequests();
        Http::fake(function ($request) use (&$methods, &$detachDown, $user, $intent, $setup, $setupId) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/v1/payment_methods/pm_new' && $request->method() === 'GET') DB::table('users')->where('id', $user->id)->update(['last_name' => 'Closed']);
            if ($path === '/v1/payment_intents/pi_restricted') return Http::response((array) $intent);
            if ($path === '/v1/setup_intents/' . $setupId) return Http::response($setup);
            if (preg_match('#\A/v1/payment_methods/(pm_\w+)(/detach)?\z#', $path, $match) && isset($methods[$match[1]])) {
                if (isset($match[2]) && $detachDown) return Http::response(['error' => ['code' => 'api_error']], 503);
                if (isset($match[2])) $methods[$match[1]]['customer'] = null;
                return Http::response($methods[$match[1]]);
            }
            throw new RuntimeException('Unexpected restricted fixture request: ' . $path);
        });
        $gateway = new Paymenter\Extensions\Gateways\AeStripe\AeStripe(['stripe_secret_key' => 'rk_test_fixture', 'stripe_webhook_secret' => 'whsec_fixture']);
        $body = json_encode(['api_version' => Paymenter\Extensions\Gateways\AeStripe\StripeRequest::API_VERSION, 'type' => 'payment_intent.succeeded', 'data' => ['object' => $intent]]);
        $webhook = function () use ($gateway, $body) {
            $at = time();
            return $gateway->webhook(Illuminate\Http\Request::create('/', 'POST', [], [], [], ['HTTP_STRIPE_SIGNATURE' => 't=' . $at . ',v1=' . hash_hmac('sha256', $at . '.' . $body, 'whsec_fixture')], $body));
        };
        $settled = fn () => App\Models\InvoiceTransaction::where('transaction_id', 'pi_restricted')->where('status', 'succeeded')->count() === 1;
        $kept = function ($reference) use (&$methods) { return BillingAgreement::withTrashed()->where('external_reference', $reference)->exists() || $methods[$reference]['customer'] !== null; };
        if ($case === 'restricted-started') {
            $first = $refusal($webhook);
            $assert($first === $rules::ONE_TIME_ONLY && $settled() && $kept('pm_pay'), 'With Stripe unable to detach, the payment settles and the webhook asks to be sent again: ' . $first);
            $detachDown = false;
            $assert($webhook()->getStatusCode() === 200 && $settled() && !$kept('pm_pay'), 'The resent webhook settles nothing twice and detaches the card without saving it.');
        } else $detachDown = false;
        $gateway->setupAgreement(Illuminate\Http\Request::create('/', 'GET', ['setup_intent' => $setupId]));
        $assert(session('notification.message') === $rules::ONE_TIME_ONLY && !$kept('pm_new'), 'The Add card return keeps no card and says why.');
        $assert($gateway->autoPayDefault($user) === null && DB::table('ae_stripe_card_saves')->where('retired', false)->doesntExist(), 'Neither turns on Auto Pay or leaves a card to remove.');
    }
} else throw new RuntimeException('Unknown native checkout follow-up case');
echo "PASS: $checks native checkout follow-up checks ($case, $theme)\n";
