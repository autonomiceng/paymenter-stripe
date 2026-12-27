<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, Invoice, Properties, User};
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB, Http, Session};
use Paymenter\Extensions\Gateways\AeStripe\AeStripe;
global $count;

$user = User::$row = new User(new Properties('cus_owner'));
clearCardRecords($user);
Invoice::$row = new Invoice($user);
Gateway::$rows = null;
Gateway::$enabled = Gateway::$present = true;
Gateway::$deleted = false;
BillingAgreement::$snapshot = null;
DB::$tables['services'] = [];
ExtensionHelper::$payments = [];
DB::$tables['ae_stripe_receipts'] = DB::$tables['ae_stripe_receipt_entries'] = [];
$gateway = new AeStripe(['stripe_secret_key' => 'fake-secret', 'stripe_webhook_secret' => 'whsec_test']);
$card = fn ($id) => (object) ['id' => $id, 'customer' => 'cus_owner', 'type' => 'card', 'allow_redisplay' => 'limited',
    'card' => (object) ['fingerprint' => 'fp_same', 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 5, 'exp_year' => 2030]];
$row = fn ($id, $pm) => ['id' => $id, 'external_reference' => $pm, 'user_id' => 7, 'gateway_id' => 2,
    'name' => 'Visa **** 4242', 'type' => 'visa', 'expiry' => '2030-05-31', 'deleted_at' => null];
$methods = ['pm_old' => $card('pm_old'), 'pm_new' => $card('pm_new'), 'pm_alias' => $card('pm_alias')];
ExtensionHelper::$agreements = ['pm_old' => $row(19, 'pm_old')];
$fail = null;
Http::$handler = function ($verb, $path, $data) use (&$methods, &$fail) {
    if ($fail === [$verb, $path]) throw new RequestException(503);
    foreach ($methods as $id => $method) {
        if ($path === '/payment_methods/' . $id . '/detach') { $method->customer = null; return $method; }
        if ($path !== '/payment_methods/' . $id) continue;
        if (isset($method->missing)) throw new RequestException(404, ['error' => ['code' => 'resource_missing']]);
        if ($verb === 'post') $method->allow_redisplay = $data['allow_redisplay'] ?? $method->allow_redisplay;
        return json_decode(json_encode($method));
    }
    throw new RuntimeException('Unexpected followup HTTP: ' . $path);
};
$save = fn ($id = 'pm_new', $source = 'seti_followup') => invoke($gateway, 'persistAgreement', $user, $methods[$id],
    ['source' => $source, 'user_id' => 7, 'accepted_at' => 1794071700]);
