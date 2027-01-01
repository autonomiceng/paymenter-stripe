<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: the same payment or refund reaches AE Stripe twice at once and is recorded once.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\EntryKind;
use Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentFact;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Payer, PaymentRequest};

$returned = function ($gateway) {
    $intent = intentOf(522, 'succeeded', 2000);
    $refund = ['id' => 're_522', 'charge' => 'ch_522', 'payment_intent' => $intent->id, 'currency' => 'usd', 'amount' => 2000,
        'status' => 'succeeded', 'created' => 1793400000];
    $GLOBALS['charges'][522] = ['refunds' => ['data' => [$refund], 'has_more' => false], 'amount_refunded' => 2000,
        'refunded' => true] + StripeHttp::charge($intent);
    invoke($gateway, 'recordIntentPayment', $intent, 'succeeded');
    return 'settled';
};
$cases += [
    // The first payment holds the invoice until it has also recorded the whole refund.
    'same-refunded-payment' => ['seed' => fn () => customerInvoice(7, 522), 'waits' => true, 'pause' => '/^insert into `invoice_transactions`/',
        'a' => $returned, 'b' => $returned,
        'check' => fn () => $rows(522) === [[20.0, 'succeeded', false]] && Invoice::find(522)->status === 'pending'
            && (float) DB::table('invoice_transactions')->where('transaction_id', 'pi_522')->value('refunded_amount') === 20.0
            && DB::table('audits')->where('event', 'ae_stripe_receipt_reversal')->count() === 1],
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
    // Staff settled it while it was pending, and its success is delivered twice at once: it asks again, once.
    'unrecorded-refund-succeeds' => ['seed' => function () {
        $invoice = customerInvoice(7, 562); customerInvoice(8, 563);
        invoiceStaff();
        ($bundled = App\Models\Gateway::create(['name' => 'Stripe', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => false]))->delete();
        $invoice->transactions()->create(['gateway_id' => $bundled->id, 'amount' => 20, 'refunded_amount' => 5, 'transaction_id' => 'pi_562', 'status' => 'succeeded']);
        DB::table('ae_stripe_payment_reviews')->insert(['intent_id' => 'refund:re_562:0', 'invoice_id' => 562, 'reason' => 'Pending', 'created_at' => time(), 'accounted_at' => time()]);
    }, 'waits' => true, 'pause' => '/^delete from `ae_stripe_payment_reviews`/',
        'a' => fn ($gateway) => invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 're_562', 'payment_intent' => 'pi_562'], EntryKind::Refund) ?? 'told',
        'b' => fn ($gateway) => invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 're_562', 'payment_intent' => 'pi_562'], EntryKind::Refund) ?? 'told',
        'check' => fn () => DB::table('ae_stripe_payment_reviews')->get(['intent_id', 'accounted_at'])->map(fn ($row) => [$row->intent_id, $row->accounted_at])->all() === [['refund:re_562:1', null]]
            && DB::table('notifications')->count() === 2],
];

// A real Confirm pauses in the HTTP fixture, after its claim committed and before Stripe saw it.
// Each worker supplies the provider state visible at its own request, including a lost or slow reply.
$prepare = function (bool $authenticated = false) {
    $invoice = Invoice::find(571) ?? customerInvoice(7, 571);
    $command = ['intent_id' => 'pi_571', 'amount_minor' => 2000, 'by_customer' => true];
    if ($authenticated) {
        $card = App\Models\BillingAgreement::create(['user_id' => 7, 'gateway_id' => App\Models\Gateway::where('extension', 'AeStripe')->value('id'),
            'name' => 'Card', 'type' => 'visa', 'expiry' => '2030-06-30', 'external_reference' => 'pm_7']);
        $command += ['state' => 'action', 'agreement_id' => $card->id, 'card' => 'pm_7', 'step' => 1, 'sent_at' => time() - 901];
    }
    seedCheckoutCommand($invoice, $command);
};
$reply = function (string $status = 'requires_payment_method', bool $lost = false) {
    $fallback = $GLOBALS['stripeHandler'];
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($fallback, &$status, $lost) {
        if ($path === '/payment_intents/pi_571/confirm') {
            if ($lost) throw new Illuminate\Http\Client\ConnectionException('No answer');
            $status = 'succeeded';
            return intentOf(571, $status, 2000);
        }
        if ($path === '/payment_intents/pi_571/cancel') return intentOf(571, 'canceled');
        if ($path !== '/payment_intents/pi_571') return $fallback($verb, $path, $data);
        if ($status === 'offline') throw new StripeFixtureError(503);
        $intent = intentOf(571, $status, $status === 'succeeded' ? 2000 : 0);
        if ($status === 'requires_confirmation') $intent->payment_method = 'pm_7';
        else $intent->confirmation_method = 'automatic';
        return $intent;
    };
};
$send = function ($gateway, bool $second = false, bool $lost = false) use ($reply) {
    $reply($second ? 'requires_confirmation' : 'requires_payment_method', $lost);
    try {
        $answer = invoke($gateway, 'confirmAttempt', Invoice::findOrFail(571), 'pi_571',
            $second ? [] : ['confirmation_token' => 'ctoken_fixture'], $second ? null : 'checkout_571');
        return $answer->outcome->name;
    } catch (PaymentPendingException) {
        return 'checking';
    }
};
$paidOnce = fn () => $rows(571) === [[20.0, 'succeeded', false]] && Invoice::findOrFail(571)->status === 'paid'
    && !DB::table('ae_stripe_attempts')->exists() && !DB::table('ae_stripe_receipt_entries')->where('allocation_key', 'excess')->exists();
