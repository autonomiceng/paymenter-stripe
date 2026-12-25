<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: a credit deposit or core payment that holds the invoice beside a return or settlement.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\{DB, Schema};

// A failed USD 10 return overlaps native fulfillment of the same customer's USD 20 credit deposit.
$cases['outbox-return-credit-deposit'] = ['seed' => function () {
    customerInvoice(7, 601);
    customerInvoice(7, 970)->items()->update(['reference_type' => App\Models\Credit::class]);
}, 'pause' => '/^insert into `credits`/', 'waits' => true,
    'a' => function ($gateway) {
        settle($gateway, 601, 3000);
        return ['credits' => DB::table('credits')->orderBy('id')->pluck('amount')->all(),
            'return' => DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'pi_601')->value('state')];
    }, 'b' => function () {
        App\Helpers\ExtensionHelper::addPayment(970, 'Other', 20, null, 'deposit_970');
        return 'deposit fulfilled';
    }, 'check' => function () use ($rows) {
        $credit = User::find(7)->credits()->where('currency_code', 'USD')->first();
        $return = DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'pi_601')->sole();
        echo 'outbox-return-credit-deposit: credit_rows=' . DB::table('credits')->count()
            . '; spendable_usd=' . $credit?->amount . '; return=' . $return->state . '; returned_minor=' . $return->amount_minor . "\n";
        return DB::table('credits')->count() === 1 && (float) $credit?->amount === 30.0
            && $return->state === 'credited' && (int) $return->amount_minor === 1000
            && (int) $return->credit_id === $credit->id && $return->due_at === null
            && $rows(601) === [[30.0, 'succeeded', false], [-10.0, 'succeeded', true]]
            && $rows(970) === [[20.0, 'succeeded', false]] && Invoice::find(970)->status === 'paid'
            && DB::table('audits')->where('event', 'ae_stripe_receipt_return')->count() === 1;
    }];
// The native deposit can also hold the user row before the return reaches its credit transaction.
$cases['outbox-deposit-return-credit'] = $cases['outbox-return-credit-deposit'];
$cases['outbox-deposit-return-credit']['a'] = $cases['outbox-return-credit-deposit']['b'];
$cases['outbox-deposit-return-credit']['b'] = $cases['outbox-return-credit-deposit']['a'];

// A core payment holds the invoice without taking the extension scope. B may already have a read view.
foreach ([false, true] as $enclosing) {
    $cases['partial-payment-current-' . ($enclosing ? 'enclosing' : 'top-level')] = [
        'seed' => fn () => customerInvoice(7, 942, 100), 'waits' => true,
        'pause' => '/^insert into `invoice_transactions`/',
        'a' => function () { App\Helpers\ExtensionHelper::addPayment(Invoice::find(942), 'Other', 40, null, 'manual_partial'); return 'partial'; },
        'b' => function ($gateway) use ($enclosing) {
            $invoice = Invoice::find(942);
            $read = fn () => invoke($gateway, 'withPaymentLock', $invoice,
                fn ($user, $current) => invoke($gateway, 'paymentBalance', $current));
            return $enclosing ? DB::transaction(function () use ($read) {
                DB::table('invoice_transactions')->count();
                return $read();
            }) : $read();
        },
        'check' => fn ($results) => $results['b']['ok'] === 6000 && $rows(942) === [[40.0, 'succeeded', false]],
    ];
}
$cases['receipt-current-enclosing'] = [
    'seed' => function () use ($gateway) {
        customerInvoice(7, 943, 100);
        $intent = intentOf(943, 'succeeded', 10000);
        invoke($gateway, 'recordIntentPayment', $intent, 'succeeded');
        App\Models\Gateway::where('extension', 'AeStripe')->update(['enabled' => false]);
        $handler = $GLOBALS['stripeHandler'];
        $GLOBALS['stripeHandler'] = fn () => $intent;
        try { $gateway->allocateReceiptReturn(Invoice::find(943), 'pi_943', 'first', 1000); }
        finally { $GLOBALS['stripeHandler'] = $handler; }
    }, 'waits' => true, 'pause' => '/^insert into `ae_stripe_receipt_entries`/',
    'a' => fn ($gateway) => $gateway->allocateReceiptReturn(Invoice::find(943), 'pi_943', 'second', 5000)['state'],
    'b' => fn ($gateway) => $gateway->withReceiptScope(7, function () use ($gateway) {
        User::whereKey(7)->lockForUpdate()->firstOrFail();
        $invoice = Invoice::whereKey(943)->lockForUpdate()->firstOrFail();
        $invoice->items()->orderBy('id')->lockForUpdate()->get();
        try { $gateway->allocateReceiptReturn($invoice, 'pi_943', 'third', 5000); }
        catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { return $e->getStatusCode(); }
        return 'overallocated';
    }),
    'check' => fn ($results) => $results['a']['ok'] === 'reserved' && $results['b']['ok'] === 409
        && (int) DB::table('ae_stripe_receipt_entries')->sum('amount_minor') === 6000,
];
