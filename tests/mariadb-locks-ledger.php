<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: a settlement beside an invoice close, payment ids MariaDB compares without case, a ledger read
// that sees a dispute another session commits, and a return allocation that counts one already committed.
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
// A repeatable-read snapshot taken before another session commits a lost dispute: the authoritative ledger read still
// sees the dispute.
$ledgerSeed = function () use ($ledgerRow) {
    customerInvoice(7, 943, 100); customerInvoice(8, 944, 100);
    $ledgerRow(943, 'pi_ledger', 'allocation', 'reserved', time() - 600);
    $ledgerRow(944, 'pi_other', 'allocation', 'reserved', time() - 600);
};
$cases['ledger-current-snapshot'] = ['seed' => $ledgerSeed, 'pause' => '/^ledger-snapshot$/',
    'a' => fn ($gateway) => DB::transaction(function () use ($gateway, $domainsLocks) {
        check(DB::selectOne('select @@tx_isolation as isolation_level')->isolation_level === 'REPEATABLE-READ', 'Ledger snapshot uses repeatable read');
        $snapshot = DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'pi_ledger')->count();
        pausePoint('ledger-snapshot');
        $stillOld = DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'pi_ledger')->count() === $snapshot;
        $ledger = $gateway->receiptLedger($domainsLocks());
        return $stillOld && count($ledger) === 2 && count(array_filter($ledger, fn ($r) => $r['state'] === 'lost')) === 1
            && DB::table('ae_stripe_locks')->count() === 0 && !$GLOBALS['stripeCalls'];
    }), 'b' => function () use ($ledgerRow) {
        DB::transaction(function () use ($ledgerRow) {
            Invoice::whereKey(943)->lockForUpdate()->firstOrFail();
            $ledgerRow(943, 'pi_ledger', 'stripe:dispute:lost', 'lost', time());
        });
        return true;
    }, 'check' => fn ($r) => $r['a']['ok'] === true && $r['b']['ok'] === true];
// The first verification read cannot reach Stripe. Both reservations stay due and neither refund is sent.
$reserveDuringOutage = function ($gateway, string $key, int $amount): string {
    $handler = $GLOBALS['stripeHandler'];
    $GLOBALS['stripeHandler'] = fn () => throw new StripeFixtureError(503);
    try { return $gateway->allocateReceiptReturn(Invoice::findOrFail(943), 'pi_943', $key, $amount)['state']; }
    finally { $GLOBALS['stripeHandler'] = $handler; }
};
// A return another session already committed counts against a second allocation of the same payment.
$cases['receipt-current-enclosing'] = [
    'seed' => function () use ($gateway, $reserveDuringOutage) {
        customerInvoice(7, 943, 100);
        settle($gateway, 943, 10000);
        check($reserveDuringOutage($gateway, 'first', 1000) === 'reserved', 'The earlier return is still reserved');
    }, 'waits' => true, 'pause' => '/^insert into `ae_stripe_receipt_entries`/',
    'a' => fn ($gateway) => $reserveDuringOutage($gateway, 'second', 5000),
    'b' => fn ($gateway) => $gateway->withReceiptScope(7, function () use ($gateway) {
        User::whereKey(7)->lockForUpdate()->firstOrFail();
        $invoice = Invoice::whereKey(943)->lockForUpdate()->firstOrFail();
        $invoice->items()->orderBy('id')->lockForUpdate()->get();
        try { $gateway->allocateReceiptReturn($invoice, 'pi_943', 'third', 5000); }
        catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { return $e->getStatusCode(); }
        return 'overallocated';
    }),
    'check' => fn ($results) => $results['a']['ok'] === 'reserved' && $results['b']['ok'] === 409
        && DB::table('ae_stripe_receipt_entries')->where('state', 'reserved')->whereNull('sent_at')->whereNotNull('due_at')->count() === 2
        && (int) DB::table('ae_stripe_receipt_entries')->sum('amount_minor') === 6000,
];
