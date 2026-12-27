<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\Gateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Http, Session};

Gateway::$enabled = true;
$consentAgreements = ExtensionHelper::$agreements;
ExtensionHelper::$agreements = [];
clearCardRecords($user);
$previousHandler = Http::$handler;
$agreementIntent = (object) ['id' => 'seti_consent', 'status' => 'requires_payment_method', 'client_secret' => 'seti_consent_secret_fixture',
    'customer' => 'cus_owner', 'payment_method' => 'pm_consent',
    'metadata' => (object) ['is_billing_agreement' => '1', 'user_id' => '7', 'ae_stripe_gateway' => '1']];
// Stripe's answer to the next confirmation, and what each confirmation sent.
$confirmedAs = 'requires_action';
$confirmations = [];
Http::$handler = function ($verb, $path, $data) use ($agreementIntent, &$confirmedAs, &$confirmations) {
    if ($path === '/setup_intents/seti_consent/confirm') {
        $confirmations[] = $data;
        $agreementIntent->status = $confirmedAs;
        return $agreementIntent;
    }
    if ($path === '/setup_intents/seti_consent') {
        if ($verb === 'post') foreach ($data['metadata'] as $key => $value) $agreementIntent->metadata->$key = $value;
        return $agreementIntent;
    }
    if ($path === '/payment_methods/pm_consent') return ['id' => 'pm_consent', 'type' => 'link',
        'customer' => 'cus_owner', 'link' => ['email' => 'consent@example.test']];
    throw new RuntimeException('Unexpected setup consent request: ' . $path);
};
$confirm = fn (array $input = []) => $gateway->confirmSetup(new Request($input
    + ['intent' => 'seti_consent', 'confirmation_token' => 'ctoken_consent', 'consent' => true, 'version' => 'off_session_v3']));
$before = count(Http::$calls);
rejects(fn () => $gateway->confirmSetup(new Request(['intent' => 'seti_consent', 'confirmation_token' => 'ctoken_consent'])), 'HTTP 422');
rejects(fn () => $confirm(['consent' => false]), 'HTTP 422');
check(count(Http::$calls) === $before, 'Missing or false consent cannot reach Stripe');
$agreementIntent->status = 'succeeded';
$gateway->webhook(eventRequest($agreementIntent, type: 'setup_intent.succeeded'));
check(!isset(ExtensionHelper::$agreements['pm_consent']), 'Setup success without recorded consent cannot persist an agreement');
check($gateway->setupAgreement(new Request(['setup_intent' => 'seti_consent']))['type'] === 'danger' && !isset(ExtensionHelper::$agreements['pm_consent']),
    'Add card without recorded consent returns to the payment methods page refused');
$agreementIntent->status = 'requires_payment_method';
Auth::$id = 99;
rejects(fn () => $confirm(), 'HTTP 403');
Auth::$id = 7;
$agreementIntent->customer = 'cus_other';
rejects(fn () => $confirm(), 'HTTP 403');
$agreementIntent->customer = 'cus_owner';
$answer = $confirm()['data'];
check($agreementIntent->metadata->ae_stripe_setup_consent === 'off_session_v3'
    && $agreementIntent->metadata->ae_stripe_setup_consent_user === '7'
    && preg_match('/^[0-9]+$/D', $agreementIntent->metadata->ae_stripe_setup_consent_at) === 1, 'Consent records terms, authenticated user and server timestamp');
$writes = array_values(array_filter(Http::$calls, fn ($call) => $call[0] === 'post'));
same('Consent is recorded before the card is confirmed', ['/setup_intents/seti_consent', '/setup_intents/seti_consent/confirm'],
    array_column(array_slice($writes, -2), 1));
same('The server confirms the card the page collected', ['confirmation_token' => 'ctoken_consent',
    'return_url' => 'https://paymenter.example.com/extensions/ae-stripe/setup-agreement', 'use_stripe_sdk' => 'true'], end($confirmations));
