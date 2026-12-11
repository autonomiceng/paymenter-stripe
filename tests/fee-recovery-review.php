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
    $boundInvoice = ['metadata' => ['ae_stripe_invoice_id' => 12], 'parent' => ['type' => 'subscription_details']];
    $invoicePayments = ['object' => 'list', 'url' => '/v1/invoice_payments', 'has_more' => false, 'data' => []];
    Http::$handler = function ($verb, $path, $data) use (&$intent, &$balance, &$boundInvoice, &$invoicePayments) {
        check(!DB::$locked, 'Fee requests run before settlement locks: ' . $path);
        return match (true) {
            $verb === 'get' && $path === '/payment_intents/pi_review' => $intent,
            $verb === 'get' && str_starts_with($path, '/payment_intents/pi_batch') => ['id' => basename($path), 'latest_charge' => ['balance_transaction' => $balance]],
            $verb === 'get' && in_array($path, ['/invoices/in_review', '/invoices/in_bound'], true) => $boundInvoice,
            $verb === 'get' && $path === '/invoice_payments' => (function () use ($data, &$invoicePayments) {
                check($data === ['payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_review'],
                    'status' => 'paid', 'limit' => 2], 'Basil invoice payments filter uses this PaymentIntent and paid status');
                return $invoicePayments;
            })(),
            default => throw new RuntimeException('Unexpected fee request: ' . $verb . ' ' . $path),
        };
    };
    $deliver = fn ($type = 'charge.succeeded') => $gateway->webhook(eventRequest($charge, type: $type));
    foreach (['charge.succeeded', 'charge.updated'] as $type) {
        check($deliver($type)['data'] === ['ignored' => true], 'Foreign charge is acknowledged: ' . $type);
        $intent->metadata = (object) ['ae_stripe_gateway' => '1', 'invoice_id' => 12];
        rejects(fn () => $deliver($type), 'HTTP 409');
        // A review on another invoice does not release this payment.
        Audit::$rows[] = ['event' => 'ae_stripe_payment_review', 'auditable_type' => Invoice::class, 'auditable_id' => 13, 'new_values' => ['payment_intent_id' => 'pi_review']];
        rejects(fn () => $deliver($type), 'HTTP 409');
        Audit::$rows = $audits;
        Audit::$rows[] = ['event' => 'ae_stripe_payment_review', 'auditable_type' => Invoice::class, 'auditable_id' => 12, 'new_values' => ['payment_intent_id' => 'pi_review']];
        check($deliver($type)['data'] === ['ignored' => true], 'Refused payment is acknowledged: ' . $type);
        Audit::$rows = $audits;
        $charge->invoice = 'in_review';
        Audit::$rows[] = ['event' => 'ae_stripe_subscription_review', 'new_values' => ['stripe_invoice_id' => 'in_review']];
        check($deliver($type)['data'] === ['ignored' => true], 'Subscription held for review is acknowledged: ' . $type);
        Audit::$rows = $audits; unset($charge->invoice); $intent->metadata = (object) [];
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
    // Legacy webhook fields remain supported, but Basil omits them on both objects.
    $charge->invoice = 'in_bound';
    rejects($deliver, 'HTTP 409');
    unset($charge->invoice);
    $paidEntry = ['id' => 'inpay_bound', 'object' => 'invoice_payment', 'invoice' => 'in_bound',
        'status' => 'paid', 'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_review'],
        'amount_paid' => 2000, 'amount_requested' => 2000, 'currency' => 'usd'];
    $invoicePayments['data'] = [$paidEntry];
    check(!isset($charge->invoice) && !isset($intent->invoice) && !isset($intent->metadata->invoice_id),
        'Basil subscription charge and PaymentIntent have no invoice field or local binding');
    foreach (['charge.succeeded', 'charge.updated'] as $type) {
        rejects(fn () => $deliver($type), 'HTTP 409');
        $calls = count(Http::$calls);
        Audit::$rows[] = ['event' => 'ae_stripe_subscription_review', 'new_values' => ['stripe_invoice_id' => 'in_bound']];
        check($deliver($type)['data'] === ['ignored' => true], 'Basil subscription review is acknowledged: ' . $type);
        check(array_column(array_slice(Http::$calls, $calls), 1) === ['/payment_intents/pi_review', '/invoice_payments'],
            'Subscription review stops before invoice retrieval: ' . $type);
        Audit::$rows = $audits;
        $calls = count(Http::$calls);
        Audit::$rows[] = ['event' => 'ae_stripe_payment_review', 'new_values' => ['payment_intent_id' => 'pi_review']];
        check($deliver($type)['data'] === ['ignored' => true], 'Basil payment review is acknowledged: ' . $type);
        check(array_column(array_slice(Http::$calls, $calls), 1) === ['/payment_intents/pi_review'],
            'Payment review stops before invoice payment lookup: ' . $type);
        Audit::$rows = $audits;
    }
    foreach (['empty', 'multiple', 'paginated', 'unpaid', 'wrong intent', 'wrong type'] as $invalid) {
        $invoicePayments['data'] = match ($invalid) {
            'empty' => [],
            'multiple' => [$paidEntry, array_merge($paidEntry, ['id' => 'inpay_other', 'invoice' => 'in_other'])],
            'unpaid' => [array_merge($paidEntry, ['status' => 'open'])],
            'wrong intent' => [array_merge($paidEntry, ['payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_other']])],
            'wrong type' => [array_merge($paidEntry, ['payment' => ['type' => 'payment_record', 'payment_record' => 'pyr_other']])],
            default => [$paidEntry],
        };
        $invoicePayments['has_more'] = $invalid === 'paginated';
        $calls = count(Http::$calls);
        check($deliver()['data'] === ['ignored' => true], 'Unresolved Basil invoice payment is acknowledged: ' . $invalid);
        check(array_column(array_slice(Http::$calls, $calls), 1) === ['/payment_intents/pi_review', '/invoice_payments'],
            'Unresolved invoice payment cannot select an invoice: ' . $invalid);
    }
    $invoicePayments['data'] = [$paidEntry]; $invoicePayments['has_more'] = false;
    Gateway::$bundled = true; $boundInvoice['metadata']['ae_stripe_gateway'] = '1';
    rejects($deliver, 'HTTP 409');
    foreach (['parent', 'binding', 'ownership'] as $missing) {
        $valid = $boundInvoice;
        if ($missing === 'parent') $boundInvoice['parent'] = null;
        elseif ($missing === 'binding') unset($boundInvoice['metadata']['ae_stripe_invoice_id']);
        else unset($boundInvoice['metadata']['ae_stripe_gateway']);
        check($deliver()['data'] === ['ignored' => true], 'Subscription settlement requires ' . $missing);
        $boundInvoice = $valid;
    }
    Gateway::$bundled = false;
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
    invoke($gateway, 'retryPaymentFees');
    check(isset(DB::$tables['ae_stripe_payment_fees']['pi_batch0']) && !isset(ExtensionHelper::$fees['pi_batch0'])
        && !isset(DB::$tables['ae_stripe_payment_fees']['pi_batch1']) && ExtensionHelper::$fees['pi_batch1'] === 0.42
        && count($GLOBALS['reportedErrors']) === $reports + 1, 'A failed row is reported and does not abort the batch');
    $user = User::$row;
    $seed(); DB::$tables['ae_stripe_payment_fees']['pi_batch0']['created_at'] = time() - 73 * 3600;
    User::$row = null; $notices = count(Notification::$rows);
    invoke($gateway, 'retryPaymentFees'); invoke($gateway, 'retryPaymentFees'); User::$row = $user;
    check(!isset(DB::$tables['ae_stripe_payment_fees']['pi_batch0']) && isset(DB::$tables['ae_stripe_payment_fees']['pi_batch1'])
        && count(Notification::$rows) === $notices + 1, 'Repeated missing-user failures reach review once, after 72 hours');
    $seed(); DB::$tables['ae_stripe_payment_fees']['pi_batch0']['created_at'] = time() - 73 * 3600;
    unset(DB::$tables['ae_stripe_payment_fees']['pi_batch1']);
    User::$row = null; $notices = count(Notification::$rows);
    FeeQuery::$beforeRead = function () { unset(DB::$tables['ae_stripe_payment_fees']['pi_batch0']); };
    invoke($gateway, 'retryPaymentFees'); User::$row = $user;
    check(count(Notification::$rows) === $notices, 'Failure escalation respects a fee recorded meanwhile');
    $seed(); DB::$tables['ae_stripe_payment_fees']['pi_batch0']['created_at'] = time() - 73 * 3600;
    Notification::$fail = true; $auditCount = count(Audit::$rows);
    invoke($gateway, 'retryPaymentFees'); Notification::$fail = false;
    check(!isset(DB::$tables['ae_stripe_payment_fees']['pi_batch0']) && count(Audit::$rows) === $auditCount + 1
        && ExtensionHelper::$fees['pi_batch1'] === 0.42, 'Failed notice does not roll back later fees');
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
