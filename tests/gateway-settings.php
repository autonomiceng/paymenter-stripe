<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: runs on tests/native-app.php (real Paymenter models, listeners and SQLite).
// The native staff gateway editor keeps saved secrets out of the page and keeps them on a blank save.
use App\Admin\Resources\GatewayResource\Pages\{CreateGateway, EditGateway};
use Livewire\Livewire;
use Paymenter\Extensions\Gateways\AeStripe\AeStripe;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Rules;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Endpoint;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;
use Paymenter\Extensions\Gateways\AeStripe\Tests\ConsumerFixtures;

nativeSharedCache();

// The gateway picker lists extensions from Composer's class map. List this copy as an installed one would be.
unlink($root . '/vendor');
mkdir($root . '/vendor/composer', 0700, true);
foreach (['vendor', 'vendor/composer'] as $dir) foreach (array_diff(scandir($release . '/' . $dir), ['.', '..', 'composer', 'autoload_classmap.php']) as $entry) {
    symlink($release . '/' . $dir . '/' . $entry, $root . '/' . $dir . '/' . $entry);
}
$classmap = (require $release . '/vendor/composer/autoload_classmap.php') + ['Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe' => realpath(__DIR__ . '/../extension/AeStripe/AeStripe.php')];
file_put_contents($root . '/vendor/composer/autoload_classmap.php', '<?php return ' . var_export($classmap, true) . ';');

auth()->login($staff);
Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));

// Before any credentials are seeded, a blank restricted key must fail native validation without HTTP.
check(!$nativeGateway->settings()->where('key', 'stripe_secret_key')->exists(), 'No restricted key is saved for the required-field case');
$calls = count($GLOBALS['stripeCalls']);
$unconfigured = Livewire::test(EditGateway::class, ['record' => $nativeGateway->id]);
$unconfigured->set('data.settings.stripe_publishable_key', 'pk_test_publishable')
    ->set('data.settings.stripe_secret_key', '')->call('save');
check($unconfigured->failedRules() === ['data.settings.stripe_secret_key' => ['Required' => []]]
    && $unconfigured->instance()->getErrorBag()->has('data.settings.stripe_secret_key'),
    'A blank restricted key with no saved key has the required validation error');
check(!$nativeGateway->settings()->where('key', 'stripe_secret_key')->exists(), 'The rejected save does not store an empty restricted key');
same('The missing-key validation makes no Stripe verification request', $calls, count($GLOBALS['stripeCalls']));

$credentials = ['stripe_secret_key' => 'rk_test_savedkey', 'stripe_publishable_key' => 'pk_test_publishable',
    'stripe_webhook_secret' => 'whsec_savedsecret'];
foreach ($credentials as $key => $value) $nativeGateway->settings()->create(['key' => $key, 'value' => $value, 'encrypted' => $key !== 'stripe_publishable_key']);
$listed = fn () => array_map(fn ($gateways) => array_map(fn ($gateway) => $gateway->extension, $gateways),
    [App\Helpers\ExtensionHelper::getCheckoutGateways(20, 'USD', 'invoice'), App\Helpers\ExtensionHelper::getBillingAgreementGateways()]);
// Stripe's answer to the requests that try a new key's rights, when the key has them all.
$rights = array_column(Endpoint::KEY_RIGHTS, 2);
$rightsHeld = fn ($verb, $path) => !in_array($path, $rights, true) ? throw new RuntimeException('Unexpected Stripe request: ' . $path)
    : ($verb === 'get' ? ['data' => [], 'has_more' => false] : throw new StripeFixtureError(404));
