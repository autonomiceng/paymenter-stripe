<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: runs on tests/native-app.php (real Paymenter models, listeners and SQLite).
use App\Helpers\ExtensionHelper;
use App\Models\{Credit, Gateway, InvoiceTransaction, Notification};
use Illuminate\Support\Facades\{DB, Schema};

require __DIR__ . '/Support/receipt-return-fixture.php';

// disabled_settlement_and_owed_refund_once
[$i, $s] = $setup();
$i->update(['status' => 'cancelled']);
seedCheckoutCommand($i, ['intent_id' => 'pi_return', 'state' => 'sent', 'sent_at' => time(), 'step' => 1]);
$nativeGateway->update(['enabled' => false]);
// An early charge on a bound attempt reaches the fee handler, which waits for the payment to post.
$charge = (object) ['id' => 'ch_return', 'payment_intent' => 'pi_return'];
rejects(fn () => $gateway->webhook(eventRequest($charge, type: 'charge.succeeded')), 'HTTP 409');
$s->lose = true;
$deliver($s);
check(count($s->posts) === 1 && $s->posts[0][1]['amount'] == 2000 && $i->fresh()->status === 'cancelled'
    && checkoutCommand($i) === null, 'A disabled gateway settles late money and starts the full owed return at once');
invoke($gateway, 'retryReceiptReturns');
check($returns()['pi_return:excess']['state'] === 'refunded' && count($s->posts) === 1,
    'A disabled worker finds the lost refund without repeating it');

// The charge arrives again after settlement, before Stripe supplies its balance transaction.
$gateway->webhook(eventRequest($charge, type: 'charge.succeeded'));
$s->intent->latest_charge->balance_transaction = (object) ['currency' => 'usd', 'fee' => 88];
$before = count($GLOBALS['stripeCalls']);
invoke($gateway, 'retryPaymentFees');
same('A fee that arrives while disabled reaches the recorded payment', 0.88,
    (float) InvoiceTransaction::where('transaction_id', 'pi_return')->value('fee'));
same('Fee recovery only reads Stripe', ['get'], array_column(array_slice($GLOBALS['stripeCalls'], $before), 0));

// A caller can allocate a return on an existing receipt while new payments are off.
[$i, $s] = $withPayment(10000, 100);
$nativeGateway->update(['enabled' => false]);
$share = $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 5000);
invoke($gateway, 'retryReceiptReturns');
check($share['state'] === 'refunded' && $status($i, 'share')['state'] === 'refunded' && $refunded() === 50.0
    && count($s->posts) === 1 && $s->posts[0][1]['amount'] == 5000,
    'An owed share allocated while disabled is refunded once without a staff hold');

// A completed return is off the due queue. Only the later event can reveal the failure.
$failed = current($s->refunds);
$failed->status = 'failed';
$bad = eventRequest($failed, type: 'refund.failed');
$bad->headers->set('Stripe-Signature', 'invalid');
same('The signature still comes first while disabled', 400, $gateway->webhook($bad)->getStatusCode());
$other = clone $failed;
$other->payment_intent = 'pi_other';
same('A different payment with the same return tag stays deferred', 503,
    $gateway->webhook(eventRequest($other, type: 'refund.failed'))->getStatusCode());
check(!credits() && $status($i, 'share')['state'] === 'refunded', 'Unrelated events cannot release credit');
foreach (['refund.failed', 'refund.failed', 'refund.updated'] as $type) {
    same('A recorded refund still receives ' . $type, 200, $gateway->webhook(eventRequest($failed, type: $type))->getStatusCode());
    check($status($i, 'share')['state'] === 'credited' && credits()['7:usd'] === 50.0 && count($s->posts) === 1,
        'A late failure replaces the refund with credit exactly once while disabled');
}

// An outside refund has no return tag or scheduled check. Its failure must still reach the same receipt.
[$i, $s] = $withPayment(10000, 100);
$outside = $s->refunds['outside'] = (object) ['id' => 're_outside', 'payment_intent' => 'pi_return',
    'currency' => 'usd', 'amount' => 5000, 'created' => 1793400000, 'status' => 'succeeded'];
