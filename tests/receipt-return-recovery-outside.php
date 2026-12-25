<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt return recovery: a refund staff make in Stripe while a return waits, and its failure beside a retry.
// Loaded by tests/receipt-return-recovery.php.
// Staff refund a closed-invoice receipt in Stripe while its return waits for a retry.
$heldClosedReturn = fn () => $copied('held', [2000, 10], function ($i, $s) use ($deliver) {
    $i->update(['status' => 'cancelled']);
    $normal = $GLOBALS['stripeHandler'];
    $GLOBALS['stripeHandler'] = fn ($verb, $path, $data, $request) => $path === '/refunds'
        ? throw new StripeFixtureError(503) : $normal($verb, $path, $data, $request);
    $deliver($s);
    $GLOBALS['stripeHandler'] = $normal;
});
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

// Our own refund is still pending when staff refund the whole receipt in Stripe: it may yet pay out, so it stays the return's refund.
[$i, $s] = $setup(); $i->update(['status' => 'cancelled']); $s->status = 'pending'; $deliver($s);
$own = $status($i)['refund_id']; $outsideRefund($s, 're_beside_ours', 2000);
$a = $status($i);
check($own !== null && $a['refund_id'] === $own && $a['state'] === 'review' && count($s->posts) === 1 && !credits(),
    'An outside refund never replaces our own refund unless ours failed');