// A restricted key can take payments but lack permission to read webhooks.
$verifyEndpoint = fn ($verb, $path) => match ([$verb, $path]) {
    ['get', '/account'] => ['id' => 'acct_fixture'],
    ['get', '/webhook_endpoints'] => ['data' => [['id' => 'we_fixture', 'url' => 'https://paymenter.example.com/extensions/ae-stripe/webhook',
        'status' => 'enabled', 'enabled_events' => ['*'], 'api_version' => StripeRequest::API_VERSION, 'metadata' => (object) []]], 'has_more' => false],
    default => $rightsHeld($verb, $path),
};
$GLOBALS['stripeHandler'] = $refuseWebhook = fn ($verb, $path) => $path === '/webhook_endpoints' ? throw new StripeFixtureError(403) : $verifyEndpoint($verb, $path);
Livewire::test(EditGateway::class, ['record' => $nativeGateway->id])->call('save');
$legacy = $listed();
$paymentGateway = App\Helpers\ExtensionHelper::getExtension('gateway', 'AeStripe', $nativeGateway->fresh()->settings);
$time = time();
$signature = 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.{}', $credentials['stripe_webhook_secret']);
check(invoke($paymentGateway, 'validWebhookSignature', '{}', $signature), 'The legacy webhook still accepts signed deliveries after a failed settings check');

// First verified save on an existing store. A partial read must keep the settings and leave the check retryable.
$former = App\Models\Gateway::create(['name' => 'Stripe', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => true]);
$invoice = nativeInvoice(121);
$invoice->transactions()->create(['gateway_id' => $former->id, 'amount' => 20, 'transaction_id' => 'pi_prior', 'status' => 'succeeded']);
$former->delete();
$intent = (object) ['id' => 'pi_prior', 'status' => 'succeeded', 'customer' => 'cus_owner', 'amount_received' => 2000, 'currency' => 'usd'];
$case = (object) ['id' => 'du_prior', 'livemode' => false, 'payment_intent' => $intent->id, 'charge' => 'ch_prior', 'amount' => 2000,
    'currency' => 'usd', 'status' => 'needs_response', 'evidence_details' => (object) ['due_by' => 1794182399]];
$pages = [];
$GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($verifyEndpoint, $case, $intent, &$pages) {
    if ($path !== '/disputes' || ($data['limit'] ?? null) === 1) return $verifyEndpoint($verb, $path);
    $pages[] = [$verb, $data['starting_after'] ?? null];
    if (isset($data['starting_after'])) {
        if (count($pages) === 2) throw new StripeFixtureError(503);
        return ['data' => [['id' => 'du_closed', 'status' => 'lost']], 'has_more' => false];
    }
    $listed = clone $case;
    if (in_array('data.charge.payment_intent', $data['expand'] ?? [], true)) {
        $listed->charge = (object) ['id' => $case->charge, 'payment_intent' => $intent];
    }
    return ['data' => [$listed], 'has_more' => true];
};
$mailbox = app(Filament\Notifications\NotificationMailbox::class);
$mailbox->flush();
$mailbox->pull();
$save = fn () => Livewire::test(EditGateway::class, ['record' => $nativeGateway->id])->call('save');
$save();
same('Verifying the legacy gateway keeps checkout and card setup available', [['AeStripe'], ['AeStripe']], $listed());
$mailbox->flush();
check(in_array('warning', array_column($mailbox->pull(), 'status'), true) && AeStripe::openDisputes() === [121],
    'A failed second dispute page warns staff and keeps the first page');
$save();
same('Save repeats an incomplete scan including the next page', [['get', null], ['get', 'du_prior'], ['get', null], ['get', 'du_prior']], $pages);
$staffAlerts = fn () => count(array_filter(notices(), fn ($notice) => $notice['user_id'] === $staff->id));
same('One open dispute claims the bundled payment once and the historical loss is ignored',
    ['AeStripe', 1, []], [payments()['121:pi_prior']['gateway'], $staffAlerts(), AeStripe::lostDisputeInvoices()]);
$GLOBALS['stripeHandler'] = fn ($verb, $path) => match ($path) {
    '/payment_intents/pi_prior' => $intent, '/disputes/du_prior' => $case, default => $verifyEndpoint($verb, $path),
};
$gateway->webhook(ConsumerFixtures::signedEvent('charge.dispute.created', $case, $credentials['stripe_webhook_secret']));
same('A live event for the listed dispute adds no staff alert', 1, $staffAlerts());
$case->status = 'won';
$gateway->webhook(ConsumerFixtures::signedEvent('charge.dispute.closed', $case, $credentials['stripe_webhook_secret']));
same('The closing event updates the listed dispute in place', [[], ['won']], [AeStripe::openDisputes(), array_column($gateway->accountDisputes($owner), 'state')]);
$GLOBALS['stripeHandler'] = $verifyEndpoint;
$saved = fn (string $key) => $nativeGateway->settings()->where('key', $key)->first()?->value;