$gateway->webhook(eventRequest($outside, type: 'refund.created'));
same('The invoice records the outside refund before the pause', 50.0, $refunded());
$nativeGateway->update(['enabled' => false]);
$outside->status = 'failed';
$before = count(notices());
foreach (['refund.failed', 'refund.failed', 'refund.updated'] as $type) {
    same('A recorded payment still receives an outside ' . $type, 200, $gateway->webhook(eventRequest($outside, type: $type))->getStatusCode());
    check($refunded() === 0.0 && $gateway->receiptReversalProjection($i, 'pi_return')[0]['status'] === 'failed'
        && count(notices()) === $before + 1 && !credits() && !$s->posts, 'One staff notice, no recorded refund or automatic credit');
}

[$i, $s] = $withPayment(10000, 100);
$nativeGateway->update(['enabled' => false]);
$misdirected = clone $s->intent;
$misdirected->metadata = (object) ['invoice_id' => '811', 'ae_stripe_gateway' => '1'];
same('A known intent cannot be redirected to a different bill', 503, $gateway->webhook(eventRequest($misdirected))->getStatusCode());
InvoiceTransaction::withoutEvents(fn () => $i->transactions()->create(['amount' => 100, 'status' => 'processing',
    'transaction_id' => 'pi_other', 'gateway_id' => null]));
foreach (['refund.failed', 'charge.updated', 'charge.dispute.created', 'radar.early_fraud_warning.created'] as $type) {
    same('Another payment stays deferred: ' . $type, 503, $gateway->webhook(eventRequest((object) [
        'id' => 'other', 'payment_intent' => 'pi_other', 'actionable' => true,
    ], type: $type))->getStatusCode());
}
foreach (['setup_intent.succeeded', 'payment_method.automatically_updated', 'charge.unknown'] as $type) {
    same('A non-payment event stays deferred: ' . $type, 503, $gateway->webhook(eventRequest((object) [
        'id' => 'other', 'payment_intent' => 'pi_return',
    ], type: $type))->getStatusCode());
}
$s->intent->latest_charge->balance_transaction = (object) ['currency' => 'usd', 'fee' => 113, 'exchange_rate' => null];
$gateway->webhook(eventRequest($charge, type: 'charge.succeeded'));
same('A first charge event while disabled still records the fee', 1.13,
    (float) InvoiceTransaction::where('transaction_id', 'pi_return')->value('fee'));
$warning = (object) ['id' => 'issfr_paused', 'charge' => 'ch_return', 'actionable' => true];
$before = count(notices());
$normal = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = fn () => throw new StripeFixtureError(500);
same('An unreadable charge defers the warning while disabled', 503,
    $gateway->webhook(eventRequest($warning, type: 'radar.early_fraud_warning.created'))->getStatusCode());
