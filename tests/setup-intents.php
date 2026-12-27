<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Models\{Gateway, User};
use Illuminate\Support\Facades\{Auth, DB, Http};
use Paymenter\Extensions\Gateways\AeStripe\AeStripe;

$savedSetupState = [User::$row, Gateway::$enabled, Auth::$id, Http::$handler];
$setupUser = User::$row = new User(new \App\Models\Properties('cus_owner'));
Gateway::$enabled = true;
Auth::$id = $setupUser->id;
$setupGateway = new AeStripe(['stripe_secret_key' => 'fake-secret']);
$remoteSetups = [];
$setupKeys = [];
$loseSetupResponse = false;
Http::$handler = function ($verb, $path, $data) use (&$remoteSetups, &$setupKeys, &$loseSetupResponse, $setupUser) {
    if ($path === '/customers/cus_owner') return ['id' => 'cus_owner'];
    if ($verb === 'post' && $path === '/setup_intents') {
        check(!DB::$userLocked, 'Setup creation does not hold the user lock during HTTP');
        $key = end(Http::$calls)[3]['Idempotency-Key'] ?? '';
        $setupKeys[] = $key;
        $id = 'seti_cycle_' . ($key === '' ? count($setupKeys) : (array_search($key, array_unique($setupKeys), true) + 1));
        $remoteSetups[$id] ??= (object) ['id' => $id, 'client_secret' => 'fixture-secret',
            'customer' => $data['customer'], 'status' => 'requires_payment_method', 'metadata' => (object) $data['metadata']];
        if ($loseSetupResponse) { $loseSetupResponse = false; throw new RuntimeException('Setup response lost'); }
        return $remoteSetups[$id];
    }
    if ($verb === 'get' && str_starts_with($path, '/setup_intents/')) return $remoteSetups[basename($path)];
    throw new RuntimeException('Unexpected setup request: ' . $path);
};
$firstSetup = $setupGateway->createBillingAgreement($setupUser)['data']['intent'];
for ($i = 0; $i < 8; $i++) {
    $reopened = $setupGateway->createBillingAgreement($setupUser)['data']['intent'];
    check($reopened === $firstSetup, 'Reopen reuses the unfinished SetupIntent after a decline');
}
check(count($remoteSetups) === 1 && count($setupKeys) === 1, 'Repeated opens create one SetupIntent');
check($setupKeys[0] !== '', 'Setup creation uses a persisted retry key');
$setupClaim = fn () => DB::table('ae_stripe_setup_claims')->where('user_id', $setupUser->id);
$setupClaim()->update(['digest' => hash('sha256', 'previous-release-payload')]);
check($setupGateway->createBillingAgreement($setupUser)['data']['intent'] === $firstSetup,
    'A stored intent survives changes to creation-only metadata across upgrades');
foreach (['requires_confirmation', 'requires_action'] as $status) {
    $remoteSetups[$firstSetup]->status = $status;
    check($setupGateway->createBillingAgreement($setupUser)['data']['intent'] === $firstSetup, 'Reuse setup status ' . $status);
}
$remoteSetups[$firstSetup]->status = 'processing';
rejects(fn () => $setupGateway->createBillingAgreement($setupUser), 'HTTP 409');
check(count($setupKeys) === 1, 'Processing setup cannot start a competing intent');
$remoteSetups[$firstSetup]->status = 'requires_payment_method';
foreach (['customer' => 'cus_other', 'user_id' => '99', 'is_billing_agreement' => '0', 'ae_stripe_gateway' => '0'] as $field => $bad) {
    $target = $field === 'customer' ? $remoteSetups[$firstSetup] : $remoteSetups[$firstSetup]->metadata;
    $original = $target->$field;
    $target->$field = $bad;
    rejects(fn () => $setupGateway->createBillingAgreement($setupUser), 'HTTP 409');
    $target->$field = $original;
}
foreach (['succeeded', 'canceled'] as $status) {
    $last = array_key_last($remoteSetups);
    $remoteSetups[$last]->status = $status;
    $next = $setupGateway->createBillingAgreement($setupUser)['data']['intent'];
    check($next !== $last, 'A terminal setup permits a new method after ' . $status);
}
// Interleave a second opener after the first has committed its creation key.
$setupClaim()->delete();
$remoteBefore = count($remoteSetups);
$keysBefore = count($setupKeys);
$interleavedSetup = null;
DB::$afterTransaction = function () use ($setupGateway, $setupUser, &$interleavedSetup) {
    DB::$afterTransaction = function () use ($setupGateway, $setupUser, &$interleavedSetup) {
        $interleavedSetup = $setupGateway->createBillingAgreement($setupUser)['data']['intent'];
    };
};
$parallelSetup = $setupGateway->createBillingAgreement($setupUser)['data']['intent'];
check($parallelSetup === $interleavedSetup && count($remoteSetups) === $remoteBefore + 1,
    'Overlapping creation requests reuse one remote SetupIntent');
