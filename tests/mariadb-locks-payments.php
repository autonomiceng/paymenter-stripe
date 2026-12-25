<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: the same payment or refund reaches AE Stripe twice at once and is recorded once.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\EntryKind;

$cases += [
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
    // A refund event is delivered twice at once: B waits for the customer, then finds the refund already recorded.
    'reversal-duplicate' => ['seed' => function () use ($gateway) { customerInvoice(7, 561); settle($gateway, 561); }, 'waits' => true, 'pause' => '/^insert into `audits`/',
        'a' => fn ($gateway) => invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 're_561', 'payment_intent' => 'pi_561'], EntryKind::Refund) ?? 'recorded',
        'b' => fn ($gateway) => invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 're_561', 'payment_intent' => 'pi_561'], EntryKind::Refund) ?? 'recorded',
        'check' => fn () => DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'pi_561')->orderBy('allocation_key')
                ->get(['allocation_key', 'state'])->map(fn ($row) => [$row->allocation_key, $row->state])->all() === [['stripe:refund:re_561', 'refunded']]
            && DB::table('audits')->where('event', 'ae_stripe_receipt_reversal')->count() === 1 && $rows(561) === [[20.0, 'succeeded', false]]],
];