same('An unverified warning stays out of the staff inbox', $before, count(notices()));
$GLOBALS['stripeHandler'] = $normal;
$gateway->webhook(eventRequest($warning, type: 'radar.early_fraud_warning.created'));
same('A warning naming only the charge still reaches staff', $before + 1, count(notices()));
$s->dispute = (object) ['id' => 'du_paused', 'payment_intent' => 'pi_return', 'currency' => 'usd',
    'amount' => 2000, 'status' => 'needs_response'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
same('A new dispute on a recorded payment reaches staff while disabled', [$i->id], $gateway::openDisputes());
$s->dispute->status = 'won';
$s->dispute->balance_transactions = [disputeEntry(-2000), disputeEntry(2000)];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
same('The bank can still close the dispute while disabled', [], $gateway::openDisputes());

// Each release path must commit its evidence even if Paymenter refuses the consequent Paid write.
$failedReleases = [];
foreach (['webhook', 'outside-list', 'allocation'] as $releasePath) {
    [$i, $s] = $withPayment(6000, 100);
    if ($releasePath === 'outside-list') {
        $s->status = 'pending';
        $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 1000);
        $s->refunds['outside'] = (object) ['id' => 're_release', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 2000, 'status' => 'pending'];
        $gateway->webhook(eventRequest($s->refunds['outside'], type: 'refund.updated'));
        ExtensionHelper::addPayment($i, null, 50);
        $s->refunds['outside']->status = 'failed';
    } else {
        $s->dispute = (object) ['id' => 'du_release', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response'];
        if ($releasePath === 'allocation') {
            $s->intent->latest_charge->disputed = true;
            $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 2000);
        } else {
            $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
        }
        ExtensionHelper::addPayment($i, null, 40);
        $s->dispute->status = 'won';
        if ($releasePath === 'allocation') $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
    }
    check($i->fresh()->status === 'pending', 'Release fixture holds otherwise funded invoice: ' . $releasePath);
    $attempted = 0;
    beforeWrite('invoices', function ($values) use (&$attempted) {
        if (($values['status'] ?? null) !== 'paid') return;
        ++$attempted;
        throw new RuntimeException('Native Paid write refused');
    });
    try {
        if ($releasePath === 'webhook') $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
        else invoke($gateway, 'retryReceiptReturns');
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'Native Paid write refused') throw $e;
    } finally { beforeWrite('invoices', null); }
    check($attempted > 0, 'Release attempted native Paid write: ' . $releasePath);
    $observed = match ($releasePath) {
        'webhook' => $returns()['pi_return:stripe:dispute:du_release']['state'] === 'won',
        'outside-list' => $returns()['pi_return:stripe:refund:re_release']['state'] === 'failed',
        'allocation' => $status($i, 'share')['state'] === 'void',
    };
    if (!$observed || $i->fresh()->status !== 'pending') $failedReleases[] = $releasePath;
}
check(!$failedReleases, 'Paid refusal must preserve each committed observation: ' . implode(', ', $failedReleases));

// A refund fails while an older successful read of it is in flight: its failure event is applied before, or after, that read.
if (!getenv('PAY_PR95_CASE') || str_starts_with(getenv('PAY_PR95_CASE'), 'refund-failure')) {
    foreach (['before', 'after'] as $order) {
        if (getenv('PAY_PR95_CASE') && getenv('PAY_PR95_CASE') !== 'refund-failure-' . $order) continue;
        [$i, $s] = $setup();
        $s->status = 'pending';
        $deliver($s);
        current($s->refunds)->status = 'succeeded';
        $normal = $GLOBALS['stripeHandler'];
        $interleaved = false;
        $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $gateway, $s, $order, &$interleaved) {
            $answer = $normal($verb, $path, $data, $request);
            if (!$interleaved && $verb === 'get' && $path === '/refunds') {
                $interleaved = true;
                $answer = unserialize(serialize($answer));
                current($s->refunds)->status = 'failed';
                if ($order === 'before') $gateway->webhook(eventRequest(current($s->refunds), type: 'refund.failed'));
            }
            return $answer;
        };
        invoke($gateway, 'retryReceiptReturns');
        $GLOBALS['stripeHandler'] = $normal;
        check($interleaved && $status($i)['state'] === ($order === 'before' ? 'credited' : 'refunded'),
            'An older successful refund read cannot undo a failure applied before it, and completes the return when it is applied first');
        if ($order === 'after') $gateway->webhook(eventRequest(current($s->refunds), type: 'refund.failed'));
        invoke($gateway, 'retryReceiptReturns');
        invoke($gateway, 'retryReceiptReturns');
        check($status($i)['state'] === 'credited' && credits()['7:usd'] === 10.0 && count($s->posts) === 1
            && count(payments()) === 2 && moneyRows()['credits'] === ['7:usd' => 1],
            'A failure applied ' . $order . ' the older successful read restores the customer money exactly once without another refund');
    }
}
if (getenv('PAY_PR95_CASE')) return;

