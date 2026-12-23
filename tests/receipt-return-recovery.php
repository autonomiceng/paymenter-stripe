<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: runs on tests/native-app.php (real Paymenter models, listeners and SQLite).
use App\Helpers\ExtensionHelper;
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction, Notification};
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{DB, Schema};

require __DIR__ . '/Support/receipt-return-fixture.php';

// Each release path must commit its evidence even if Paymenter refuses the consequent Paid write.
$failedReleases = [];
foreach (['webhook', 'outside-list', 'allocation'] as $releasePath) {
    [$i, $s] = $setup(6000, 100); $deliver($s);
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

// Staff refund a closed-invoice receipt in Stripe while its return waits for a retry.
$heldClosedReturn = function () use ($setup, $deliver) {
    [$i, $s] = $setup();
    $i->update(['status' => 'cancelled']);
    $normal = $GLOBALS['stripeHandler'];
    $GLOBALS['stripeHandler'] = fn ($verb, $path, $data, $request) => $path === '/refunds'
        ? throw new StripeFixtureError(503) : $normal($verb, $path, $data, $request);
    $deliver($s);
    $GLOBALS['stripeHandler'] = $normal;
    return [$i, $s];
};
$outsideRefund = function ($s, $id, $amount) use ($gateway) {
    $s->refunds[$id] = (object) ['id' => $id, 'payment_intent' => 'pi_return', 'charge' => 'ch_return', 'currency' => 'usd',
        'amount' => $amount, 'status' => 'succeeded', 'metadata' => (object) [], 'created' => 1793400000];
    $s->intent->latest_charge->amount_refunded = $amount;
    $gateway->webhook(eventRequest($s->refunds[$id], type: 'refund.created'));
    invoke($gateway, 'retryReceiptReturns');
};
[$i, $s] = $heldClosedReturn(); $outsideRefund($s, 're_whole', 2000);
$a = $status($i);
check($a['state'] === 'refunded' && $a['refund_id'] === 're_whole' && $a['sent_at'] === null && !$s->posts && !credits()
    && count(payments()) === 1 && $net() === 0.0 && $i->refresh()->status === 'cancelled'
    && $returns()['pi_return:excess']['due_at'] === null && !$gateway->receiptReversalProjection($i, 'pi_return')[0]['needs_review'],
    'One Stripe refund of the whole closed receipt completes its return and native pair without a send');
$s->refunds['re_whole']->status = 'failed'; $s->intent->latest_charge->amount_refunded = 0;
$gateway->webhook(eventRequest($s->refunds['re_whole'], type: 'refund.failed'));
check($status($i)['state'] === 'review' && $returns()['pi_return:excess']['due_at'] !== null && !$s->posts && !credits(),
    'A later failure of that refund reopens the return without a send or credit');
[$i, $s] = $heldClosedReturn(); $outsideRefund($s, 're_whole', 2000);
$posted = payments();
$s->refunds['re_whole']->status = 'failed'; // The failure event has not arrived yet.
$s->refunds['re_second'] = (object) (['id' => 're_second', 'status' => 'succeeded'] + (array) $s->refunds['re_whole']);
beforeWrite('ae_stripe_receipt_entries', function ($values) {
    if (($values['state'] ?? null) !== 'review') return;
    beforeWrite('ae_stripe_receipt_entries', null);
    beforeLock('invoices', fn () => throw new RuntimeException('Held return processor deferred'));
});
$gateway->webhook(eventRequest($s->refunds['re_second'], type: 'refund.created'));
beforeWrite('ae_stripe_receipt_entries', null);
check($status($i)['state'] === 'review' && $returns()['pi_return:excess']['due_at'] !== null
    && payments() === $posted && !$s->posts && !credits(),
    'Recording another outside refund reopens a completed return immediately without moving money');

// That refund fails while a retry matches it: the failure is recorded before (by a webhook, or by another retry that
// lists it), or after, the retry settles (by a webhook, or by a retry that listed it before that settlement, alone or
// after the failure's webhook). Last, the failure stays unseen while a second refund is recorded.
foreach (['before', 'listed', 'after', 'listed after', 'listed after its webhook', 'second'] as $order) {
    [$i, $s] = $heldClosedReturn(); $normal = $GLOBALS['stripeHandler']; $interleaved = false;
    $s->refunds['re_late'] = (object) ['id' => 're_late', 'payment_intent' => 'pi_return', 'charge' => 'ch_return', 'currency' => 'usd',
        'amount' => 2000, 'status' => 'succeeded', 'metadata' => (object) [], 'created' => 1793400000];
    $s->intent->latest_charge->amount_refunded = 2000;
    $fail = function () use ($s) { $s->refunds['re_late']->status = 'failed'; $s->intent->latest_charge->amount_refunded = 0; };
    $listedAfter = str_starts_with($order, 'listed after');
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $gateway, $s, $order, $fail, $listedAfter, &$interleaved) {
        $answer = $normal($verb, $path, $data, $request);
        if (!$interleaved && $listedAfter && $verb === 'get' && $path === '/refunds') {
            // Another retry that read the refund as succeeded settles first; this retry's list shows the failure.
            $interleaved = true; invoke($gateway, 'retryReceiptReturns'); $fail();
            // As above, defer the failure's processor to see what the observation commit itself changed.
            beforeWrite('ae_stripe_receipt_entries', function ($values) {
                if (($values['state'] ?? null) !== 'review') return;
                beforeWrite('ae_stripe_receipt_entries', null);
                beforeLock('invoices', fn () => throw new RuntimeException('Failure processor deferred'));
            });
            if ($order !== 'listed after') $gateway->webhook(eventRequest($s->refunds['re_late'], type: 'refund.failed'));
        } elseif (!$interleaved && $order !== 'after' && $verb === 'get' && $path === '/refunds') {
            // The retry has read the refund as succeeded; the failure commits before its settlement lock.
            $interleaved = true; $answer = unserialize(serialize($answer)); $fail();
            if ($order === 'listed') invoke($gateway, 'retryReceiptReturns');
            elseif ($order === 'before') $gateway->webhook(eventRequest($s->refunds['re_late'], type: 'refund.failed'));
            else {
                $s->refunds['re_second'] = (object) (['id' => 're_second', 'status' => 'succeeded'] + (array) $s->refunds['re_late']);
                $s->intent->latest_charge->amount_refunded = 2000;
                $gateway->webhook(eventRequest($s->refunds['re_second'], type: 'refund.created'));
            }
        } elseif (!$interleaved && $order === 'after' && $path === '/refunds/re_late') {
            // The failure event has missed the unmatched ID; the retry settles before the failure is recorded.
            $interleaved = true; invoke($gateway, 'retryReceiptReturns'); $fail(); $answer = $s->refunds['re_late'];
        }
        return $answer;
    };
    if ($order !== 'after') invoke($gateway, 'retryReceiptReturns');
    else $gateway->webhook(eventRequest((object) (['status' => 'failed'] + (array) $s->refunds['re_late']), type: 'refund.failed'));
    $GLOBALS['stripeHandler'] = $normal;
    check($interleaved && $status($i)['state'] === 'review' && $returns()['pi_return:excess']['due_at'] !== null && !$s->posts && !credits()
        && count(payments()) === 1
        && (!$listedAfter || $returns()['pi_return:stripe:refund:re_late']['state'] === 'failed'),
        'A matched refund that fails ' . ([
            'listed' => 'before the retry settles, seen only in a refund list,', 'listed after' => 'after the retry settles, seen only in a refund list,',
            'listed after its webhook' => 'after the retry settles, seen by its webhook and then in a refund list,',
            'second' => 'unseen while a second refund is recorded',
        ][$order] ?? $order . ' the retry settles') . ' leaves the return due and in review without a send or credit');
}
// A retry commits its send reservation; before it sends, a whole Stripe refund is matched and then fails, or has failed
// and only another retry's refund list shows it, or another retry lists it, rolls back its settlement and it then fails.
foreach (['matched', 'listed', 'interrupted'] as $seen) {
    [$i, $s] = $setup(); $i->update(['status' => 'cancelled']); $interleaved = false;
    beforeWrite('ae_stripe_receipt_entries', function ($a) use ($gateway, $s, $outsideRefund, $seen, &$interleaved) {
        if ($interleaved || empty($a['sent_at'])) return;
        $interleaved = true;
        afterNextCommit(function () use ($gateway, $s, $outsideRefund, $seen) {
            if ($seen === 'matched') $outsideRefund($s, 're_stale', 2000);
            else $s->refunds['re_stale'] = (object) ['id' => 're_stale', 'payment_intent' => 'pi_return', 'charge' => 'ch_return',
                'currency' => 'usd', 'amount' => 2000, 'metadata' => (object) [], 'status' => 'succeeded'];
            if ($seen === 'interrupted') {
                $s->intent->latest_charge->amount_refunded = 2000;
                // The one-shot settlement write fault above, on the allocation only.
                beforeWrite('ae_stripe_receipt_entries', function ($a) {
                    if (($a['kind'] ?? null) !== 'allocation' || ($a['state'] ?? null) !== 'refunded') return;
                    beforeWrite('ae_stripe_receipt_entries', null);
                    throw new RuntimeException('Commit interrupted after remote refund');
                });
                invoke($gateway, 'retryReceiptReturns');
            }
            $s->refunds['re_stale']->status = 'failed'; $s->intent->latest_charge->amount_refunded = 0;
            if ($seen === 'matched') $gateway->webhook(eventRequest($s->refunds['re_stale'], type: 'refund.failed'));
            elseif ($seen === 'listed') invoke($gateway, 'retryReceiptReturns');
        });
    });
    $deliver($s); beforeWrite('ae_stripe_receipt_entries', null);
    check($interleaved && $status($i)['state'] === 'review' && $returns()['pi_return:excess']['due_at'] !== null && !$s->posts && !credits()
        && isset($returns()['pi_return:stripe:refund:re_stale']) && count(payments()) === 1 && $refunded() === ($seen === 'interrupted' ? 20.0 : 0.0),
        'A send reserved before an outside refund is ' . ($seen === 'interrupted' ? 'listed by a retry whose settlement rolls back' : $seen)
        . ' is never sent, even after that refund fails');
}

