<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: two Pays, settlements, saved cards, fees and receipt returns at once.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\EntryKind;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Payer, PaymentRequest};

$cases += [
    // Both public Pay returns finish preparation before overlapping final card saves.
    'pay-return-card-save' => ['prepared_b' => true, 'seed' => function () {
            foreach (['cache' => false, 'cache_locks' => true] as $table => $locks) {
                if (!Illuminate\Support\Facades\Schema::hasTable($table)) Illuminate\Support\Facades\Schema::create($table, function ($schema) use ($locks) {
                    $schema->string('key')->primary();
                    if ($locks) $schema->string('owner'); else $schema->text('value');
                    $schema->integer('expiration');
                });
            }
            customerInvoice(7, 801); customerInvoice(8, 802);
        }, 'pause' => '/^insert into `billing_agreements`/', 'a' => fn ($gateway) => $payAndSave($gateway, 7, 801), 'b' => fn ($gateway) => $payAndSave($gateway, 8, 802),
        'check' => fn ($results) => $results['a']['ok'] === 'redirect' && $results['b']['ok'] === 'redirect'
            && Invoice::whereIn('id', [801, 802])->where('status', 'paid')->count() === 2
            && App\Models\BillingAgreement::orderBy('user_id')->get()->map(fn ($row) => [$row->user_id, $row->external_reference])->all()
                === [[7, 'pm_801'], [8, 'pm_802']] && DB::table('audits')->where('auditable_type', App\Models\Property::class)->count() > 0],
    // A gateway staff member also owns the settling invoice (the access alert's notification recipient FK).
    'access-staff-settlement' => ['seed' => function () {
            customerInvoice(7, 801);
            $role = App\Models\Role::create(['name' => 'Gateway staff', 'permissions' => ['admin.gateways.viewAny', 'admin.gateways.update']]);
            User::find(7)->update(['role_id' => $role->id]);
            seedCheckoutCommand((object) ['id' => 801, 'user' => User::find(7)], ['key' => 'checkout_801']);
        }, 'waits' => true, 'pause' => '/^insert into `invoice_transactions`/', 'a' => function ($gateway) {
            $intent = intentOf(801, 'succeeded', 2000);
            $intent->metadata->ae_stripe_attempt = 'checkout_801';
            invoke($gateway, 'recordIntentPayment', $intent, 'succeeded');
            return 'settled';
        }, 'b' => fn ($gateway) => invoke($gateway, 'notifyPaymentAccessRefusal') ?? 'reviewed',
        'check' => fn () => $rows(801) === [[20.0, 'succeeded', false]] && Invoice::find(801)->status === 'paid'
            && DB::table('audits')->where('event', 'ae_stripe_access_refused')->count() === 1
            && DB::table('audits')->where('auditable_type', App\Models\Property::class)->count() > 0
            && DB::table('notifications')->where('user_id', 7)->where('title', 'Stripe access needs attention')->count() === 1],
    // Two deliveries share one durable audit. A failed notification must leave a pending marker and no partial notice.
    'access-notice-retry' => ['seed' => function () {
            customerInvoice(7, 801);
            $role = App\Models\Role::create(['name' => 'Gateway staff', 'permissions' => ['admin.gateways.viewAny', 'admin.gateways.update']]);
            User::find(7)->update(['role_id' => $role->id]);
        }, 'waits' => true, 'pause' => '/^insert into `notifications`/', 'a' => function ($gateway) {
            $fail = true;
            App\Models\Notification::created(function () use (&$fail) { if ($fail) { $fail = false; throw new RuntimeException('Delivery failed'); } });
            // Let the first delivery fail after its insert; pause only the retry.
            $GLOBALS['pauses'] = [];
            invoke($gateway, 'notifyPaymentAccessRefusal');
            check(DB::table('notifications')->count() === 0 && noticeCount('ae_stripe_access_refused', false) === 1, 'Failed delivery keeps its pending notice only');
            dueNotices();
            pauseBefore('/^insert into `notifications`/');
            invoke($gateway, 'notifyPaymentAccessRefusal');
            return 'retried';
        }, 'b' => fn ($gateway) => DB::transaction(function () use ($gateway) {
            DB::table('ae_stripe_outbox')->count(); // Dedupe must also survive an older enclosing transaction snapshot.
            invoke($gateway, 'notifyPaymentAccessRefusal');
            return 'reviewed';
        }), 'check' => fn () => DB::table('notifications')->where('user_id', 7)->where('title', 'Stripe access needs attention')->count() === 1
            && DB::table('audits')->where('event', 'ae_stripe_access_refused')->count() === 1
            && noticeCount('ae_stripe_access_refused', true) === 1],
    'gateway-access' => ['seed' => fn () => customerInvoice(7, 812),
        'pause' => '/^insert into `audits`/', 'a' => fn ($gateway) => invoke($gateway, 'notifyPaymentAccessRefusal') ?? 'recorded',
        'b' => fn () => App\Helpers\ExtensionHelper::addPayment(812, 'Other', 20, null, 'other_812')->id,
        'check' => fn () => $rows(812) === [[20.0, 'succeeded', false]] && Invoice::find(812)->status === 'paid'],
    'gateway-signature' => ['seed' => function () {
            customerInvoice(7, 814);
            App\Models\Gateway::where('extension', 'AeStripe')->first()->settings()->create(['key' => 'ae_stripe_webhook_continuity',
                'value' => json_encode(['credentials' => ['stripe_webhook_secret' => 'whsec_test'], 'previous' => [['secret' => 'whsec_old', 'until' => null]]])]);
        }, 'pause' => '/^select .* from `settings`/', 'a' => function ($gateway) {
            // Only pause after acquiring the gateway lock, past the initial unlocked state read.
            $GLOBALS['pauses'] = [];
            DB::listen(function ($query) { if (str_contains($query->sql, 'for update')) pauseBefore('/^select .* from `settings`/'); });
            $time = time();
            return invoke($gateway, 'validWebhookSignature', '{}', 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.{}', 'whsec_test'));
        }, 'b' => fn () => App\Helpers\ExtensionHelper::addPayment(814, 'Other', 20, null, 'other_814')->id,
        'check' => fn ($results) => $results['a']['ok'] === true && $rows(814) === [[20.0, 'succeeded', false]] && Invoice::find(814)->status === 'paid'],
    // Different customers have different save/cache locks. Exercise persistence directly: A has validated its absent agreement and pauses before inserting; B must save its first card without a shared empty-index gap deadlock.
    'saved-cards' => ['seed' => function () { customerInvoice(7, 821); customerInvoice(8, 822); }, 'pause' => '/^insert into `billing_agreements`/',
        'a' => fn ($gateway) => invoke($gateway, 'persistSavedMethod', User::find(7), (object) ['id' => 'pm_7'], ['source' => 'seti_7']),
        'b' => fn ($gateway) => invoke($gateway, 'persistSavedMethod', User::find(8), (object) ['id' => 'pm_8'], ['source' => 'seti_8']),
        'check' => fn () => App\Models\BillingAgreement::orderBy('user_id')->get()->map(fn ($row) => [$row->user_id, $row->external_reference])->all()
            === [[7, 'pm_7'], [8, 'pm_8']] && DB::table('ae_stripe_card_saves')->count() === 2],
    // An earlier completed read must not hide a save committed while the second request waits for the owner.
    'saved-cards-duplicate' => ['seed' => fn () => customerInvoice(7, 823), 'waits' => true, 'pause' => '/^insert into `billing_agreements`/',
        'a' => fn ($gateway) => invoke($gateway, 'persistSavedMethod', User::find(7), (object) ['id' => 'pm_7'], ['source' => 'seti_7']), 'b' => function ($gateway) {
            DB::transaction(fn () => App\Models\BillingAgreement::count());
            return invoke($gateway, 'persistSavedMethod', User::find(7), (object) ['id' => 'pm_7'], ['source' => 'seti_7']);
        }, 'check' => fn () => App\Models\BillingAgreement::count() === 1 && App\Models\BillingAgreement::first()->external_reference === 'pm_7'
            && DB::table('ae_stripe_card_saves')->count() === 1],
    // Two customers submit Pay on invoices with no stored attempt; each reserves its own attempt row.
    'pay-pay' => ['seed' => function () { customerInvoice(7, 301); customerInvoice(8, 302); }, 'pause' => '/^insert into `ae_stripe_attempts`/',
        'a' => function ($gateway) { return invoke($gateway, 'checkoutIntent', Invoice::find(301), new PaymentRequest(Payer::Form, acceptedAmount: 2000, acceptedCurrency: 'usd'))->intent->id; },
        'b' => function ($gateway) { return invoke($gateway, 'checkoutIntent', Invoice::find(302), new PaymentRequest(Payer::Form, acceptedAmount: 2000, acceptedCurrency: 'usd'))->intent->id; },
        'check' => fn () => $attempt(7, 301)['intent_id'] === 'pi_301' && $attempt(8, 302)['intent_id'] === 'pi_302'],
    // Pay now on a card the bank declines, recording the failed payment, while a neighbouring invoice settles.
    'pay-settlement' => ['seed' => function () {
            savedCardCommand();
            customerInvoice(8, 402);
        }, 'pause' => '#^POST /payment_intents/pi_401/confirm$#', 'a' => function ($gateway) {
            try { invoke($gateway, 'confirmAttempt', Invoice::find(401), 'pi_401', ['off_session' => 'true'], 'checkout_401', 2000, 'usd'); }
            catch (Paymenter\Extensions\Gateways\AeStripe\PaymentDeclinedException $e) { return $e->getMessage(); }
            return 'not declined';
        }, 'b' => fn ($gateway) => settle($gateway, 402), 'check' => fn ($results) => $results['a']['ok'] === 'Insufficient funds. Try a different card, or contact your bank.'
            && $rows(401) === [[20.0, 'failed', false]] && $rows(402) === [[20.0, 'succeeded', false]]
            && Invoice::find(401)->status === 'pending' && Invoice::find(402)->status === 'paid'],
    // Webhooks settle two neighbouring invoices of different customers at once.
    'settlement-settlement' => ['seed' => function () { customerInvoice(7, 501); customerInvoice(8, 502); }, 'pause' => '/^insert into `invoice_transactions`/',
        'a' => fn ($gateway) => settle($gateway, 501), 'b' => fn ($gateway) => settle($gateway, 502),
        'check' => fn () => $rows(501) === [[20.0, 'succeeded', false]] && $rows(502) === [[20.0, 'succeeded', false]]
            && Invoice::find(501)->status === 'paid' && Invoice::find(502)->status === 'paid'],
    // The same, paused after A has replaced any card label of its new payment, just before it saves the new label.
    'settlement-card-label' => ['seed' => function () { customerInvoice(7, 511); customerInvoice(8, 512); }, 'pause' => '/^insert ignore into `ae_stripe_transaction_methods`/',
        'a' => fn ($gateway) => settle($gateway, 511), 'b' => fn ($gateway) => settle($gateway, 512),
        'check' => fn () => $rows(511) === [[20.0, 'succeeded', false]] && $rows(512) === [[20.0, 'succeeded', false]]
            && DB::table('ae_stripe_transaction_methods')->pluck('label')->all() === ['Visa **** 4242', 'Visa **** 4242']],
    // Two customers' charge fees are recorded at once, each on a settled payment with no fee row yet.
    'fee-fee' => ['seed' => function () use ($gateway) { customerInvoice(7, 701); customerInvoice(8, 702); settle($gateway, 701); settle($gateway, 702); },
        'pause' => '/^insert into `ae_stripe_payment_fees`/',
        'a' => fn ($gateway) => invoke($gateway, 'recordChargeFee', (object) ['payment_intent' => 'pi_701', 'paid' => true, 'status' => 'succeeded']),
        'b' => fn ($gateway) => invoke($gateway, 'recordChargeFee', (object) ['payment_intent' => 'pi_702', 'paid' => true, 'status' => 'succeeded']),
        'check' => fn () => DB::table('ae_stripe_payment_fees')->count() === 0
            && DB::table('invoice_transactions')->where('fee', 0.5)->count() === 2],
    // Two customers overpay neighbouring invoices; Stripe refuses each refund, so each excess becomes account credit. Another customer's finished return sorts between their payments in the receipt index, as in a used ledger.
    'receipt-returns' => ['seed' => function () {
            customerInvoice(7, 601); customerInvoice(8, 602); customerInvoice(9, 6015);
            DB::table('ae_stripe_receipts')->insert(['intent_id' => 'pi_6015', 'invoice_id' => 6015, 'user_id' => 9,
                'currency_code' => 'USD', 'received_minor' => 3000]);
            DB::table('ae_stripe_receipt_entries')->insert(['payment_intent_id' => 'pi_6015', 'allocation_key' => 'excess', 'kind' => 'allocation',
                'amount_minor' => 1000, 'state' => 'refunded', 'updated_at' => time()]);
        }, 'pause' => '/^insert into `credits`/', 'a' => fn ($gateway) => settle($gateway, 601, 3000), 'b' => fn ($gateway) => settle($gateway, 602, 3000),
        'check' => fn () => $rows(601) === [[30.0, 'succeeded', false], [-10.0, 'succeeded', true]] && $rows(602) === [[30.0, 'succeeded', false], [-10.0, 'succeeded', true]]
            && DB::table('credits')->orderBy('user_id')->get(['user_id', 'amount'])->map(fn ($c) => [$c->user_id, (float) $c->amount])->all() === [[7, 10.0], [8, 10.0]]
            && DB::table('ae_stripe_receipt_entries')->whereIn('payment_intent_id', ['pi_601', 'pi_602'])->orderBy('payment_intent_id')->pluck('state')->all() === ['credited', 'credited']
            && DB::table('audits')->where('event', 'ae_stripe_receipt_return')->count() === 2
            && DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_receipt_return:credited:customer')->where('state', 'sent')->orderBy('recipient_id')->pluck('recipient_id')->all() === [7, 8]],
    // The same webhook is delivered twice at once: B waits for the customer, then finds the payment settled.
    'same-payment-duplicate' => ['seed' => fn () => customerInvoice(7, 521), 'waits' => true, 'pause' => '/^insert into `invoice_transactions`/',
        'a' => fn ($gateway) => settle($gateway, 521), 'b' => fn ($gateway) => settle($gateway, 521),
        'check' => fn () => $rows(521) === [[20.0, 'succeeded', false]] && Invoice::find(521)->status === 'paid' && DB::table('ae_stripe_transaction_methods')->count() === 1],
    // The customer comes back from the bank while the webhook settles the same payment.
    'same-payment-return' => ['seed' => fn () => customerInvoice(7, 531), 'waits' => true, 'pause' => '/^insert into `invoice_transactions`/',
        'a' => fn ($gateway) => settle($gateway, 531), 'b' => function ($gateway) {
            auth()->login(User::find(7));
            $page = $gateway->finishPayment(Illuminate\Http\Request::create('/', 'GET', ['invoice' => 531, 'payment_intent' => 'pi_531',
                'payment_intent_client_secret' => 'pi_secret']));
            return $page instanceof Illuminate\Http\RedirectResponse ? 'redirect' : $page->getData()['message'];
        }, 'check' => fn ($results) => $results['b']['ok'] === 'redirect' && $rows(531) === [[20.0, 'succeeded', false]]
            && Invoice::find(531)->status === 'paid' && DB::table('ae_stripe_transaction_methods')->count() === 1],
    // A settlement is rolled back after writing its payment row and runs again. Another session, which has written more rows than A, locks the card label row A inserts next and then waits for A's customer. InnoDB breaks that cycle by rolling back A, the smaller transaction; A runs again once the other session ends. Its first payment row id is gone.
    'rollback-retry' => ['seed' => function () {
            customerInvoice(7, 541);
            DB::statement('create table if not exists lock_ballast (id int primary key)');
            DB::table('lock_ballast')->truncate();
        }, 'waits' => true, 'deadlocks' => 1, 'pause' => '/^insert ignore into `ae_stripe_transaction_methods`/', 'a' => fn ($gateway) => settle($gateway, 541),
        'b' => function () {
            DB::beginTransaction();
            DB::table('lock_ballast')->insert(array_map(fn ($id) => ['id' => $id], range(1, 200)));
            // A's payment row is not committed, so its id shows only in the table's counter.
            $payment = DB::table('information_schema.tables')->where('table_schema', DB::getDatabaseName())->where('table_name', 'invoice_transactions')->value('auto_increment') - 1;
            DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $payment)->lockForUpdate()->first();
            DB::table('ae_stripe_locks')->where('scope', 'user:7')->lockForUpdate()->first();
            DB::rollBack();
            return $payment;
        }, 'check' => fn ($results) => $rows(541) === [[20.0, 'succeeded', false]] && Invoice::find(541)->status === 'paid'
            && DB::table('invoice_transactions')->pluck('id')->all() === [$results['b']['ok'] + 1]
            && DB::table('ae_stripe_transaction_methods')->pluck('invoice_transaction_id')->all() === [$results['b']['ok'] + 1]],
    // A refund event is delivered twice at once: B waits for the customer, then finds the refund already recorded.
    'reversal-duplicate' => ['seed' => function () use ($gateway) { customerInvoice(7, 561); settle($gateway, 561); }, 'waits' => true, 'pause' => '/^insert into `audits`/',
        'a' => fn ($gateway) => invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 're_561', 'payment_intent' => 'pi_561'], EntryKind::Refund) ?? 'recorded',
        'b' => fn ($gateway) => invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 're_561', 'payment_intent' => 'pi_561'], EntryKind::Refund) ?? 'recorded',
        'check' => fn () => DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'pi_561')->orderBy('allocation_key')
                ->get(['allocation_key', 'state'])->map(fn ($row) => [$row->allocation_key, $row->state])->all() === [['stripe:refund:re_561', 'refunded']]
            && DB::table('audits')->where('event', 'ae_stripe_receipt_reversal')->count() === 1 && $rows(561) === [[20.0, 'succeeded', false]]],
];
