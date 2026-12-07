<?php

use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use Illuminate\Support\Facades\{DB, Http};

// Competing settlements for different invoices share an intent, with no native row to arbitrate.
$first = new Invoice($user); $first->id = 91; $first->status = 'cancelled';
$second = new Invoice($user); $second->id = 92; $second->status = 'cancelled';
Invoice::$rows = [$first->id => $first, $second->id => $second];
$payments = ExtensionHelper::$payments;
Http::$handler = fn () => throw new \Illuminate\Http\Client\ConnectionException('Stripe unavailable');
$captured = (object) ['id' => 'pi_contention', 'customer' => 'cus_owner', 'currency' => 'usd',
    'amount_received' => 2000, 'status' => 'succeeded', 'metadata' => (object) ['invoice_id' => $first->id, 'ae_stripe_gateway' => '1']];
$gateway->webhook(eventRequest($captured));
$captured->metadata->invoice_id = $second->id;
$gateway->webhook(eventRequest($captured));
$receipt = DB::$tables['ae_stripe_receipts'][$captured->id] ?? null;
check(($receipt['invoice_id'] ?? null) === $first->id && $receipt['received_minor'] === 2000
    && ExtensionHelper::$payments === $payments + [$first->id . ':' . $captured->id => ['gateway' => 'AeStripe', 'amount' => 20.0, 'status' => 'succeeded', 'is_credit_transaction' => false]],
    'One verified gross receipt owns the intent even when its whole return is pending');