// The customer overpays and the confirmation is delivered twice.
[$i, $s] = $setup();
$before = $activations;
$deliver($s);
$deliver($s);
invoke($gateway, 'retryReceiptReturns');
check($i->fresh()->status === 'paid' && $activations === $before + 1, 'A funded excess settles the invoice exactly once');
$a = $status($i);
check($a['provider_created_at'] === 1793400000, 'Owned refund response supplies its provider creation date');
check($a['state'] === 'refunded' && $a['amount_minor'] === 1000 && count($s->refunds) === 1 && count($s->posts) === 1,
    'Duplicate success and scheduled retries return only the excess once');
check(payments()['810:pi_return']['amount'] === 20.0 && $refunded() === 10.0 && $i->fresh()->remaining === 0.0 && count(payments()) === 1
    && !credits() && count(notices()) === 1, 'Native receipt, return adjustment and customer notice remain distinct and deduplicated');
check(moneyRows() === ['payments' => ['810:pi_return' => 1], 'credits' => []],
    'Duplicate success stores one raw receipt row, its native confirmed refund and no credit row');
$r = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:failed:1', 1000);
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:failed:1', 1000);
check($r['state'] === 'refunded' && count($s->refunds) === 2, 'Domains and excess share one receipt budget and immutable allocations');
rejects(fn () => $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:failed:2', 1), 'HTTP 409');
rejects(fn () => $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:failed:1', 900), 'HTTP 409');
$gateway->withReceiptScope((int) $i->user_id, fn () => DB::table('ae_stripe_receipt_entries')->insert(['payment_intent_id'=>'pi_return','kind'=>'dispute','allocation_key'=>'stripe:dispute:synthetic_loss','state'=>'lost','amount_minor'=>1000,'updated_at'=>1]));
check(method_exists($gateway, 'receiptLedgerProjection') && method_exists($gateway, 'receiptReversalProjection'), 'Gateway offers plain receipt reads');
$lockedAt = count(lockLog());
$ledger = DB::transaction(fn () => $gateway->receiptLedger($i));
check(in_array('ae_stripe_receipt_entries', array_slice(lockLog(), $lockedAt), true), 'The locked ledger read retains receipt locks');
$reversals = $gateway->receiptReversalProjection($i, 'pi_return');
$plainAt = count(lockLog());
check([DB::transaction(fn () => $gateway->receiptLedgerProjection($i)), $gateway->receiptReversalProjection($i, 'pi_return')] === [$ledger, $reversals]
    && count(lockLog()) === $plainAt, 'Projection preserves the ledger and reversal review without locks inside a transaction');


// Staff need to reconcile an excess payment after an unreadable refund response.
[$i, $s] = $setup();
$normal = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $s) {
    $answer = $normal($verb, $path, $data, $request);
    return $verb === 'post' && $path === '/refunds' && count($s->posts) === 1 ? null : $answer;
};
$deliver($s);
$GLOBALS['stripeHandler'] = $normal;
check($status($i)['state'] === 'reserved' && count($s->posts) === 1 && !credits() && count(payments()) === 1,
    'A non-object refund response stops the send pass and leaves the return due');

// The customer has overpaid and Stripe's refund response is lost.
[$i, $s] = $setup();
$s->lose = true;
$deliver($s);
check($status($i)['state'] === 'reserved' && count($s->refunds) === 1 && !credits() && !notices(), 'A lost refund response waits for the next read and cannot create spendable credit');
$setReturn('pi_return:excess', ['sent_at' => time() - 3 * 86400]);
invoke($gateway, 'retryReceiptReturns');
$deliver($s);
check($status($i)['state'] === 'refunded' && count($s->posts) === 1 && count($s->refunds) === 1, 'Refund metadata recovers a lost response even after key expiry without another send');

// The first refund request never reaches Stripe.
[$i, $s] = $setup();
$s->drop = true;
$deliver($s);
$key = $status($i)['key'];
$s->drop = false;
invoke($gateway, 'retryReceiptReturns');
check($status($i)['state'] === 'refunded' && count($s->posts) === 2 && $s->posts[0][0] === $key && $s->posts[1][0] === $key,
    'An unsent refund retries the exact payment, amount and idempotency key');

// Staff must resolve a refund whose delivery is still unknown after the key expires.
[$i, $s] = $setup();
$s->drop = true;
$deliver($s);
$setReturn('pi_return:excess', ['sent_at' => time() - 86400]);
$s->drop = false;
invoke($gateway, 'retryReceiptReturns');
check($status($i)['state'] === 'review' && count($s->posts) === 1 && !credits(), 'An expired unknown send stops with a resolution path instead of a duplicate refund or credit');

// The customer's pending refund eventually fails.
[$i, $s] = $setup();
$s->status = 'pending';
$deliver($s);
invoke($gateway, 'retryReceiptReturns');
check($status($i)['state'] === 'pending' && !credits() && count($s->posts) === 1, 'A pending refund never becomes account credit');
current($s->refunds)->status = 'failed';
current($s->refunds)->created = 1793489520;
invoke($gateway, 'retryReceiptReturns');
$deliver($s);
check($status($i)['state'] === 'credited' && credits()['7:usd'] === 10.0 && count($s->posts) === 1,
    'A proven failed refund becomes account credit exactly once');
check($status($i)['provider_created_at'] === 1793400000, 'A later failed refund response cannot move the stored creation date');

foreach (['succeeded', 'failed'] as $remoteStatus) {
    [$i, $s] = $setup();
    $s->status = $remoteStatus;
    beforeWrite('ae_stripe_receipt_entries', function ($a) {
        if (!in_array($a['state'] ?? '', ['refunded', 'credited'], true)) return;
        beforeWrite('ae_stripe_receipt_entries', null);
        throw new RuntimeException('Commit interrupted after remote refund');
    });
    $deliver($s);
    check($status($i)['state'] === 'review' && !credits() && count(payments()) === 1,
        'Interrupted local settlement rolls back credit and the return adjustment');
    check(moneyRows() === ['payments' => ['810:pi_return' => 1], 'credits' => []],
        'Rollback leaves only the raw receipt row and no credit row');
    $marker = $returns()['pi_return:excess']['sent_at'];
    check($marker !== null && $marker === $s->marker && count($s->posts) === 1,
        'Interrupted settlement keeps the exact first-send marker committed before the ' . $remoteStatus . ' refund');
    // A fixed older marker cannot match a rewrite made in the same second.
    $setReturn('pi_return:excess', ['sent_at' => $marker = $marker - 60]);
    invoke($gateway, 'retryReceiptReturns');
    $deliver($s);
    check(count($s->posts) === 1 && count(payments()) === ($remoteStatus === 'failed' ? 2 : 1)
        && $refunded() === ($remoteStatus === 'failed' ? 0.0 : 10.0)
        && ($remoteStatus === 'failed' ? credits()['7:usd'] === 10.0 : !credits()),
        'Recovery reconciles the remote outcome after local rollback and completes only once');
    check(moneyRows() === ['payments' => (['810:pi_return' => 1] + ($remoteStatus === 'failed' ? ['810:' . $status($i)['key'] => 1] : [])),
        'credits' => $remoteStatus === 'failed' ? ['7:usd' => 1] : []],
        'Recovery adds one raw adjustment row and at most one credit row');
    check($returns()['pi_return:excess']['sent_at'] === $marker, 'Recovery keeps the first-send marker unchanged');
}

foreach (['succeeded', 'failed'] as $remoteStatus) {
    [$i, $s] = $setup();
    $s->status = $remoteStatus;
    beforeWrite('ae_stripe_receipt_entries', function ($a) {
        if (!in_array($a['state'] ?? '', ['refunded', 'credited'], true)) return;
        beforeWrite('ae_stripe_receipt_entries', null);
        afterNextCommit(fn () => throw new PDOException('Lost commit acknowledgement'));
    });
    $deliver($s);
    invoke($gateway, 'retryReceiptReturns');
    $deliver($s);
    check($status($i)['state'] === ($remoteStatus === 'failed' ? 'credited' : 'refunded')
        && count($s->posts) === 1 && count(payments()) === ($remoteStatus === 'failed' ? 2 : 1)
        && $refunded() === ($remoteStatus === 'failed' ? 0.0 : 10.0)
        && ($remoteStatus === 'failed' ? credits()['7:usd'] === 10.0 : !credits()),
        'A lost commit acknowledgement preserves a completed return instead of crediting it twice');
    check(moneyRows() === ['payments' => (['810:pi_return' => 1] + ($remoteStatus === 'failed' ? ['810:' . $status($i)['key'] => 1] : [])),
        'credits' => $remoteStatus === 'failed' ? ['7:usd' => 1] : []],
        'A lost commit acknowledgement stores one raw adjustment row and at most one credit row');
}

[$i, $s] = $setup();
$s->intent->latest_charge->disputed = true;
$deliver($s);
invoke($gateway, 'retryReceiptReturns');
check($status($i)['state'] === 'review' && !$s->posts && !credits() && count(notices()) === 2,
    'A disputed receipt surfaces the invoice and Stripe path without refunding or crediting it');

[$i, $s] = $setup();
$s->refunds['external'] = (object) ['id' => 're_external', 'amount' => 1000];
$deliver($s);
check($status($i)['state'] === 'review' && !$s->posts && !credits(), 'Unallocated external returns cannot cause duplicate reimbursement');

require __DIR__ . '/receipt-return-recovery-outside.php';
require __DIR__ . '/receipt-return-recovery-allocations.php';
// A sibling finishes while the first worker is reading Stripe, after its snapshot was taken.
[$i, $s] = $withPayment(2000, 20);
$normal = $GLOBALS['stripeHandler']; $interleaved = false;
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $gateway, $i, &$interleaved) {
    if (!$interleaved && $verb === 'get' && $path === '/refunds') {
        $interleaved = true;
        $sibling = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:sibling', 1000);
        check($sibling['state'] === 'refunded', 'Sibling refund commits before the first worker lists refunds');
    }
    return $normal($verb, $path, $data, $request);
};
$a = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:first', 1000);
$GLOBALS['stripeHandler'] = $normal;
check($interleaved && $a['state'] === 'refunded' && count($s->posts) === 2 && !credits()
    && !$gateway->receiptReversalProjection($i, 'pi_return'), 'Locked current ownership permits both legitimate sibling returns');

