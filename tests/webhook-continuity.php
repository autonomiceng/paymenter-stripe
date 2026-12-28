<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Models\{Extension, Gateway, Properties};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Http, Route};
use Paymenter\Extensions\Gateways\AeStripe\AeStripe;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Endpoint;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

(function () {
    if (!Route::has('extensions.gateways.ae-stripe.webhook')) require __DIR__ . '/../extension/AeStripe/routes.php';
    $handler = Http::$handler; $rows = Gateway::$rows; $tables = DB::$tables; $bundled = Gateway::$bundledEnabled;
    $component = \Livewire\Livewire::$component;
    $config = ['stripe_secret_key' => 'rk_test_original', 'stripe_publishable_key' => 'pk_test_original', 'stripe_webhook_secret' => 'whsec_test'];
    $extension = new Extension(['id' => 3, 'enabled' => true, 'changed' => true]);
    $extension->settingValues = new Properties(''); $extension->settingValues->values = $config;
    DB::$tables['extensions'] = [['id' => 3, 'deleted_at' => null]];
    Gateway::$rows = ['AeStripe' => [$extension]];
    $gateway = new AeStripe($config);
    $events = ['payment_intent.succeeded', 'payment_intent.payment_failed', 'payment_intent.processing',
        'setup_intent.succeeded', 'subscription_schedule.canceled', 'invoice.created', 'invoice.payment_succeeded', 'charge.updated', 'charge.succeeded', 'customer.created'];
    $reversalEvents = ['refund.created', 'refund.updated', 'refund.failed', 'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed', 'charge.dispute.funds_reinstated', 'radar.early_fraud_warning.created'];
    $endpoint = (object) ['id' => 'we_existing', 'url' => route('extensions.gateways.ae-stripe.webhook'),
        'enabled_events' => $events, 'api_version' => '2026-12-16.endive', 'status' => 'enabled'];
    $endpoints = [$endpoint]; $failure = null; $secondPage = false; $creationCache = []; $loseCreation = false;
    // The rights the key lacks, Stripe's status and code when it refuses them, and the request that tries each right.
    $lacksRight = [403, 'more_permissions_required'];
    $denied = []; $refusal = $lacksRight;
    $probes = array_map(fn ($right) => $right[1] . ' ' . $right[2], Endpoint::KEY_RIGHTS);
    Http::$handler = function ($verb, $path, $data) use (&$endpoints, &$failure, &$secondPage, &$creationCache, &$loseCreation, &$denied, &$refusal, $probes) {
        check(DB::transactionLevel() === 0, 'Webhook verification HTTP runs outside every transaction');
        if ($failure === $verb) throw new RuntimeException('Synthetic provider detail must not be shown');
        $right = array_search("$verb $path", $probes, true);
        if (in_array($right, $denied, true)) throw new \Illuminate\Http\Client\RequestException($refusal[0], ['error' => ['type' => 'invalid_request_error', 'code' => $refusal[1]]]);
        if ($right && $path !== '/account') {
            if ($verb === 'get') return (object) ['data' => [], 'has_more' => false];
            throw new \Illuminate\Http\Client\RequestException(404, ['error' => ['type' => 'invalid_request_error']]);
        }
        if ($path === '/account') {
            $key = end(Http::$calls)[3]['Authorization'];
            return (object) ['id' => str_contains($key, 'otheraccount') ? 'acct_other' : 'acct_original'];
        }
        if ($path === '/webhook_endpoints' && $verb === 'get') {
            if ($secondPage && !isset($data['starting_after'])) return (object) ['data' => [(object) ['id' => 'we_unrelated', 'url' => 'https://example.invalid/other']], 'has_more' => true];
            return (object) ['data' => $endpoints, 'has_more' => false];
        }
        if ($path === '/webhook_endpoints' && $verb === 'post') {
            $key = end(Http::$calls)[3]['Idempotency-Key'];
            if (isset($creationCache[$key])) return $creationCache[$key];
            $number = count($creationCache);
            $created = json_decode(json_encode(['id' => 'we_new_' . $number, 'secret' => 'whsec_created_' . $number, 'created' => time(), 'status' => 'enabled'] + $data));
            $endpoints[] = $created; $creationCache[$key] = $created;
            if ($loseCreation) { $loseCreation = false; throw new \Illuminate\Http\Client\ConnectionException('Lost creation response'); }
            return $created;
        }
        if ($path === '/webhook_endpoints/we_existing' && $verb === 'post') {
            foreach ($data as $key => $value) $endpoints[0]->$key = $value;
            return $endpoints[0];
        }
        throw new RuntimeException('Unexpected continuity request');
    };
    try {
        $endpointCase = getenv('PAY_WEBHOOK_ENDPOINT_CASE');
        if (!$endpointCase && !getenv('PAY_PR95_CASE')) {
            // In the creating request Laravel has already indexed names, but AeStripe has not booted.
            $routes = [Route::$routes, Route::$definitions, Route::$names];
            Route::$routes = Route::$definitions = Route::$names = []; Route::$indexNames = false;
            $endpoints = [];
            $extension->settingValues->values = array_replace($config, ['stripe_secret_key' => 'rk_live_fixture',
                'stripe_publishable_key' => 'pk_live_fixture', 'stripe_webhook_secret' => '']);
            try {
                (new AeStripe($extension->settingValues->values))->enabled($extension);
                $saved = json_decode($extension->settingValues->values['ae_stripe_webhook_continuity'], true);
                check(count($endpoints) === 1 && $endpoints[0]->url === $endpoint->url
                    && $saved['endpoint'] === $endpoints[0]->id && $saved['credentials']['stripe_webhook_secret'] === $endpoints[0]->secret,
                    'First live enable creates and binds the same webhook URL as the booted gateway');
            } finally {
                [Route::$routes, Route::$definitions, Route::$names] = $routes; Route::$indexNames = true;
                $extension->settingValues->values = $config; $endpoints = [$endpoint]; $creationCache = [];
            }
        }
        // Keep each overlap independently selectable for red/green evidence.
        $baseHandler = Http::$handler;
        foreach ($endpointCase ? [] : ['revoke', 'url', 'verification'] as $race) {
            if (getenv('PAY_PR95_CASE') && getenv('PAY_PR95_CASE') !== 'webhook-' . $race) continue;
            $extension->settingValues->values = $config;
            $state = ['account' => 'acct_original', 'mode' => 'test', 'endpoint' => 'we_existing',
                'delivery' => 'endpoint', 'credentials' => $config, 'previous' => []];
            $extension->settingValues->values['ae_stripe_webhook_continuity'] = json_encode($state);
            $extension->settingValues->values['stripe_webhook_secret'] = 'whsec_overlap';
            $endpoint->url = $race === 'url' ? 'https://example.invalid/old' : route('extensions.gateways.ae-stripe.webhook');
            $endpoint->enabled_events = array_merge($events, $reversalEvents); $endpoints = [$endpoint];
            $interleaved = false; $nestedFailed = false; $outerFailed = false;
            $oldAppUrl = $GLOBALS['fakeAppUrl'] ?? null;
            Http::$handler = function ($verb, $path, $data) use ($baseHandler, $race, $gateway, $extension, &$interleaved, &$nestedFailed) {
                $pause = $race === 'url' ? $verb === 'post' && $path === '/webhook_endpoints/we_existing' : $path === '/account';
                if (!$interleaved && $pause) {
                    $interleaved = true;
                    if ($race === 'url') {
                        $GLOBALS['fakeAppUrl'] = 'https://moved.example.com';
                        $extension->settingValues->values['stripe_webhook_secret'] = 'whsec_selected';
                    }
                    if ($race === 'revoke') $extension->settingValues->values['stripe_revoke_previous_secrets'] = true;
                    $outerHandler = Http::$handler;
                    if ($race === 'verification') Http::$handler = fn () => throw new \Illuminate\Http\Client\ConnectionException('Verification failed');
                    try { $gateway->updated($extension); }
                    catch (\App\Exceptions\DisplayException $e) { $nestedFailed = true; }
                    Http::$handler = $outerHandler;
                }
                return $baseHandler($verb, $path, $data);
            };
            try { $gateway->updated($extension); }
            catch (\App\Exceptions\DisplayException $e) { $outerFailed = true; }
            Http::$handler = $baseHandler;
            if ($race === 'verification') {
                check($interleaved && ($outerFailed || $gateway->config('stripe_webhook_secret') === 'whsec_overlap'),
                    'A successful verification cannot report success after a failed shared verification restored old credentials');
            } else {
                // A blocked concurrent save retries after the active operation has released its shared guard.
                if ($nestedFailed) $gateway->updated($extension);
                $saved = json_decode($extension->settingValues->values['ae_stripe_webhook_continuity'], true);
                if ($race === 'revoke') check($interleaved && $saved['previous'] === []
                    && !$extension->settingValues->values['stripe_revoke_previous_secrets'],
                    'A concurrent explicit revocation is preserved and removes the outgoing secret');
                else check($interleaved && $endpoint->url === route('extensions.gateways.ae-stripe.webhook')
                    && $saved['credentials']['stripe_webhook_secret'] === 'whsec_selected',
                    'A delayed endpoint write cannot replace the URL selected by a newer save');
            }
            $GLOBALS['fakeAppUrl'] = $oldAppUrl;
        }
        if (getenv('PAY_PR95_CASE')) return;
        $stateKey = 'ae_stripe_webhook_continuity';
        foreach (['create-after-delete', 'create-after-abandoned-claim'] as $case) {
            if ($endpointCase && $endpointCase !== $case) continue;
            $endpoints = [];
            $extension->settingValues->values = $freshConfig = array_replace($config, ['stripe_webhook_secret' => '']);
            $gateway = new AeStripe($freshConfig);
            $loseCreation = true;
            $claimKey = 'ae_stripe_webhook_claim';
            $abandonedClaim = null;
            if ($case === 'create-after-abandoned-claim') {
                Http::$handler = function ($verb, $path, $data) use ($baseHandler, $extension, $claimKey, &$abandonedClaim) {
                    if ($verb === 'post' && $path === '/webhook_endpoints') $abandonedClaim = $extension->settingValues->values[$claimKey] ?? null;
                    return $baseHandler($verb, $path, $data);
                };
            }
            try { $gateway->updated($extension); } catch (\App\Exceptions\DisplayException $e) {}
            Http::$handler = $baseHandler;
            check(count($endpoints) === 1 && !isset($extension->settingValues->values[$stateKey]),
                'A lost create response leaves one Stripe endpoint without a local binding');
            if ($case === 'create-after-abandoned-claim') {
                check($abandonedClaim !== null, 'The interrupted save has an outstanding claim');
                $extension->settingValues->values[$claimKey] = $abandonedClaim;
            }
            $deleted = $endpoints[0]->id;
            $endpoints = [];
            $gateway->updated($extension);
            $saved = json_decode($extension->settingValues->values[$stateKey], true);
            check(count($endpoints) === 1 && $endpoints[0]->id !== $deleted && $saved['endpoint'] === $endpoints[0]->id
                && $saved['credentials']['stripe_webhook_secret'] === $endpoints[0]->secret,
                "$case creates and binds a new endpoint after deleting the first one");
            $creationCache = [];
        }
        if (!$endpointCase || $endpointCase === 'replacement-overlap') {
            $endpoint->enabled_events = array_merge($events, $reversalEvents);
            $endpoints = [$endpoint];
            $extension->settingValues->values = array_replace($config, ['stripe_webhook_secret' => 'whsec_replacement',
                $stateKey => json_encode(['account' => 'acct_original', 'mode' => 'test', 'endpoint' => 'we_deleted',
                    'delivery' => 'endpoint', 'credentials' => $config, 'previous' => [['secret' => 'whsec_older', 'until' => null]]])]);
            $gateway = new AeStripe($extension->settingValues->values);
            $gateway->updated($extension);
            $state = json_decode($extension->settingValues->values[$stateKey], true);
            check($state['endpoint'] === $endpoint->id && $state['credentials']['stripe_webhook_secret'] === 'whsec_replacement'
                && $state['previous'] === [], 'A replacement endpoint starts with no overlap from the previous endpoint');
        }
        if ($endpointCase && $endpointCase !== 'pasted-secret') return;

        $extension->settingValues->values = $config; $gateway = new AeStripe($config);
        $endpoint->url = route('extensions.gateways.ae-stripe.webhook'); $endpoint->enabled_events = $events;
        $endpoints = [$endpoint];
        $gateway->upgraded();
        Http::$calls = [];
        invoke($gateway, 'retryReceiptReturns');
        check(!array_filter(Http::$calls, fn ($call) => str_starts_with($call[1], '/webhook_endpoints')),
            'The receipt-return sweep makes no webhook endpoint requests when an unbound endpoint matches the gateway URL');

        $gateway = new AeStripe($extension->settingValues->values);
        $gateway->updated($extension);
        $subscriptionUpdates = array_values(array_filter(Http::$calls, fn ($c) => $c[0] === 'post' && $c[1] === '/webhook_endpoints/we_existing'));
        check(count($subscriptionUpdates) === 1 && !array_diff($reversalEvents, $endpoints[0]->enabled_events)
            && $endpoints[0]->id === 'we_existing' && $gateway->config('stripe_webhook_secret') === 'whsec_test',
            'Upgrading adds refund and dispute subscriptions in place with the original endpoint and signing secret');
        $state = json_decode($extension->settingValues->values[$stateKey], true);
        check($state['account'] === 'acct_original' && $state['endpoint'] === 'we_existing', 'Saving pins the Stripe account and endpoint without proving the signing secret');
        if ($endpointCase === 'pasted-secret') return;
        $extension->settingValues->values['stripe_link_display'] = 'inside_card';
        $beforeSettings = $extension->settingValues->values; $before = count(Http::$calls);
        $failure = 'get'; // An unrelated edit must also succeed while Stripe is unreachable.
        $gateway->updated($extension);
        check(count(Http::$calls) === $before && $extension->settingValues->values === $beforeSettings,
            'Changing only how Link shows makes zero Stripe requests and leaves verified credentials and state untouched');
        $failure = null;
        $older = json_decode($extension->settingValues->values[$stateKey], true);
        $older['events'] = array_slice($older['events'] ?? [], 0, -1);
        $extension->settingValues->values[$stateKey] = json_encode($older);
        $added = array_pop($endpoints[0]->enabled_events);
        $gateway->updated($extension);
        check(in_array($added, $endpoints[0]->enabled_events, true) && $gateway->config('stripe_webhook_secret') === 'whsec_test',
            'After an update adds an event, saving with unchanged keys subscribes the same endpoint to it');
        foreach (['stripe_secret_key' => 'rk_test_single_change', 'stripe_publishable_key' => 'pk_test_single_change',
            'stripe_webhook_secret' => 'whsec_single_change'] as $name => $value) {
            $original = $extension->settingValues->values[$name];
            $extension->settingValues->values[$name] = $value; $before = count(Http::$calls);
            $gateway->updated($extension);
            $requests = array_slice(Http::$calls, $before);
            $rights = $name === 'stripe_secret_key' ? array_column(Endpoint::KEY_RIGHTS, 2) : [];
            check(array_column($requests, 1) === [...$rights, '/account', '/webhook_endpoints'] && $gateway->config($name) === $value,
                'Changing one Stripe credential checks the account and full endpoint list, and a new restricted key\'s rights: ' . $name);
            $extension->settingValues->values[$name] = $original; $gateway->updated($extension);
        }
        // Only Stripe's code for a missing right counts. After any other 403, a rate limit or a server error the save can't tell.
        $kept = $gateway->config('stripe_secret_key');
        foreach ([[array_keys($probes), $lacksRight], [['Customer Sessions', 'Payment Disputes'], $lacksRight],
            [array_keys($probes), [403, null]], [['Customer Sessions'], [429, null]], [['Customer Sessions'], [500, null]]] as [$denied, $refusal]) {
            $extension->settingValues->values['stripe_secret_key'] = 'rk_test_limited'; $before = count(Http::$calls);
            $message = paymentStops(fn () => $gateway->updated($extension));
            same("A save names every missing right with its level, and none when Stripe answers $refusal[0] $refusal[1]", $refusal === $lacksRight ? $denied : [],
                array_keys(array_filter(Endpoint::KEY_RIGHTS, fn ($level, $right) => str_contains($message, "$right ($level[0])"), ARRAY_FILTER_USE_BOTH)));
            check($extension->settingValues->values['stripe_secret_key'] === $kept
                && !in_array('/webhook_endpoints', array_column(array_slice(Http::$calls, $before), 1), true),
                'A key whose rights are missing or unknown is refused before the webhook is read or created, and the saved key stays');
        }
        [$denied, $refusal] = [['Customer Sessions'], $lacksRight];
        $extension->settingValues->values['stripe_secret_key'] = 'sk_test_full'; $before = count(Http::$calls);
        $gateway->updated($extension);
        check(array_column(array_slice(Http::$calls, $before), 1) === ['/account', '/webhook_endpoints'], 'A secret key has every right, so none is tried');
        $denied = [];
        $extension->settingValues->values['stripe_secret_key'] = $kept; $gateway->updated($extension);
        $endpoint->url = 'https://old.example.invalid/extensions/ae-stripe/webhook';
        foreach ([['api_version', '2019-10-08'], ['api_version', null], ['status', 'disabled']] as [$field, $value]) {
            [$endpoint->api_version, $endpoint->status, $endpoint->$field] = [StripeRequest::API_VERSION, 'enabled', $value];
            $before = count(Http::$calls);
            $previousKey = $gateway->config('stripe_secret_key');
            $extension->settingValues->values['stripe_secret_key'] = 'rk_test_mismatched_version';
            $refused = false;
            try {
                $gateway->updated($extension);
            } catch (\App\Exceptions\DisplayException $e) {
                $refused = true;
            }
            check($refused && $extension->settingValues->values['stripe_secret_key'] === $previousKey
                && array_column(array_slice(Http::$calls, $before + count($probes)), 0) === ['get', 'get'],
                "A credential save refuses an endpoint before writing to Stripe when its $field is " . ($value ?? 'null'));
        }
        $endpoint->status = 'enabled';
        // The saves below keep this endpoint: an earlier version of the same Stripe release needs no replacement.
        $endpoint->api_version = '2000-01-01' . strrchr(StripeRequest::API_VERSION, '.');
        $endpoint->url = route('extensions.gateways.ae-stripe.webhook');
        $extension->settingValues->values = $beforeSettings;
        $gateway = new AeStripe($beforeSettings);
        $before = count(Http::$calls); $secondPage = true;
        $extension->settingValues->values['stripe_secret_key'] = 'rk_test_replacement';
        $extension->settingValues->values['stripe_webhook_secret'] = 'whsec_rotated';
        $gateway->updated($extension);
        check($gateway->config('stripe_secret_key') === 'rk_test_replacement', 'A replacement key on the same account takes effect after verification');
        check(!array_filter(array_slice(Http::$calls, $before + count($probes)), fn ($call) => $call[0] !== 'get'), 'A settings edit reuses a matching endpoint found on a later page without deleting it');
        $oldRequest = eventRequest((object) ['id' => 'pi_paid_inflight', 'metadata' => (object) ['ae_stripe_gateway' => '1']], type: 'payment_intent.succeeded');
        check($gateway->webhook($oldRequest)['status'] === 200, 'A delivery signed before rotation remains verifiable');
        $pending = json_decode($extension->settingValues->values[$stateKey], true);
        check($pending['previous'][0]['until'] === null, 'The outgoing secret has no expiry until a delivery proves the replacement');
        check($gateway->oldWebhookSecretWorks($extension), 'A host can offer to stop a replaced secret while it works');
        $freshGateway = new AeStripe($config); // A request that started before the edit.
        $body = $oldRequest->body; $at = time();
        $newRequest = new Request(body: $body, signature: 't=' . $at . ',v1=' . hash_hmac('sha256', $at . '.' . $body, 'whsec_rotated'));
        check($freshGateway->webhook($newRequest)['status'] === 200 && $freshGateway->config('stripe_secret_key') === 'rk_test_replacement', 'A request started before rotation refreshes the saved signing secrets');
        $state = json_decode($extension->settingValues->values[$stateKey], true); $deadline = $state['previous'][0]['until'];
        check($deadline >= time() + 72 * 3600 - 5 && $deadline <= time() + 72 * 3600,
            'The first delivery proving the replacement starts the outgoing secret\'s 72-hour clock');
        $state['previous'][0]['until'] = $deadline -= 10;
        $extension->settingValues->values[$stateKey] = json_encode($state);
        $gateway->webhook($newRequest);
        $gateway->updated($extension);
        check(json_decode($extension->settingValues->values[$stateKey], true)['previous'][0]['until'] === $deadline, 'Later deliveries and ordinary edits do not extend the old secret deadline');
        $state['previous'][0]['until'] = time() - 1; $extension->settingValues->values[$stateKey] = json_encode($state);
        check($gateway->webhook($oldRequest)['status'] === 400 && $gateway->webhook($newRequest)['status'] === 200, 'Expired old secrets stop authenticating while the current secret keeps working');
        check(!$gateway->oldWebhookSecretWorks($extension), 'An expired secret leaves a host nothing to stop');
        // A mistyped nonempty secret must never time out the secret Stripe actually uses.
        $extension->settingValues->values['stripe_webhook_secret'] = 'whsec_typo';
        $gateway->updated($extension);
        $pending = json_decode($extension->settingValues->values[$stateKey], true);
        check($pending['previous'][0]['secret'] === 'whsec_rotated' && $pending['previous'][0]['until'] === null
            && $gateway->webhook($newRequest)['status'] === 200, 'A wrong saved secret keeps genuine deliveries accepted without an expiry');
        $extension->settingValues->values['stripe_webhook_secret'] = 'whsec_rotated';
        $gateway->updated($extension); $gateway->webhook($newRequest);
        check($gateway->config('stripe_webhook_secret') === 'whsec_rotated', 'An outgoing secret without a deadline can be restored to fix a typo');

        // Admin A opens the form, admin B rolls and saves C, then A saves its stale B field.
        $staleAdmin = new AeStripe($extension->settingValues->values);
        $extension->settingValues->values['stripe_webhook_secret'] = 'whsec_second_rotation';
        $gateway->updated($extension);
        $secondRequest = new Request(body: $body, signature: 't=' . $at . ',v1=' . hash_hmac('sha256', $at . '.' . $body, 'whsec_second_rotation'));
        check($gateway->webhook($secondRequest)['status'] === 200, 'The first admin save accepts a delivery proving the real rotation');
        $extension->settingValues->values['stripe_webhook_secret'] = 'whsec_rotated';
        $staleAdmin->updated($extension);
        $stale = json_decode($extension->settingValues->values[$stateKey], true);
        check($gateway->webhook($newRequest)['status'] === 200, 'The old B delivery still verifies inside its overlap after the stale save');
        $afterOldDelivery = json_decode($extension->settingValues->values[$stateKey], true);
        foreach ($afterOldDelivery['previous'] as &$entry) $entry['until'] = time() - 1;
        unset($entry);
        $extension->settingValues->values[$stateKey] = json_encode($afterOldDelivery);
        $at = time();
        $freshSecondRequest = new Request(body: $body, signature: 't=' . $at . ',v1=' . hash_hmac('sha256', $at . '.' . $body, 'whsec_second_rotation'));
        check($gateway->webhook($freshSecondRequest)['status'] === 200
            && $stale['credentials']['stripe_webhook_secret'] === 'whsec_second_rotation'
            && $extension->settingValues->values['stripe_webhook_secret'] === 'whsec_second_rotation',
            'B to C proof, stale B save and old B delivery cannot retire C: its fresh paid delivery verifies after overlap expiry');

        foreach (['rk_test_otheraccount', 'rk_live_original'] as $invalidKey) {
            $extension->settingValues->values['stripe_secret_key'] = $invalidKey;
            try { $gateway->updated($extension); throw new RuntimeException('Expected refusal'); }
            catch (\App\Exceptions\DisplayException $e) {
                check(!str_contains($e->getMessage(), $invalidKey), 'Account or mode refusal never exposes an API key');
            }
            check($extension->settingValues->values['stripe_secret_key'] === 'rk_test_replacement', 'A refused credential edit restores the accepted key');
        }
        $extension->settingValues->values['stripe_webhook_secret'] = '';
        rejects(fn () => $gateway->updated($extension), "Copy this endpoint's signing secret from Stripe, then save again. Its deliveries were kept.");
        check($extension->settingValues->values['stripe_webhook_secret'] === 'whsec_second_rotation', 'Clearing the signing secret preserves the old accepted secret and endpoint');
        $endpoint->url = 'https://old.example.invalid/extensions/ae-stripe/webhook';
        $extension->settingValues->values['stripe_publishable_key'] = 'pk_test_site_moved';
        $gateway->updated($extension);
        check($endpoint->url === route('extensions.gateways.ae-stripe.webhook'), 'A site URL change updates the same endpoint, keeping pending deliveries and its signing secret');
        $extension->settingValues->values['stripe_webhook_secret'] = 'whsec_emergency';
        $gateway->updated($extension);
        check($gateway->webhook($freshSecondRequest)['status'] === 200, 'The outgoing secret still verifies before explicit revocation');
        $extension->settingValues->values['stripe_revoke_previous_secrets'] = true;
        $gateway->updated($extension);
        $at = time();
        $emergencyRequest = new Request(body: $body, signature: 't=' . $at . ',v1=' . hash_hmac('sha256', $at . '.' . $body, 'whsec_emergency'));
        check($gateway->webhook($freshSecondRequest)['status'] === 400 && $gateway->webhook($emergencyRequest)['status'] === 200,
            'Explicit revocation immediately refuses the leaked outgoing secret while accepting its replacement');
        check(json_decode($extension->settingValues->values[$stateKey], true)['previous'] === []
            && !$extension->settingValues->values['stripe_revoke_previous_secrets'] && !$gateway->config('stripe_revoke_previous_secrets'),
            'Revocation clears all previous secrets and resets its one-shot setting');
        foreach ([false, true] as $failedFirstSave) {
            $page = \Livewire\Livewire::$component = new \App\Admin\Resources\GatewayResource\Pages\EditGateway($extension);
            $page->data = ['settings' => array_intersect_key($extension->settingValues->values, array_column($gateway->getConfig(), null, 'name'))];
            $workingSecret = $page->data['settings']['stripe_webhook_secret'];
            $page->data['settings']['stripe_webhook_secret'] = 'whsec_form_replacement_' . (int) $failedFirstSave;
            $page->data['settings']['stripe_revoke_previous_secrets'] = true;
            // Native EditGateway persists submitted fields, invokes the hook, and does not refill the form.
            $saveForm = function () use ($page, $extension, $gateway) {
                $extension->settingValues->values = array_replace($extension->settingValues->values, $page->data['settings']);
                $gateway->updated($extension);
            };
            // A refusal after the endpoint list read still reaches the editor.
            if ($failedFirstSave) $endpoints[] = (object) ['id' => 'we_duplicate', 'url' => route('extensions.gateways.ae-stripe.webhook')];
            if ($failedFirstSave) {
                $event = \Filament\Resources\Events\RecordSaved::class;
                $notifications = \Filament\Notifications\Notification::$sent;
                $refusal = null;
                // ExtensionHelper::call(mayFail: true) reports Exceptions and continues.
                try { $saveForm(); } catch (\Exception $e) { $refusal = $e->getMessage(); }
                $halted = false;
                try {
                    if ($listener = \Illuminate\Support\Facades\Event::$listeners[$event] ?? null) {
                        $listener($extension, $page->data, $page);
                    }
                } catch (\Filament\Support\Exceptions\Halt $e) { $halted = true; }
                check($halted && $refusal !== null
                    && array_slice(\Filament\Notifications\Notification::$sent, count($notifications)) === [$refusal],
                    'Native editor stops before its success notification and shows the actual refusal');
                unset(\Illuminate\Support\Facades\Event::$listeners[$event]);
                \Filament\Notifications\Notification::$sent = $notifications; array_pop($endpoints);
                check($extension->settingValues->values['stripe_webhook_secret'] === $workingSecret, 'A failed same-form save restores the working secret');
            } else {
                $saveForm(); $workingSecret = $page->data['settings']['stripe_webhook_secret'];
            }
            check($page->data['settings']['stripe_revoke_previous_secrets'] === false,
                'Every attempted save disarms the open form, including credential restoration after failure');
            $page->data['settings']['stripe_webhook_secret'] = 'whsec_form_typo';
            $failure = null; $saveForm(); // Same page, no refill/reload or fresh revocation selection.
            $at = time();
            $formWorkingRequest = new Request(body: $body, signature: 't=' . $at . ',v1=' . hash_hmac('sha256', $at . '.' . $body, $workingSecret));
            check($gateway->webhook($formWorkingRequest)['status'] === 200,
                'A later mistyped save in the same open form preserves genuine paid deliveries after success or failure');
            $page->data['settings']['stripe_webhook_secret'] = $workingSecret; $saveForm();
        }
        \Livewire\Livewire::$component = $component;
        $extension->settingValues->values['stripe_webhook_secret'] = 'whsec_after_emergency';
        $gateway->updated($extension);
        check($gateway->webhook($formWorkingRequest)['status'] === 200, 'A later ordinary rotation retains overlap because revocation does not stay enabled');
        $failure = 'get'; Gateway::$bundledEnabled = true;
        $extension->settingValues->values['stripe_secret_key'] = 'rk_test_failed';
        rejects(fn () => $gateway->enabled($extension), 'Stripe setup could not be verified. The previous credentials were kept. Check the API key permissions and save again.');
        check(Gateway::$bundledEnabled && $extension->settingValues->values['stripe_secret_key'] === 'rk_test_replacement', 'Failed verification preserves bundled Stripe and the existing key');
        $failure = null; $endpoints = []; $secondPage = false;
        $extension->settingValues->values = array_replace($config, ['stripe_webhook_secret' => '']);
        $gateway = new AeStripe(array_replace($config, ['stripe_webhook_secret' => '']));
        $before = count(Http::$calls); $loseCreation = true; Gateway::$bundledEnabled = true;
        paymentStops(fn () => $gateway->enabled($extension));
        check(Gateway::$bundledEnabled, 'A lost webhook creation reply leaves bundled Stripe enabled');
        $extension->settingValues->values['stripe_webhook_secret'] = $endpoints[0]->secret;
        $gateway = new AeStripe($extension->settingValues->values);
        $gateway->updated($extension);
        check(count($endpoints) === 1 && !array_diff($reversalEvents, $endpoints[0]->enabled_events),
            'A fresh endpoint subscribes to refunds and disputes and is preserved when its secret is pasted');
        check($extension->settingValues->values['stripe_webhook_secret'] === $endpoints[0]->secret, 'The fresh gateway saves the pasted endpoint signing secret');
        $creates = array_values(array_filter(array_slice(Http::$calls, $before), fn ($call) => $call[0] === 'post' && !in_array("post $call[1]", $probes, true)));
        check(count($creates) === 1 && !empty($creates[0][3]['Idempotency-Key']), 'Pasting the secret after a lost reply requires no further Stripe write');
        check(!array_filter(Http::$calls, fn ($call) => $call[0] === 'delete'), 'No credential edit deletes a Stripe endpoint');

        $endpoints = [];
        $extension->settingValues->values = $config;
        $gateway = new AeStripe($config); $before = count(Http::$calls);
        $gateway->updated($extension);
        $cliState = json_decode($extension->settingValues->values[$stateKey], true);
        check($cliState['account'] === 'acct_original' && $cliState['mode'] === 'test'
            && $cliState['endpoint'] === null && $cliState['delivery'] === 'stripe_cli'
            && $cliState['credentials'] === $config && $cliState['previous'] === [],
            'TEST mode with a saved secret and no endpoint saves verified CLI forwarding state');
        check(array_column(array_slice(Http::$calls, $before), 1) === [...array_column(Endpoint::KEY_RIGHTS, 2), '/account', '/webhook_endpoints'],
            'CLI forwarding verifies the account and endpoint list without creating an endpoint');
        $configFields = array_column((new AeStripe)->getConfig(), null, 'name');
        check(str_contains($configFields['stripe_webhook_secret']['description'], 'Webhooks: Stripe CLI forwarding (test mode)'),
            'The gateway webhook setting plainly shows test-mode CLI forwarding');
        check($gateway->webhook(eventRequest((object) ['id' => 'pi_cli', 'metadata' => (object) ['ae_stripe_gateway' => '1']]))['status'] === 200,
            'CLI-forwarded events authenticate with the saved signing secret');
        $extension->settingValues->values['stripe_link_display'] = 'inside_card_with_email';
        $beforeSettings = $extension->settingValues->values; $before = count(Http::$calls);
        $gateway->updated($extension);
        check(count(Http::$calls) === $before && $extension->settingValues->values === $beforeSettings,
            'Unrelated saves of verified CLI forwarding make zero Stripe requests');
        foreach ([['stripe_secret_key' => 'rk_test_otheraccount'],
            ['stripe_secret_key' => 'rk_live_original', 'stripe_publishable_key' => 'pk_live_original']] as $replacement) {
            $extension->settingValues->values = array_replace($beforeSettings, $replacement);
            rejects(fn () => $gateway->updated($extension), 'Keep this gateway on its original Stripe account and mode. Use a separate gateway for another account.');
            check(array_intersect_key($extension->settingValues->values, $config) === $config
                && json_decode($extension->settingValues->values[$stateKey], true) === $cliState,
                'CLI forwarding retains the original account and mode lock and restores refused credentials');
        }
        $extension->settingValues->values['stripe_webhook_secret'] = 'whsec_cli_rotated';
        $gateway->updated($extension);
        $rotatedCli = json_decode($extension->settingValues->values[$stateKey], true);
        check($rotatedCli['delivery'] === 'stripe_cli' && $rotatedCli['previous'] === [['secret' => 'whsec_test', 'until' => null]],
            'CLI forwarding retains outgoing secrets until a signed delivery proves the replacement');
        $extension->settingValues->values['stripe_revoke_previous_secrets'] = true; $before = count(Http::$calls);
        $gateway->updated($extension);
        check(json_decode($extension->settingValues->values[$stateKey], true)['previous'] === []
            && array_column(array_slice(Http::$calls, $before), 1) === ['/account', '/webhook_endpoints'],
            'Explicit CLI secret revocation runs verification even with unchanged credentials');
        // Stripe signs endpoint deliveries with the endpoint's own secret, never the CLI one.
        $endpoints = [$endpoint]; $cliBefore = json_decode($extension->settingValues->values[$stateKey], true);
        $extension->settingValues->values['stripe_revoke_previous_secrets'] = true;
        rejects(fn () => $gateway->updated($extension), 'Copy this endpoint\'s signing secret from Stripe, then save again. Its deliveries were kept.');
        check(json_decode($extension->settingValues->values[$stateKey], true) === $cliBefore,
            'A new endpoint cannot inherit the CLI forwarding secret');
        $extension->settingValues->values['stripe_webhook_secret'] = 'whsec_endpoint_new';
        $gateway->updated($extension);
        $moved = json_decode($extension->settingValues->values[$stateKey], true);
        check($moved['delivery'] === 'endpoint' && $moved['endpoint'] === 'we_existing'
            && $moved['credentials']['stripe_webhook_secret'] === 'whsec_endpoint_new',
            'Saving the endpoint signing secret moves CLI forwarding to the endpoint');
        $endpoints = [];

        $liveConfig = ['stripe_secret_key' => 'rk_live_original', 'stripe_publishable_key' => 'pk_live_original', 'stripe_webhook_secret' => 'whsec_live_fixture'];
        $extension->settingValues->values = $liveConfig;
        $gateway = new AeStripe($liveConfig); $before = count(Http::$calls);
        rejects(fn () => $gateway->updated($extension), 'The saved Stripe webhook is missing. Restore its endpoint or verify its delivery history before changing setup.');
        check(!isset($extension->settingValues->values[$stateKey])
            && array_intersect_key($extension->settingValues->values, $liveConfig) === $liveConfig
            && array_column(array_slice(Http::$calls, $before), 1) === [...array_column(Endpoint::KEY_RIGHTS, 2), '/account', '/webhook_endpoints'],
            'Live mode keeps the missing-endpoint refusal and credentials without creating CLI state or an endpoint');
        $configFields = array_column((new AeStripe)->getConfig(), null, 'name');
        check(!str_contains($configFields['stripe_webhook_secret']['description'], 'Stripe CLI forwarding'),
            'The live gateway never shows test-mode CLI forwarding');

    } finally {
        \Livewire\Livewire::$component = $component;
        Http::$handler = $handler; Gateway::$rows = $rows; DB::$tables = $tables; Gateway::$bundledEnabled = $bundled;
    }
})();
