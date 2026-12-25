<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: an outbox send and the Stripe call it makes while another session holds its rows.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\EntryKind;

$cases = [
    'outbox-recipient-failure' => ['seed' => function () use ($gateway) {
        customerInvoice(7, 961); customerInvoice(8, 962); invoiceStaff();
        pendingNotice('ae_stripe_attempt_review', 'Review', [7, 8]);
    }, 'pause' => '/^insert into `notifications`/', 'a' => function ($gateway) {
        App\Models\Notification::created(function ($notice) { if ($notice->user_id === 7) throw new RuntimeException('private provider detail'); });
        $id = DB::table('ae_stripe_outbox')->where('recipient_id', 7)->value('id');
        invoke($gateway, 'deliverPaymentNotices', $id);
        for ($n = 1; $n < 8; ++$n) { dueNotices(); invoke($gateway, 'deliverPaymentNotices', $id); }
        return 'failed';
    }, 'b' => function ($gateway) {
        $id = DB::table('ae_stripe_outbox')->where('recipient_id', 8)->value('id');
        invoke($gateway, 'deliverPaymentNotices', $id);
        return 'delivered';
    }, 'check' => fn () => DB::table('notifications')->pluck('user_id')->all() === [8]
        && DB::table('ae_stripe_outbox')->where('recipient_id', 7)->value('state') === 'failed'
        && DB::table('ae_stripe_outbox')->where('recipient_id', 7)->value('attempts') === 8
        && DB::table('ae_stripe_outbox')->where('recipient_id', 8)->value('state') === 'sent'
        && DB::table('invoice_transactions')->count() === 0],
    'outbox-allocation-http' => ['seed' => function () use ($gateway) {
        customerInvoice(7, 954);
        settle($gateway, 954);
    }, 'pause' => '#^GET /payment_intents/pi_954$#', 'a' => function ($gateway) {
        $handler = $GLOBALS['stripeHandler'];
        $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($handler) {
            if ($path === '/payment_intents/pi_954') check(DB::transactionLevel() === 0, 'Allocation observations run outside every transaction');
            return $handler($verb, $path, $data, $request);
        };
        return $gateway->allocateReceiptReturn(Invoice::find(954), 'pi_954', 'domains:failed:1', 1000)['state'];
    }, 'b' => fn () => User::where('id', 7)->update(['first_name' => 'Updated']),
        'check' => fn ($results) => $results['a']['ok'] === 'credited' && $rows(954) === [[20.0, 'succeeded', false], [-10.0, 'succeeded', true]]
            && (float) DB::table('credits')->where('user_id', 7)->value('amount') === 10.0 && User::find(7)->first_name === 'Updated'],
    'outbox-customer-http' => ['seed' => function () {
        customerInvoice(7, 951)->user->properties()->where('key', 'stripe_id')->delete();
    }, 'pause' => '#^POST /customers$#', 'a' => function ($gateway) {
        $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) {
            check(DB::transactionLevel() === 0, 'Customer creation runs outside every transaction');
            $claim = DB::table('ae_stripe_customer_claims')->where('user_id', 7)->first();
            check($request->header('Idempotency-Key')[0] === $claim->key && $data == json_decode($claim->payload, true, flags: JSON_THROW_ON_ERROR), 'Customer payload and key are committed before send');
            return ['id' => 'cus_created'];
        };
        return invoke($gateway, 'createOrGetStripeCustomer', User::find(7), false)->id;
    }, 'b' => fn () => User::where('id', 7)->update(['first_name' => 'Updated']),
        'check' => fn ($results) => $results['a']['ok'] === 'cus_created' && User::find(7)->properties()->where('key', 'stripe_id')->value('value') === 'cus_created'
            && !DB::table('ae_stripe_customer_claims')->where('user_id', 7)->exists()
            && DB::table('invoice_transactions')->count() === 0 && User::find(7)->first_name === 'Updated'],
    'outbox-refund-http' => ['seed' => fn () => customerInvoice(7, 601), 'waits' => true,
        'pause' => '#^POST /refunds$#', 'a' => function ($gateway) {
            $handler = $GLOBALS['stripeHandler'];
            $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($handler, $gateway) {
                if ($verb === 'post' && $path === '/refunds') {
                    check(DB::transactionLevel() === 1, 'Receipt HTTP runs only under its own payment lock');
                    $row = DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', $data['payment_intent'])->where('kind', 'allocation')->sole();
                    $key = invoke($gateway, 'returnKey', $row->payment_intent_id, $row->allocation_key, (int) $row->amount_minor);
                    check($row->sent_at !== null && $request->header('Idempotency-Key')[0] === $key && $data['metadata']['ae_stripe_return'] === $key,
                        'Refund uses its committed reservation and key');
                }
                return $handler($verb, $path, $data, $request);
            };
            return settle($gateway, 601, 3000);
        }, 'b' => fn () => User::where('id', 7)->update(['first_name' => 'Updated']),
        'check' => fn () => $rows(601) === [[30.0, 'succeeded', false], [-10.0, 'succeeded', true]]
            && (float) DB::table('credits')->where('user_id', 7)->value('amount') === 10.0
            && DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_receipt_return:credited:customer')->where('state', 'sent')->pluck('recipient_id')->all() === [7]
            && User::find(7)->first_name === 'Updated'],
    'outbox-reversal-http' => ['seed' => function () use ($gateway) { customerInvoice(7, 561); settle($gateway, 561); },
        'pause' => '#^GET /refunds/re_561$#', 'a' => function ($gateway) {
            $handler = $GLOBALS['stripeHandler'];
            $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($handler) {
                if ($path === '/refunds/re_561') check(DB::transactionLevel() === 0, 'Reversal observations run outside every transaction');
                return $handler($verb, $path, $data, $request);
            };
            return invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 're_561', 'payment_intent' => 'pi_561'], EntryKind::Refund) ?? 'recorded';
        }, 'b' => fn () => User::where('id', 7)->update(['first_name' => 'Updated']),
        'check' => fn () => DB::table('ae_stripe_receipt_entries')->where('allocation_key', 'stripe:refund:re_561')->value('state') === 'refunded'
            && DB::table('audits')->where('event', 'ae_stripe_receipt_reversal')->count() === 1
            && $rows(561) === [[20.0, 'succeeded', false]] && User::find(7)->first_name === 'Updated'],
    'outbox-confirm-http' => ['seed' => function () {
        savedCardCommand();
    }, 'pause' => '#^POST /payment_intents/pi_401/confirm$#',
        'a' => function ($gateway) {
            $handler = $GLOBALS['stripeHandler']; $levels = [];
            $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($handler, &$levels) {
                if ($verb === 'post' && str_starts_with($path, '/payment_intents/pi_401')) $levels[] = DB::transactionLevel();
                return $handler($verb, $path, $data, $request);
            };
            try { invoke($gateway, 'confirmAttempt', Invoice::find(401), 'pi_401', ['off_session' => 'true'], 'checkout_401', 2000, 'usd'); }
            catch (Paymenter\Extensions\Gateways\AeStripe\PaymentDeclinedException $e) { return ['declined' => $e->getMessage(), 'levels' => $levels]; }
            return 'not declined';
        }, 'b' => fn () => User::where('id', 7)->update(['first_name' => 'Updated']),
        'check' => fn ($results) => $results['a']['ok']['levels'] === [0]
            && $results['a']['ok']['declined'] === 'Insufficient funds. Try a different card, or contact your bank.'
            && $rows(401) === [[20.0, 'failed', false]] && User::find(7)->first_name === 'Updated'],
    'outbox-action-http' => ['seed' => function () {
        seedCheckoutCommand(customerInvoice(7, 931), ['key' => 'checkout_931', 'intent_id' => 'pi_931']);
    }, 'pause' => '#^POST /payment_intents/pi_931/cancel$#',
        'a' => function ($gateway) {
            $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) {
                check(DB::transactionLevel() === 0, 'Cancellation HTTP runs outside every transaction');
                if ($verb === 'get') return intentOf(931, 'requires_payment_method', 0);
                check(checkoutCommand((object) ['id' => 931, 'user' => User::find(7)])['state'] === 'retiring', 'Cancellation is sent after its retirement commits');
                return intentOf(931, 'canceled', 0);
            };
            return $gateway->cancelInvoicePayments(Invoice::find(931));
        }, 'b' => fn () => User::where('id', 7)->update(['first_name' => 'Updated']),
        'check' => fn ($results) => $results['a']['ok'] === true && $attempt(7, 931) === null
            && DB::table('invoice_transactions')->count() === 0 && User::find(7)->first_name === 'Updated'],
    'outbox-settlement-stale-snapshot' => ['seed' => function () { customerInvoice(7, 941); customerInvoice(8, 942); }, 'waits' => true,
        'pause' => '/^insert into `invoice_transactions`/', 'a' => fn ($gateway) => settle($gateway, 941),
        'b' => fn ($gateway) => DB::transaction(function () use ($gateway) {
            DB::table('invoice_transactions')->count();
            $intent = intentOf(942, 'succeeded', 2000); $intent->id = 'pi_941';
            invoke($gateway, 'recordIntentPayment', $intent, 'succeeded');
            return 'settled';
        }), 'check' => fn () => $rows(941) === [[20.0, 'succeeded', false]] && !$rows(942)
            && DB::table('ae_stripe_receipts')->where('intent_id', 'pi_941')->sole()->invoice_id === 941],
    'outbox-first-core-seeders' => ['seed' => fn () => customerInvoice(7, 902), 'waits' => true,
        'pause' => '/^select .* from `invoices`.*for update$/',
        'a' => fn ($gateway) => DB::transaction(fn () => invoke($gateway, 'withPaymentLock', Invoice::find(902), fn () => 'checked')),
        'b' => fn ($gateway) => DB::transaction(fn () => invoke($gateway, 'withPaymentLock', Invoice::find(902), fn () => 'checked')),
        'check' => fn ($results) => $results['a']['ok'] === 'checked' && $results['b']['ok'] === 'checked'
            && DB::table('ae_stripe_locks')->where('scope', 'user:7')->count() === 1],
    'outbox-core-owner-writer' => ['seed' => fn () => customerInvoice(7, 903), 'waits' => true,
        'pause' => '/^select .* from `invoices`.*for update$/',
        'a' => fn ($gateway) => DB::transaction(fn () => invoke($gateway, 'withPaymentLock', Invoice::find(903), fn () => 'checked')),
        'b' => fn () => User::where('id', 7)->update(['first_name' => 'Updated']),
        'check' => fn ($results) => $results['a']['ok'] === 'checked' && User::find(7)->first_name === 'Updated'],
    // An invoice-only caller can ask Stripe to retire payments while another request holds the gateway scope.
    // The caller waits for the after-commit retirement before applying credit.
    'outbox-core-invoice-order' => ['seed' => fn () => customerInvoice(7, 901),
        'pause' => '/^select .* from `invoices`.*for update$/',
        'a' => fn ($gateway) => invoke($gateway, 'withPaymentLock', Invoice::find(901), fn () => 'checked'),
        'b' => fn ($gateway) => DB::transaction(function () use ($gateway) {
            return $gateway->cancelInvoicePayments(Invoice::whereKey(901)->lockForUpdate()->firstOrFail());
        }), 'check' => fn ($results) => $results['a']['ok'] === 'checked' && $results['b']['ok'] === false && Invoice::find(901)->status === 'pending'],
];