$beforeAnswer = '#^POST /payment_intents/pi_571/confirm$#';
foreach ([1, 2] as $step) {
    $cases['cancel-during-confirm-' . $step] = ['seed' => fn () => $prepare($step === 2), 'pause' => $beforeAnswer,
        'a' => fn ($gateway) => $send($gateway, $step === 2), 'b' => function ($gateway) use ($reply, $step) {
            $reply($step === 2 ? 'requires_confirmation' : 'requires_payment_method');
            $invoice = Invoice::findOrFail(571);
            auth()->login($invoice->user);
            // A read started before authentication finishes after step two has already been claimed.
            if ($step === 2) invoke($gateway, 'observeIntent', $invoice, IntentFact::of(intentOf(571, 'requires_action')));
            try { invoke($gateway, 'checkoutIntent', $invoice, new PaymentRequest(Payer::Form)); return 'second Pay admitted'; }
            catch (PaymentPendingException) {}
            return [$gateway->cancelInvoicePayments($invoice), array_column($GLOBALS['stripeCalls'], 0)];
        }, 'check' => fn ($r) => $r['a']['ok'] === 'Paid' && $r['b']['ok'] === [false, ['get']] && $paidOnce()];
}
$cases['double-confirm'] = ['seed' => $prepare, 'pause' => $beforeAnswer,
    'a' => $send, 'b' => fn ($gateway) => [$send($gateway), array_column($GLOBALS['stripeCalls'], 0)],
    'check' => fn ($r) => $r['a']['ok'] === 'Paid' && $r['b']['ok'] === ['checking', ['get']] && $paidOnce()];
$cases['cancel-before-confirm'] = ['seed' => $prepare, 'pause' => '#^GET /payment_intents/pi_571$#',
    'a' => $send, 'b' => function ($gateway) use ($reply) {
        $reply();
        return $gateway->cancelInvoicePayments(Invoice::findOrFail(571));
    }, 'check' => fn ($r) => $r['a']['ok'] === 'checking' && $r['b']['ok'] && !$rows(571) && !DB::table('ae_stripe_attempts')->exists()];
$cases['confirm-webhook-first'] = ['seed' => $prepare, 'pause' => $beforeAnswer,
    'a' => $send, 'b' => function ($gateway) {
        require_once __DIR__ . '/Support/ConsumerFixtures.php';
        return $gateway->webhook(Paymenter\Extensions\Gateways\AeStripe\Tests\ConsumerFixtures::signedEvent(
            'payment_intent.succeeded', intentOf(571, 'succeeded', 2000), 'whsec_test'))->getStatusCode();
    }, 'check' => fn ($r) => $r['a']['ok'] === 'Paid' && $r['b']['ok'] === 200 && $paidOnce()];
$cases['cancel-slow-confirm'] = ['seed' => $prepare, 'pause' => $beforeAnswer,
    'a' => $send, 'b' => function ($gateway) use ($reply) {
        $invoice = Invoice::findOrFail(571);
        ageCheckoutSend($invoice);
        $reply('succeeded');
        return [$gateway->cancelInvoicePayments($invoice), array_column($GLOBALS['stripeCalls'], 0)];
    }, 'check' => fn ($r) => $r['a']['ok'] === 'Paid' && $r['b']['ok'] === [false, ['get', 'get']] && $paidOnce()];
$cases['cancel-offline-confirm'] = ['seed' => $prepare, 'pause' => $beforeAnswer,
    'a' => fn ($gateway) => $send($gateway, lost: true), 'b' => function ($gateway) use ($reply) {
        $invoice = Invoice::findOrFail(571);
        $reply('offline');
        if ($gateway->cancelInvoicePayments($invoice)) return 'released early';
        ageCheckoutSend($invoice);
        try { $gateway->cancelInvoicePayments($invoice); return 'missing outage'; }
        catch (Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException) {}
        $state = checkoutCommand($invoice)['state'] ?? null;
        $reply();
        $gateway->retryChargeAttempts();
        return [$state, array_column($GLOBALS['stripeCalls'], 0)];
    }, 'check' => fn ($r) => $r['a']['ok'] === 'checking' && $r['b']['ok'] === ['retiring', ['get', 'get', 'post']]
        && !$rows(571) && !DB::table('ae_stripe_attempts')->exists()];
