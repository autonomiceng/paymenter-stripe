<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: a failed return credits the customer the right amount beside their own credit deposit.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\DB;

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
