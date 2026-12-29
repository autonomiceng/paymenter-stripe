<?php
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, Gateway, Invoice, Notification, User};
use Illuminate\Support\Facades\{DB, Http, Log, Schedule};

(function () use ($gateway) {
    $handler = Http::$handler;
    $enabled = Gateway::$enabled;
    $tables = DB::$tables;
    DB::$tables['ae_stripe_transaction_methods'] ??= [];
    unset(DB::$tables['ae_stripe_payment_fees']);
    \Illuminate\Database\Migrations\Migrator::$ran = array_filter(\Illuminate\Database\Migrations\Migrator::$ran, fn ($file) => !str_contains($file, 'create_ae_stripe_payment_fees'), ARRAY_FILTER_USE_KEY);
    \Illuminate\Database\Schema\Blueprint::$primary = [];
    $gateway->boot();
    Gateway::$enabled = true;
    $gateway->upgraded();
    check(in_array('payment_intent_id', \Illuminate\Database\Schema\Blueprint::$primary, true) && \Illuminate\Support\Facades\Schema::hasTable('ae_stripe_transaction_methods'), 'Fee migration keeps PaymentIntent unique and preserves the method table');
    DB::$tables['ae_stripe_payment_fees']['sentinel'] = ['payment_intent_id' => 'sentinel', 'created_at' => time()];
    $gateway->installed();
    check(isset(DB::$tables['ae_stripe_payment_fees']['sentinel']), 'Upgrade and install reruns preserve existing records');
    DB::$tables['ae_stripe_payment_fees'] = [];
    Gateway::$enabled = true;
    $invoice = Invoice::$row;
    $invoice->currency_code = 'usd';
    $balance = ['fee' => 100, 'currency' => 'jpy', 'exchange_rate' => null, 'status' => 'available'];
    $intentId = 'pi_recovery';
    Http::$handler = function ($verb, $path, $data) use (&$balance, &$intentId) {
        check(!DB::$locked, 'Fee path resolves Stripe data before its transaction');
        if ($path === '/payment_intents/pi_recovery') {
            check($data === ['expand' => ['latest_charge.balance_transaction']], 'One expanded intent read supplies the charge and its balance');
            return ['id' => $intentId, 'latest_charge' => $balance === null ? ['id' => 'ch_recovery'] : ['id' => 'ch_recovery', 'balance_transaction' => $balance]];
        }
        throw new RuntimeException('Unexpected recovery request: ' . $path);
    };
    $charge = (object) ['id' => 'ch_recovery', 'payment_intent' => 'pi_recovery', 'balance_transaction' => 'bt_recovery'];
    ExtensionHelper::$payments['12:pi_recovery'] = ['gateway' => 'AeStripe', 'amount' => 20.0, 'status' => 'succeeded'];
    $deliver = fn () => $gateway->webhook(eventRequest($charge, type: 'charge.succeeded'));
    $pending = fn () => isset(DB::$tables['ae_stripe_payment_fees']['pi_recovery']);
    // Bring every pending fee due, then run the task.
    $recheck = function () use ($gateway) {
        foreach (DB::$tables['ae_stripe_payment_fees'] as &$row) $row['due_at'] = 0;
        unset($row);
        invoke($gateway, 'retryPaymentFees');
    };
    $writes = ExtensionHelper::$feeWrites;
    check($deliver()['status'] === 200 && $pending() && ExtensionHelper::$feeWrites === $writes, 'Missing rate keeps the fee pending without a money write');
    $balance['exchange_rate'] = 150;
    $locks = count(DB::$modelLocks);
    end(Schedule::$callbacks)();
    check(!$pending() && ExtensionHelper::$fees['pi_recovery'] === 0.67
        && ExtensionHelper::$feeWrites === $writes + 1, 'Registered task recovers the converted fee once');
    check(array_slice(DB::$modelLocks, $locks, 4) === ['ae_stripe_locks:user:7', User::class, Invoice::class, App\Models\InvoiceTransaction::class],
        'Fee worker uses the settlement lock order');
    $calls = count(Http::$calls);
    $deliver(); $recheck();
    check(count(Http::$calls) === $calls, 'Recorded fee replays do not repeat remote lookups');
    check(ExtensionHelper::$feeWrites === $writes + 1 && !$pending(), 'Recorded native fee blocks webhook and task replays');

    $reset = function () {
        DB::$tables['ae_stripe_payment_fees'] = []; DB::$tables['ae_stripe_outbox'] = [];
        unset(ExtensionHelper::$fees['pi_recovery']);
    };
    $reset(); $balance = null;
    $writes = ExtensionHelper::$feeWrites;
    check($deliver()['status'] === 200 && $pending() && ExtensionHelper::$feeWrites === $writes,
        'Missing balance transaction remains pending without a zero fee');
    $balance = ['fee' => 100, 'currency' => 'jpy', 'exchange_rate' => 150, 'status' => 'available'];
    $intentId = 'pi_wrong';
    $recheck();
    check($pending() && ExtensionHelper::$feeWrites === $writes, 'A different PaymentIntent cannot supply a fee');
    $intentId = 'pi_recovery';
    $recheck();
    check(!$pending() && ExtensionHelper::$feeWrites === $writes + 1, 'Task retrieves a later charge balance transaction');
    $reset(); $balance = ['fee' => 0, 'currency' => 'usd'];
    $deliver();
    check(!$pending() && ExtensionHelper::$fees['pi_recovery'] === 0.0, 'A zero fee is recorded as zero');
    $calls = count(Http::$calls); $deliver(); $recheck();
    check(count(Http::$calls) === $calls && !$pending(), 'A recorded zero fee is final');
    $reset(); $balance = ['fee' => 100, 'currency' => 'jpy', 'exchange_rate' => 150, 'status' => 'pending'];
    $deliver();
    check(!$pending(), 'Pending funds already have a final fee');
    $reset(); $balance['exchange_rate'] = null; $deliver(); $balance['exchange_rate'] = 150;
    $balance['status'] = 'available';
    $writes = ExtensionHelper::$feeWrites;
    // Start the task between the webhook snapshot and lock acquisition.
    DB::$beforeUserLock = $recheck;
    $deliver();
    check(!$pending() && ExtensionHelper::$feeWrites === $writes + 1, 'Task wins concurrent webhook delivery without a duplicate fee');
    $reset(); $balance['exchange_rate'] = null; $deliver(); $balance['exchange_rate'] = 150;
    $writes = ExtensionHelper::$feeWrites;
    DB::$beforeUserLock = $deliver;
    $recheck();
    check(ExtensionHelper::$feeWrites === $writes + 1, 'Webhook wins concurrent task delivery without a duplicate fee');
    $reset(); $balance['exchange_rate'] = null; $deliver();
    FeeQuery::$readLocks = [];
    $deliver();
    check(array_slice(FeeQuery::$readLocks, 0, 2) === [[false, true], [true, true]],
        'An existing fee is locked after discovery so gateway recovery cannot race review escalation');
    $reset(); FeeQuery::$readLocks = [];
    $deliver();
    check(!in_array([true, false], FeeQuery::$readLocks, true), 'First fee insertion never takes a missing-key gap lock');
    $reset(); $balance['exchange_rate'] = null; $deliver();
    DB::$tables['ae_stripe_payment_fees']['pi_recovery']['created_at'] = time() - 72 * 3600;
    $notices = count(Notification::$rows); $audits = count(Audit::$rows);
    Notification::$fail = true;
    $recheck();
    check($pending() && count(Audit::$rows) === $audits + 1 && count(pendingOutbox()) === 1 && count(Notification::$rows) === $notices,
        'Notice failure preserves the committed review and pending delivery');
    Notification::$fail = false;
    dueOutbox();
    invoke($gateway, 'retryPaymentNotices');
    $recheck(); $deliver(); $recheck();
    check(count(Notification::$rows) === $notices + 1 && count(Audit::$rows) === $audits + 1,
        'Repeated fee checks leave one audit and one staff inbox notice');
    same('Fee review identifies the payment', 'pi_recovery', end(Audit::$rows)['new_values']['payment_intent_id']);
    $balance['exchange_rate'] = 150;
    $recheck();
    same('The hourly recheck records a late fee and ends recovery', [false, 0.67], [$pending(), ExtensionHelper::$fees['pi_recovery'] ?? null]);
    $reset(); $balance = ['fee' => 42, 'currency' => 'usd'];
    $deliver();
    check(ExtensionHelper::$fees['pi_recovery'] === 0.42, 'Same-currency fee needs no rate');
    foreach ([['fee' => 'invalid', 'currency' => 'usd'], ['fee' => -1, 'currency' => 'usd'],
        ['fee' => -1, 'currency' => 'jpy', 'exchange_rate' => 1000],
        ['fee' => 10], ['currency' => 'usd'], ['fee' => 10, 'currency' => 'invalid', 'exchange_rate' => 150],
        ['fee' => 10, 'currency' => []],
        ['fee' => 10, 'currency' => 123]] as $invalidBalance) {
        $reset(); $balance = $invalidBalance; $writes = ExtensionHelper::$feeWrites;
        $deliver();
        check($pending() && ExtensionHelper::$feeWrites === $writes, 'Malformed fee never writes money');
    }
    $reset(); $oldHandler = Http::$handler;
    Http::$handler = fn () => throw new \Illuminate\Http\Client\RequestException(404);
    $reports = count($GLOBALS['reportedErrors'] ?? []);
    check($deliver()['status'] === 200 && $pending() && count($GLOBALS['reportedErrors'] ?? []) === $reports
        && end(Log::$warnings) === ['AeStripe payment fee read will retry', ['invoice_id' => 12, 'http_status' => 404, 'code' => null]],
        'Missing remote balance logs only local context and stays pending');
    Http::$handler = $oldHandler; $balance = null;
    $recheck();
    DB::$tables['ae_stripe_payment_fees']['pi_recovery']['created_at'] = time() - 73 * 3600;
    Gateway::$enabled = false;
    $notices = count(Notification::$rows);
    $warnings = count(Log::$warnings);
    Http::$handler = fn () => throw new \Illuminate\Http\Client\RequestException(401);
    $GLOBALS['fakeStripeTime'] = time();
    $recheck();
    Gateway::$enabled = true; // Turning payments back on keeps the same wait.
    $calls = count(Http::$calls);
    foreach ([5, 10, 20, 40, 80, 160, 320, 640, 1280, 1440, 1440] as $minutes) {
        $GLOBALS['fakeStripeTime'] += $minutes * 60 - 1;
        invoke($gateway, 'retryPaymentFees');
        same("No early read during the $minutes-minute wait", $calls, count(Http::$calls));
        ++$GLOBALS['fakeStripeTime'];
        invoke($gateway, 'retryPaymentFees');
        same("One read after $minutes minutes", ++$calls, count(Http::$calls));
    }
    same('A readable reply ends the earlier failure and repeated refusals warn once', $warnings + 1, count(Log::$warnings));
    $told = array_filter(DB::$tables['ae_stripe_outbox'], fn ($row) => $row['kind'] === 'ae_stripe_access_refused:staff' && $row['state'] === 'sent');
    same('A refused key and an overdue fee each tell staff once and leave the fee pending', [[99], 2, true],
        [array_column($told, 'recipient_id'), count(Notification::$rows) - $notices, $pending()]);
    $advice = Notification::$rows[$notices]['body'];
    check(str_ends_with(end(Notification::$rows)['body'], $advice) && end(Audit::$rows)['new_values']['next_step'] === $advice,
        'The fee notice and audit give the same remedy as the refused key notice');
    Http::$handler = $oldHandler; $balance = ['fee' => 42, 'currency' => 'usd'];
    $GLOBALS['fakeStripeTime'] += 86400;
    invoke($gateway, 'retryPaymentFees');
    unset($GLOBALS['fakeStripeTime']);
    same('The first readable fee ends recovery', [false, 0.42], [$pending(), ExtensionHelper::$fees['pi_recovery'] ?? null]);
    $reset();
    $balance = ['fee' => 42, 'currency' => 'jpy']; $deliver();
    Gateway::$present = false; $calls = count(Http::$calls); $recheck();
    check(count(Http::$calls) === $calls && $pending(), 'A missing gateway leaves pending fees alone');
    Gateway::$present = true; $reset();
    $gateway->webhook(eventRequest((object) ['id' => 'ch_no_intent'], type: 'charge.updated'));
    check(DB::$tables['ae_stripe_payment_fees'] === [], 'Non-PaymentIntent charge has no fee record');
    DB::$beforeUserLock = function () { ExtensionHelper::$payments['12:pi_recovery']['gateway'] = 'Stripe'; };
    rejects($deliver, 'HTTP 409');
    check(DB::$tables['ae_stripe_payment_fees'] === [], 'Ownership is reread under the settlement lock');
    check($deliver()['status'] === 200 && DB::$tables['ae_stripe_payment_fees'] === [], 'Bundled fee remains owned by bundled gateway');
    ExtensionHelper::$payments['12:pi_recovery']['gateway'] = 'AeStripe';
    $reset(); $balance['exchange_rate'] = null; $deliver();
    DB::$tables['ae_stripe_payment_fees']['pi_deleted'] = ['payment_intent_id' => 'pi_deleted', 'created_at' => time() - 1];
    $balance = ['fee' => 42, 'currency' => 'usd']; $notices = count(Notification::$rows);
    $recheck();
    check(!isset(DB::$tables['ae_stripe_payment_fees']['pi_deleted']) && count(Notification::$rows) === $notices
        && !$pending() && ExtensionHelper::$fees['pi_recovery'] === 0.42,
        'A removed payment drops its pending fee without blocking other fee records');
    $charge->payment_intent = 'pi_before_settlement';
    $charge->metadata = (object) ['invoice_id' => 12, 'ae_stripe_gateway' => '1'];
    Http::$handler = fn () => (object) ['id' => 'pi_before_settlement', 'metadata' => $charge->metadata];
    rejects($deliver, 'HTTP 409');
    Http::$handler = $handler; Gateway::$enabled = $enabled; DB::$tables = $tables;
})();
