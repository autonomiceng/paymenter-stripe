<?php

use Illuminate\Support\Facades\{DB, Schema};

// A failed owned refund has already been returned as credit. Foreign failures are still failures.
$binding = ['payment_intent_id' => 'pi_history', 'invoice_id' => $invoice->id, 'user_id' => $user->id,
    'currency' => 'usd', 'received_minor' => 2000, 'customer' => 'cus_owner', 'closed_invoice' => false,
    'subscription_invoice_id' => null];
foreach ([
    ['partial', 'refund', 'refunded', 're_partial', 500],
    ['full', 'refund', 'refunded', 're_full', 2000],
    ['failure', 'refund', 'failed', 're_failure', 500],
    ['credit', 'allocation', 'credited', 're_credit', 500],
    ['credit-no-id', 'allocation', 'credited', null, 500],
    ['late-open', 'refund', 'open', 're_credit', 500, 2000], // Read before the credit, written after it.
] as $fixture) {
    [$key, $kind, $state, $refundId, $amount, $updated] = $fixture + [5 => 1000];
    $source = $kind === 'refund' ? 'stripe:refund:' . $refundId : $key;
    $entry = ['allocation_key' => $source, 'state' => $state, 'refund_id' => $refundId, 'amount_minor' => $amount,
        'return_key' => $kind === 'allocation' ? $key : null, 'updated_at' => $updated, 'provider_created_at' => null];
    if (Schema::hasTable('ae_stripe_receipts')) {
        DB::$tables['ae_stripe_receipts']['pi_history'] = ['intent_id' => 'pi_history'] + array_diff_key($binding, ['payment_intent_id' => true]);
        DB::$tables['ae_stripe_receipt_entries']['pi_history:' . $source] = $entry + ['payment_intent_id' => 'pi_history', 'kind' => $kind];
    } else {
        DB::$tables['ae_stripe_receipt_returns']['pi_history:' . $source] = $entry + $binding;
    }
}
$history = $gateway->invoiceReversalHistory($invoice);
$byRefund = array_column($history, null, 'id');
check(($byRefund['re_credit']['status'] ?? null) === 'credited'
    && ($byRefund['re_failure']['status'] ?? null) === 'failed'
    && ($byRefund['re_partial']['amount_minor'] ?? null) === 500
    && ($byRefund['re_full']['amount_minor'] ?? null) === 2000
    && count(array_filter($history, fn ($row) => $row['status'] === 'credited' && $row['id'] === null)) === 1,
    'Reversal history shows completed account credit with an optional refund ID, alongside partial, full and failed refunds');
