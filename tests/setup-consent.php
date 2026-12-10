<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\Gateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, Http};

Gateway::$enabled = true;
$consentAgreements = ExtensionHelper::$agreements;
ExtensionHelper::$agreements = [];
$previousHandler = Http::$handler;
$agreementIntent = (object) ['id' => 'seti_consent', 'status' => 'requires_payment_method',
    'customer' => 'cus_owner', 'payment_method' => 'pm_consent', 'latest_attempt' => null,
    'metadata' => (object) ['is_billing_agreement' => '1', 'user_id' => '7', 'ae_stripe_gateway' => '1']];
Http::$handler = function ($verb, $path, $data) use ($agreementIntent) {
    if ($path === '/setup_intents/seti_consent') {
        if ($verb === 'post') foreach ($data['metadata'] as $key => $value) $agreementIntent->metadata->$key = $value;
        return $agreementIntent;
    }
    if ($path === '/payment_methods/pm_consent') return ['id' => 'pm_consent', 'type' => 'link',
        'customer' => 'cus_owner', 'link' => ['email' => 'consent@example.test']];
    throw new RuntimeException('Unexpected setup consent request: ' . $path);
};
$before = count(Http::$calls);
rejects(fn () => $gateway->setupConsent(new Request(['intent' => 'seti_consent'])), 'HTTP 422');
rejects(fn () => $gateway->setupConsent(new Request(['intent' => 'seti_consent', 'consent' => false])), 'HTTP 422');
check(count(Http::$calls) === $before, 'Missing or false consent cannot reach Stripe');
$agreementIntent->status = 'succeeded';
$gateway->webhook(eventRequest($agreementIntent, type: 'setup_intent.succeeded'));
check(!isset(ExtensionHelper::$agreements['pm_consent']), 'Setup success without recorded consent cannot persist an agreement');
check($gateway->setupAgreement(new Request(['setup_intent' => 'seti_consent']))['type'] === 'danger' && !isset(ExtensionHelper::$agreements['pm_consent']),
    'Add card without recorded consent returns to the payment methods page refused');
$agreementIntent->status = 'requires_payment_method';
Auth::$id = 99;
rejects(fn () => $gateway->setupConsent(new Request(['intent' => 'seti_consent', 'consent' => true])), 'HTTP 403');
Auth::$id = 7;
$agreementIntent->customer = 'cus_other';
rejects(fn () => $gateway->setupConsent(new Request(['intent' => 'seti_consent', 'consent' => true])), 'HTTP 403');
$agreementIntent->customer = 'cus_owner';
$gateway->setupConsent(new Request(['intent' => 'seti_consent', 'consent' => true]));
check($agreementIntent->metadata->ae_stripe_setup_consent === 'off_session_v1'
    && $agreementIntent->metadata->ae_stripe_setup_consent_user === '7'
    && preg_match('/^[0-9]+$/D', $agreementIntent->metadata->ae_stripe_setup_consent_at) === 1, 'Consent records terms, authenticated user and server timestamp');
$agreementIntent->status = 'requires_action';
$before = count(Http::$calls);
$recordedMetadata = clone $agreementIntent->metadata;
check($gateway->setupConsent(new Request(['intent' => 'seti_consent', 'consent' => true]))['data']['ok'] === true
    && count(Http::$calls) === $before + 1 && end(Http::$calls)[0] === 'get'
    && $agreementIntent->metadata == $recordedMetadata, 'Setup authentication retry preserves recorded consent without metadata writes');
foreach (['ae_stripe_setup_consent' => 'unknown', 'ae_stripe_setup_consent_at' => '', 'ae_stripe_setup_consent_user' => '99'] as $key => $invalid) {
    $saved = $agreementIntent->metadata->$key;
    $agreementIntent->metadata->$key = $invalid;
    rejects(fn () => $gateway->setupConsent(new Request(['intent' => 'seti_consent', 'consent' => true])), 'HTTP 409');
    $agreementIntent->metadata->$key = $saved;
}
// A new form accepts v2; a v1 authentication resume never rewrites the old terms.
check($gateway->setupConsent(new Request(['intent' => 'seti_consent', 'consent' => true, 'version' => 'off_session_v2']))['data']['ok'] === true
    && $agreementIntent->metadata == $recordedMetadata, 'Legacy authentication resumes without acquiring new consent scope');
$agreementIntent->status = 'requires_payment_method';
rejects(fn () => $gateway->setupConsent(new Request(['intent' => 'seti_consent', 'consent' => true, 'version' => 'unknown'])), 'HTTP 422');
$gateway->setupConsent(new Request(['intent' => 'seti_consent', 'consent' => true, 'version' => 'off_session_v3']));
check($agreementIntent->metadata->ae_stripe_setup_consent === 'off_session_v3', 'New setup forms record the v3 version of the Add card dialog');
$gateway->setupConsent(new Request(['intent' => 'seti_consent', 'consent' => true, 'version' => 'off_session_v2']));
check($agreementIntent->metadata->ae_stripe_setup_consent === 'off_session_v2', 'A form opened before the upgrade still records its v2 version');
$agreementIntent->status = 'succeeded';
$gateway->webhook(eventRequest($agreementIntent, type: 'setup_intent.succeeded'));
$gateway->setupAgreement(new Request(['setup_intent' => 'seti_consent']));
check(isset(ExtensionHelper::$agreements['pm_consent']), 'Recorded consent permits agreement on webhook and redirect');
unset(ExtensionHelper::$agreements['pm_consent']);
foreach (['customer' => 'cus_other', 'ae_stripe_setup_consent' => 'unknown', 'ae_stripe_setup_consent_at' => ''] as $key => $invalid) {
    $target = $key === 'customer' ? $agreementIntent : $agreementIntent->metadata;
    $saved = $target->$key;
    $target->$key = $invalid;
    check(invoke($gateway, 'setupBillingAgreement', $agreementIntent) === false
        && !isset(ExtensionHelper::$agreements['pm_consent']), 'Setup persistence refuses ' . $key . ' without an agreement');
    $target->$key = $saved;
}
$agreementIntent->metadata->ae_stripe_setup_consent_user = '99';
check(invoke($gateway, 'setupBillingAgreement', $agreementIntent) === false, 'Consent recorded for another user cannot persist');
rejects(fn () => $gateway->setupConsent(new Request(['intent' => 'seti_consent', 'consent' => true])), 'HTTP 409');
Gateway::$enabled = false;
rejects(fn () => $gateway->setupConsent(new Request(['intent' => 'seti_consent', 'consent' => true])), 'HTTP 409');
Http::$handler = $previousHandler;
ExtensionHelper::$agreements = $consentAgreements;