[$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
// Deliberately corrupt the binding outside database constraints to exercise recovery.
Schema::withoutForeignKeyConstraints(fn () => DB::table('invoices')->where('id', $i->id)->update(['currency_code' => 'EUR'])); $i->refresh();
current($s->refunds)->status = 'failed'; invoke($gateway, 'retryReceiptReturns');
check($status($i)['state'] === 'review' && !credits() && count(payments()) === 1,
    'A changed native currency cannot credit or adjust the wrong currency');

[$i, $s] = $setup();
$normal = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = fn ($verb, $path, $data, $request) => $path === '/refunds' ? (object) ['data' => [], 'has_more' => true] : $normal($verb, $path, $data, $request);
$deliver($s);
check($status($i)['state'] === 'review' && $status($i)['sent_at'] === null && !$s->posts && !credits(),
    'Incomplete history cannot start the replay timer, send money or create credit');
$GLOBALS['stripeHandler'] = $normal; invoke($gateway, 'retryReceiptReturns');
check($status($i)['state'] === 'refunded' && count($s->posts) === 1, 'Restoring readable history automatically returns the reserved excess');
// A list still unfinished after ten pages. It shows only another return of ours: an outside refund would hold the send by itself.
[$i, $s] = $withPayment(2000, 20); $gateway->allocateReceiptReturn($i, 'pi_return', 'first', 500);
$normal = $GLOBALS['stripeHandler']; $pages = 0;
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $s, &$pages) {
    if ($verb !== 'get' || $path !== '/refunds') return $normal($verb, $path, $data, $request);
    return (object) ['data' => [(object) (['id' => 're_page_' . ++$pages] + (array) current($s->refunds))], 'has_more' => true];
};
$a = $gateway->allocateReceiptReturn($i, 'pi_return', 'second', 500);
check($pages === 10 && $a['state'] === 'review' && $a['sent_at'] === null && count($s->posts) === 1 && !credits(),
    'A refund list longer than ten pages stops the send');
