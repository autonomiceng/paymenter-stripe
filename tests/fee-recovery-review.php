<?php
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, Gateway, Invoice, Notification, User};
use Illuminate\Support\Facades\{DB, Http};

(function () use ($gateway) {
    $tables = DB::$tables; $payments = ExtensionHelper::$payments; $handler = Http::$handler;
    $audits = Audit::$rows; $enabled = Gateway::$enabled; $bundled = Gateway::$bundled;
    Gateway::$enabled = true; Gateway::$bundled = false;
    DB::$tables['ae_stripe_payment_fees'] = [];
    $charge = (object) ['id' => 'ch_review', 'payment_intent' => 'pi_review', 'balance_transaction' => 'bt_review'];
    $intent = (object) ['id' => 'pi_review', 'metadata' => (object) []];
    $balance = ['fee' => 42, 'currency' => 'usd', 'status' => 'pending'];
    Http::$handler = function ($verb, $path) use (&$intent, &$balance) {
        check(!DB::$locked, 'Fee requests run before settlement locks: ' . $path);
        return match (true) {
            $verb === 'get' && $path === '/payment_intents/pi_review' => $intent,
            $verb === 'get' && str_starts_with($path, '/payment_intents/pi_batch') => ['id' => basename($path), 'latest_charge' => ['balance_transaction' => $balance]],
            default => throw new RuntimeException('Unexpected fee request: ' . $verb . ' ' . $path),
        };
    };
    $deliver = fn ($type = 'charge.succeeded') => $gateway->webhook(eventRequest($charge, type: $type));
    foreach (['charge.succeeded', 'charge.updated'] as $type) {
        check($deliver($type)['data'] === ['ignored' => true], 'Foreign charge is acknowledged: ' . $type);
        $intent->metadata = (object) ['ae_stripe_gateway' => '1', 'invoice_id' => 12];
        rejects(fn () => $deliver($type), 'HTTP 409');
        // A review on another invoice does not release this payment.
        DB::$tables['ae_stripe_payment_reviews'][$intent->id] = ['intent_id' => $intent->id, 'invoice_id' => 13, 'accounted_at' => null];
        rejects(fn () => $deliver($type), 'HTTP 409');
        DB::$tables['ae_stripe_payment_reviews'][$intent->id]['invoice_id'] = 12;
        check($deliver($type)['data'] === ['ignored' => true], 'Refused payment is acknowledged: ' . $type);
        unset(DB::$tables['ae_stripe_payment_reviews'][$intent->id]);
        $intent->metadata = (object) [];
    }
    $intent->id = 'pi_wrong'; rejects($deliver, 'HTTP 409'); $intent->id = 'pi_review';
    Gateway::$bundled = true; $intent->metadata = (object) ['invoice_id' => 12];
    check($deliver()['data'] === ['ignored' => true], 'Bundled gateway retains unmarked charges awaiting settlement');
    $intent->metadata = (object) [];
    $charge->metadata = (object) ['ae_stripe_gateway' => '1', 'invoice_id' => 12];
    check($deliver()['data'] === ['ignored' => true], 'Charge metadata alone cannot settle an unbound PaymentIntent');
    $intent->metadata = (object) ['ae_stripe_gateway' => '1'];
    check($deliver()['data'] === ['ignored' => true], 'Gateway marker alone has no PaymentIntent settlement path');
    unset($charge->metadata); Gateway::$bundled = false; $intent->metadata = (object) [];
    ExtensionHelper::$payments['12:pi_review'] = ['gateway' => 'AeStripe', 'amount' => 20.0, 'status' => 'succeeded'];
    foreach ([['paid' => false, 'status' => 'succeeded'], ['paid' => true, 'status' => 'pending'], ['paid' => true, 'status' => 'failed']] as $state) {
        $charge->paid = $state['paid']; $charge->status = $state['status']; $calls = count(Http::$calls);
        check($deliver('charge.updated')['data'] === ['ignored' => true] && DB::$tables['ae_stripe_payment_fees'] === []
            && count(Http::$calls) === $calls, 'Unsettled charge cannot create a terminal fee record');
    }
    $charge->paid = true; $charge->status = 'succeeded';
    $intent->latest_charge = (object) ['balance_transaction' => (object) $balance];
    $deliver();
    check(!isset(DB::$tables['ae_stripe_payment_fees']['pi_review']) && ExtensionHelper::$fees['pi_review'] === 0.42, 'Pending balance funds have a final fee');
    $pending = ['payment_intent_id' => 'pi_review', 'created_at' => time()];
    // The hourly recheck of every pending fee: brings each due, then runs the task.
    $recheck = function () use ($gateway) {
        foreach (DB::$tables['ae_stripe_payment_fees'] as &$row) $row['due_at'] = 0;
        unset($row);
        invoke($gateway, 'retryPaymentFees');
    };
    $seed = function ($count = 2) use ($pending) {
        DB::$tables['ae_stripe_payment_fees'] = []; DB::$tables['ae_stripe_outbox'] = [];
        for ($i = 0; $i < $count; ++$i) {
            $id = 'pi_batch' . $i;
            ExtensionHelper::$payments['12:' . $id] = ['gateway' => 'AeStripe', 'amount' => 20.0, 'status' => 'succeeded'];
            unset(ExtensionHelper::$fees[$id]);
            DB::$tables['ae_stripe_payment_fees'][$id] = array_merge($pending, ['payment_intent_id' => $id]);
        }
    };
    $seed();
    DB::$beforeUserLock = fn () => throw new RuntimeException('Lock wait timeout');
    $reports = count($GLOBALS['reportedErrors'] ?? []);
    $recheck();
    check(isset(DB::$tables['ae_stripe_payment_fees']['pi_batch0']) && !isset(ExtensionHelper::$fees['pi_batch0'])
        && !isset(DB::$tables['ae_stripe_payment_fees']['pi_batch1']) && ExtensionHelper::$fees['pi_batch1'] === 0.42
        && count($GLOBALS['reportedErrors']) === $reports + 1, 'A failed row is reported and does not abort the batch');
    $user = User::$row;
    $seed(); DB::$tables['ae_stripe_payment_fees']['pi_batch0']['created_at'] = time() - 73 * 3600;
    User::$row = null; $notices = count(Notification::$rows);
    $recheck(); $recheck(); User::$row = $user;
    check(isset(DB::$tables['ae_stripe_payment_fees']['pi_batch0']) && isset(DB::$tables['ae_stripe_payment_fees']['pi_batch1'])
        && count(Notification::$rows) === $notices + 1, 'Repeated missing-user failures reach review once, after 72 hours');
    $seed(); DB::$tables['ae_stripe_payment_fees']['pi_batch0']['created_at'] = time() - 73 * 3600;
    unset(DB::$tables['ae_stripe_payment_fees']['pi_batch1']);
    User::$row = null; $notices = count(Notification::$rows);
    FeeQuery::$beforeRead = function () { unset(DB::$tables['ae_stripe_payment_fees']['pi_batch0']); };
    $recheck(); User::$row = $user;
    check(count(Notification::$rows) === $notices, 'Failure escalation respects a fee recorded meanwhile');
    $seed(); DB::$tables['ae_stripe_payment_fees']['pi_batch0']['created_at'] = time() - 73 * 3600;
    DB::$tables['ae_stripe_payment_fees']['pi_batch1']['created_at'] = time() - 74 * 3600;
    DB::$beforeUserLock = fn () => throw new RuntimeException('Lock wait timeout');
    Notification::$fail = true; $auditCount = count(Audit::$rows);
    $recheck(); Notification::$fail = false;
    check(isset(DB::$tables['ae_stripe_payment_fees']['pi_batch1']) && count(Audit::$rows) === $auditCount + 1
        && ExtensionHelper::$fees['pi_batch0'] === 0.42, 'Fees due together run oldest first and a failed notice does not roll back the newer fee');
    unset(ExtensionHelper::$fees['pi_review']);
    $other = clone Invoice::$row; $other->id = 13; Invoice::$rows[13] = $other;
    DB::$tables['ae_stripe_payment_fees'] = [];
    DB::$beforeUserLock = function () {
        ExtensionHelper::$payments['13:pi_review'] = ExtensionHelper::$payments['12:pi_review'];
        unset(ExtensionHelper::$payments['12:pi_review']);
    };
    rejects($deliver, 'HTTP 409');
    unset(Invoice::$rows[13]);
    Http::$handler = $handler; Gateway::$enabled = $enabled; Gateway::$bundled = $bundled;
    DB::$tables = $tables; ExtensionHelper::$payments = $payments; Audit::$rows = $audits;
})();
