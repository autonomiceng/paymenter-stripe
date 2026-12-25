<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: a webhook chosen as a deadlock victim runs again once, and its replay records nothing twice.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

// A competing transaction holds an independent row and waits on the invoice. The victim tries
// that row while holding the invoice. Ballast makes the other transaction heavier.
$victimSeed = function () {
    $invoice = customerInvoice(7, 945);
    seedCheckoutCommand($invoice, ['key' => 'checkout_fixture']);
    // An earlier native $5 makes part of the Stripe payment excess, so settlement also writes a receipt return.
    App\Helpers\ExtensionHelper::addPayment($invoice, 'Other', 5, null, 'native_prior');
    DB::statement('create table if not exists lock_ballast (id int primary key)');
    DB::table('lock_ballast')->truncate();
    DB::table('lock_ballast')->insert(['id' => 2]);
};
$retryWinner = function () {
    check((int) DB::selectOne('select @@session.innodb_lock_wait_timeout as seconds')->seconds === 1, 'Winner uses a one-second lock timeout');
    return DB::transaction(function () {
        DB::table('lock_ballast')->where('id', 2)->lockForUpdate()->first();
        DB::table('lock_ballast')->insert(array_map(fn ($id) => ['id' => $id], range(10, 209)));
        $invoice = Invoice::whereKey(945)->lockForUpdate()->firstOrFail();
        // The victim has lost its invoice lock. Its tentative row and every AeStripe money effect must be gone.
        check(!DB::table('lock_ballast')->where('id', 1)->exists() && $invoice->status === 'pending'
            && DB::table('invoice_transactions')->pluck('transaction_id')->diff(['native_prior'])->isEmpty()
            && DB::table('credits')->count() === 0 && DB::table('ae_stripe_receipts')->count() === 0
            && DB::table('ae_stripe_receipt_entries')->count() === 0,
            'The winning session sees the whole victim transaction rolled back before its retry');
        App\Helpers\ExtensionHelper::addPayment($invoice, 'Other', 8, null, 'native_partial');
        return 'committed';
    });
};
// Each victim attempt writes a tentative row and queues an after-commit callback; only the committed attempt keeps them.
$tentative = function (int &$rounds, int &$commits) {
    check(!DB::table('lock_ballast')->where('id', 1)->exists(), 'Each victim attempt starts without the rolled-back tentative write');
    DB::table('lock_ballast')->insert(['id' => 1]);
    DB::afterCommit(function () use (&$commits) { ++$commits; });
    if (++$rounds === 1) pausePoint('victim-owned-row-lock');
};
$victimStart = fn () => check(DB::transactionLevel() === 0 && (int) DB::selectOne('select @@session.innodb_lock_wait_timeout as seconds')->seconds === 1,
    'AeStripe owns the transaction and uses a one-second lock timeout');
// Settlement claims the payment, reserves the excess and inserts the payment row, then core announces the payment
// inside the same transaction. A listener waits for the independent row after the tentative money writes.
$runWebhookVictim = function ($gateway) use ($tentative, $victimStart) {
    $victimStart();
    $rounds = $commits = 0;
    Illuminate\Support\Facades\Event::listen(App\Events\InvoiceTransaction\Created::class, function ($event) use (&$rounds, &$commits, $tentative) {
        if ($rounds >= 2) return; // The later receipt-return credit is separate work, not a settlement retry.
        check(DB::transactionLevel() > 1 && DB::table('ae_stripe_receipts')->where('intent_id', 'pi_945')->count() === 1
            && DB::table('invoice_transactions')->where('transaction_id', 'pi_945')->count() === 1
            && (int) DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'pi_945')->where('allocation_key', 'excess')
                ->value('amount_minor') === ($rounds === 0 ? 500 : 1300),
            'Each settlement attempt has written its claim, receipt return and payment from a fresh balance');
        $tentative($rounds, $commits);
        DB::table('lock_ballast')->where('id', 2)->lockForUpdate()->first();
    });
    $body = json_encode(['api_version' => StripeRequest::API_VERSION, 'type' => 'payment_intent.succeeded', 'request' => ['idempotency_key' => 'checkout_fixture'],
        'data' => ['object' => intentOf(945, 'succeeded', 2000)]], JSON_THROW_ON_ERROR);
    $time = time();
    $request = Illuminate\Http\Request::create('/', 'POST', [], [], [], ['HTTP_STRIPE_SIGNATURE' =>
        't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, 'whsec_test')], $body);
    check($gateway->webhook($request)->getStatusCode() === 200, 'The victim webhook completes after its own in-process retry');
    // Stripe may redeliver even after a successful response. Payment, return and credit must stay unique.
    check($gateway->webhook($request)->getStatusCode() === 200, 'A replay acknowledges the already settled payment');
    check($rounds === 2 && $commits === 1 && DB::transactionLevel() === 0,
        'Settlement retries its victim transaction once and discards the rolled-back after-commit callback');
    return ['attempts' => $rounds, 'commits' => $commits, 'refunds' => count(array_filter($GLOBALS['stripeCalls'],
        fn ($call) => $call === ['post', '/refunds']))];
};
$cases['webhook-owned-row-victim'] = ['seed' => $victimSeed, 'timeout' => 1, 'waits' => true,
    'deadlocks' => 1, 'blocked_sql' => '/^select .* from `invoices`.*for update$/', 'pause' => '/^victim-owned-row-lock$/',
    'a' => $runWebhookVictim, 'b' => $retryWinner,
    'check' => fn ($r) => $r['b']['ok'] === 'committed'
        && DB::table('lock_ballast')->count() === 202 && Invoice::findOrFail(945)->status === 'paid'
        && $r['a']['ok'] === ['attempts' => 2, 'commits' => 1, 'refunds' => 1]
        && $rows(945) === [[5.0, 'succeeded', false], [8.0, 'succeeded', false], [20.0, 'succeeded', false], [-13.0, 'succeeded', true]]
        && DB::table('credits')->count() === 1 && (float) DB::table('credits')->sum('amount') === 13.0
        && DB::table('ae_stripe_receipts')->count() === 1 && DB::table('ae_stripe_receipt_entries')->count() === 1
        && DB::table('ae_stripe_receipt_entries')->where('state', 'credited')->where('amount_minor', 1300)->count() === 1
        && checkoutCommand((object) ['id' => 945, 'user' => User::findOrFail(7)]) === null];