$GLOBALS['stripeHandler'] = $normal;

[$i, $s] = $setup(); $inboxDown(); $deliver($s); $inboxUp();
invoke($gateway, 'retryReceiptReturns');
$gateway->retryChargeAttempts();
check($status($i)['state'] === 'refunded' && count($s->posts) === 1 && count(notices()) === 1,
    'Notification failure retries the notice without repeating the completed return');

[$i, $s] = $setup(); $s->status = 'failed'; $inboxDown(); $deliver($s); $inboxUp();
// The invoice row is unavailable to the sweep, then restored with the same identity.
$invoiceRow = (array) DB::table('invoices')->where('id', $i->id)->first();
Schema::disableForeignKeyConstraints(); DB::table('invoices')->where('id', $i->id)->delete();
invoke($gateway, 'retryReceiptReturns');
$held = $returns()['pi_return:excess'];
DB::table('invoices')->insert($invoiceRow); Schema::enableForeignKeyConstraints();
$deliver($s); invoke($gateway, 'retryReceiptReturns'); $gateway->retryChargeAttempts();
check(credits()['7:usd'] === 10.0 && $held['state'] === 'credited' && $held['due_at'] === null
    && $status($i)['state'] === 'credited' && count($s->posts) === 1 && count(notices()) === 1,
    'An unavailable invoice cannot erase completed credit or add it twice when its binding is restored');