$page = Livewire::test(EditGateway::class, ['record' => $nativeGateway->id]);
$html = $page->html();
check(!array_diff(array_keys($page->get('data.settings')), array_column($gateway->getConfig(), 'name')) && !str_contains($html, 'acct_fixture'),
    'The editor sends only its own fields, not the internal webhook state');
preg_match("/const VERSION = '([^']+)'/", file_get_contents(__DIR__ . '/../extension/AeStripe/vendor/stripe-php/Lib/Stripe.php'), $sdk);
check(str_contains($html, $sdk[1]) && str_contains($html, StripeRequest::API_VERSION)
    && str_contains($html, 'href="https://github.com/stripe/stripe-php/releases/tag/v' . $sdk[1] . '" target="_blank"'),
    'The editor shows the bundled stripe-php version and Stripe API version, linked to that release');
foreach (['stripe_secret_key', 'stripe_webhook_secret'] as $key) {
    $field = $page->instance()->form->getComponentByStatePath('settings.' . $key);
    check($page->get('data.settings.' . $key) === null && !str_contains($html, $credentials[$key]),
        "The editor never sends the saved $key to the page");
    check($field->isPassword() && str_ends_with($field->getPlaceholder(), '••••' . substr($credentials[$key], -4)),
        "The $key field is masked and says a saved value stays");
}
check($page->get('data.settings.stripe_publishable_key') === $credentials['stripe_publishable_key'], 'The publishable key still shows');

$calls = count($GLOBALS['stripeCalls']);
$continuity = $saved('ae_stripe_webhook_continuity');
check(is_string($continuity) && $continuity !== '', 'The saved webhook continuity is present before the blank save');
$page->call('save');
check(!$page->instance()->getErrorBag()->any(), 'A save with blank secret fields passes validation: ' . json_encode($page->instance()->getErrorBag()->toArray()));
foreach ($credentials as $key => $value) check($saved($key) === $value, "A blank save keeps the saved $key");
check($saved('ae_stripe_webhook_continuity') === $continuity, 'A blank save keeps webhook continuity byte-for-byte');
same('Keeping the saved credentials needs no Stripe verification', $calls, count($GLOBALS['stripeCalls']));
same('An unrelated save keeps the choices in use when they were never saved', ['domain_and_large_payments', '200', 'above_card'],
    [$saved('stripe_3ds_when'), $saved('stripe_3ds_over'), $saved('stripe_link_display')]);
foreach (['', '0'] as $amount) {
    $page->set('data.settings.stripe_3ds_over', $amount)->call('save');
    check($page->instance()->getErrorBag()->has('data.settings.stripe_3ds_over') && $saved('stripe_3ds_over') === '200', "A 3D Secure amount of '$amount' is refused");
}
$page->set('data.settings.stripe_3ds_over', '150')->set('data.settings.stripe_3ds_when', 'bank_decides')->call('save');
$other = Livewire::test(EditGateway::class, ['record' => $nativeGateway->id])->call('save');
$amountShows = fn () => $other->instance()->form->getComponentByStatePath('settings.stripe_3ds_over') !== null;
same('A choice that reads no amount hides it and keeps it for later', [false, 'bank_decides', '150', true],
    [$amountShows(), $saved('stripe_3ds_when'), $saved('stripe_3ds_over'), $other->set('data.settings.stripe_3ds_when', 'domain_and_large_payments') && $amountShows()]);
$other->set('data.settings.stripe_3ds_over', '')->set('data.settings.stripe_3ds_when', 'every_payment')->call('save');
same('An empty amount goes back to the default when it hides, so it can\'t stop the save', [false, 'every_payment', '200'],
    [$other->instance()->getErrorBag()->any(), $saved('stripe_3ds_when'), $saved('stripe_3ds_over')]);