$remove = fn ($id = 'pm_old') => $gateway->cancelBillingAgreement(new BillingAgreement(ExtensionHelper::$agreements[$id]));
$case = $followupCase ?? getenv('PAY_FOLLOWUP_CASE');
if (in_array($case, ['pending', 'removed-replay'], true)) {
    $fail = ['post', '/payment_methods/pm_new'];
    try { $save(); throw new RuntimeException('Expected pending save'); } catch (\Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException $e) {}
    $fail = null;
    check($remove(), 'Removing an agreement with an unfinished incoming save succeeds');
    if ($case === 'pending') check($methods['pm_new']->customer === null, 'Removal detaches matching pending-receipt incoming methods');
    (new BillingAgreement(ExtensionHelper::$agreements['pm_old']))->delete();
    // The same saved source must remain removed even if a later operation reattaches the provider method.
    $methods['pm_new']->customer = 'cus_owner';
    $before = ExtensionHelper::$agreements;
    try { $save(); throw new RuntimeException('A removed save receipt must refuse replay'); }
    catch (\App\Exceptions\DisplayException $e) { check(str_contains($e->getMessage(), 'removed'), 'Removed pending sources refuse replay'); }
    check(ExtensionHelper::$agreements === $before, 'A removed receipt cannot recreate an agreement');
    try { $save('pm_new', 'seti_other'); throw new RuntimeException('A new source must not restore a removed reference'); }
    catch (\App\Exceptions\DisplayException $e) { check(str_contains($e->getMessage(), 'removed'), 'New sources cannot restore removed provider references'); }
    $setup = (object) ['id' => 'seti_followup', 'status' => 'succeeded', 'customer' => 'cus_owner', 'payment_method' => 'pm_new',
        'metadata' => (object) ['user_id' => '7', 'is_billing_agreement' => '1', 'ae_stripe_gateway' => '1', 'ae_stripe_setup_consent' => 'off_session_v3',
            'ae_stripe_setup_consent_user' => '7', 'ae_stripe_setup_consent_at' => '1794071700']];
    $handler = Http::$handler;
    Http::$handler = fn ($verb, $path, $data) => $path === '/setup_intents/seti_followup' ? $setup : $handler($verb, $path, $data);
    check($gateway->setupAgreement(new Request(['setup_intent' => $setup->id]))['type'] === 'danger', 'A delayed Add card return reports the removed source');
    $warnings = count(\Illuminate\Support\Facades\Log::$warnings);
    check($gateway->webhook(eventRequest($setup, type: 'setup_intent.succeeded'))['status'] === 200, 'A delayed setup webhook acknowledges the removed source');
    check((bool) array_filter(array_slice(\Illuminate\Support\Facades\Log::$warnings, $warnings), fn ($warning) => str_contains($warning[1]['reason'] ?? '', 'removed')), 'The setup webhook reaches the removed-source refusal');
    $paid = (object) ['id' => 'pi_removed', 'customer' => 'cus_owner', 'payment_method' => 'pm_new', 'status' => 'succeeded',
        'amount' => 2000, 'amount_received' => 2000, 'currency' => 'usd', 'payment_method_options' => (object) ['card' => (object) ['setup_future_usage' => 'off_session']],
        'metadata' => (object) ['invoice_id' => 12, 'ae_stripe_gateway' => '1', 'ae_stripe_consent' => '1', 'ae_stripe_consent_version' => 'off_session_v3', 'ae_stripe_consent_at' => '1794071700']];
    check($gateway->webhook(eventRequest($paid))['status'] === 200 && ExtensionHelper::$agreements === $before, 'A delayed payment webhook cannot restore the removed method');
    check(count(ExtensionHelper::$payments) === 1 && (ExtensionHelper::$payments['12:pi_removed']['status'] ?? null) === 'succeeded', 'Refusing to restore the saved method still records the completed payment exactly once');
} elseif (in_array($case, ['cleanup-replay', 'cleanup-removal'], true)) {
    ExtensionHelper::$agreements['pm_new'] = $row(20, 'pm_new');
    $fail = ['post', '/payment_methods/pm_alias/detach']; // Its copy stays attached, as one saved before saving detached.
    $save('pm_alias'); // This completed receipt points at the newer local agreement, pm_new.
    $fail = null;
    check($gateway->deduplicateCards(true, fn ($line) => null) === 0, 'Cleanup completes after a duplicate was reused');
    check(ExtensionHelper::$agreements['pm_new']['deleted_at'] !== null, 'Cleanup retires the unbound newer copy');
    if ($case === 'cleanup-replay') {
        $save('pm_alias');
        check(count(BillingAgreement::where('user_id', 7)->where('gateway_id', 2)->get()) === 1, 'A completed save still replays against the surviving agreement');
    } else {
        check($remove(), 'The surviving agreement is removable after cleanup');
        check($methods['pm_alias']->customer === null, 'Removal still detaches the receipt-linked incoming copy after cleanup');
    }
} elseif ($case === 'missing') {
    $fail = ['post', '/payment_methods/pm_new/detach'];
    $save();
    $fail = null;
    $methods['pm_old']->missing = true;
    check($remove(), 'A clicked method confirmed missing still removes locally');
    check($methods['pm_new']->customer === null, 'A stored verified identity allows removal of matching siblings after clicked 404');
} elseif ($case === 'warning') {
    $methods['pm_old']->missing = true;
    check($remove(), 'Missing clicked method without a verified identity remains locally removable');
    check(str_contains(Session::$flashes['notification']['message'] ?? '', 'other copies'), 'Incomplete copy removal warns the customer');
} elseif ($case === 'index') {
    $save();
    for ($i = 0; $i < 12; $i++) {
        $id = 'pm_unrelated_' . $i;
        $methods[$id] = $card($id);
        $methods[$id]->card->fingerprint = 'fp_' . $i;
        $saveId = seedCardSave($user, $id, ['kept' => 'pm_old']);
        seedCardMethod($user, $id, 'cus_owner', 2, ['save_id' => $saveId, 'identity' => hash('sha256', 'card:fp_' . $i)]);
    }
    $before = count(Http::$calls);
    $save('pm_alias', 'seti_fresh');
    check(!array_filter(array_slice(Http::$calls, $before), fn ($c) => str_contains($c[1], 'pm_unrelated_')),
        'Verified unrelated receipt-only methods add no Stripe reads or writes');
    $unknown = 'pm_unknown';
    $methods[$unknown] = $card($unknown);
    seedCardSave($user, $unknown);
    $methods['pm_fresh'] = $card('pm_fresh'); // pm_alias was detached by its own save.
    $before = count(Http::$calls);
    invoke($gateway, 'persistAgreement', $user, $methods['pm_fresh'], ['source' => 'seti_unknown', 'user_id' => 7, 'accepted_at' => 1794071700]);
    check(count(array_filter(array_slice(Http::$calls, $before), fn ($c) => $c[1] === '/payment_methods/' . $unknown)) === 2,
        'Unknown receipt-only identity is remotely verified and matching copies are refreshed');
    // An attached copy known only by a receipt cannot be refreshed once removal was confirmed.
    seedCardMethod($user, $unknown, 'cus_owner', 2, ['removed' => true]);
    $methods['pm_next'] = $card('pm_next');
    $before = count(Http::$calls);
    try {
        invoke($gateway, 'persistAgreement', $user, $methods['pm_next'], ['source' => 'seti_next']);
        throw new RuntimeException('A removed copy must block the refresh');
    } catch (App\Exceptions\DisplayException $e) {
        check(!array_filter(array_slice(Http::$calls, $before), fn ($call) => $call[0] === 'post'),
            'The removed receipt copy stops the save before any provider write');
    }
} elseif ($case === 'cleanup-lock') {
    ExtensionHelper::$agreements['pm_new'] = $row(20, 'pm_new');
    $handler = Http::$handler;
    $entered = false;
    Http::$handler = function ($verb, $path, $data) use ($handler, &$entered, $save) {
        if (!$entered && $verb === 'post') {
            $entered = true;
            $before = count(Http::$calls);
            try { $save('pm_alias'); throw new RuntimeException('Cleanup must exclude concurrent saves'); }
            catch (\Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException $e) { check(count(Http::$calls) === $before, 'Cleanup excludes a concurrent save before provider work'); }
        }
        return $handler($verb, $path, $data);
    };
    check($gateway->deduplicateCards(true, fn ($line) => null) === 0 && $entered, 'Cleanup lock regression exercises provider writes');
} elseif (in_array($case, ['cleanup-setup', 'cleanup-checkout'], true)) {
    ExtensionHelper::$agreements['pm_new'] = $row(20, 'pm_new');
    $methods['pm_old']->allow_redisplay = 'unspecified';
    $setup = (object) ['id' => 'seti_cleanup', 'status' => 'succeeded', 'customer' => 'cus_owner', 'payment_method' => 'pm_alias',
        'metadata' => (object) ['user_id' => '7', 'is_billing_agreement' => '1', 'ae_stripe_setup_consent' => 'off_session_v3',
            'ae_stripe_setup_consent_user' => '7', 'ae_stripe_setup_consent_at' => '1794071700']];
    $paid = (object) ['id' => 'pi_cleanup', 'customer' => 'cus_owner', 'payment_method' => 'pm_alias',
        'payment_method_options' => (object) ['card' => (object) ['setup_future_usage' => 'off_session']],
        'metadata' => (object) ['invoice_id' => 12, 'ae_stripe_gateway' => '1', 'ae_stripe_consent' => '1', 'ae_stripe_consent_version' => 'off_session_v3', 'ae_stripe_consent_at' => '1794071700']];
    $saveEntry = $case === 'cleanup-setup' ? fn () => $gateway->setupAgreement(new Request(['setup_intent' => $setup->id]))
        : fn () => invoke($gateway, 'savePaidMethod', $paid);
    $handler = Http::$handler;
    $entered = false;
    Http::$handler = function ($verb, $path, $data) use ($handler, $setup, $saveEntry, &$entered, $case) {
        if ($path === '/setup_intents/seti_cleanup') return $setup;
        if (!$entered && $verb === 'post' && $path === '/payment_methods/pm_old') {
            $entered = true;
            $before = count(Http::$calls);
            if ($case === 'cleanup-setup') check(($saveEntry()['type'] ?? null) === 'danger', 'Cleanup makes an interleaved Add card return retryable');
            else {
                try { $saveEntry(); throw new RuntimeException('Cleanup must refuse interleaved checkout saving'); }
                catch (\Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException $e) { check(true, 'Cleanup makes checkout saving retryable'); }
            }
            check(!array_filter(array_slice(Http::$calls, $before), fn ($call) => $call[0] === 'post'), 'An interleaved save sends no writes before cleanup finishes');
        }
        return $handler($verb, $path, $data);
    };
    check($gateway->deduplicateCards(true, fn ($line) => null) === 0 && $entered, 'The cleanup/save ordering scenario reaches the stale redisplay write');
    $saveEntry();
    check($methods['pm_old']->allow_redisplay === 'always', 'After cleanup, retrying the save retains always redisplay');
} elseif ($case === 'cache') {
    $GLOBALS['fakeConfig']['cache.default'] = 'array';
    $GLOBALS['fakeConfig']['cache.stores.array.driver'] = 'array';
    $before = count(Http::$calls);
    try { $save(); throw new RuntimeException('An isolated cache must refuse saving'); }
    catch (\Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException $e) { check(str_contains($e->getMessage(), 'Open a ticket'), 'Unsupported caches explain the shared store requirement'); }
    check(!$remove() && $gateway->deduplicateCards(true, fn ($line) => null) > 0, 'Removal and cleanup refuse the same isolated cache');
    check(count(Http::$calls) === $before, 'Isolated-cache refusal precedes all provider reads and writes');
    $GLOBALS['fakeConfig']['cache.default'] = 'database';
    unset($GLOBALS['fakeConfig']['cache.stores.array.driver']);
} elseif ($case === 'link') {
    foreach ($methods as $method) { $method->type = 'link'; $method->link = (object) ['email' => 'Same@Example.com']; unset($method->card); }
    foreach (['pm_other' => 'other@example.com', 'pm_unknown' => null] as $id => $email) {
        $methods[$id] = (object) ['id' => $id, 'type' => 'link', 'customer' => 'cus_owner', 'link' => (object) ['email' => $email]];
    }
    foreach (['pm_other' => 21, 'pm_unknown' => 22] as $id => $number) ExtensionHelper::$agreements[$id] = array_replace($row($number, $id), ['type' => 'link']);
    ExtensionHelper::$agreements['pm_old']['type'] = 'link';
    ExtensionHelper::$agreements['pm_new'] = array_replace($row(20, 'pm_new'), ['type' => 'link']);
    $fail = ['post', '/payment_methods/pm_alias/detach'];
    $save('pm_alias');
    check(!$remove('pm_new') && ExtensionHelper::$agreements['pm_old']['deleted_at'] !== null && ExtensionHelper::$agreements['pm_new']['deleted_at'] === null, 'Failed Link removal reconciles detached copies and retains its live clicked row for retry');
    $fail = null;
    check($remove('pm_new'), 'Link copy removal succeeds on retry');
    check($methods['pm_old']->customer === null && $methods['pm_new']->customer === null && $methods['pm_alias']->customer === null,
        'Link removal detaches both local and receipt-only matching account copies');
    check($methods['pm_other']->customer === 'cus_owner' && $methods['pm_unknown']->customer === 'cus_owner', 'Different or unknown Link accounts are untouched');
} elseif ($case === 'contract') {
    $imported = new BillingAgreement(ExtensionHelper::$agreements['pm_old']);
    $plain = $gateway->savedCards($user, [$imported])[19];
    check($plain['identity'] === null && $plain['usable'] && !$gateway->markSavedCardMissing($user, 'pm_old', $plain['version'])
        && $gateway->saveAutoPayDefault(new Request(['agreement_id' => 19]))['status'] === 200,
        'A plain imported agreement lists and binds without a verified save and refuses a missing mark');
    $save();
    ExtensionHelper::$agreements['pm_gone'] = array_replace($row(21, 'pm_gone'), ['deleted_at' => '2026-10-23 12:00:00']);
    ExtensionHelper::$agreements['pm_other'] = array_replace($row(22, 'pm_other'), ['gateway_id' => 3]);
    $agreements = BillingAgreement::withTrashed()->get();
    $cards = $gateway->savedCards($user, $agreements);
    $identity = hash('sha256', 'card:fp_same');
    check(array_keys($cards) === [19] && $cards[19]['identity'] === $identity && $cards[19]['usable'], 'Saved cards report the verified identity of live AE Stripe agreements only');
    check($gateway->markSavedCardMissing($user, 'pm_old', $cards[19]['version']),
        'A missing card is marked only with the current version');
    $missing = $gateway->savedCards($user, $agreements)[19];
    check(!$missing['usable'] && $missing['identity'] === $identity && !$gateway->markSavedCardMissing($user, 'pm_old', $missing['version']), 'A missing card keeps its identity and is not usable');
    $save('pm_alias', 'seti_fresh');
    check(!$gateway->markSavedCardMissing($user, 'pm_old', $cards[19]['version']) && $gateway->savedCards($user, $agreements)[19]['usable'],
        'A later verified save makes the card usable again and rejects the original missing report');
    // A failure after the switch leaves both cards saved. The scheduled retry checks Stripe before detaching again.
    $methods['pm_next'] = $card('pm_next');
    $methods['pm_next']->card->fingerprint = 'next';
    ExtensionHelper::$agreements['pm_next'] = $row(23, 'pm_next');
    seedAutoPay($user, 19);
    seedRenewalSchedule(Invoice::$row, ['agreement_id' => 19, 'state' => \Paymenter\Extensions\Gateways\AeStripe\Payments\RenewalState::Waiting]);
    $replace = fn () => $gateway->saveAutoPayDefault(new Request(['enabled' => true, 'agreement_id' => 23, 'replaces' => 19,
        'consent' => true, 'version' => AeStripe::AUTO_PAY_CONSENT]));
    $methods['pm_next']->missing = true;
    check($replace()['status'] === 409 && $gateway->autoPayCard($user) === 19, 'A missing replacement leaves the original card in place');
    unset($methods['pm_next']->missing);
    $fail = ['get', '/payment_methods/pm_next'];
    same('An unanswered check of the replacement asks the customer to retry and changes nothing', [503, 19], [$replace()['status'], $gateway->autoPayCard($user)]);
    $fail = ['get', '/payment_methods/pm_old'];
    $replace();
    $fail = null;
    $gateway->saveAutoPayDefault(new Request(['enabled' => true, 'agreement_id' => 19, 'consent' => true, 'version' => AeStripe::AUTO_PAY_CONSENT]));
    invoke($gateway, 'retryReplacedCards');
    check($methods['pm_old']->customer === 'cus_owner' && $gateway->autoPayCard($user) === 19, 'Choosing the original card again cancels its pending removal');
    seedRenewalSchedule(Invoice::$row, ['agreement_id' => 19, 'state' => \Paymenter\Extensions\Gateways\AeStripe\Payments\RenewalState::Waiting]);
    $fail = ['post', '/payment_methods/pm_old/detach'];
    $response = $replace();
    same('Removal starts after the new card is saved', $fail, array_slice(end(Http::$calls), 0, 2));
    same('After a failed removal only the new card can renew, and no payment was made', [200, 23, 'stopped', 2, []],
        [$response['status'], $gateway->autoPayDefault($user)['agreement_id'], DB::table('ae_stripe_renewals')->where('invoice_id', 12)->first()->state,
            count(BillingAgreement::where('user_id', 7)->where('gateway_id', 2)->get()), ExtensionHelper::$payments]);
    check($replace()['status'] === 409, 'Replaying a saved-card replacement cannot move Auto Pay a second time');
    $fail = null;
    $started = [DB::$tables, ExtensionHelper::$agreements];
    // Paymenter's staff service form still offers the old card.
    DB::$tables['services'][] = ['id' => 42, 'user_id' => 7, 'billing_agreement_id' => 19, 'status' => 'active'];
    invoke($gateway, 'retryReplacedCards');
    same('A started removal ends when staff chose the old card for a service, and the card can be charged again', ['cus_owner', true, []],
        [$methods['pm_old']->customer, $gateway->savedCards($user, BillingAgreement::where('user_id', 7)->get())[19]['usable'], DB::$tables['ae_stripe_card_removals']]);
    [DB::$tables, ExtensionHelper::$agreements] = $started;
    // Losing the new card must not strand a started removal.
    check($remove('pm_next'), 'The new card is removed while the old one waits');
    (new BillingAgreement(ExtensionHelper::$agreements['pm_next']))->delete();
    ExtensionHelper::$agreements['pm_new'] = $row(24, 'pm_new');
    $methods['pm_new']->customer = 'cus_owner';
    invoke($gateway, 'retryReplacedCards');
    same('A started removal finishes without the new card and keeps the same card saved again since', [null, 'cus_owner', [24]],
        [$methods['pm_old']->customer, $methods['pm_new']->customer, array_column(BillingAgreement::where('user_id', 7)->where('gateway_id', 2)->get(), 'id')]);
    [DB::$tables, ExtensionHelper::$agreements] = $started;
    $methods['pm_old']->customer = $methods['pm_next']->customer = 'cus_owner';
    DB::$tables['services'][] = ['id' => 41, 'user_id' => 7, 'billing_agreement_id' => 19, 'status' => 'cancelled'];
    invoke($gateway, 'retryReplacedCards');
    same('A cancelled service still linked to the old card does not prevent its removal on retry', [null, 'cus_owner', [23]], [$methods['pm_old']->customer, $methods['pm_next']->customer,
        array_column(BillingAgreement::where('user_id', 7)->where('gateway_id', 2)->get(), 'id')]);
} elseif ($case === 'version') {
    $meta = (new ReflectionClass(AeStripe::class))->getAttributes(\App\Attributes\ExtensionMeta::class)[0]->getArguments();
    check(version_compare($meta['version'], '0.1.2', '>'), 'A schema-changing update advertises a newer extension version');
} elseif ($case === 'terms') {
    $view = file_get_contents(__DIR__ . '/../extension/AeStripe/resources/views/billing-agreement.blade.php');
    check(!str_contains($view, 'id="setup-terms"') && !str_contains($view, 'id="setup-consent-note"'), 'Add card shows no consent sentence of its own');
}
echo "PASS: $case, $count followup assertions\n";