check(count($setupKeys) === $keysBefore + 2 && $setupKeys[$keysBefore] === end($setupKeys),
    'Overlapping requests send the same committed idempotency key');
$remoteSetups[$parallelSetup]->status = 'succeeded';
$remoteBefore = count($remoteSetups);
DB::$afterTransaction = function () use ($setupGateway, $setupUser, &$interleavedSetup) {
    DB::$afterTransaction = function () use ($setupGateway, $setupUser, &$interleavedSetup) {
        $interleavedSetup = $setupGateway->createBillingAgreement($setupUser)['data']['intent'];
    };
};
$parallelSetup = $setupGateway->createBillingAgreement($setupUser)['data']['intent'];
check($parallelSetup === $interleavedSetup && count($remoteSetups) === $remoteBefore + 1,
    'Concurrent terminal rotation preserves the newer unfinished attempt');
$normalHandler = Http::$handler;
Http::$handler = function ($verb, $path, $data) use ($normalHandler) {
    if (str_starts_with($path, '/setup_intents/')) throw new RuntimeException('Setup lookup failed');
    return $normalHandler($verb, $path, $data);
};
$before = count($setupKeys);
rejects(fn () => $setupGateway->createBillingAgreement($setupUser), 'Setup lookup failed');
check(count($setupKeys) === $before, 'Failed lookup cannot create a replacement setup');
Http::$handler = $normalHandler;
$storedBefore = (array) $setupClaim()->first();
$missingSetup = new \Illuminate\Http\Client\RequestException(404, ['error' => ['code' => 'resource_missing']]);
Http::$handler = function ($verb, $path, $data) use ($normalHandler, $missingSetup) {
    if (str_starts_with($path, '/setup_intents/')) throw $missingSetup;
    return $normalHandler($verb, $path, $data);
};
$before = count($setupKeys);
try {
    $setupGateway->createBillingAgreement($setupUser);
    throw new RuntimeException('Expected missing setup lookup to propagate');
} catch (\Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException $error) {
    check($error->error->status === 404 && $error->error->code === 'resource_missing', 'Missing setup lookup requires reconciliation in its original account');
}
check(count($setupKeys) === $before && (array) $setupClaim()->first() === $storedBefore,
    'A 404 lookup retains the unresolved intent without creating a replacement');
Http::$handler = $normalHandler;
$storedBefore = (array) $setupClaim()->first();
$changedCustomer = clone $setupUser;
$changedCustomer->props = new \App\Models\Properties('cus_changed');
User::$row = $changedCustomer;
Http::$handler = function ($verb, $path, $data) use ($normalHandler) {
    if ($path === '/customers/cus_changed') return ['id' => 'cus_changed'];
    return $normalHandler($verb, $path, $data);
};
rejects(fn () => $setupGateway->createBillingAgreement($changedCustomer), 'HTTP 409');
check((array) $setupClaim()->first() === $storedBefore, 'Changed customer retains the unresolved setup for reconciliation');
$remoteSetups[$parallelSetup]->status = 'succeeded';
$changedCustomer->props->customer = 'cus_owner';
Http::$handler = function ($verb, $path, $data) use ($normalHandler) {
    if ($path === '/customers/cus_owner') return ['id' => 'cus_owner', 'deleted' => true];
    if ($path === '/customers' && $verb === 'post') return ['id' => 'cus_replacement'];
    return $normalHandler($verb, $path, $data);
};
$replacementSetup = $setupGateway->createBillingAgreement($changedCustomer)['data']['intent'];
check($replacementSetup !== $parallelSetup && $remoteSetups[$replacementSetup]->customer === 'cus_replacement',
    'Replacing a deleted customer rotates the old terminal intent and permits account setup');
