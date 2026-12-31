<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: a Pay or webhook chosen as a deadlock victim runs again, once, and stops after its retries.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

// A competing transaction holds an independent row and waits on the invoice. The victim tries
// that row while holding the invoice. Ballast makes the other transaction heavier.
$victimSeed = function (bool $webhook) {
    $invoice = customerInvoice(7, 945);
    seedCheckoutCommand($invoice, ['key' => 'checkout_fixture']);
    // An earlier native $5 makes part of the Stripe payment excess, so settlement also writes a receipt return.
    if ($webhook) App\Helpers\ExtensionHelper::addPayment($invoice, 'Other', 5, null, 'native_prior');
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
// Pause after the invoice lock, before the invoice item read, then close the cycle on the independent row.
$runPaymentVictim = function ($gateway) use ($tentative, $victimStart) {
    $victimStart();
    $rounds = $commits = $completions = 0;
    DB::connection()->beforeExecuting(function ($sql) use (&$rounds, &$commits, $tentative) {
        if ($rounds >= 2 || !preg_match('/^select .* from `invoice_items`.*for update$/', $sql)) return;
        check(DB::transactionLevel() === 1, 'The invoice item lock runs inside the payment lock transaction');
        $tentative($rounds, $commits);
        DB::table('lock_ballast')->where('id', 2)->lockForUpdate()->first();
    });
    $due = invoke($gateway, 'withPaymentLock', Invoice::findOrFail(945), function ($user, $invoice) use ($gateway, &$completions) {
        ++$completions;
        $due = invoke($gateway, 'paymentBalance', $invoice);
        App\Helpers\ExtensionHelper::addPayment($invoice, 'AeStripe', $due / 100, null, 'synthetic_payment');
        return $due;
    });
    check($due === 1200 && $completions === 1, 'Payment completion rereads the winning payment and runs exactly once');
    check($rounds === 2 && $commits === 1 && DB::transactionLevel() === 0,
        'The payment lock retries its victim transaction once and discards the rolled-back after-commit callback');
    return ['attempts' => $rounds, 'commits' => $commits];
};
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
$victimCase = fn (bool $webhook, callable $check) => ['seed' => fn () => $victimSeed($webhook), 'timeout' => 1, 'waits' => true,
    'deadlocks' => 1, 'blocked_sql' => '/^select .* from `invoices`.*for update$/', 'pause' => '/^victim-owned-row-lock$/',
    'a' => $webhook ? $runWebhookVictim : $runPaymentVictim, 'b' => $retryWinner,
    'check' => fn ($r) => $r['b']['ok'] === 'committed'
        && DB::table('lock_ballast')->count() === 202 && Invoice::findOrFail(945)->status === 'paid' && $check($r)];
$cases['payment-owned-row-victim'] = $victimCase(false, fn ($r) => $r['a']['ok'] === ['attempts' => 2, 'commits' => 1]
    && $rows(945) === [[8.0, 'succeeded', false], [12.0, 'succeeded', false]] && DB::table('credits')->count() === 0
    && DB::table('ae_stripe_receipts')->count() === 0 && DB::table('ae_stripe_receipt_entries')->count() === 0);
$cases['webhook-owned-row-victim'] = $victimCase(true, fn ($r) => $r['a']['ok'] === ['attempts' => 2, 'commits' => 1, 'refunds' => 1]
    && $rows(945) === [[5.0, 'succeeded', false], [8.0, 'succeeded', false], [20.0, 'succeeded', false], [-13.0, 'succeeded', true]]
    && DB::table('credits')->count() === 1 && (float) DB::table('credits')->sum('amount') === 13.0
    && DB::table('ae_stripe_receipts')->count() === 1 && DB::table('ae_stripe_receipt_entries')->count() === 1
    && DB::table('ae_stripe_receipt_entries')->where('state', 'credited')->where('amount_minor', 1300)->count() === 1
    && checkoutCommand((object) ['id' => 945, 'user' => User::findOrFail(7)]) === null);

$cases['webhook-retry-exhaustion'] = ['seed' => fn () => $victimSeed(true), 'timeout' => 1, 'waits' => true,
    'deadlocks' => 3, 'rounds' => 3, 'blocked_sql' => '/^select .* from `invoices`.*for update$/',
    'pause' => '/^victim-owned-row-lock$/', 'a' => function ($gateway) use ($victimStart, $tentative, $rows) {
        $victimStart();
        $rounds = $commits = 0;
        $armed = true;
        Illuminate\Support\Facades\Event::listen(App\Events\InvoiceTransaction\Created::class,
            function ($event) use (&$armed, &$rounds, &$commits, $tentative) {
                if (!$armed) return;
                check(DB::transactionLevel() > 1 && DB::table('ae_stripe_receipts')->count() === 1
                    && DB::table('invoice_transactions')->where('transaction_id', 'pi_945')->count() === 1
                    && (int) DB::table('ae_stripe_receipt_entries')->value('amount_minor') === 500,
                    'Each failing settlement has tentatively written the payment, claim and excess receipt');
                if ($rounds > 0) pauseBefore('/^victim-owned-row-lock$/');
                $tentative($rounds, $commits);
                if ($rounds > 1) pausePoint('victim-owned-row-lock');
                DB::table('lock_ballast')->where('id', 2)->lockForUpdate()->first();
            });
        $body = json_encode(['api_version' => StripeRequest::API_VERSION, 'type' => 'payment_intent.succeeded', 'request' => ['idempotency_key' => 'checkout_fixture'],
            'data' => ['object' => intentOf(945, 'succeeded', 2000)]], JSON_THROW_ON_ERROR);
        $time = time();
        $request = Illuminate\Http\Request::create('/extensions/ae-stripe/webhook', 'POST', [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'HTTP_STRIPE_SIGNATURE' =>
                't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, 'whsec_test')], $body);
        Illuminate\Support\Facades\Route::post('/extensions/ae-stripe/webhook', fn (Illuminate\Http\Request $request) => $gateway->webhook($request));
        $kernel = app(Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        check($rounds === 3 && $commits === 0 && DB::transactionLevel() === 0,
            'All three settlement attempts fail and discard their after-commit callbacks');
        check($response->getStatusCode() === 500, 'Exhausted settlement retries return an HTTP error for Stripe to redeliver');
        check($rows(945) === [[5.0, 'succeeded', false]] && Invoice::findOrFail(945)->status === 'pending'
            && DB::table('ae_stripe_receipts')->count() === 0 && DB::table('ae_stripe_receipt_entries')->count() === 0
            && DB::table('credits')->count() === 0 && DB::table('ae_stripe_transaction_methods')->count() === 0
            && DB::table('ae_stripe_payment_fees')->count() === 0 && !DB::table('lock_ballast')->where('id', 1)->exists()
            && $GLOBALS['stripeCalls'] === [['get', '/charges/ch_945']], 'An exhausted delivery changes no money and only reads the charge once');
        $armed = false;
        check($kernel->handle($request)->getStatusCode() === 200, 'A later redelivery settles after the lock conflict ends');
        check($kernel->handle($request)->getStatusCode() === 200, 'A duplicate redelivery acknowledges the settled payment');
        return ['attempts' => $rounds, 'commits' => $commits, 'refunds' => count(array_filter($GLOBALS['stripeCalls'],
            fn ($call) => $call === ['post', '/refunds']))];
    }, 'b' => function () {
        for ($round = 0; $round < 3; ++$round) {
            if ($round > 0) { pauseBefore('/^exhaustion-next$/'); pausePoint('exhaustion-next'); }
            DB::transaction(function () use ($round) {
                DB::table('lock_ballast')->where('id', 2)->lockForUpdate()->first();
                DB::table('lock_ballast')->insert(array_map(fn ($id) => ['id' => $id], range(10 + 200 * $round, 209 + 200 * $round)));
                $invoice = Invoice::whereKey(945)->lockForUpdate()->firstOrFail();
                check($invoice->status === 'pending' && !DB::table('lock_ballast')->where('id', 1)->exists()
                    && DB::table('invoice_transactions')->pluck('transaction_id')->all() === ['native_prior']
                    && DB::table('ae_stripe_receipts')->count() === 0 && DB::table('ae_stripe_receipt_entries')->count() === 0
                    && DB::table('credits')->count() === 0, 'Each winning transaction sees every victim money write rolled back');
            });
        }
        return 'committed';
    }, 'check' => fn ($r) => $r['b']['ok'] === 'committed'
        && $r['a']['ok'] === ['attempts' => 3, 'commits' => 0, 'refunds' => 1]
        && DB::table('lock_ballast')->count() === 601 && Invoice::findOrFail(945)->status === 'paid'
        && $rows(945) === [[5.0, 'succeeded', false], [20.0, 'succeeded', false], [-5.0, 'succeeded', true]]
        && DB::table('ae_stripe_receipts')->count() === 1 && DB::table('ae_stripe_receipt_entries')->count() === 1
        && DB::table('ae_stripe_receipt_entries')->where('state', 'credited')->where('amount_minor', 500)->count() === 1
        && DB::table('credits')->count() === 1 && (float) DB::table('credits')->sum('amount') === 5.0
        && checkoutCommand((object) ['id' => 945, 'user' => User::findOrFail(7)]) === null];
