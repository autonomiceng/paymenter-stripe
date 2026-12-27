<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{Gateway, Invoice};
use Illuminate\Support\Facades\{DB, Http};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Payer, PaymentRequest};

Gateway::$enabled = true;
$oldHandler = Http::$handler;
$user->props->values = [];
$checkoutIntent = clone $intent; $checkoutIntent->amount = 29; $checkoutIntent->amount_received = 0; $checkoutIntent->status = 'requires_payment_method';
$posts = 0;
$lost = true;
Http::$handler = function ($verb, $path, $data) use (&$posts, &$lost, $checkoutIntent) {
    if ($path === '/payment_intents' && $verb === 'post') {
        ++$posts;
        if ($lost) { $lost = false; throw new RuntimeException('Lost response'); }
        return $checkoutIntent;
    }
    if ($path === '/payment_intents/pi_test') return $checkoutIntent;
    throw new RuntimeException('Unexpected intent request');
};
$checkoutInvoice = clone $invoice; $checkoutInvoice->id = 919; $checkoutInvoice->total = 0.29; Invoice::$rows[919] = $checkoutInvoice;
$data = new PaymentRequest(Payer::Form, 'cus_owner');
rejects(fn () => invoke($gateway, 'checkoutIntent', $checkoutInvoice, $data), 'Lost response');
$key = end(Http::$calls)[3]['Idempotency-Key'];
$resume = (object) checkoutCommand($checkoutInvoice);
invoke($gateway, 'checkoutIntent', $checkoutInvoice, $data, resume: $resume);
check($posts === 2 && Http::$calls[count(Http::$calls) - 2][3]['Idempotency-Key'] === $key,
    'Recovery retries a lost unconfirmed Create with its persisted key');
seedCheckoutCommand($checkoutInvoice, ['intent_id' => null, 'created_at' => time() - 86400]);
invoke($gateway, 'checkoutIntent', $checkoutInvoice, $data);
same('An expired unconfirmed creation can safely start again without a hold', 3, $posts);

unset(Invoice::$rows[919]);

$before = count(Http::$calls);
$gateway->webhook(eventRequest((object) ['metadata' => (object) ['ae_stripe_gateway' => '1']], type: 'setup_intent.succeeded'));
same('Unrelated SetupIntent is acknowledged without effects', $before, count(Http::$calls));

$paymentIntent = (object) ['id' => 'pi_first', 'amount' => 1999, 'amount_received' => 1999, 'currency' => 'usd', 'metadata' => (object) ['invoice_id' => 12, 'ae_stripe_gateway' => '1']];
Http::$handler = function ($verb, $path) {
    if ($verb === 'get' && str_starts_with($path, '/payment_intents/')) return [
        'id' => substr($path, strlen('/payment_intents/')), 'status' => 'succeeded', 'customer' => 'cus_owner',
        'amount' => 2500, 'amount_received' => 1999, 'currency' => 'usd',
        'latest_charge' => ['payment_method_details' => ['type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']]]];
    throw new RuntimeException('Unexpected payment request: ' . $path);
};
$gateway->webhook(eventRequest($paymentIntent));
$before = ExtensionHelper::$applications;
$paymentIntent->currency = 'JPY';
$paymentIntent->id = 'pi_wrong_currency';
$gateway->webhook(eventRequest($paymentIntent));
same('PaymentIntent currency mismatch cannot apply payment', $before, ExtensionHelper::$applications);

$invoice->status = 'paid';
$paymentIntent->id = 'pi_second_settled';
$paymentIntent->currency = 'usd';
$gateway->webhook(eventRequest($paymentIntent));
check(ExtensionHelper::$applications === $before + 1 && $invoice->status === 'paid', 'A different settled intent is recorded on the paid invoice');
$invoice->status = 'pending';