$cases['cancel-twice'] = ['seed' => $prepare, 'pause' => '#^GET /payment_intents/pi_571$#',
    'a' => function ($gateway) use ($reply) {
        $reply('canceled');
        return [$gateway->cancelInvoicePayments(Invoice::findOrFail(571)), array_column($GLOBALS['stripeCalls'], 0)];
    }, 'b' => function ($gateway) use ($reply) {
        $reply();
        return [$gateway->cancelInvoicePayments(Invoice::findOrFail(571)), array_column($GLOBALS['stripeCalls'], 0)];
    }, 'check' => fn ($r) => $r['a']['ok'] === [false, ['get']] && $r['b']['ok'] === [true, ['get', 'post']]
        && !$rows(571) && !DB::table('ae_stripe_attempts')->exists()];

// The cancelling transaction took a repeatable-read snapshot before the other connection claimed Pay.
$cases['cancel-current-confirm'] = ['seed' => fn () => customerInvoice(7, 571), 'pause' => '/^before-invoice-lock$/',
    'a' => fn ($gateway) => DB::transaction(function () use ($gateway) {
        $invoice = Invoice::findOrFail(571);
        $before = checkoutCommand($invoice)['state'] ?? null;
        pausePoint('before-invoice-lock');
        $locked = Invoice::whereKey(571)->lockForUpdate()->firstOrFail();
        return [$before, checkoutCommand($invoice)['state'] ?? null, $gateway->awaitingPaymentInvoices()->where('invoice_id', $locked->id)->lockForUpdate()->first()?->invoice_id];
    }), 'b' => function ($gateway) use ($prepare, $send) { $prepare(); return $send($gateway, lost: true); },
    'check' => fn ($r) => $r['a']['ok'] === [null, null, 571] && $r['b']['ok'] === 'checking' && !$rows(571)];
$cases['cancel-legacy-debit'] = ['seed' => fn () => customerInvoice(7, 571), 'pause' => '/^before-processing-row$/',
    'a' => fn ($gateway) => DB::transaction(function () use ($gateway) {
        $invoice = Invoice::findOrFail(571);
        pausePoint('before-processing-row');
        $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        return $gateway->awaitingPaymentInvoices()->where('invoice_id', $locked->id)->lockForUpdate()->exists();
    }), 'b' => fn () => App\Models\InvoiceTransaction::withoutEvents(fn () => Invoice::findOrFail(571)->transactions()->create([
        'amount' => 20, 'status' => 'processing',
        'gateway_id' => App\Models\Gateway::where('extension', 'AeStripe')->value('id'), 'transaction_id' => 'pi_571'])->exists),
    'check' => fn ($r) => $r['a']['ok'] === false && $r['b']['ok'] && !DB::table('ae_stripe_attempts')->exists()];
$cases['cancel-processing-debit'] = ['seed' => $prepare, 'pause' => '/^processing-debit$/',
    'a' => function ($gateway) use ($reply) {
        $invoice = Invoice::findOrFail(571);
        seedCheckoutCommand($invoice, ['state' => 'sent', 'step' => 1, 'sent_at' => time() - 5 * 86400]);
        $reply('processing');
        $gateway->cancelInvoicePayments($invoice);
        pausePoint('processing-debit');
        return settle($gateway, 571);
    }, 'b' => function ($gateway) use ($reply) {
        Illuminate\Support\Carbon::setTestNow(now()->addDays(5));
        $reply('processing');
        $block = DB::transaction(fn () => $gateway->awaitingPaymentInvoices()->where('invoice_id', Invoice::whereKey(571)->lockForUpdate()->firstOrFail()->id)->lockForUpdate()->exists());
        return [$block, $gateway->cancelInvoicePayments(Invoice::findOrFail(571)), array_column($GLOBALS['stripeCalls'], 0)];
    }, 'check' => fn ($r) => $r['b']['ok'] === [true, false, ['get']] && $paidOnce()];

// An external writer bypasses retirement, as native expiry can. Late money must still go back in full.
$cases['unprotected-invoice-expiry'] = ['seed' => $prepare, 'pause' => $beforeAnswer,
    'a' => function ($gateway) use ($send) {
        $fallback = $GLOBALS['stripeHandler'];
        $GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($fallback) {
            $reply = $fallback($verb, $path, $data);
            if ($path === '/refunds' && $verb === 'post') $reply['status'] = 'succeeded';
            return $reply;
        };
        $send($gateway);
        return count(array_filter($GLOBALS['stripeCalls'], fn ($call) => $call === ['post', '/refunds']));
    }, 'b' => fn () => DB::transaction(fn () => Invoice::whereKey(571)->lockForUpdate()->firstOrFail()->update(['status' => 'cancelled'])),
    'check' => fn ($r) => $r['a']['ok'] === 1 && $r['b']['ok'] && Invoice::findOrFail(571)->status === 'cancelled'
        && DB::table('ae_stripe_receipt_entries')->where('allocation_key', 'excess')->where('amount_minor', 2000)->value('state') === 'refunded'];