foreach (['-5', '25,00'] as $amount) {
    $page->set('data.settings.stripe_dispute_fee', $amount)->call('save');
    check($page->instance()->getErrorBag()->has('data.settings.stripe_dispute_fee') && blank($saved('stripe_dispute_fee')), "A dispute fee of $amount is refused");
}
foreach (['25.00' => 25.0, '' => null] as $amount => $fee) {
    $page->set('data.settings.stripe_dispute_fee', (string) $amount)->call('save');
    same("A dispute fee saved as '$amount' charges that", [false, $fee], [$page->instance()->getErrorBag()->any(), blank($saved('stripe_dispute_fee')) ? null : (float) $saved('stripe_dispute_fee')]);
}

// A new signing secret still replaces the saved one after the usual verification.
$page->set('data.settings.stripe_webhook_secret', 'whsec_replaced')->call('save');
check($saved('stripe_webhook_secret') === 'whsec_replaced' && $saved('stripe_secret_key') === $credentials['stripe_secret_key'],
    'A typed secret replaces only its own saved value');

$fresh = Livewire::test(EditGateway::class, ['record' => $nativeGateway->id]);
check($fresh->get('data.settings.stripe_webhook_secret') === null && !str_contains($fresh->html(), 'whsec_replaced')
    && !str_contains($fresh->html(), 'whsec_savedsecret')
    && str_ends_with($fresh->instance()->form->getComponentByStatePath('settings.stripe_webhook_secret')->getPlaceholder(), '••••aced'),
    'The replaced secret is masked when the editor opens again');

// Create is different from an upgrade. A new gateway has no working settings to fall back on.
$nativeGateway->delete();
$staffRole->update(['permissions' => array_merge($staffRole->permissions, ['admin.gateways.create'])]);
auth()->login($staff->refresh());
config(['cache.default' => 'file']);
$mailbox->flush();
$mailbox->pull();
$calls = count($GLOBALS['stripeCalls']);
$create = Livewire::test(CreateGateway::class)->set('data.name', 'Card payments')->set('data.extension', 'AeStripe');
foreach ($credentials as $key => $value) $create->set('data.settings.' . $key, $value);
$create->call('create');
$draft = App\Models\Gateway::where('extension', 'AeStripe')->firstOrFail();
same('Only the established gateway remains available after a failed settings save',
    [[['AeStripe'], ['AeStripe']], [[], []]], [$legacy, $listed()]);
same('The cache refusal makes no provider call', $calls, count($GLOBALS['stripeCalls']));
foreach ($credentials as $key => $value) {
    check($draft->settings()->where('key', $key)->first()?->value === $value, "Create keeps the submitted $key for retry");
}
$mailbox->flush();
same('Create reports only the refusal', ['danger'], array_column($mailbox->pull(), 'status'));
check(str_ends_with($create->effects['redirect'] ?? '', '/edit'), 'Create returns to the saved gateway for retry');

nativeSharedCache();
$GLOBALS['stripeHandler'] = $refuseWebhook;
$retry = Livewire::test(EditGateway::class, ['record' => $draft->id]);
check(!array_diff(array_keys($retry->get('data.settings')), array_column($gateway->getConfig(), 'name')),
    'The editor sends only form settings during setup');
$retry->call('save');
same('Retry reaches the webhook check after fixing the cache', [...$rights, '/account', '/webhook_endpoints'],
    array_column(array_slice($GLOBALS['stripeCalls'], $calls), 1));
same('Failed first verification blocks checkout and card setup', [[], []], $listed());
check(AeStripe::firstVerificationPending($draft), 'The gateway tells hosts that the first verification failed');
auth()->login($owner);
$calls = count($GLOBALS['stripeCalls']);
rejects(fn () => App\Helpers\ExtensionHelper::pay($draft->fresh(), nativeInvoice(123)), Rules::PAUSED);
same('Paying an invoice directly makes no Stripe request during setup', $calls, count($GLOBALS['stripeCalls']));
auth()->login($staff);
$GLOBALS['stripeHandler'] = $verifyEndpoint;
Livewire::test(EditGateway::class, ['record' => $draft->id])->call('save');
same('A successful retry enables checkout and card setup', [['AeStripe'], ['AeStripe']], $listed());
check(!AeStripe::firstVerificationPending($draft), 'The gateway tells hosts once verification succeeds');
$draft->delete();