// Currency-specific reverse conversion also applies to recorded payments and charge fees.
$invoice->currency_code = 'JPY';
$paymentIntent->id = 'pi_yen';
$paymentIntent->currency = 'jpy';
$paymentIntent->amount = $paymentIntent->amount_received = 123;
$gateway->webhook(eventRequest($paymentIntent));
same('JPY webhook records yen without dividing by 100', 123.0, ExtensionHelper::$payments['12:pi_yen']['amount']);
Http::$handler = feeIntentReply(['fee' => 5, 'currency' => 'jpy']);
$gateway->webhook(eventRequest((object) ['payment_intent' => 'pi_yen', 'balance_transaction' => 'bt_test'], type: 'charge.updated'));
same('Same-currency JPY fee remains in invoice currency', 5.0, ExtensionHelper::$fees['pi_yen']);
// Use separate payments for each currency fixture. A recorded native fee is final.
ExtensionHelper::$payments['12:pi_yen_cross'] = ExtensionHelper::$payments['12:pi_yen'];
// Settlement USD -> invoice JPY: convert major units then round to whole yen.
Http::$handler = feeIntentReply(['fee' => 333, 'currency' => 'usd', 'exchange_rate' => 0.007]);
$gateway->webhook(eventRequest((object) ['payment_intent' => 'pi_yen_cross', 'balance_transaction' => 'bt_test'], type: 'charge.updated'));
same('Cross-currency fee rounds to invoice JPY minor units', 476.0, ExtensionHelper::$fees['pi_yen_cross']);
$invoice->currency_code = 'usd';
ExtensionHelper::$payments['12:pi_usd_cross'] = ExtensionHelper::$payments['12:pi_yen'];
Http::$handler = feeIntentReply(['fee' => 100, 'currency' => 'jpy', 'exchange_rate' => 150]);
$gateway->webhook(eventRequest((object) ['payment_intent' => 'pi_usd_cross', 'balance_transaction' => 'bt_test'], type: 'charge.updated'));
same('Settlement JPY fee converts back to invoice USD cents', 0.67, ExtensionHelper::$fees['pi_usd_cross']);
foreach ([null, 0, -1, 'invalid', 'INF', 'NaN', '1e309'] as $rateIndex => $invalidRate) {
    foreach ([false, true] as $hasFee) {
        $feeIntent = (object) ['id' => 'pi_fee_' . $rateIndex . '_' . (int) $hasFee,
            'amount' => 2000, 'amount_received' => 2000, 'currency' => 'usd', 'customer' => 'cus_owner',
            'metadata' => (object) ['invoice_id' => 12, 'ae_stripe_gateway' => '1']];
        $applications = ExtensionHelper::$applications;
        check($gateway->webhook(eventRequest($feeIntent))['status'] === 200
            && ExtensionHelper::$applications === $applications + 1,
            'Payment settles before fee conversion: ' . $feeIntent->id);
        if ($hasFee) ExtensionHelper::$fees[$feeIntent->id] = 0.67;
        $fees = ExtensionHelper::$fees;
        $payment = ExtensionHelper::$payments['12:' . $feeIntent->id];
        Http::$handler = feeIntentReply(['fee' => 100, 'currency' => 'jpy', 'exchange_rate' => $invalidRate]);
        for ($delivery = 0; $delivery < 2; ++$delivery) {
            $result = $gateway->webhook(eventRequest((object) [
                'payment_intent' => $feeIntent->id, 'balance_transaction' => 'bt_test'], type: 'charge.updated'));
            check($result['status'] === 200 && $result['data']['received'] === true,
                'Unavailable fee conversion acknowledges each delivery: ' . $feeIntent->id);
            check(ExtensionHelper::$fees === $fees,
                'Unavailable fee conversion preserves existing or absent fee: ' . $feeIntent->id);
            check(ExtensionHelper::$payments['12:' . $feeIntent->id] === $payment
                && $payment === ['gateway' => 'AeStripe', 'amount' => 20.0, 'status' => 'succeeded', 'is_credit_transaction' => false]
                && ExtensionHelper::$applications === $applications + 1,
                'Unavailable fee conversion preserves the settled payment: ' . $feeIntent->id);
            check(isset(DB::$tables['ae_stripe_payment_fees'][$feeIntent->id]) === !$hasFee,
                'Unavailable conversion keeps a missing fee pending, and a recorded fee final: ' . $feeIntent->id);
        }
        Http::$handler = feeIntentReply(['fee' => 100, 'currency' => 'jpy', 'exchange_rate' => 150]);
        $result = $gateway->webhook(eventRequest((object) [
            'payment_intent' => $feeIntent->id, 'balance_transaction' => 'bt_test'], type: 'charge.updated'));
        check($result['status'] === 200 && ExtensionHelper::$fees[$feeIntent->id] === 0.67,
            'A valid rate records the converted fee after unavailable conversion: ' . $feeIntent->id);
    }
}
Http::$handler = $oldHandler;
Gateway::$enabled = false;

// The setup guide's event table is what staff check on an existing endpoint, so it names exactly the events registered.
preg_match('/^\| Events \|.*?\n\n/ms', file_get_contents(__DIR__ . '/../docs/stripe-setup.md'), $table);
preg_match_all('/`([a-z_.]+)`/', $table[0], $documented);
$registered = array_keys(Paymenter\Extensions\Gateways\AeStripe\Webhook::EVENTS);
sort($documented[1]);
sort($registered);
same('docs/stripe-setup.md lists every event the webhook registers and no other', $registered, $documented[1]);

// Staff set a restricted key's rights from this table, and a save checks the same ones.
preg_match('/^\| Permission in Stripe \|.*?\n\n/ms', file_get_contents(__DIR__ . '/../docs/settings.md'), $table);
preg_match_all('/^\| ([^|(]+?)(?: \([^|]*\))? \| (Read|Write) \|/m', $table[0], $documented);
same('docs/settings.md lists every right a save checks, with its level, and no other',
    array_map(fn ($right) => $right[0], Paymenter\Extensions\Gateways\AeStripe\Stripe\Endpoint::KEY_RIGHTS), array_combine($documented[1], $documented[2]));