foreach (['succeeded', 'failed'] as $later) {
    [$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
    current($s->refunds)->status = $later; $inboxDown();
    invoke($gateway, 'retryReceiptReturns'); $inboxUp();
    invoke($gateway, 'retryReceiptReturns');
    $gateway->retryChargeAttempts();
    $sent = notices();
    check(count($sent) === 2 && DB::table('ae_stripe_outbox')->where('source', current($s->refunds)->id)->where('state', 'sent')
        ->where('kind', 'ae_stripe_receipt_return:' . ($later === 'failed' ? 'credited' : 'refunded') . ':customer')->exists(),
        'A pending notice cannot hide a completion notice after settlement crashes; sweep alone recovers it');
}

[$i, $s] = $setup(); $deliver($s);
check(!array_filter($owner->properties()->pluck('key')->all(), fn ($key) => str_starts_with($key, 'ae_stripe_receipt_')),
    'Native customer profile properties contain no receipt history or return reasons');
$firstKey = $status($i)['key']; current($s->refunds)->status = 'failed';
$failed = clone current($s->refunds);
$gateway->webhook(eventRequest($failed, type: 'refund.failed'));
$gateway->webhook(eventRequest($failed, type: 'refund.failed'));
$gateway->webhook(eventRequest($failed, type: 'refund.updated'));
$a = $status($i);
check($a['state'] === 'credited' && $a['key'] === $firstKey && credits()['7:usd'] === 10.0
    && count($s->posts) === 1 && count(payments()) === 2 && count(notices()) === 2,
    'An already-notified successful refund can later fail and become credit once, with the same adjustment');
check(payments()['810:' . $firstKey]['is_credit_transaction'] && $refunded() === 0.0 && $i->fresh()->remaining === 0.0, 'Credit fallback posts a keyed credit transfer');
$owner->properties()->updateOrCreate(['key' => 'ae_stripe_receipt_pi_return'], ['value' => json_encode(['allocations' => ['excess' => ['state' => 'pending']]])]);
invoke($gateway, 'retryReceiptReturns'); $deliver($s);
check(credits()['7:usd'] === 10.0 && count($s->posts) === 1,
    'A stale stock-admin property write cannot overwrite the authoritative credit-once row');
$owner->properties()->where('key', 'ae_stripe_receipt_pi_return')->delete();
$cash = fn () => (float) DB::table('invoice_transactions')->where('status', 'succeeded')->where('is_credit_transaction', false)->selectRaw('SUM(amount - refunded_amount) as cash')->value('cash');
check($cash() === 20.0, 'Credit fallback preserves all cash received in native revenue');
$next = nativeInvoice(811, 10);
DB::transaction(fn () => ExtensionHelper::addPayment($next, null, 10.0, null, 'credit_spend', isCreditTransaction: true));
check($cash() === 20.0, 'Later account-credit spending does not double-count cash revenue');

[$i, $s] = $setup(); $deliver($s);
check($refunded() === 10.0 && count(payments()) === 1 && $cash() === 10.0, 'A cash refund is recorded on the original receipt and lowers cash revenue');
current($s->refunds)->status = 'failed'; current($s->refunds)->failure_reason = 'charge_for_pending_refund_disputed';
$gateway->webhook(eventRequest(current($s->refunds), type: 'refund.failed'));
invoke($gateway, 'retryReceiptReturns');
check($status($i)['state'] === 'review' && !credits() && count(payments()) === 1 && $refunded() === 0.0,
    'A later disputed refund is held and surfaced without credit or a second adjustment');
same('A refund Stripe failed is no longer on its way, and staff still review it', [[], [$i->id]], [$gateway::pendingRefundInvoices(), $gateway::refundReviews()]);

[$i, $s] = $setup(); $i->update(['status' => 'cancelled']); $s->status = 'pending';
$before = $activations;
$deliver($s); $i->update(['status' => 'pending']); $deliver($s);
check(count(payments()) === 1 && $refunded() === 0.0 && $i->refresh()->status === 'pending' && $activations === $before,
    'Reopening an invoice cannot spend a closed receipt already reserved for a whole return');
current($s->refunds)->status = 'succeeded'; invoke($gateway, 'retryReceiptReturns'); $deliver($s);
check($status($i)['state'] === 'refunded' && count($s->posts) === 1 && count(payments()) === 1
    && $net() === 0.0 && $i->refresh()->status === 'pending'
    && $activations === $before, 'A reopened invoice retains one whole return without paid processing');

foreach (['succeeded', 'failed'] as $outcome) {
    [$i, $s] = $setup(); $i->update(['status' => 'cancelled']); $s->status = 'pending';
    $before = $activations;
    $deliver($s); $deliver($s);
    check($status($i)['amount_minor'] === 2000 && $status($i)['state'] === 'pending' && count(payments()) === 1 && $refunded() === 0.0
        && !credits() && $i->refresh()->status === 'cancelled', 'Closed-invoice gross receipt is recorded while its full return is pending');
    current($s->refunds)->status = $outcome; invoke($gateway, 'retryReceiptReturns'); $deliver($s); $gateway->retryChargeAttempts();
    check($status($i)['state'] === ($outcome === 'failed' ? 'credited' : 'refunded') && $net() === 0.0 && $i->fresh()->remaining === 0.0
        && count(payments()) === ($outcome === 'failed' ? 2 : 1) && count($s->posts) === 1 && $i->refresh()->status === 'cancelled'
        && $activations === $before, 'Whole closed-invoice receipt returns once without native paid events, activation or Domains late-money funding');
    check($outcome === 'failed' ? credits()['7:usd'] === 20.0 : !credits(), 'Closed receipt fallback credits only a proved failed refund');
}

// Who is told about a return runs last, on the same fixture.
require __DIR__ . '/receipt-return-notices.php';