User::$row = $setupUser;
Http::$handler = $normalHandler;
$setupClaim()->delete();
$loseSetupResponse = true;
rejects(fn () => $setupGateway->createBillingAgreement($setupUser), 'Setup response lost');
$lostKey = end($setupKeys);
$setupGateway->createBillingAgreement($setupUser);
check($lostKey === end($setupKeys), 'Lost setup response retries with the committed key');
// The first request's key expires before its reply arrives. The form opens again, and the late reply changes nothing.
$setupClaim()->delete();
$lateSetup = $reopened = null;
Http::$handler = function ($verb, $path, $data) use ($normalHandler, $setupGateway, $setupUser, $setupClaim, &$lateSetup, &$reopened) {
    $answer = $normalHandler($verb, $path, $data);
    if ($verb !== 'post' || $path !== '/setup_intents' || $lateSetup) return $answer;
    $lateSetup = $answer;
    $setupClaim()->update(['created' => time() - 86400]);
    $reopened = $setupGateway->createBillingAgreement($setupUser)['data']['intent'];
    return $answer;
};
rejects(fn () => $setupGateway->createBillingAgreement($setupUser), 'HTTP 409');
Http::$handler = $normalHandler;
check($reopened !== null && $reopened !== $lateSetup->id && $setupGateway->createBillingAgreement($setupUser)['data']['intent'] === $reopened,
    'An expired unanswered creation opens the form on a new setup, and its late reply cannot replace that setup');
$lateSetup->status = 'succeeded'; $agreements = App\Helpers\ExtensionHelper::$agreements;
$setupGateway->setupAgreement(new Illuminate\Http\Request(['setup_intent' => $lateSetup->id]));
check(App\Helpers\ExtensionHelper::$agreements === $agreements, 'The late setup, which the customer never confirmed, saves no card');
Auth::$id = 99;
$before = count(Http::$calls);
rejects(fn () => $setupGateway->createBillingAgreement($setupUser), 'HTTP 403');
check(count(Http::$calls) === $before, 'Foreign user cannot retrieve or create a setup');
Auth::$id = $setupUser->id;
// Auto Pay charges a saved card or Link later; the form offers no other method.
$setupClaim()->delete();
$createdTypes = [];
Http::$handler = function ($verb, $path, $data) use ($normalHandler, &$createdTypes) {
    if ($verb === 'post' && $path === '/setup_intents') $createdTypes[] = $data['allowed_payment_method_types'] ?? null;
    return $normalHandler($verb, $path, $data);
};
$add = $setupGateway->createBillingAgreement($setupUser)['data']['intent'];
check($createdTypes === [['card', 'link']], 'Account setup offers only card and Link');
// Two open forms must never share the setup that carries their consent, even during a bank check.
$remoteSetups[$add]->status = 'requires_action';
$setupTables = DB::$tables;
foreach ([19, 20] as $old) {
    App\Helpers\ExtensionHelper::$agreements['pm_old'] = ['id' => $old, 'user_id' => 7, 'gateway_id' => 2, 'external_reference' => 'pm_old', 'deleted_at' => null];
    seedAutoPay($setupUser, $old);
    $replace = $setupGateway->createBillingAgreement($setupUser, $old)['data']['intent'];
    check($replace !== $add && ($remoteSetups[$replace]->metadata->ae_stripe_replaces ?? null) === (string) $old
        && $setupGateway->createBillingAgreement($setupUser, $old)['data']['intent'] === $replace,
        'Replace opens and reuses a separate setup for only the chosen old card');
}
check($setupGateway->createBillingAgreement($setupUser)['data']['intent'] !== $replace, 'Add cannot take over a replacement setup');
// A lost reply holds up neither the other form nor another card.
foreach ([[20, null], [null, 20], [20, 19]] as [$lost, $next]) {
    seedAutoPay($setupUser, $lost ?? $next);
    App\Helpers\ExtensionHelper::$agreements['pm_old']['id'] = $lost ?? $next;
    $setupClaim()->delete();
    $loseSetupResponse = true;
    rejects(fn () => $setupGateway->createBillingAgreement($setupUser, $lost), 'Setup response lost');
    $lostKey = end($setupKeys);
    if ($next) { App\Helpers\ExtensionHelper::$agreements['pm_old']['id'] = $next; seedAutoPay($setupUser, $next); }
    $opened = $remoteSetups[$setupGateway->createBillingAgreement($setupUser, $next)['data']['intent']];
    check(($opened->metadata->ae_stripe_replaces ?? null) === ($next ? (string) $next : null) && $lostKey !== end($setupKeys),
        'A setup for something else opens under its own key after a lost reply');
}
DB::$tables = $setupTables;
App\Helpers\ExtensionHelper::$agreements = $agreements;
$setupClaim()->delete();
[User::$row, Gateway::$enabled, Auth::$id, Http::$handler] = $savedSetupState;
