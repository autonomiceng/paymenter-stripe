<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: a settlement beside an invoice close, and payment ids MariaDB compares without case.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\DB;

// Ledger fixtures use only local rows. No settlement, allocation or provider calls are needed.
$ledgerRow = function (int $invoice, string $payment, string $key, string $state, int $at): void {
    DB::table('ae_stripe_receipts')->insertOrIgnore(['intent_id' => $payment, 'invoice_id' => $invoice,
        'user_id' => Invoice::findOrFail($invoice)->user_id, 'currency_code' => 'USD', 'received_minor' => 10000]);
    DB::table('ae_stripe_receipt_entries')->insert(['payment_intent_id' => $payment, 'allocation_key' => $key,
        'kind' => explode(':', $key)[1] ?? 'allocation',
        'amount_minor' => 1000, 'state' => $state, 'updated_at' => $at]);
};
$domainsLocks = function () {
    User::whereKey(7)->lockForUpdate()->firstOrFail();
    App\Models\Credit::where('user_id', 7)->lockForUpdate()->get();
    return Invoice::whereKey(943)->lockForUpdate()->firstOrFail();
};
// Close holds the native owner/invoice prefix while a concurrent Stripe settlement reaches the same invoice.
$cases['settlement-close'] = [
    'seed' => function () use ($ledgerRow) {
        customerInvoice(7, 943);
        User::findOrFail(7)->credits()->create(['currency_code' => 'USD', 'amount' => 3]);
        $ledgerRow(943, 'pi_prior', 'allocation', 'reserved', time());
    }, 'timeout' => 1, 'waits' => true, 'pause' => '/^close-holds-invoice$/',
    'blocked_sql' => '/^select .* from `(users|invoices)`.*for update$/',
    'a' => fn ($gateway) => DB::transaction(function () use ($gateway, $domainsLocks) {
        $invoice = $domainsLocks();
        $invoice->items()->orderBy('id')->lockForUpdate()->get();
        pausePoint('close-holds-invoice');
        $allocation = $gateway->receiptReturnStatus($invoice, 'pi_prior', 'allocation');
        $invoice->update(['status' => 'cancelled']);
        return $allocation['state'];
    }),
    'b' => fn ($gateway) => settle($gateway, 943),
    'check' => fn ($results) => $results['a']['ok'] === 'reserved' && $results['b']['ok'] === 'settled'
        && Invoice::findOrFail(943)->status === 'cancelled'
        && $rows(943) === [[20.0, 'succeeded', false], [-20.0, 'succeeded', true]]
        && (float) User::findOrFail(7)->credits()->sole()->amount === 23.0,
];
// MariaDB compares ids without case or trailing spaces. A copy of either kind on another invoice leaves a payment unproven,
// whether its invoice is read alone, in a list or under the lock.
$cases['ledger-id-copies'] = ['seed' => function () use ($gateway) {
    foreach ([943, 944, 945] as $id) { customerInvoice(7, $id); settle($gateway, $id); }
    $row = array_diff_key((array) DB::table('invoice_transactions')->where('invoice_id', 945)->first(), ['id' => 0]);
    foreach (['PI_943', 'pi_944 '] as $copy) DB::table('invoice_transactions')->insert(['transaction_id' => $copy] + $row);
}, 'pause' => '/^ledger-id-copies$/', 'a' => function ($gateway) {
    pausePoint('ledger-id-copies');
    $list = $gateway->receiptPostingFactsFor(array_map(fn ($id) => Invoice::findOrFail($id), [945, 943, 944]));
    foreach ($list as $id => $facts) {
        check($facts === $gateway->receiptPostingFacts(Invoice::findOrFail($id)), 'An invoice has the same facts alone and in a list: ' . $id);
        check($facts === invoke($gateway, 'withPaymentLock', Invoice::findOrFail($id), fn ($user, $current) =>
            ['authoritative' => false] + $gateway->receiptPostingFacts($current, locked: true)), 'The lock reads the same facts: ' . $id);
    }
    return array_keys(array_filter($list, fn ($facts) => $facts['invalid']));
}, 'b' => fn () => true, 'check' => fn ($r) => $r['a']['ok'] === [943, 944]];