same('A bank check gets the client secret Stripe.js needs to open it', ['status' => 'requires_action', 'client_secret' => 'seti_consent_secret_fixture'], $answer);
$confirmedAs = 'succeeded';
// Staff acting as the customer save the next card.
Session::put('impersonating', 7); Session::put(Auth::getName(), 6);
same('A setup left at its bank check takes the next card, and a saved card gets no client secret',
    ['status' => 'succeeded', 'client_secret' => null], $confirm(['confirmation_token' => 'ctoken_next'])['data']);
Session::forget('impersonating'); Session::forget(Auth::getName());
$agreementIntent->status = 'requires_payment_method';
rejects(fn () => $confirm(['version' => 'unknown']), 'HTTP 422');
$agreementIntent->status = 'succeeded';
$gateway->webhook(eventRequest($agreementIntent, type: 'setup_intent.succeeded'));
$gateway->setupAgreement(new Request(['setup_intent' => 'seti_consent']));
check(isset(ExtensionHelper::$agreements['pm_consent']), 'Recorded consent permits agreement on webhook and redirect');
same('A card staff saved while acting as the customer names the staff member', 6,
    DB::table('ae_stripe_card_saves')->where('source', 'seti_consent')->first()->consent_staff_id ?? null);
unset(ExtensionHelper::$agreements['pm_consent']);
foreach (['customer' => 'cus_other', 'ae_stripe_setup_consent' => 'unknown', 'ae_stripe_setup_consent_at' => ''] as $key => $invalid) {
    $target = $key === 'customer' ? $agreementIntent : $agreementIntent->metadata;
    $saved = $target->$key;
    $target->$key = $invalid;
    check(invoke($gateway, 'setupBillingAgreement', $agreementIntent->id, false) === false
        && !isset(ExtensionHelper::$agreements['pm_consent']), 'Setup persistence refuses ' . $key . ' without an agreement');
    $target->$key = $saved;
}
// Add and Replace can only confirm their own setups.
(function () use ($gateway, $user, $agreementIntent, $confirm) {
    $tables = DB::$tables; $previous = Http::$handler; $agreements = ExtensionHelper::$agreements;
    $service = \App\Models\Service::$row;
    $renewing = \App\Models\Service::$row = new \App\Models\Service;
    $renewing->plan->type = 'recurring'; $renewing->subscription_id = null;
    $replace = ['replaces' => 19, 'auto_pay_version' => $gateway::AUTO_PAY_CONSENT];
    $old = ['id' => 19, 'user_id' => 7, 'gateway_id' => 2, 'external_reference' => 'pm_old', 'name' => 'Visa **** 4242',
        'type' => 'visa', 'expiry' => '2030-05-31', 'deleted_at' => null];
    $card = fn ($id, $fingerprint) => (object) ['id' => $id, 'type' => 'card', 'customer' => 'cus_owner',
        'card' => (object) ['fingerprint' => $fingerprint, 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 6, 'exp_year' => 2032]];
    foreach (['return', 'webhook', 'same', 'off', 'changed', 'reselected', 'failed', 'add'] as $case) {
        clearCardRecords($user);
        ExtensionHelper::$agreements = ['pm_old' => $old];
        $renewing->billing_agreement_id = 19;
        seedAutoPay($user, 19);
        seedRenewalSchedule(new \App\Models\Invoice($user), ['agreement_id' => 19, 'state' => \Paymenter\Extensions\Gateways\AeStripe\Payments\RenewalState::Waiting]);
        $agreementIntent->status = 'requires_payment_method';
        $agreementIntent->metadata = (object) ['is_billing_agreement' => '1', 'user_id' => '7', 'ae_stripe_gateway' => '1'];
        if ($case !== 'add') $agreementIntent->metadata->ae_stripe_replaces = '19';
        $detached = [];
        Http::$handler = function ($verb, $path, $data) use ($previous, $card, $case, &$detached) {
            if (str_ends_with($path, '/detach')) { $detached[] = basename(dirname($path)); return (object) ['customer' => null]; }
            if ($path === '/payment_methods/pm_other') return $card('pm_other', 'other');
            if ($path === '/payment_methods/pm_old') return $card('pm_old', 'old');
            if ($path === '/payment_methods/pm_consent' && $case !== 'webhook') return $card('pm_consent', $case === 'same' ? 'old' : 'new');
            return $previous($verb, $path, $data);
        };
        if ($case === 'return') {
            $before = count(Http::$calls);
            check($confirm(['replaces' => 20] + $replace)['status'] === 409 && $confirm(['auto_pay_version' => 'old'] + $replace)['status'] === 409
                && count(Http::$calls) === $before, 'Only the present Auto Pay card and current terms can start a replacement');
        }
        if ($case === 'return') rejects(fn () => $confirm(), 'HTTP 409');
        if ($case === 'add') rejects(fn () => $confirm($replace), 'HTTP 409');
        $confirm($case === 'add' ? [] : $replace);
        if ($case === 'failed') $agreementIntent->status = 'requires_payment_method';
        if ($case === 'off' || $case === 'reselected') $gateway->turnOffAutoPay($user);
        if ($case === 'reselected') $gateway->saveAutoPayDefault(new Request(['enabled' => true, 'agreement_id' => 19, 'consent' => true, 'version' => $gateway::AUTO_PAY_CONSENT]));
        if ($case === 'changed') {
            ExtensionHelper::$agreements['pm_other'] = ['id' => 20, 'external_reference' => 'pm_other'] + $old;
            $gateway->saveAutoPayDefault(new Request(['enabled' => true, 'agreement_id' => 20, 'consent' => true, 'version' => $gateway::AUTO_PAY_CONSENT]));
        }
        $mail = fn () => count(array_filter(DB::$tables['ae_stripe_outbox'] ?? [], fn ($row) => $row['kind'] === 'ae_stripe_auto_pay_mail:on:customer'));
        $sent = $mail(); $payments = ExtensionHelper::$payments;
        $webhook = fn () => $gateway->webhook(eventRequest($agreementIntent, type: 'setup_intent.succeeded'));
        if ($case === 'webhook') $webhook();
        $result = $gateway->setupAgreement(new Request(['setup_intent' => $agreementIntent->id]));
        if ($case !== 'failed') $webhook();
        $moved = in_array($case, ['return', 'webhook'], true);
        $expected = match ($case) { 'return', 'webhook' => 4, 'off' => null, 'changed' => 20, default => 19 };
        same("Replace ($case) keeps the last choice, the right cards and one email per move without paying",
            [$expected, $expected, $moved, !in_array($case, ['failed', 'same']), $moved ? ['pm_old'] : ($case === 'same' ? ['pm_consent'] : []),
                (int) $moved, true, $case === 'failed' ? 'danger' : 'success'],
            [$gateway->autoPayDefault($user)['agreement_id'] ?? null, $renewing->billing_agreement_id, isset(ExtensionHelper::$agreements['pm_old']['deleted_at']),
                isset(ExtensionHelper::$agreements['pm_consent']), $detached, $mail() - $sent, ExtensionHelper::$payments === $payments, $result['type']]);
        if ($case === 'same') same('Same card refreshes expiry without cancelling a renewal retry', ['2032-06-30', 'waiting'],
            [ExtensionHelper::$agreements['pm_old']['expiry'], DB::table('ae_stripe_renewals')->where('invoice_id', 12)->first()->state]);
    }
    DB::$tables = $tables; Http::$handler = $previous; ExtensionHelper::$agreements = $agreements; \App\Models\Service::$row = $service;
})();

$agreementIntent->metadata->ae_stripe_setup_consent_user = '99';
check(invoke($gateway, 'setupBillingAgreement', $agreementIntent->id, false) === false, 'Consent recorded for another user cannot persist');
rejects(fn () => $confirm(), 'HTTP 409');
Gateway::$enabled = false;
check($confirm()['status'] === 409, 'Add card is refused while the gateway is off');
Http::$handler = $previousHandler;
clearCardRecords($user);
ExtensionHelper::$agreements = $consentAgreements;
