<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, Properties, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Http};
use Paymenter\Extensions\Gateways\AeStripe\AeStripe;

(function () {
    $state = [User::$row, Gateway::$rows, Gateway::$enabled, Gateway::$present, Gateway::$deleted,
        Auth::$id, BillingAgreement::$snapshot, ExtensionHelper::$agreements, DB::$tables, Http::$handler];
    try {
        User::$row = new User(new Properties('cus_owner'));
        Gateway::$rows = null;
        Gateway::$enabled = Gateway::$present = true;
        Gateway::$deleted = false;
        Auth::$id = 7;
        BillingAgreement::$snapshot = null;
        $gateway = new AeStripe(['stripe_secret_key' => 'fake-secret']);
        $setup = (object) ['id' => 'seti_expiry', 'status' => 'succeeded', 'customer' => 'cus_owner',
            'payment_method' => 'pm_new', 'metadata' => (object) [
                'user_id' => '7', 'is_billing_agreement' => '1', 'ae_stripe_setup_consent' => 'off_session_v3',
                'ae_stripe_setup_consent_user' => '7', 'ae_stripe_setup_consent_at' => '1700000000']];
        $card = fn ($id, $month, $year) => (object) ['id' => $id, 'customer' => 'cus_owner', 'type' => 'card',
            'allow_redisplay' => 'unspecified', 'card' => (object) ['fingerprint' => 'fp_same', 'brand' => 'visa',
                'last4' => '4242', 'exp_month' => $month, 'exp_year' => $year]];
        foreach (['month', 'year', 'lost update', 'refused update', 'older attached', 'retained update'] as $case) {
            [$month, $year, $expiry] = $case === 'year' ? [5, 2031, '2031-05-31'] : [6, 2030, '2030-06-30'];
            $setup->id = 'seti_expiry_' . str_replace(' ', '_', $case);
            User::$row->props->values = [];
            clearCardRecords(User::$row);
            ExtensionHelper::$agreements = ['pm_old' => ['id' => 19, 'external_reference' => 'pm_old',
                'user_id' => 7, 'gateway_id' => 2, 'name' => 'Visa **** 4242', 'type' => 'visa',
                'expiry' => '2030-05-31', 'deleted_at' => null]];
            DB::$tables['services'] = [['id' => 41, 'billing_agreement_id' => 19, 'auto_pay' => true]];
            $tables = tablesExceptCardRecords();
            $methods = ['pm_old' => $card('pm_old', 5, 2030), 'pm_new' => $card('pm_new', $month, $year)];
            $failure = $case;
            Http::$handler = function ($verb, $path, $data) use ($setup, &$methods, &$failure) {
                if ($path === '/setup_intents/' . $setup->id) return $setup;
                foreach ($methods as $id => $method) {
                    if ($path === '/payment_methods/' . $id . '/detach') { $method->customer = null; return $method; }
                    if ($path !== '/payment_methods/' . $id) continue;
                    if ($verb === 'post') {
                        check(!DB::$userLocked, 'Expiry replacement updates outside the owner lock');
                        if (isset($data['card']) && in_array($failure, ['refused update', 'older attached', 'retained update'], true)) { $failure = null; throw new \Illuminate\Http\Client\RequestException(400, ['error' => ['code' => 'invalid_expiry_year']]); }
                        foreach ($data['card'] ?? [] as $key => $value) $method->card->$key = $value;
                        if (isset($data['allow_redisplay'])) $method->allow_redisplay = $data['allow_redisplay'];
                        if (isset($data['card']) && $failure === 'lost update') { $failure = null; throw new \Illuminate\Http\Client\ConnectionException('Lost update response'); }
                    }
                    return $method;
                }
                throw new RuntimeException('Unexpected expiry request: ' . $path);
            };
            $setup->payment_method = 'pm_new';
            $result = $gateway->setupAgreement(new Request(['setup_intent' => $setup->id]));
            check(($result['type'] === 'success') === in_array($case, ['month', 'year'], true), 'Only the configured failure reaches the customer');
            if ($result['type'] === 'danger') {
                check(count(ExtensionHelper::$agreements) === 1 && ExtensionHelper::$agreements['pm_old']['expiry'] === '2030-05-31',
                    'A Stripe failure retains one agreement and rolls back the local expiry');
                check($methods['pm_new']->customer === 'cus_owner', 'Failed updates never detach the new method');
                if (in_array($case, ['older attached', 'retained update'], true)) {
                    $methods['pm_later'] = $card('pm_later', 5, 2030);
                    $setup->payment_method = $case === 'retained update' ? 'pm_old' : 'pm_later';
                    if ($case === 'retained update') { $methods['pm_old']->card->exp_month = 8; $methods['pm_old']->card->exp_year = 2034; }
                    $oldSetupId = $setup->id;
                    $setup->id .= '_later';
                    $gateway->setupAgreement(new Request(['setup_intent' => $setup->id]));
                    $setup->payment_method = 'pm_new';
                    $setup->id = $oldSetupId;
                    [$month, $year, $expiry] = $case === 'retained update' ? [8, 2034, '2034-08-31'] : [5, 2030, '2030-05-31'];
                }
                $result = $gateway->setupAgreement(new Request(['setup_intent' => $setup->id]));
            }
            check(count(ExtensionHelper::$agreements) === 1 && isset(ExtensionHelper::$agreements['pm_old']),
                'Saving the same fingerprint with a different expiry updates one existing agreement');
            check($methods['pm_old']->card->exp_month === $month && $methods['pm_old']->card->exp_year === $year
                && ExtensionHelper::$agreements['pm_old']['expiry'] === $expiry,
                'The retained Stripe method and local saved card both show the confirmed expiry');
            check($methods['pm_new']->customer === null && $methods['pm_old']->customer === 'cus_owner' && $methods['pm_old']->allow_redisplay === 'always',
                'The retained card stays attached and its new Stripe copy is detached');
            check(str_contains($result['message'], 'This card is already saved. We updated its expiry to'), 'Expiry updates show the customer one notice');
            check(tablesExceptCardRecords() === $tables, 'Expiry updates leave service preferences and charge history unchanged');
            $gateway->setupAgreement(new Request(['setup_intent' => $setup->id]));
            check(count(ExtensionHelper::$agreements) === 1 && ExtensionHelper::$agreements['pm_old']['expiry'] === $expiry,
                'A repeated setup return preserves the updated agreement');
            $methods['pm_latest'] = $card('pm_latest', 7, 2033);
            $setup->payment_method = 'pm_latest';
            $oldSetupId = $setup->id;
            $setup->id .= '_latest';
            $gateway->setupAgreement(new Request(['setup_intent' => $setup->id]));
            $setup->payment_method = 'pm_new';
            $setup->id = $oldSetupId;
            $gateway->setupAgreement(new Request(['setup_intent' => $setup->id]));
            check(ExtensionHelper::$agreements['pm_old']['expiry'] === '2033-07-31'
                && $methods['pm_old']->card->exp_year === 2033 && count(ExtensionHelper::$agreements) === 1,
                'An older setup retry never rolls back a later confirmed expiry');
        }
        // The bank reissued the card: only the live row of the customer who holds it at Stripe takes what Stripe holds now.
        $gateway = new AeStripe(['stripe_webhook_secret' => 'whsec_test', 'stripe_secret_key' => 'fake-secret']);
        $fresh = function ($id, $month, $year) use ($card) {
            $method = $card($id, $month, $year);
            [$method->card->last4, $method->card->fingerprint] = ['1881', 'fp_reissued'];
            return $method;
        };
        $reply = $reissued = $fresh('pm_old', 9, 2036);
        $wallet = (object) ['id' => 'pm_old', 'customer' => 'cus_owner', 'type' => 'link', 'link' => (object) ['email' => 'user@example.test']];
        $saveHandler = Http::$handler;
        Http::$handler = function ($verb, $path) use (&$reply) {
            return $verb === 'get' && $path === '/payment_methods/pm_old' ? $reply : throw new RuntimeException('Unexpected reissue request: ' . $verb . ' ' . $path);
        };
        $deliver = fn ($id = 'pm_old') => $gateway->webhook(eventRequest((object) ['id' => $id], type: 'payment_method.automatically_updated'))['status'];
        $index = fn () => array_column(DB::$tables['ae_stripe_card_methods'], null, 'reference');
        // The customer already added the reissued card by hand: a second row, which the reissue leaves as it is.
        $stored = ExtensionHelper::$agreements + ['pm_hand' => ['id' => 20, 'external_reference' => 'pm_hand', 'name' => 'Visa **** 1881', 'expiry' => '2036-09-30'] + ExtensionHelper::$agreements['pm_old']];
        ExtensionHelper::$agreements = $stored;
        $indexed = $index();
        $tables = tablesExceptCardRecords();
        $reissued->customer = 'cus_other';
        ExtensionHelper::$agreements['pm_old']['deleted_at'] = '2026-10-23 12:00:00';
        $removed = ExtensionHelper::$agreements;
        same('A reissue of a card removed here is acknowledged', 200, $deliver());
        same('A reissue changes nothing on a removed card', $removed, ExtensionHelper::$agreements);
        ExtensionHelper::$agreements = $stored;
        $deliver();
        $deliver('pm_unknown');
        $reply = $wallet;
        $deliver();
        same('Another customer\'s card, an unknown card and a wallet change nothing', [$stored, $indexed], [ExtensionHelper::$agreements, $index()]);
        $reply = $reissued;
        $reissued->customer = 'cus_owner';
        // While a save, removal or cleanup holds the customer's cards, the event stays unacknowledged for Stripe to send again.
        $cards = \Illuminate\Support\Facades\Cache::lock('ae-stripe-save-method-' . $stored['pm_old']['user_id'], 600);
        $cards->get();
        try { $deliver(); $answer = 'acknowledged'; } catch (\Paymenter\Extensions\Gateways\AeStripe\SavedMethodBusyException) { $answer = 'busy'; }
        same('A reissue during another card change waits and changes nothing', ['busy', $stored, $indexed], [$answer, ExtensionHelper::$agreements, $index()]);
        $cards->release();
        foreach (['first', 'second'] as $delivery) {
            $revision = $index()['pm_old']['version'];
            same('A reissue is acknowledged: ' . $delivery, 200, $deliver());
            same('Only the reissued card takes the new name and expiry: ' . $delivery,
                array_replace_recursive($stored, ['pm_old' => ['name' => 'Visa **** 1881', 'expiry' => '2036-09-30']]), ExtensionHelper::$agreements);
            same('The reissued card takes its new identity and keeps its save and marks: ' . $delivery,
                array_replace_recursive($indexed, ['pm_old' => ['identity' => hash('sha256', 'card:fp_reissued'), 'version' => $index()['pm_old']['version']]]), $index());
            check($index()['pm_old']['version'] !== $revision, 'The reissued card takes a new revision: ' . $delivery);
        }
        // A card moved from the bundled gateway has no index row until something verifies it.
        DB::$tables['ae_stripe_card_methods'] = array_filter(DB::$tables['ae_stripe_card_methods'], fn ($row) => $row['reference'] !== 'pm_old');
        $deliver();
        $moved = $index()['pm_old'] ?? [];
        same('A reissue of a moved card stores its identity with no save and no marks', [hash('sha256', 'card:fp_reissued'), null, false, false, null],
            [$moved['identity'] ?? null, $moved['save_id'] ?? null, $moved['missing'] ?? null, $moved['removed'] ?? null, $moved['removing'] ?? null]);
        same('A reissue leaves Auto Pay on the card it was on', $tables, tablesExceptCardRecords());
        // Added once more, the reissued card is the same card on both rows: each takes the expiry, and none is added.
        $methods = ['pm_old' => $reissued, 'pm_hand' => $fresh('pm_hand', 9, 2036), 'pm_again' => $fresh('pm_again', 10, 2037)];
        [$setup->id, $setup->payment_method, Http::$handler] = ['seti_expiry_reissued', 'pm_again', $saveHandler];
        $gateway->setupAgreement(new Request(['setup_intent' => $setup->id]));
        same('Adding the reissued card again updates both rows, adds none and leaves Auto Pay where it was',
            [['pm_old' => '2037-10-31', 'pm_hand' => '2037-10-31'], $tables],
            [array_column(ExtensionHelper::$agreements, 'expiry', 'external_reference'), tablesExceptCardRecords()]);
    } finally {
        [User::$row, Gateway::$rows, Gateway::$enabled, Gateway::$present, Gateway::$deleted,
            Auth::$id, BillingAgreement::$snapshot, ExtensionHelper::$agreements, DB::$tables, Http::$handler] = $state;
    }
})();
