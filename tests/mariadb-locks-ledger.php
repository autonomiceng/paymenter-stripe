<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: settlement beside a core upgrade or close, and ledger reads under concurrent writes.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\{DB, Schema};

// Core upgrade holds Service before User. Settlement releases its prefix before waiting on Service, so the zero-cost
// product change commits without a deadlock. Against a turn-on and pay's settlement, which relinks the customer's
// services to its card, both commit, the payment is recorded and Auto Pay is on with one email.
$cases['auto-pay-settlement-core-upgrade'] = [
    'seed' => function () {
        serviceInvoice(7, 946);
        $service = App\Models\Service::firstOrFail();
        $service->update(['expires_at' => now()->addMonth()]);
        $target = App\Models\Product::create(['category_id' => $service->product->category_id, 'name' => 'Upgrade', 'slug' => 'upgrade']);
        $plan = $target->plans()->create(['name' => 'Monthly', 'type' => 'recurring', 'billing_unit' => 'month', 'billing_period' => 1]);
        foreach ([$service->plan, $plan] as $priced) $priced->prices()->create(['currency_code' => 'USD', 'price' => 20, 'setup_fee' => 0]);
        $service->product->upgrades()->attach($target);
        App\Models\BillingAgreement::create(['user_id' => 7, 'gateway_id' => App\Models\Gateway::where('extension', 'AeStripe')->first()->id,
            'external_reference' => 'pm_946', 'name' => 'Visa **** 4242', 'type' => 'card']);
    }, 'timeout' => 1, 'waits' => true, 'blocked_sql' => '/^select .* from `services`.*for update$/',
    'pause' => '/^select .* from `users`.*for update$/',
    'a' => function () {
        auth()->login(User::findOrFail(7));
        $upgrade = new App\Livewire\Services\Upgrade;
        $upgrade->service = App\Models\Service::firstOrFail();
        $upgrade->upgradeProduct = App\Models\Product::where('slug', 'upgrade')->firstOrFail();
        $upgrade->doUpgrade();
        check(DB::transactionLevel() === 0, 'Core service upgrade ends its own transaction');
        return 'upgraded';
    }, 'b' => function ($gateway) {
        $intent = intentOf(946, 'succeeded', 2000);
        $intent->payment_method = 'pm_946';
        $intent->metadata = (object) ['invoice_id' => '946', 'ae_stripe_gateway' => '1', 'ae_stripe_auto_pay' => 'auto_pay_account_v3',
            'ae_stripe_auto_pay_at' => (string) time(), 'ae_stripe_auto_pay_gen' => '0'];
        invoke($gateway, 'recordIntentPayment', $intent, 'succeeded');
        return 'settled';
    }, 'check' => function ($r) use ($rows) {
        $card = App\Models\BillingAgreement::where('external_reference', 'pm_946')->value('id');
        $autoPay = autoPayRow(User::findOrFail(7));
        return $r['a']['ok'] === 'upgraded' && $r['b']['ok'] === 'settled'
            && App\Models\Service::firstOrFail()->product->slug === 'upgrade' && App\Models\Service::firstOrFail()->billing_agreement_id === $card
            && $rows(946) === [[20.0, 'succeeded', false]] && Invoice::findOrFail(946)->status === 'paid' && ($autoPay['card_id'] ?? null) === $card && ($autoPay['consented_at'] ?? null) !== null
            && DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_auto_pay_mail:on:customer')->where('recipient_id', 7)->count() === 1;
    },
];

// Ledger fixtures use only local rows. No settlement, allocation or provider calls are needed.
$ledgerRow = function (int $invoice, string $payment, string $key, string $state, int $at): void {
    DB::table('ae_stripe_receipts')->insertOrIgnore(['intent_id' => $payment, 'invoice_id' => $invoice,
        'user_id' => Invoice::findOrFail($invoice)->user_id, 'currency_code' => 'USD', 'received_minor' => 10000]);
    DB::table('ae_stripe_receipt_entries')->insert(['payment_intent_id' => $payment, 'allocation_key' => $key,
        'kind' => explode(':', $key)[1] ?? 'allocation',
        'amount_minor' => 1000, 'state' => $state, 'updated_at' => $at]);
};
$ledgerSeed = function () use ($ledgerRow) {
    customerInvoice(7, 943, 100); customerInvoice(8, 944, 100);
    $ledgerRow(943, 'pi_ledger', 'allocation', 'reserved', time() - 600);
    $ledgerRow(944, 'pi_other', 'allocation', 'reserved', time() - 600);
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
$cases['ledger-other-invoice-update'] = ['seed' => $ledgerSeed, 'pause' => '/^ledger-held$/',
    'a' => fn ($gateway) => DB::transaction(function () use ($gateway, $domainsLocks) {
        $ledger = $gateway->receiptLedger($domainsLocks());
        pausePoint('ledger-held');
        return count($ledger) === 1 && $ledger[0]['state'] === 'reserved' && !$GLOBALS['stripeCalls'];
    }), 'b' => fn () => DB::transaction(function () {
        Invoice::whereKey(944)->lockForUpdate()->firstOrFail();
        return DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'pi_other')->update(['state' => 'review']);
    }), 'check' => fn ($r) => $r['a']['ok'] === true && $r['b']['ok'] === 1
        && DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'pi_other')->value('state') === 'review'];
$cases['ledger-dispute-pages'] = ['seed' => function () use ($ledgerSeed, $ledgerRow) {
    $ledgerSeed();
    foreach ([['pi_a', 'stripe:dispute:z', 'lost', 600], ['pi_a0', 'stripe:dispute:a', 'lost', 600],
        ['pi_b', 'stripe:dispute:a', 'lost', 600], ['pi_b', 'stripe:dispute:b', 'lost', 600],
        ['pi_c', 'stripe:dispute:cutoff', 'lost', 300], ['pi_d', 'stripe:dispute:recent', 'lost', 299],
        ['pi_e', 'stripe:dispute:won', 'won', 600], ['pi_f', 'stripe:refund:other', 'lost', 600]] as [$payment, $key, $state, $age]) {
        $ledgerRow(943, $payment, $key, $state, 2000000000 - $age);
    }
}, 'pause' => '/^ledger-pages$/', 'a' => function ($gateway) {
    pausePoint('ledger-pages');
    Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::createFromTimestamp(2000000000));
    $refused = false;
    try { DB::transaction(fn () => $gateway->lostDisputes(0, '', 2)); }
    catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { $refused = $e->getStatusCode() === 409; }
    check($refused, 'Dispute discovery refuses enclosing transactions');
    $page = $gateway->lostDisputes(0, '', 2);
    $next = fn ($rows) => $gateway->lostDisputes((int) end($rows)['updated_at'],
        end($rows)['payment_intent_id'] . ':' . end($rows)['allocation_key'], 2);
    $second = $next($page); $last = $next($second);
    return array_column($page, 'payment_intent_id') === ['pi_a0', 'pi_a']
        && array_column($second, 'allocation_key') === ['stripe:dispute:a', 'stripe:dispute:b']
        && count($last) === 1 && $last[0]['allocation_key'] === 'stripe:dispute:cutoff' && $next($last) === []
        && $page === $gateway->lostDisputes(0, '', 2) && !$GLOBALS['stripeCalls'];
}, 'b' => fn () => true, 'check' => fn ($r) => $r['a']['ok'] === true];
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
