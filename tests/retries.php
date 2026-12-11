<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{Gateway, Invoice};
use Illuminate\Support\Facades\Http;

Gateway::$enabled = true;
$oldHandler = Http::$handler;
$secondInvoice = clone $invoice;
$secondInvoice->id = 13;
Invoice::$rows = [12 => $invoice, 13 => $secondInvoice];
Http::$handler = function ($verb, $path) {
    if ($path === '/payment_intents/pi_bound') return ['id' => 'pi_bound', 'status' => 'succeeded',
        'amount' => 2500, 'amount_received' => 1999, 'currency' => 'usd', 'customer' => 'cus_owner'];
    throw new RuntimeException('Unexpected payment request: ' . $path);
};
$paymentIntent->id = 'pi_bound';
$paymentIntent->currency = 'usd';
$paymentIntent->amount = $paymentIntent->amount_received = 1999;
$paymentIntent->metadata->invoice_id = 12;
$gateway->webhook(eventRequest($paymentIntent));
check(isset(ExtensionHelper::$payments['12:pi_bound']), 'The payment settles on the invoice it names');
$paymentIntent->metadata->invoice_id = 13;
$before = ExtensionHelper::$applications;
$gateway->webhook(eventRequest($paymentIntent));
check(ExtensionHelper::$applications === $before, 'The same payment cannot settle a second local invoice');
$paymentIntent->id = 'pi_customer_mismatch';
$paymentIntent->metadata->invoice_id = 12;
$paymentIntent->customer = 'cus_other';
$gateway->webhook(eventRequest($paymentIntent));
check(ExtensionHelper::$applications === $before, 'A payment for another customer cannot settle a local invoice');
Invoice::$rows = [];

Http::$handler = $oldHandler;
Gateway::$enabled = false;