[$i, $s] = $heldClosedReturn(); $outsideRefund($s, 're_partial', 500);
$a = $status($i);
check($a['state'] === 'review' && str_contains($a['reason'], 're_partial') && $returns()['pi_return:excess']['due_at'] !== null
    && !$s->posts && !credits() && count(payments()) === 1 && $refunded() === 5.0, 'A partial outside refund posts only the confirmed cash, holding the rest');

// The pending return fails on a dispute that is later won; staff then refund the receipt in Stripe.
[$i, $s] = $setup(); $i->update(['status' => 'cancelled']); $s->status = 'pending'; $deliver($s);
current($s->refunds)->status = 'failed'; current($s->refunds)->failure_reason = 'charge_for_pending_refund_disputed';
$s->intent->latest_charge->disputed = true;
$s->dispute = (object) ['id' => 'dp_won', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => 'won'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
$gateway->webhook(eventRequest(current($s->refunds), type: 'refund.failed'));
check($status($i)['state'] === 'review' && !credits() && count(payments()) === 1 && $refunded() === 0.0, 'A won dispute alone does not credit or refund the receipt');
$outsideRefund($s, 're_after_win', 2000);
$a = $status($i);
check($a['state'] === 'refunded' && $a['refund_id'] === 're_after_win' && count($s->posts) === 1 && !credits()
    && count(payments()) === 1 && $net() === 0.0,
    'After a won dispute, one Stripe refund of the whole receipt completes the refused return');

// A caller that waives a line before returning its money keeps one credit note. Native manual actions cannot alter owned receipts.
[$i, $s] = $setup(10000, 100); $deliver($s);
$waiver = $i->adjustmentNotes()->create(['type' => 'credit', 'amount' => -30]);
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:waive', 3000);
$payment = InvoiceTransaction::where('transaction_id', 'pi_return')->sole();
check($i->fresh()->total === 70.0 && $i->fresh()->remaining === 0.0 && $refunded() === 30.0 && $i->adjustmentNotes()->count() === 1
    && $i->fresh()->status === 'paid' && !$gateway->supportsRefunds(),
    'One waiver and one confirmed refund close the live share without a second note, and native gateway refund stays disabled');
rejects(fn () => ExtensionHelper::refundLocally($payment, 1), 'HTTP 403');
try { ExtensionHelper::refund($payment, 1); throw new LogicException('Gateway refund accepted'); }
catch (RuntimeException) { check($refunded() === 30.0 && count($s->posts) === 1, 'Native gateway refund fails without changing the receipt'); }
$permissions = $staffRole->permissions;
$staffRole->update(['permissions' => [...$permissions, 'admin.invoice_transactions.update', 'admin.invoice_transactions.delete']]);
$panel = Filament\Facades\Filament::getCurrentPanel();
Filament\Facades\Filament::setCurrentPanel('admin');
$other = ExtensionHelper::addPayment(nativeInvoice(812, 1), null, 1, null, 'manual');
$gate = Illuminate\Support\Facades\Gate::forUser($staff->fresh());
check($gate->allows('update', $other) && $gate->allows('delete', $other)
    && $gate->denies('update', $payment), 'Unmanaged invoices retain native transaction authorization');
Filament\Facades\Filament::setCurrentPanel($panel);
$staffRole->update(['permissions' => $permissions]);
$calls = count($GLOBALS['stripeCalls']);
try { $gateway->pay($i, 30); throw new LogicException('Paid invoice was chargeable'); }
catch (App\Exceptions\DisplayException) { check(count($GLOBALS['stripeCalls']) === $calls, 'A paid invoice cannot start another payment'); }
$waiver->update(['status' => 'voided']);
$waiver->delete();
check($i->fresh()->total === 100.0 && $refunded() === 30.0, 'Native note changes do not change the cash record');

[$i, $s] = $setup(4000, 100); $deliver($s); $outsideRefund($s, 're_partial', 1000);
invoke($gateway, 'withPaymentLock', $i, fn ($user, $current) => $current->adjustmentNotes()->create(['type' => 'credit', 'amount' => -15]));
$balance = invoke($gateway, 'withPaymentLock', $i, fn ($user, $current) => invoke($gateway, 'paymentBalance', $current));
check($i->fresh()->remaining === 55.0 && $balance === 5500 && $i->fresh()->status === 'pending',
    'Checkout quotes current native bill less note and net receipt');

// A cancellation waives the bill once, while confirmed outside return clears just its partial deposit.
[$i, $s] = $setup(4000, 100); $deliver($s);
$i->refresh()->update(['status' => 'cancelled']);
$outsideRefund($s, 're_deposit', 4000);
check($i->fresh()->total === 0.0 && $i->fresh()->remaining === 0.0 && $refunded() === 40.0
    && count(payments()) === 1 && $i->adjustmentNotes()->count() === 1, 'Cancelled deposit refund clears native balance without a second credit note');

// Reversal evidence ends only a caller allocation that has never been sent.
foreach (['lost', 'won', 'open', 'foreign'] as $reversal) {
    foreach ([false, true] as $sent) {
        [$i, $s] = $setup(2000, 20); $deliver($s);
        $key = 'domains:void';
        if ($sent) {
            $s->drop = true;
            $gateway->allocateReceiptReturn($i, 'pi_return', $key, 2000);
            $marker = $status($i, $key)['sent_at'];
            check($marker !== null, 'An uncertain send has a committed marker');
        }
        if ($reversal === 'foreign') {
            $s->refunds['external'] = (object) ['id' => 're_external', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100, 'status' => 'succeeded'];
            $event = eventRequest($s->refunds['external'], type: 'refund.created');
        } else {
            $s->dispute = (object) ['id' => 'dp_return', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100,
                'status' => $reversal === 'open' ? 'needs_response' : $reversal];
            $s->intent->latest_charge->disputed = true;
            $event = eventRequest($s->dispute, type: 'charge.dispute.updated');
        }
        $a = $gateway->allocateReceiptReturn($i, 'pi_return', $key, 2000);
        check($a['state'] === ($reversal === 'foreign' && !$sent ? 'void' : 'review') && ($returns()['pi_return:' . $key]['due_at'] === null) === ($a['state'] === 'void')
            && count($gateway->receiptReversalProjection($i, 'pi_return')) === (int) ($reversal === 'foreign') && count($s->posts) === (int) $sent && !credits(),
            'Remote-only ' . $reversal . ' holds the reservation until it is recorded; a refund list records a foreign refund like its webhook');
        $gateway->webhook($event);
        if (in_array($reversal, ['lost', 'open'], true)) $s->intent->latest_charge->disputed = false;
        invoke($gateway, 'retryReceiptReturns');
        $a = $status($i, $key);
        $observations = $gateway->receiptReversalProjection($i, 'pi_return');
        check(count($observations) === 1 && $observations[0]['status'] === ($reversal === 'foreign' ? 'refunded' : $reversal)
            && $observations[0]['amount_minor'] === 100, 'The caller sees the recorded reversal when reading the return outcome');
        check($a['state'] === ($sent ? 'review' : 'void') && $a['sent_at'] === ($sent ? $marker : null)
            && count($s->posts) === (int) $sent && !credits() && count(payments()) === ($reversal === 'lost' ? 2 : 1), 'Reversal ' . $reversal . ' voids only an unsent caller allocation');
        if ($sent) continue;
        $calls = count($GLOBALS['stripeCalls']);
        invoke($gateway, 'retryReceiptReturns');
        check($gateway->allocateReceiptReturn($i, 'pi_return', $key, 2000) === $a && count($GLOBALS['stripeCalls']) === $calls
            && $returns()['pi_return:' . $key]['due_at'] === null, 'Void is terminal across sweep, status and same-key allocation');
        $replacement = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:replacement', 2000);
        check($replacement['state'] === 'void' && !$s->posts && !credits(), 'Void releases the full reserved capacity without moving money');
    }
}

// A recorded reversal is not proof of a different, as-yet-unrecorded reversal.
[$i, $s] = $setup(2000, 20); $deliver($s);
foreach (['first', 'second'] as $suffix) {
    $s->refunds[$suffix] = (object) ['id' => 're_' . $suffix, 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100, 'status' => 'succeeded'];
}
$gateway->webhook(eventRequest($s->refunds['first'], type: 'refund.created'));
$s->intent->latest_charge->disputed = true;
$s->dispute = (object) ['id' => 'dp_return', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100, 'status' => 'needs_response'];
$key = 'domains:multiple-reversals';
$a = $gateway->allocateReceiptReturn($i, 'pi_return', $key, 2000);
check($a['state'] === 'review' && $returns()['pi_return:' . $key]['due_at'] !== null && !$s->posts && !credits()
    && count($gateway->receiptReversalProjection($i, 'pi_return')) === 2, 'Recorded refunds, one recorded from the refund list, cannot stand in for an unrecorded dispute');
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
invoke($gateway, 'retryReceiptReturns');
check($status($i, $key)['state'] === 'void' && count($gateway->receiptReversalProjection($i, 'pi_return')) === 3 && !$s->posts && !credits(),
    'Void leaves all the recorded reversals visible to the caller');

// A sibling finishes while the first worker is reading Stripe, after its snapshot was taken.
[$i, $s] = $setup(2000, 20); $deliver($s);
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

$returnAudits = fn () => array_filter(audits(), fn ($audit) => $audit['event'] === 'ae_stripe_receipt_return');
// Who was told that Stripe refused the key: one entry per delivered gateway notice.
$accessNotices = fn () => DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_access_refused:staff')->where('state', 'sent')->pluck('recipient_id')->all();
foreach ([401, 429, 503] as $outageStatus) {
    [$i, $s] = $setup(); $normal = $GLOBALS['stripeHandler'];
    $customerNotices = fn () => array_filter(notices(), fn ($n) => $n['user_id'] === $i->user_id);
    $GLOBALS['stripeHandler'] = fn ($verb, $path, $data, $request) => $path === '/refunds'
        ? throw new StripeFixtureError($outageStatus) : $normal($verb, $path, $data, $request);
    $deliver($s); invoke($gateway, 'retryReceiptReturns'); invoke($gateway, 'retryReceiptReturns');
    // Only a refused key tells staff, once, on the gateway notice.
    $access = $outageStatus === 401 ? [99] : [];
    same('HTTP ' . $outageStatus . ': the return stays due with nobody told about it', ['reserved', true, $access, count($access), 0],
        [$status($i)['state'], $returns()['pi_return:excess']['due_at'] !== null, $accessNotices(), count(notices()), count($returnAudits())]);
    $setReturn('pi_return:excess', ['updated_at' => time() - 86400]);
    invoke($gateway, 'retryReceiptReturns');
    $a = $status($i);
    check($a['state'] === 'review' && $returns()['pi_return:excess']['due_at'] !== null && !$customerNotices()
        && count($returnAudits()) === 1 && count(notices()) === count($access) + 1 && notices()[count($access)]['user_id'] === 99,
        'HTTP ' . $outageStatus . ': past the checking window the return audit and staff alert appear without a customer attention notice');
    $GLOBALS['stripeHandler'] = $normal; $s->intent->customer = 'cus_other'; // Access returns, but verification still holds the same review reason.
    invoke($gateway, 'retryReceiptReturns'); invoke($gateway, 'retryReceiptReturns');
    check($status($i)['state'] === 'review' && $status($i)['reason'] === $a['reason'] && count($customerNotices()) === 1,
        'A staff-only outage notice cannot suppress the customer notice when access returns with the same review state');
    $s->intent->customer = 'cus_owner'; invoke($gateway, 'retryReceiptReturns'); invoke($gateway, 'retryReceiptReturns');
    check($status($i)['state'] === 'refunded' && count($customerNotices()) === 2,
        'A later return state change sends its customer completion notice exactly once');
}

// A rate limit on a refund already on its way changes nothing, however old the refund, and the next read settles it.
[$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
$setReturn('pi_return:excess', ['sent_at' => time() - 3 * 86400]);
$before = [$status($i), count(notices()), count(audits())];
$normal = $GLOBALS['stripeHandler']; $GLOBALS['stripeHandler'] = fn () => throw new StripeFixtureError(429);
invoke($gateway, 'retryReceiptReturns');
same('A rate limited check leaves a pending refund as it was', $before, [$status($i), count(notices()), count(audits())]);
$GLOBALS['stripeHandler'] = $normal; current($s->refunds)->status = 'succeeded'; invoke($gateway, 'retryReceiptReturns');
check($status($i)['state'] === 'refunded' && count($s->posts) === 1 && count($returnAudits()) === 2, 'The next read settles the refund without another send or a review');

// A key that can read refunds but not send one is refused inside the payment lock.
[$i, $s] = $setup(); $normal = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = fn ($verb, $path, $data, $request) => $verb === 'post' ? throw new StripeFixtureError(403) : $normal($verb, $path, $data, $request);
$deliver($s); invoke($gateway, 'retryReceiptReturns');
same('A key refused on the refund send tells staff once', ['reserved', [99], 1], [$status($i)['state'], $accessNotices(), count(notices())]);

// A dispute or refund event read with a refused key raises the same single notice.
[$i, $s] = $setup(2000, 20); $deliver($s);
$normal = $GLOBALS['stripeHandler']; $GLOBALS['stripeHandler'] = fn () => throw new StripeFixtureError(401);
foreach (['charge.dispute.created', 'refund.updated'] as $type) rejects(fn () => $gateway->webhook(eventRequest((object) ['id' => 'du_refused',
    'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 500, 'status' => 'needs_response'], type: $type)), 'Stripe request failed');
same('A refused key found by events tells staff once', [[99], 1], [$accessNotices(), count(notices())]);
$GLOBALS['stripeHandler'] = $normal;

foreach ([new ConnectionException('Offline'), new StripeFixtureError(401), new StripeFixtureError(403), new StripeFixtureError(429)] as $outage) {
    [$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
    $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:outage', 1000);
    $setReturn('pi_return:excess', ['due_at' => 1]);
    $setReturn('pi_return:domains:outage', ['due_at' => 2]);
    $calls = 0; $GLOBALS['stripeHandler'] = function () use (&$calls, $outage) { ++$calls; throw $outage; };
    invoke($gateway, 'retryReceiptReturns');
    check($calls === 1 && $returns()['pi_return:domains:outage']['due_at'] === 2,
        'Receipt sweep stops its indexed due batch after the first connection, authentication or rate limit failure');
}

foreach ([['jpy', 20, 10, 10], ['ugx', 2000, 10, 1000]] as [$currency, $received, $total, $excess]) {
    [$i, $s] = $setup($received, $total, $currency); $deliver($s);
    check($status($i)['state'] === 'refunded' && $s->posts[0][1]['amount'] === $excess, 'Return amount uses Stripe minor units for ' . $currency);
}

foreach ([['usd', 1050, 10, '$0.50'], ['usd', 2000, 10, '$10.00'], ['jpy', 20, 10, '¥10'],
    ['isk', 2000, 10, 'kr10'], ['ugx', 2000, 10, 'USh10']] as [$currency, $received, $total, $display]) {
    [$i, $s] = $setup($received, $total, $currency); $deliver($s);
    check(str_contains(notices()[0]['body'], $display),
        'Refund notice uses currency display precision for ' . $display);
}

$returnMail = fn () => strip_tags(DB::table('email_logs')->where('user_id', 7)->orderByDesc('id')->value('body'));
[$i, $s] = $setup(1500, 15); $s->status = 'failed'; $i->items()->update(['description' => 'example.com registration']); $deliver($s);
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:whole', 1500);
check(str_contains($returnMail(), 'example.com registration') && !str_contains(collect(notices())->firstWhere('title', 'Added to account credit')['body'], 'example.com'),
    'A whole-invoice account credit mail names the refunded item; the bell stays short');
[$i, $s] = $setup(1500, 15); $s->status = 'failed'; $i->items()->update(['description' => 'example.com registration', 'price' => 10]);
$i->items()->create(['quantity' => 1, 'price' => 5, 'description' => 'example.net registration']); $deliver($s);
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:one-line', 500);
check($status($i, 'domains:one-line')['state'] === 'credited' && !preg_match('/example\.(com|net)/', $returnMail()),
    'A refund of one line of a multi-item invoice names no item, since the return does not record its lines');
[$i, $s] = $setup(4500, 45); $s->status = 'failed'; $i->items()->update(['description' => 'example.com registration', 'price' => 20]);
$i->items()->create(['quantity' => 1, 'price' => 10, 'description' => 'example.net registration']);
$i->adjustmentNotes()->create(['type' => 'debit', 'amount' => 15, 'description' => 'Fixture debit', 'status' => 'active']); $deliver($s);
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:items-sum', 3000);
check($status($i, 'domains:items-sum')['state'] === 'credited' && !preg_match('/example\.(com|net)/', $returnMail()),
    'A refund equal to the items but not the whole payment names no item when a debit note was also paid');
// Only the return of a cancelled domain order says so. The card is the one the payment recorded.
$permissions = $staffRole->permissions; $staffRole->update(['permissions' => [...$permissions, 'admin.invoice_transactions.update']]);
$registrar = App\Models\Server::create(['name' => 'Domains', 'extension' => 'Domains', 'type' => 'server', 'enabled' => true]);
$card = fn ($payment) => DB::table('ae_stripe_transaction_methods')->updateOrInsert(['invoice_transaction_id' => $payment], ['label' => 'Visa **** 4242']);
$staffRefund = function ($i, $payment) use ($gateway, $owner) {
    auth()->login(App\Models\User::findOrFail(99));
    $gateway->refundPayment($i, $payment, 'staff:' . Illuminate\Support\Str::uuid(), 1500, 'Customer asked for it'); auth()->login($owner);
};
// Domains issues a renewal line with no service. Staff can also refund a renewal that still stands.
$named = [];
foreach (['cancelled', 'staff'] as $case) {
    [$i, $s] = $setup(1500, 15); $i->items()->update(['description' => 'example.org renewal']); $deliver($s);
    $payment = $i->transactions()->where('transaction_id', 'pi_return')->value('id'); $card($payment);
    if ($case === 'staff') $staffRefund($i, $payment); else $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:renewal', 1500);
    $named[$case] = str_contains($returnMail(), 'example.org renewal');
}
same('The refund mail of a renewal names its line, whether the renewal was cancelled or staff refunded it', ['cancelled' => true, 'staff' => true], $named);
check(!str_contains($returnMail(), 'cancelled'), 'The mail of a staff refund does not say the renewal was cancelled');
foreach (['cancelled' => ['cancelled', 'domains:order'], 'active' => ['active', 'domains:order'], 'staff' => ['cancelled', null]] as $case => [$state, $key]) {
    [$i, $s] = $setup(1500, 15); $deliver($s);
    $domain = nativeService([$i]); $domain->product->update(['server_id' => $registrar->id]);
    $domain->properties()->create(['name' => 'Domain', 'key' => 'domain', 'value' => 'example.net']); $domain->update(['status' => $state]);
    $payment = $i->transactions()->where('transaction_id', 'pi_return')->value('id');
    $card($payment);
    if ($key) $gateway->allocateReceiptReturn($i, 'pi_return', $key, 1500);
    else $staffRefund($i, $payment);
    same("A refund names the card, and either its cancelled order's domain or its line: $case", [true, $case === 'cancelled', $case !== 'cancelled'],
        [str_contains($returnMail(), '4242'), str_contains($returnMail(), 'example.net'), str_contains($returnMail(), 'Fixture')]);
    $domain->product->update(['server_id' => null]);
}
$registrar->delete(); $staffRole->update(['permissions' => $permissions]);
check(!str_contains((new Paymenter\Extensions\Gateways\AeStripe\Notices\NoticeMail('Fixture', '{{ 6 * 7 }} @php echo 6 * 7; @endphp', '/', 'Open'))->render(), '42'),
    'A name in a notice is never run as a template');

[$i, $s] = $setup(2000, 20); $deliver($s);
$header = (array) DB::table('ae_stripe_receipts')->first();
DB::table('ae_stripe_receipts')->delete(); // A native payment with no AE Stripe receipt.
$handler = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = function (...$args) use ($handler) {
    check(DB::transactionLevel() === 0 || DB::transactionLevel() === 1 && holdsScope('user:7'), 'Every return request runs outside the caller transaction');
    return $handler(...$args);
};
$underCallerLocks = fn (callable $work) => $gateway->withReceiptScope((int) $i->user_id, function () use ($i, $work) {
    $i->user()->lockForUpdate()->firstOrFail();
    $current = Invoice::whereKey($i->id)->lockForUpdate()->firstOrFail();
    $current->items()->orderBy('id')->lockForUpdate()->get();
    return $work($current);
});
rejects(fn () => $underCallerLocks(fn ($current) => $gateway->allocateReceiptReturn($current, 'pi_return', 'domains:old:1', 500)), 'HTTP 409');
check(!$returns() && !$s->posts, 'A payment without a receipt record is refused and leaves no allocation');
$gateway->withReceiptScope((int) $i->user_id, fn () => DB::table('ae_stripe_receipts')->insert($header));
$underCallerLocks(function ($current) use ($gateway, $s) {
    $a = $gateway->allocateReceiptReturn($current, 'pi_return', 'domains:old:1', 500);
    check($a['state'] === 'reserved' && !$s->posts, 'Nested Domains transaction reserves before external I/O');
});
check($status($i, 'domains:old:1')['state'] === 'refunded' && count($s->posts) === 1, 'A nested reservation is refunded after the caller commits');
try {
    $underCallerLocks(function ($current) use ($gateway) {
        $gateway->allocateReceiptReturn($current, 'pi_return', 'domains:rollback', 500);
        throw new RuntimeException('Caller rolled back');
    });
} catch (RuntimeException $e) { check($e->getMessage() === 'Caller rolled back', 'Domains caller controls its transaction'); }
check($status($i, 'domains:rollback') === null && count($s->posts) === 1, 'A rolled-back caller reservation cannot send a refund');

// Customer completion mail uses a durable recipient entry and a real after-commit database queue.
config(['settings.mail_disable' => false, 'queue.default' => 'database',
    'queue.connections.database.connection' => 'sqlite', 'queue.connections.database.after_commit' => true]);
Illuminate\Support\Facades\Mail::fake();
$drainReturnMail = function () {
    foreach (DB::table('jobs')->orderBy('id')->pluck('id') as $id) {
        $job = Illuminate\Support\Facades\Queue::pop();
        check($job !== null, 'A retained database job can be consumed');
        $job->fire(); $job->delete();
    }
};
$mailRows = fn () => DB::table('ae_stripe_outbox')->whereIn('kind',
    ['ae_stripe_return_mail:refunded:customer', 'ae_stripe_return_mail:credited:customer']);
[$i, $s] = $setup(2000, 20); $deliver($s);
DB::table('email_logs')->delete();
beforeWrite('jobs', function () {
    check(DB::transactionLevel() === 0, 'The queue refuses insertion after the notice transaction commits');
    throw new RuntimeException('Queue insertion unavailable');
});
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:queue-failure', 2000);
check($status($i, 'domains:queue-failure')['state'] === 'refunded' && count($s->posts) === 1
    && count(notices()) === 1 && DB::table('jobs')->count() === 0
    && $mailRows()->where('state', 'pending')->count() === 1,
    'Queue insertion failure preserves a pending completion email after refund and bell delivery commit');
beforeWrite('jobs', null); $inboxUp();
$nativeGateway->update(['enabled' => false]);
$callsBeforePausedNotices = count($GLOBALS['stripeCalls']);
$gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
check(count($GLOBALS['stripeCalls']) === $callsBeforePausedNotices, 'Paused collection retries completion mail without provider calls');

check(DB::table('jobs')->count() === 2, 'Repeated recovery can queue duplicate jobs for the same retained mail entry');
$drainReturnMail();
check(Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class, fn ($mail) =>
    $mail->hasTo($owner->email) && str_contains($mail->mail['body'], '$20.00')
    && substr_count(strip_tags($mail->mail['body']), e($i->number)) === 1
    && str_contains($mail->mail['body'], e(route('invoices.show', $i))))->count() === 1
    && $mailRows()->where('state', 'sent')->where('payload', '{}')->count() === 1
    && DB::table('email_logs')->where('user_id', $owner->id)->where('status', 'sent')->whereNotNull('sent_at')->count() === 1
    && count($s->posts) === 1 && count(notices()) === 1,
    'Recovered queue jobs send one customer email for the return without repeating money or the bell item');
$nativeGateway->update(['enabled' => true]);

Illuminate\Support\Facades\Mail::fake();
[$i, $s] = $setup(); $deliver($s); $drainReturnMail();
check(Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class)->count() === 1,
    'A completed return sends its first completion email');
$normal = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = fn () => throw new ConnectionException('Provider temporarily unreachable');
try {
    $gateway->webhook(eventRequest(clone current($s->refunds), type: 'refund.updated'));
    throw new RuntimeException('A refund webhook returns a retryable error during a provider outage');
} catch (\Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException $e) {
    check($e->error->unknown && $e->error->status === null, 'A refund webhook defers when the provider did not answer');
}
$duringOutage = $status($i)['state'];
$GLOBALS['stripeHandler'] = $normal;
invoke($gateway, 'retryReceiptReturns'); $drainReturnMail();
$completions = array_filter(audits(), fn ($audit) => $audit['event'] === 'ae_stripe_receipt_return' && $audit['new_values']['state'] === 'refunded');
same('An outage replay keeps the refund complete and recovery leaves one completion record', ['refunded', 1], [$duringOutage, count($completions)]);
check($status($i)['state'] === 'refunded' && count($s->posts) === 1
    && Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class)->count() === 1
    && $mailRows()->count() === 1,
    'Replay recovery reuses the completed allocation mail entry without a second completion email');
current($s->refunds)->status = 'failed';
$gateway->webhook(eventRequest(clone current($s->refunds), type: 'refund.failed'));
$drainReturnMail();
check($status($i)['state'] === 'credited'
    && Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class)->count() === 2
    && $mailRows()->count() === 2,
    'A real later change to account credit sends one different completion email');
// An email given up after eight attempts keeps the customer's dashboard notice and tells staff once.
$staffRole->update(['permissions' => [...$staffRole->permissions, 'admin.email_logs.viewAny', 'admin.email_logs.view']]);
$alerts = fn () => array_values(array_filter(notices(), fn ($notice) => $notice['user_id'] === 99 && str_contains($notice['url'], '/admin/email-logs/')));
$mailDown = new class(Illuminate\Support\Facades\Mail::getFacadeRoot()->manager) extends Illuminate\Support\Testing\Fakes\MailFake {
    public function send($view, array $data = [], $callback = null) { throw new RuntimeException('Mail unavailable'); }
};
foreach (['refund', 'account'] as $case) {
    [$i, $s] = $setup(); DB::table('jobs')->delete();
    $mailUp = Illuminate\Support\Facades\Mail::fake(); Illuminate\Support\Facades\Mail::swap($mailDown); DB::table('email_logs')->delete();
    if ($case === 'refund') $deliver($s);
    else invoke($gateway, 'queueNoticeAndMail', ['kind' => 'ae_stripe_auto_pay_mail:on', 'source' => 'user_7_on_1'],
        ['user_id' => 7, 'title' => 'Account fixture', 'body' => 'Fixture', 'url' => '/']);
    $posts = count($s->posts);
    for ($n = 1; $n <= 8; ++$n) {
        check(!$alerts(), 'Staff hear nothing while the email can still be sent');
        $inboxUp(); invoke($gateway, 'retryPaymentNotices'); $drainReturnMail();
    }
    $inboxUp(); invoke($gateway, 'retryPaymentNotices'); $drainReturnMail();
    Illuminate\Support\Facades\Mail::swap($mailUp);
    $alert = $alerts()[0] ?? null;
    $unsent = json_decode(DB::table('ae_stripe_outbox')->where('state', 'failed')->sole()->payload)->title;
    $log = App\Models\EmailLog::sole();
    check(count($alerts()) === 1 && str_contains($alert['body'], $unsent) && $alert['url'] === url('/admin/email-logs/' . $log->id)
        && [$log->status, $log->to, $log->error] === ['failed', $owner->email, 'Mail unavailable'],
        'Staff learn once which email failed, with a link to its address and error in Email logs: ' . $case);
    check(count(array_filter(notices(), fn ($notice) => $notice['user_id'] === 7 && $notice['title'] === $unsent)) === 1
        && count($s->posts) === $posts,
        'The dashboard notice arrives without the email, the failed entry keeps its words and no refund repeats: ' . $case);
}
$setup(); $inboxDown();
invoke($gateway, 'queuePaymentNotices', ['kind' => 'ae_stripe_mail_failed', 'source' => '1'],
    invoke($gateway, 'staffPaymentNotices', 'invoice', ['title' => 'Fixture', 'body' => 'Fixture', 'url' => '/']));
for ($n = 1; $n < 8; ++$n) { $inboxUp(); $inboxDown(); invoke($gateway, 'retryPaymentNotices'); }
same('A staff notice that fails for good queues no other', ['failed'], DB::table('ae_stripe_outbox')->pluck('state')->all());
$inboxUp();
// New staff instructions within one state are delivered once without repeating customer notices or mail.
if (!getenv('PAY_OUTBOX_CASE') || getenv('PAY_OUTBOX_CASE') === 'reason') {
    [$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
    $baseline = count(notices());
    current($s->refunds)->status = 'requires_action';
    invoke($gateway, 'retryReceiptReturns'); invoke($gateway, 'retryReceiptReturns');
    $gateway->webhook(eventRequest(clone current($s->refunds), type: 'refund.updated'));
    $sent = array_slice(notices(), $baseline);
    check(array_column($sent, 'user_id') === [$owner->id, 99]
        && DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_receipt_return:review:customer')->where('recipient_id', $owner->id)->count() === 1,
        'A pending refund that needs staff action tells the customer once that it needs review and staff once per detail, even when replayed');
    check(count($s->posts) === 1 && !credits() && $status($i)['state'] === 'pending',
        'Instruction notices cannot change the return money or state');
}

// A failed bell delivery and an accepted mail job must both recheck the invoice owner on retry.
if (!getenv('PAY_OUTBOX_CASE') || getenv('PAY_OUTBOX_CASE') === 'recipient') {
    foreach (['return', 'refusal'] as $case) {
        Illuminate\Support\Facades\Mail::fake(); DB::table('email_logs')->delete();
        [$i, $s] = $setup(); $inboxDown();
        if ($case === 'return') $deliver($s);
        else invoke($gateway, 'withPaymentLock', $i, fn () => invoke($gateway, 'queueRefusalNotice', $i, 'Fixture', 'ownership-' . $case));
        check(DB::table('ae_stripe_outbox')->where('state', 'pending')->exists(), 'Recipient check starts with undelivered work');
        // Simulate out-of-band rebinding for a receipt, and a normal reassignment before any receipt.
        if ($case === 'return') Schema::withoutForeignKeyConstraints(fn () => DB::table('invoices')->where('id', $i->id)->update(['user_id' => 99]));
        else $i->update(['user_id' => 99]);
        $i->refresh(); $inboxUp();
        invoke($gateway, 'retryPaymentNotices'); $drainReturnMail(); invoke($gateway, 'retryPaymentNotices');
        check(!notices() && Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class)->isEmpty()
            && DB::table('email_logs')->count() === 0 && !DB::table('ae_stripe_outbox')->where('state', 'sent')->exists(),
            'Reassigned invoice skips old-owner bell and queued mail delivery: ' . $case);
    }
}
config(['queue.default' => 'sync']);
