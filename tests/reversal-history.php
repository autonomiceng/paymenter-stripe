<?php

use Illuminate\Support\Facades\DB;

// A failed owned refund has already been returned as credit. Foreign failures are still failures.
$binding = ['payment_intent_id' => 'pi_history', 'invoice_id' => $invoice->id, 'user_id' => $user->id,
    'currency_code' => 'usd', 'received_minor' => 2000, 'customer' => 'cus_owner', 'closed_invoice' => false];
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
        'updated_at' => $updated, 'provider_created_at' => null, 'credit_id' => null, 'cash_status' => null];
    DB::$tables['ae_stripe_receipts']['pi_history'] = ['intent_id' => 'pi_history'] + array_diff_key($binding, ['payment_intent_id' => true]);
    DB::$tables['ae_stripe_receipt_entries']['pi_history:' . $source] = $entry + ['payment_intent_id' => 'pi_history', 'kind' => $kind];
}
$history = $gateway->invoiceReversalHistory($invoice);
$byRefund = array_column($history, null, 'id');
check(($byRefund['re_credit']['status'] ?? null) === 'credited'
    && ($byRefund['re_failure']['status'] ?? null) === 'failed'
    && ($byRefund['re_partial']['amount_minor'] ?? null) === 500
    && ($byRefund['re_full']['amount_minor'] ?? null) === 2000
    && count(array_filter($history, fn ($row) => $row['status'] === 'credited' && $row['id'] === null)) === 1,
    'Reversal history shows completed account credit with an optional refund ID, alongside partial, full and failed refunds');

// A staff request can wait for Stripe before it has a refund ID.
$staffKey = 'staff:8632a3ad-e093-463e-9003-90fead15f8a6';
$intent = $binding['payment_intent_id'];
$staffRow = &DB::$tables['ae_stripe_receipt_entries'][$intent . ':' . $staffKey];
$staffRow = ['payment_intent_id' => $intent, 'kind' => 'allocation', 'allocation_key' => $staffKey, 'amount_minor' => 300,
    'updated_at' => 3000, 'provider_created_at' => null, 'refund_id' => null, 'cash_status' => null, 'credit_id' => null];
$returnKey = invoke($gateway, 'returnKey', $intent, $staffKey, 300);
foreach (['reserved' => 'pending', 'pending' => 'pending', 'review' => 'review'] as $state => $display) {
    $staffRow['state'] = $state;
    $rows = $gateway->invoiceReversalHistory($invoice);
    $last = end($rows);
    check(count($rows) === count($history) + 1 && $last['entry_key'] === 'return:' . $returnKey && $last['id'] === null
        && $last['recorded_at'] === 3000 && $last['status'] === $display && !$last['cash_confirmed'],
        'An unconfirmed staff refund appears once without a provider ID or cash deduction');
}
// Stripe's own open row for the refund keeps that review visible, and either row can name the note, whichever was written last.
$staffRow['refund_id'] = 're_staff';
$seen = &DB::$tables['ae_stripe_receipt_entries'][$intent . ':stripe:refund:re_staff'];
foreach ([[2000, 7, null], [4000, null, 7]] as [$updated, $ours, $theirs]) {
    $staffRow['note_id'] = $ours;
    $seen = ['allocation_key' => 'stripe:refund:re_staff', 'kind' => 'refund', 'state' => 'open', 'updated_at' => $updated, 'note_id' => $theirs] + $staffRow;
    $row = array_column($gateway->invoiceReversalHistory($invoice), null, 'entry_key')['refund:re_staff'];
    check([$row['status'], $row['review'], $row['note_id']] === ['open', true, 7], 'An open refund says our return is in review and names its note');
}
unset($seen, DB::$tables['ae_stripe_receipt_entries'][$intent . ':stripe:refund:re_staff']);
check([$history[0]['review'], $history[0]['note_id']] === [false, null], 'A refund without a note or a review says neither');
$staffRow['state'] = 'refunded';
$staffRow['cash_status'] = 'confirmed';
$rows = $gateway->invoiceReversalHistory($invoice);
$last = end($rows);
check(count($rows) === count($history) + 1 && $last['entry_key'] === 'refund:re_staff' && $last['cash_confirmed'],
    'Confirmation replaces the waiting row with one canonical cash refund');
unset($staffRow);
