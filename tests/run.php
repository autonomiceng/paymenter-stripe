<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
require_once __DIR__ . '/entered.php';
if ($directory = getenv('PAY_CI_COVERAGE_DIRECTORY')) {
    $run = proc_open([PHP_BINARY, '-n', __DIR__ . '/ci-coverage.php', $directory], [], $pipes);
    exit(proc_close($run));
}
// Run the checkout browser regression alone without the native/browser matrix.
if (getenv('PAY_OFFLINE_SUITE') === 'payment-errors') {
    $run = proc_open([getenv('PAYMENTER_TEST_NODE') ?: 'node', __DIR__ . '/payment-errors.mjs'], [], $pipes);
    exit(proc_close($run));
}
if (getenv('PAY_MARIADB_CASE')) {
    $php = getenv('PAY_MARIADB_PHP') ?: PHP_BINARY;
    putenv('PAYMENTER_TEST_PHP=' . $php);
    $run = proc_open([$php, '-d', 'auto_prepend_file=' . __DIR__ . '/entered.php', __DIR__ . '/mariadb-locks.php'], [], $pipes);
    exit(proc_close($run));
}
// Any nonempty mode, even "0", goes to the matrix, which rejects unknown modes before starting a child.
if (!in_array(getenv('PAY_PENDING_MATRIX'), [false, ''], true)) { require __DIR__ . '/native-pending-matrix.php'; return; }
if (in_array('--receipt-returns', $argv, true)) putenv('PAY_NATIVE_SUITE=receipt-returns');
if (getenv('PAY_OFFLINE_SUITE') === 'subscription-payments') putenv('PAY_NATIVE_SUITE=subscription-cancellations');
if (getenv('PAY_NATIVE_SUITE') === 'transaction-method') {
    require __DIR__ . '/native-transaction-method.php';
    return;
}
if (getenv('PAY_NATIVE_SUITE') === 'receipt-storage') {
    require __DIR__ . '/native-receipt-returns.php';
    return;
}
if (getenv('PAY_NATIVE_SUITE') === 'conversion-bootstrap') {
    $argv[1] = getenv('PAYMENTER_TEST_APP');
    require __DIR__ . '/conversion-bootstrap.php';
    return;
}
if (getenv('PAY_NATIVE_SUITE')) {
    // A separate process: the native suite declares its own helpers on real Paymenter classes. It inherits the
    // descriptors: passing STDOUT rewinds a file log, so the child would overwrite output written before it started.
    $run = proc_open([getenv('PAYMENTER_TEST_PHP') ?: PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/entered.php', '-d', 'memory_limit=512M', __DIR__ . '/native-suite.php'], [], $pipes);
    exit(proc_close($run));
}
if (getenv('PAY_CLEANUP_CASE') === 'notice-native' || getenv('PAY_BINDING_CASE') === 'native' || getenv('PAY_CHECKOUT_NATIVE')) {
    require __DIR__ . '/native-saved-notices.php';
    return;
}
require __DIR__ . '/fakes.php';
require __DIR__ . '/../extension/AeStripe/AeStripe.php';

use App\Helpers\ExtensionHelper;
use App\Models\{Gateway, Invoice, Properties, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, Event, Http, Log, Route};
use Paymenter\Extensions\Gateways\AeStripe\AeStripe;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

$count = 0;
function check($value, $label) {
    global $count;
    if (!$value) throw new RuntimeException($label);
    ++$count;
}
function savedNotice($user, $token) {
    check(is_string($token) && preg_match('/\A[a-f0-9]{32}\z/', $token), 'Successful save returns a valid tab token');
    $state = json_decode($user->props->values['ae_stripe_notice_' . hash('sha256', $token)] ?? 'null', true);
    check(($state['user_id'] ?? null) === (int) $user->id && ($state['invoice_id'] ?? null) === 12
        && ($state['consumed'] ?? true) === false && ($state['notice']['type'] ?? null) === 'success', 'Only the matching owned unconsumed property supplies success');
    return $state['notice'];
}
function rejects($callback, $message) {
    try { $callback(); } catch (Exception $e) { check($e->getMessage() === $message, $message); return; }
    throw new RuntimeException('Expected: ' . $message);
}
function paymentStops($callback) {
    try { $callback(); } catch (\App\Exceptions\DisplayException $e) { check(true, 'Payment stops without a false success or an unsafe retry'); return $e->getMessage(); }
    throw new RuntimeException('Expected a payment status message');
}
function invoke($gateway, $method, ...$args) { return (new ReflectionMethod($gateway, $method))->invoke($gateway, ...$args); }
function eventRequest($intent, $time = null, $type = 'payment_intent.succeeded', $apiVersion = StripeRequest::API_VERSION) {
    if (str_starts_with($type, 'charge.')) $intent = (object) array_merge(['paid' => true, 'status' => 'succeeded'], (array) $intent);
    $body = json_encode(['api_version' => $apiVersion, 'type' => $type, 'data' => ['object' => $intent]]);
    $time ??= time();
    return new Request(body: $body, signature: 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, 'whsec_test'));
}
$user = User::$row = new User(new Properties('cus_owner'));
$invoice = Invoice::$row = new Invoice($user);
$gateway = new AeStripe(['stripe_webhook_secret' => 'whsec_test', 'stripe_secret_key' => 'fake-secret']);
$gateway->installed();
$intent = (object) ['id' => 'pi_test', 'customer' => 'cus_owner', 'status' => 'requires_payment_method',
    'payment_method_types' => ['card', 'link'], 'confirmation_method' => 'automatic', 'client_secret' => 'pi_test_secret', 'currency' => 'usd', 'amount' => 2000, 'amount_received' => 0, 'payment_method' => 'pm_test',
    'metadata' => (object) ['invoice_id' => 12, 'ae_stripe_gateway' => '1']];
$method = (object) ['id' => 'pm_test', 'customer' => 'cus_owner', 'type' => 'card',
    'card' => (object) ['brand' => 'visa', 'last4' => '4242', 'exp_year' => 2030, 'exp_month' => 5]];
Http::$handler = function ($verb, $path, $data) use (&$intent, &$method) {
    return match (true) {
        $path === '/customers/cus_owner' => ['id' => 'cus_owner'],
        $path === '/payment_intents' => $intent,
        $path === '/customer_sessions' => ['client_secret' => 'cuss_test_secret'],
        $path === '/payment_intents/pi_test' && $verb === 'get' => $intent,
        $path === '/payment_intents/pi_test' && $verb === 'post' => (function () use (&$intent, $data) {
            $intent->payment_method_options = json_decode(json_encode($data['payment_method_options']));
            $intent->metadata->ae_stripe_consent = $data['metadata']['ae_stripe_consent'];
            return $intent;
        })(),
        $path === '/payment_methods/' . $method->id => $method,
        $path === '/setup_intents/seti_test' => ['id' => 'seti_test', 'status' => 'succeeded',
            'payment_method' => $method->id, 'latest_attempt' => null,
            'customer' => 'cus_owner',
            'metadata' => ['user_id' => 7, 'is_billing_agreement' => '1',
                'ae_stripe_setup_consent' => 'off_session_v1', 'ae_stripe_setup_consent_at' => '1700000000',
                'ae_stripe_setup_consent_user' => '7']],
        default => throw new RuntimeException('Unexpected HTTP request: ' . $path),
    };
};

// Select the existing behavior fragments without running the full offline suite.
if ($suite = getenv('PAY_OFFLINE_SUITE')) {
    $files = match ($suite) {
        'charge-attempts', 'agreement-persistence', 'auto-pay-consent', 'setup-intents', 'webhook-continuity', 'adoption' => [$suite],
        'subscription-listeners' => ['subscription-listeners', 'schema-scheduler'],
        'payment-fees' => ['fee-recovery', 'fee-recovery-review'],
        'adoption-store' => ['gateway-lifecycle', 'adoption', 'adoption-store'],
        'conversion' => ['gateway-lifecycle', 'adoption', 'adoption-store', 'conversion'],
        'ci-coverage' => ['native-ci-selection'],
        default => throw new RuntimeException('Unknown offline suite'),
    };
    if ($suite === 'subscription-listeners') {
        $bundled = Gateway::$bundled;
        Gateway::$bundled = false;
        $gateway->boot();
        Gateway::$bundled = $bundled;
    }
    if ($suite === 'adoption') require_once __DIR__ . '/../extension/AeStripe/Adoption.php';
    foreach ($files as $file) require __DIR__ . '/' . $file . '.php';
    echo "PASS: $count $suite assertions\n";
    return;
}

if (getenv('PAY_CHECKOUT_CASE')) {
    require __DIR__ . '/checkout-followups.php';
    return;
}

if (getenv('PAY_BINDING_CASE')) {
    require __DIR__ . '/cleanup-bindings.php';
    return;
}

if (getenv('PAY_CLEANUP_CASE')) {
    require __DIR__ . '/cleanup-http.php';
    return;
}

if (getenv('PAY_FOLLOWUP_CASE')) {
    require __DIR__ . '/saved-method-followups.php';
    return;
}

if (getenv('PAY_DEDUPE_CASE')) {
    require __DIR__ . '/saved-method-dedupe.php';
    echo "PASS: $count saved method assertions\n";
    return;
}

if (in_array('--payment-fees', $argv, true)) {
    require __DIR__ . '/fee-recovery.php';
    require __DIR__ . '/fee-recovery-review.php';
    echo "PASS: $count payment fee assertions\n";
    return;
}

if (in_array('--charge-attempts', $argv, true) || getenv('PAY_BANK_NOTICE')) {
    require __DIR__ . '/charge-attempts.php';
    echo "PASS: $count charge attempt assertions\n";
    return;
}

if (in_array('--webhook-continuity', $argv, true)) {
    require __DIR__ . '/webhook-continuity.php';
    echo "PASS: $count webhook continuity assertions\n";
    return;
}

if (in_array('--gateway-lifecycle', $argv, true)) {
    require __DIR__ . '/gateway-lifecycle.php';
    echo "PASS: $count gateway lifecycle assertions\n";
    return;
}
if (in_array('--auto-pay-consent', $argv, true)) {
    require __DIR__ . '/auto-pay-consent.php';
    echo "PASS: $count Auto Pay consent assertions\n";
    return;
}

if (in_array('--setup-intents', $argv, true)) {
    require __DIR__ . '/setup-intents.php';
    echo "PASS: $count setup intent assertions\n";
    return;
}

\Illuminate\Console\Application::$callbacks = [];
$gateway->boot();
check(count(Event::$listeners) === 2, 'Invoice cancellation and new-service defaults listen even while bundled Stripe owns subscriptions');
check(Route::$routes === ['/extensions/ae-stripe/webhook', '/extensions/stripe-saved/webhook',
    '/extensions/ae-stripe/setup-agreement', '/extensions/stripe-saved/setup-agreement',
    '/extensions/ae-stripe/consent', '/extensions/ae-stripe/setup-consent', '/extensions/ae-stripe/disable-core', '/extensions/ae-stripe/confirm', '/extensions/ae-stripe/payment-return', '/extensions/ae-stripe/auto-pay-default'], 'Distinct routes are still registered');
$legacyWebhook = Route::$definitions['/extensions/stripe-saved/webhook'];
check($legacyWebhook === Route::$definitions['/extensions/ae-stripe/webhook'], 'Legacy webhook shares the POST handler and CSRF exemption');
[$handlerClass, $handlerMethod] = $legacyWebhook['action'];
$legacyGateway = new $handlerClass(['stripe_webhook_secret' => 'whsec_test']);
$legacyEvent = eventRequest((object) ['id' => 'evt_converted'], type: 'unhandled.event');
check($legacyGateway->$handlerMethod($legacyEvent)['status'] === 200, 'Legacy webhook accepts an event signed with the stored secret');
check($legacyGateway->$handlerMethod(new Request(body: $legacyEvent->body, signature: 't=' . time() . ',v1=invalid'))['status'] === 400, 'Legacy webhook refuses a bad signature');
check(Route::$definitions['/extensions/stripe-saved/setup-agreement'] === Route::$definitions['/extensions/ae-stripe/setup-agreement'], 'Legacy setup return shares the authenticated GET handler');
Gateway::$bundled = false;
$gateway->boot();
check(count(\Illuminate\Console\Application::$callbacks) === 2, 'Commands registered once per extension boot including bundled-present path');
check(count(Event::$listeners) === 4, 'Standalone fork registers legacy subscription callbacks');
Gateway::$bundled = true;

$view = $gateway->pay($invoice, 20);
check($view['data']['customerSessionSecret'] === 'cuss_test_secret', 'Session secret passed to Elements');
$calls = Http::$calls;
check($calls[1][2]['customer'] === $calls[2][2]['customer'], 'Intent and session share the invoice customer');
check(!isset($calls[1][2]['setup_future_usage']), 'No saving on initial intent');
check($calls[2][2]['components']['payment_element']['features'] === [
    'payment_method_redisplay' => 'disabled', 'payment_method_save' => 'disabled', 'payment_method_remove' => 'disabled',
], 'Saved methods are listed natively, not again in the Stripe form; native consent/removal disabled');
// The remaining consent endpoint checks exercise an older manual intent.
$intent->confirmation_method = 'manual';
Auth::$id = 99;
rejects(fn () => $gateway->pay($invoice, 20), 'HTTP 403');
rejects(fn () => $gateway->consent(new Request(['intent' => 'pi_test', 'save' => true])), 'HTTP 403');
Auth::$id = 7;
$intent->customer = 'cus_other';
rejects(fn () => $gateway->consent(new Request(['intent' => 'pi_test', 'save' => true])), 'HTTP 403');
$intent->customer = 'cus_owner';
$intent->metadata->ae_stripe_gateway = '0';
rejects(fn () => $gateway->consent(new Request(['intent' => 'pi_test', 'save' => true])), 'HTTP 403');
$intent->metadata->ae_stripe_gateway = '1';
$gateway->consent(new Request(['intent' => 'pi_test', 'save' => false]));
check($intent->payment_method_options->card->setup_future_usage === 'none' && $intent->payment_method_options->link->setup_future_usage === 'none' && $intent->metadata->ae_stripe_consent === '0', 'Unchecked clears future usage');
$intent->amount_received = 2000;
$gateway->webhook(eventRequest($intent));
check(ExtensionHelper::$agreements === [], 'Unchecked never creates agreement');
$gateway->consent(new Request(['intent' => 'pi_test', 'save' => true]));
check($intent->payment_method_options->card->setup_future_usage === 'off_session' && $intent->payment_method_options->link->setup_future_usage === 'off_session' && $intent->metadata->ae_stripe_consent === '1', 'Explicit consent enables future usage');
$gateway->webhook(eventRequest($intent));
$gateway->webhook(eventRequest($intent));
check(count(ExtensionHelper::$agreements) === 1, 'Retried success has one agreement per method');
check(count(ExtensionHelper::$payments) === 1, 'Retried success uses the same native transaction key');
$gateway->webhook(eventRequest($intent, type: 'payment_intent.processing'));
$gateway->webhook(eventRequest($intent, type: 'payment_intent.payment_failed'));
check(ExtensionHelper::$payments['12:pi_test']['status'] === 'succeeded', 'Delayed failure/processing cannot downgrade success');
check(ExtensionHelper::$agreements['pm_test']['name'] === 'Visa **** 4242', 'Card label preserved');
check(ExtensionHelper::$agreements['pm_test']['gateway'] === 'AeStripe', 'Independent native gateway');
check(ExtensionHelper::$agreements['pm_test']['expiry'] === '2030-05-31', 'Card expiry preserved');
check((bool) array_filter(Http::$calls, fn ($call) => $call[0] === 'post' && $call[1] === '/payment_methods/pm_test' && $call[2] === ['allow_redisplay' => 'always']), 'Redisplay opt-in reaches Stripe');
$method->customer = 'cus_other';
$warningCount = count(Log::$warnings);
$callCount = count(Http::$calls);
invoke($gateway, 'savePaidMethod', $intent);
check(count(Log::$warnings) === $warningCount + 1 && str_contains(end(Log::$warnings)[0], 'customer mismatch'), 'Payment method customer mismatch adds its own warning');
check(count(array_filter(array_slice(Http::$calls, $callCount), fn ($call) => $call[0] === 'post')) === 0, 'Payment method mismatch cannot update redisplay');
$method->customer = 'cus_owner';
$intent->customer = 'cus_other';
$warningCount = count(Log::$warnings);
$callCount = count(Http::$calls);
invoke($gateway, 'savePaidMethod', $intent);
check(count(Log::$warnings) === $warningCount + 1 && str_contains(end(Log::$warnings)[0], 'customer mismatch'), 'Intent customer mismatch adds its own warning');
check(count(Http::$calls) === $callCount, 'Intent customer mismatch returns before method lookup');
$intent->customer = 'cus_owner';
$intent->status = 'succeeded';
rejects(fn () => $gateway->consent(new Request(['intent' => 'pi_test', 'save' => true])), 'HTTP 409');
$intent->metadata->ae_stripe_consent = '0';
$before = count(Http::$calls);
invoke($gateway, 'savePaidMethod', $intent);
check(count(Http::$calls) === $before, 'Future usage without consent metadata cannot save');

$method = (object) ['id' => 'pm_link', 'type' => 'link', 'customer' => 'cus_owner',
    'link' => (object) ['email' => 'saved@example.com']];
$setup = (object) ['id' => 'seti_test', 'metadata' => (object) ['user_id' => 7, 'is_billing_agreement' => '1', 'ae_stripe_gateway' => '1']];
$gateway->webhook(eventRequest($setup, type: 'setup_intent.succeeded'));
$gateway->setupAgreement(new Request(['setup_intent' => 'seti_test']));
check(count(ExtensionHelper::$agreements) === 2, 'Setup webhook plus redirect retry creates one agreement');
check(ExtensionHelper::$agreements['pm_link']['name'] === 'Link · s***@example.com', 'Native setup labels Link truthfully');
check((bool) array_filter(Http::$calls, fn ($call) => $call[0] === 'post' && $call[1] === '/payment_methods/pm_link' && $call[2] === ['allow_redisplay' => 'always']), 'Account setup grants redisplay after authorization');
Auth::$id = 99;
rejects(fn () => $gateway->setupAgreement(new Request(['setup_intent' => 'seti_test'])), 'HTTP 403');
Auth::$id = 7;

$link = (object) ['type' => 'link', 'link' => (object) ['email' => 'link@example.com']];
check(invoke($gateway, 'getPaymentDetails', $link)['name'] === 'Link · l***@example.com', 'Stripe Link email');
$link = (object) ['type' => 'link', 'billing_details' => (object) ['email' => 'bill@example.com']];
check(invoke($gateway, 'getPaymentDetails', $link)['name'] === 'Link · b***@example.com', 'Stripe billing email fallback');
check(invoke($gateway, 'getPaymentDetails', (object) ['type' => 'link'])['name'] === 'Link', 'Missing email never invented');

$valid = eventRequest($intent);
check($gateway->webhook(new Request(body: $valid->body))['status'] === 400, 'Missing signature rejected');
check($gateway->webhook(new Request(body: $valid->body . ' ', signature: $valid->signature))['status'] === 400, 'Tampering rejected');
check($gateway->webhook(eventRequest($intent, time() - 301))['status'] === 400, 'Old replay rejected');
check($gateway->webhook(eventRequest($intent, time() + 301))['status'] === 400, 'Future timestamp rejected');
check(invoke($gateway, 'isValidSignature', $valid->body, $valid->signature . ',v1=invalid', 'whsec_test'), 'Any matching rotated signature accepted');
check(!invoke($gateway, 'isValidSignature', $valid->body, $valid->signature, ''), 'Empty secret rejected');
$invalid = eventRequest($intent);
$invalid->body = '{}';
$invalidTime = time();
$invalid->signature = 't=' . $invalidTime . ',v1=' . hash_hmac('sha256', $invalidTime . '.{}', 'whsec_test');
check($gateway->webhook($invalid)['status'] === 400, 'Signed invalid event shape rejected');
$warningCount = count(Log::$warnings);
$mismatchedVersion = eventRequest((object) [], type: 'customer.updated', apiVersion: '2019-10-08');
check($gateway->webhook($mismatchedVersion)['status'] === 503 && count(Log::$warnings) === $warningCount + 1,
    'A signed event with an unsupported API version is refused with a warning so Stripe retries');
array_pop(Log::$warnings);
Gateway::$enabled = false;
$before = count(Http::$calls);
$invalid->signature = 't=' . $invalidTime . ',v1=forged';
check($gateway->webhook($invalid)['status'] === 400 && Log::$lines === [], 'Disabled webhook rejects a forged signature');
check($gateway->webhook($valid)['status'] === 503, 'Disabled webhook is not acknowledged, so Stripe retries');
check(count(Http::$calls) === $before, 'Disabled webhook makes no HTTP requests');
check(Log::$lines === ['AeStripe webhook deferred: gateway disabled or missing'], 'Disabled log contains no payload or secrets');
rejects(fn () => $gateway->consent(new Request(['intent' => 'pi_test', 'save' => true])), 'HTTP 409');
$before = count(Http::$calls);
rejects(fn () => $gateway->pay($invoice, 20), 'HTTP 409');
check(count(Http::$calls) === $before, 'Disabled checkout rejects before any HTTP request');
$oldHandler = Http::$handler;
$disabledSetupId = 'seti_abcdefghijklmnopqrstuvwxyz';
$disabledSetupIntent = (object) ['id' => $disabledSetupId, 'status' => 'succeeded', 'customer' => 'cus_owner',
    'payment_method' => 'pm_disabled', 'latest_attempt' => null,
    'metadata' => (object) ['user_id' => '7', 'is_billing_agreement' => '1',
        'ae_stripe_setup_consent' => 'off_session_v1', 'ae_stripe_setup_consent_at' => '1700000000',
        'ae_stripe_setup_consent_user' => '7']];
Http::$handler = function ($verb, $path) use ($disabledSetupIntent, $disabledSetupId) {
    if ($path === '/customers/cus_owner') return ['id' => 'cus_owner'];
    if ($path === '/setup_intents') return ['id' => 'seti_created'];
    if ($path === '/setup_intents/' . $disabledSetupId) return $disabledSetupIntent;
    if ($path === '/payment_methods/pm_disabled') return ['id' => 'pm_disabled', 'type' => 'card',
        'customer' => 'cus_owner', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_year' => 2030, 'exp_month' => 5]];
    throw new RuntimeException('Unexpected disabled setup request: ' . $path);
};
$before = count(Http::$calls);
rejects(fn () => $gateway->createBillingAgreement($user), 'HTTP 409');
check(count(Http::$calls) === $before, 'Disabled agreement creation makes no HTTP requests');
$before = count(Http::$calls);
rejects(fn () => $gateway->setupAgreement(new Request(['setup_intent' => $disabledSetupId])), 'HTTP 409');
check(count(Http::$calls) === $before, 'Disabled setup redirect makes no HTTP requests');
$disabledSetupIntent->status = 'requires_payment_method';
$before = count(Http::$calls);
rejects(fn () => $gateway->setupConsent(new Request(['intent' => $disabledSetupId, 'consent' => true])), 'HTTP 409');
check(count(Http::$calls) === $before, 'Disabled setup consent makes no HTTP requests');
Http::$handler = $oldHandler;
require __DIR__ . '/charge-attempts.php';
require __DIR__ . '/gateway-lifecycle.php';
require __DIR__ . '/webhook-continuity.php';
require __DIR__ . '/subscription-listeners.php';
require __DIR__ . '/adoption.php';
require __DIR__ . '/adoption-store.php';
require __DIR__ . '/conversion.php';
require __DIR__ . '/converted-metadata.php';
require __DIR__ . '/settings.php';
require __DIR__ . '/views.php';
require __DIR__ . '/amounts.php';
require __DIR__ . '/handlers.php';
require __DIR__ . '/retries.php';
require __DIR__ . '/subscription-attempts.php';
require __DIR__ . '/setup-consent.php';
require __DIR__ . '/auto-pay-consent.php';
require __DIR__ . '/staff-auto-pay.php';
require __DIR__ . '/setup-intents.php';
require __DIR__ . '/ownership.php';
require __DIR__ . '/checkout-owner.php';
require __DIR__ . '/failures.php';
require __DIR__ . '/payment-regressions.php';
require __DIR__ . '/method-consent.php';
require __DIR__ . '/fee-recovery.php';
require __DIR__ . '/fee-recovery-review.php';
require __DIR__ . '/schema-scheduler.php';
require __DIR__ . '/transaction-method.php';
require __DIR__ . '/native-upgrade.php';
require __DIR__ . '/agreement-persistence.php';
require __DIR__ . '/saved-method-dedupe.php';
require __DIR__ . '/card-expiry.php';
require __DIR__ . '/converted-card-dedupe.php';
foreach (['pending', 'removed-replay', 'version', 'cleanup-replay', 'cleanup-removal', 'missing', 'warning', 'index', 'cleanup-lock', 'cleanup-setup', 'cleanup-checkout', 'cache', 'link', 'terms', 'notices'] as $followupCase) {
    (function () use ($followupCase) { require __DIR__ . '/saved-method-followups.php'; })();
}
foreach (['http', 'contention', 'notice-first', 'post-state', 'retry', 'recovery', 'state-customer', 'state-owner', 'state-gateway', 'state-id', 'state-expiry', 'state-receipt', 'state-service', 'state-account', 'removal-customer', 'removal-owner', 'removal-gateway', 'removal-id'] as $cleanupCase) {
    (function () use ($cleanupCase) { require __DIR__ . '/cleanup-http.php'; })();
}
foreach (['pending-survivor', 'removed-survivor', 'reserved-survivor', 'bound-reservation', 'bound-reservation-late', 'orphan-reservation', 'removal-partial', 'removal-owner', 'removal-gateway', 'removal-id', 'removal-missing', 'save-reserved', 'save-reserved-new', 'save-reserved-expiry', 'save-replay', 'notice-during-cleanup', 'legacy-reserved-survivor', 'removing-message'] as $checkoutCase) {
    (function () use ($checkoutCase) { require __DIR__ . '/checkout-followups.php'; })();
}
foreach (['account-during', 'reserved-account', 'repair-account', 'repair-service', 'lost-detach', 'unreconciled', 'survivor-change', 'missing-identity', 'missing-customer', 'turn-off', 'inherit-during', 're-add'] as $bindingCase) {
    (function () use ($bindingCase) { require __DIR__ . '/cleanup-bindings.php'; })();
}
require __DIR__ . '/panel-sync.php';
require __DIR__ . '/native-ci-selection.php';
require __DIR__ . '/native-fixture-lifetime.php';
echo "PASS: $count offline assertions\n";