// Switching the gateway type also starts a first verification, even on an existing enabled row.
$switched = App\Models\Gateway::create(['name' => 'Existing gateway', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => true]);
$GLOBALS['stripeHandler'] = $refuseWebhook;
$edit = Livewire::test(EditGateway::class, ['record' => $switched->id])->set('data.extension', 'AeStripe');
foreach ($credentials as $key => $value) $edit->set('data.settings.' . $key, $value);
$edit->call('save');
check(!$edit->instance()->getErrorBag()->any(), 'Switching the gateway type passes form validation');
same('Changing the gateway type cannot bypass first verification', ['AeStripe', true, [[], []]],
    [$switched->refresh()->extension, AeStripe::firstVerificationPending($switched), $listed()]);
$switched->delete();
$GLOBALS['stripeHandler'] = $verifyEndpoint;
$nativeGateway->restore();

// Other gateways can use the same names. Their fields keep native formatting and dehydration.
$bundled = App\Models\Gateway::create(['name' => 'Bundled Stripe', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => false]);
foreach ($credentials as $key => $value) $bundled->settings()->create(['key' => $key, 'value' => $value, 'encrypted' => $key !== 'stripe_publishable_key']);
$other = Livewire::test(EditGateway::class, ['record' => $bundled->id]);
foreach (['stripe_secret_key', 'stripe_webhook_secret'] as $key) {
    $field = $other->instance()->form->getComponentByStatePath('settings.' . $key);
    check($other->get('data.settings.' . $key) === $credentials[$key], "Another gateway's saved $key still shows");
    foreach ([null, '', '  ', 'other-secret', '0'] as $value) {
        $field->state($value)->callAfterStateHydrated();
        check(data_get($other->instance(), $field->getStatePath()) === $value, "Another gateway's $key keeps its hydrated value");
        check($field->getStateToDehydrate($value) === [$field->getStatePath() => $value === '' ? null : $value],
            "Another gateway's $key keeps native blank and populated submission values");
    }
}

// First enable must find the endpoint created from the named route, even before AeStripe boots.
url()->forceRootUrl('https://billing.example.com/billing(v2)/');
app('router')->getRoutes()->refreshNameLookups();
$endpointUrl = route('extensions.gateways.ae-stripe.webhook');
$coldRoutes = new Illuminate\Routing\RouteCollection;
app('router')->setRoutes($coldRoutes);
url()->setRoutes($coldRoutes);
$nativeGateway->settings()->where('key', 'ae_stripe_webhook_continuity')->delete();
$GLOBALS['stripeHandler'] = fn ($verb, $path) => match ([$verb, $path]) {
    ['get', '/account'] => ['id' => 'acct_fixture'],
    ['get', '/webhook_endpoints'] => ['data' => [['id' => 'we_fixture', 'url' => $endpointUrl,
        'status' => 'enabled', 'enabled_events' => ['*'], 'api_version' => StripeRequest::API_VERSION]], 'has_more' => false],
    default => $rightsHeld($verb, $path),
};
$calls = count($GLOBALS['stripeCalls']);
$gateway->enabled($nativeGateway);
check(json_decode($saved('ae_stripe_webhook_continuity'), true)['endpoint'] === 'we_fixture'
    && array_column(array_slice($GLOBALS['stripeCalls'], $calls), 1) === [...$rights, '/account', '/webhook_endpoints'],
    'First enable matches the encoded named-route endpoint without a provider write');

// Core still boots and lists a disabled gateway, so AE Stripe stays out of checkout and card setup until the bundled row is deleted.
same('A disabled bundled row keeps AE Stripe out of checkout and saved-method setup', [['Stripe'], ['Stripe']], $listed());
$bundled->delete();
same('Deleting the bundled row offers AE Stripe again', [['AeStripe'], ['AeStripe']], $listed());
