<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{Gateway, BillingAgreement, Invoice};
use Illuminate\Support\Facades\{Http, Log};

Gateway::$enabled = Gateway::$bundled = Gateway::$bundledEnabled = true;
$invoice->status = 'pending';
$invoice->currency_code = 'usd';
$user->props->customer = 'cus_owner';
$owned = (object) ['id' => 'pi_ownership', 'amount' => 2000, 'amount_received' => 2000, 'currency' => 'usd', 'customer' => 'cus_owner',
    'metadata' => (object) ['invoice_id' => 12, 'ae_stripe_gateway' => '1']];
$before = ExtensionHelper::$applications;
check($gateway->webhook(eventRequest($owned))['status'] === 200 && ExtensionHelper::$applications === $before + 1,
    'Marked intent is recorded while bundled is enabled');
unset($owned->metadata->ae_stripe_gateway);
$owned->id = 'pi_bundled';
foreach (['payment_intent.succeeded', 'payment_intent.processing', 'payment_intent.payment_failed'] as $type) {
    $before = ExtensionHelper::$applications;
    check($gateway->webhook(eventRequest($owned, type: $type))['status'] === 200
        && ExtensionHelper::$applications === $before, 'Unmarked intent ignored while bundled enabled: ' . $type);
    check(end(Log::$contexts) === ['event_type' => $type, 'invoice_id' => 12], 'Ignored event logs only type and invoice id');
}
$before = count(Http::$calls);
$bundledSetup = (object) ['id' => 'seti_bundled', 'metadata' => (object) ['user_id' => 7, 'is_billing_agreement' => '1']];
check($gateway->webhook(eventRequest($bundledSetup, type: 'setup_intent.succeeded'))['status'] === 200
    && count(Http::$calls) === $before, 'Unmarked setup is ignored while bundled Stripe is enabled');
check(invoke($gateway, 'ownsWebhookObject', (object) ['parent' => (object) ['subscription_details' => (object) [
    'metadata' => (object) ['ae_stripe_gateway' => '1']]]], 'invoice.created'), 'Subscription phase metadata identifies fork invoice');
Gateway::$bundledEnabled = false;
$before = ExtensionHelper::$applications;
$disabledResult = $gateway->webhook(eventRequest($owned));
check(($disabledResult['data']['ignored'] ?? false) === true && ExtensionHelper::$applications === $before,
    'Disabled but present bundled row still owns unmarked intents');
check(($gateway->webhook(eventRequest((object) ['metadata' => (object) []], type: 'setup_intent.succeeded'))['data']['ignored'] ?? false) === true,
    'Disabled but present bundled row still owns unmarked event: setup_intent.succeeded');
$owned->metadata->ae_stripe_gateway = '1';
$owned->id = 'pi_marked_disabled_bundled';
$gateway->webhook(eventRequest($owned));
check(ExtensionHelper::$applications === $before + 1, 'Marked intent still settles with a disabled bundled row');
unset($owned->metadata->ae_stripe_gateway);
$owned->id = 'pi_bundled';
Gateway::$bundledDeleted = true;
$before = ExtensionHelper::$applications;
$gateway->webhook(eventRequest($owned));
$gateway->webhook(eventRequest($owned));
check(!isset(ExtensionHelper::$payments['12:pi_bundled']) && ExtensionHelper::$applications === $before && count(array_filter(\App\Models\Audit::$rows,
    fn ($row) => ($row['new_values']['payment_intent_id'] ?? null) === 'pi_bundled')) === 1, 'Sole owner lists an in-flight bundled payment for staff once and records nothing');
Gateway::$bundledDeleted = false;
Gateway::$bundled = false;
check(invoke($gateway, 'ownsWebhookObject', $owned, 'payment_intent.succeeded'), 'Missing bundled row permits in-flight intent');
Gateway::$bundled = true;

$oldHandler = Http::$handler;
Http::$handler = feeIntentReply(['fee' => 10, 'currency' => 'usd']);
ExtensionHelper::$payments['12:pi_foreign'] = ['gateway' => 'Stripe', 'status' => 'succeeded'];
$before = count(Http::$calls);
$gateway->webhook(eventRequest((object) ['payment_intent' => 'pi_foreign', 'balance_transaction' => 'bt_test'], type: 'charge.updated'));
check(count(Http::$calls) === $before && !isset(ExtensionHelper::$fees['pi_foreign']), 'Fee updates never touch bundled transactions after cutover');
unset(ExtensionHelper::$payments['12:pi_foreign']);
Gateway::$bundledEnabled = true;
$gateway->webhook(eventRequest((object) ['payment_intent' => 'pi_ownership', 'balance_transaction' => 'bt_test'], type: 'charge.updated'));
check(ExtensionHelper::$fees['pi_ownership'] === 0.1, 'Recorded fork ownership permits fee update even without charge metadata');
Gateway::$bundled = false;
Http::$handler = fn () => ['id' => 'pi_ownercharge', 'status' => 'requires_action', 'client_secret' => 'pi_ownercharge_secret',
    'amount' => 2000, 'amount_received' => 0, 'confirmation_method' => 'manual', 'currency' => 'usd', 'customer' => 'cus_owner'];
$ownerInvoice = clone $invoice; $ownerInvoice->id = 917; $ownerInvoice->status = 'pending'; Invoice::$rows[917] = $ownerInvoice;
[$console, $GLOBALS['fakeConsole']] = [$GLOBALS['fakeConsole'] ?? true, false]; // A customer's Pay: a console renewal without authority never reaches Stripe.
paymentStops(fn () => $gateway->charge($ownerInvoice, 20, new BillingAgreement));
$GLOBALS['fakeConsole'] = $console;
$create = current(array_filter(array_reverse(Http::$calls), fn ($call) => $call[0] === 'post')); // The command's own read follows its Create.
check($create[2]['metadata']['invoice_id'] === 917 && $create[2]['metadata']['ae_stripe_gateway'] === '1',
    'Off-session intent preserves metadata and marks gateway');
unset(Invoice::$rows[917]);
Http::$handler = fn () => ['id' => 'seti_created'];
$gateway->createBillingAgreement($user);
check(end(Http::$calls)[2]['metadata'] === ['user_id' => 7, 'is_billing_agreement' => '1', 'ae_stripe_gateway' => '1'],
    'Account setup marks gateway and preserves purpose');
Http::$handler = $oldHandler;
Gateway::$bundledEnabled = false;
Gateway::$enabled = false;
