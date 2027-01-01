<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt reversals: stale and late events, a failed delivery and a receipt that changed since it was paid.
// Loaded by tests/receipt-reversals.php.
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction, Role, Service, User};
use Illuminate\Support\Carbon;
use Paymenter\Extensions\Gateways\AeStripe\Payments\RenewalState;
use Illuminate\Support\Facades\DB;

// Captured invoice 49: 1164 USD cents, canonical won before old open deliveries.
[$i, $s] = $withPayment(1164, 11.64);
$s->dispute = (object) ['id' => 'du_234567890123456789012345', 'object' => 'dispute', 'livemode' => false,
    'charge' => 'ch_return', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 1164,
    'status' => 'won', 'evidence_details' => (object) ['due_by' => 1794182399], 'metadata' => (object) []];
$won = eventRequest($s->dispute, type: 'charge.dispute.closed');
$gateway->webhook($won); $gateway->webhook($won);
$stale = clone $s->dispute; $stale->status = 'needs_response';
$gateway->webhook(eventRequest($stale, type: 'charge.dispute.created'));
check($gateway->receiptReversalProjection($i, 'pi_return')[0]['status'] === 'won'
    && !$gateway->receiptReversalProjection($i, 'pi_return')[0]['needs_review'] && count(audits()) === 1,
    'A closed won dispute before its open event stays cleared on canonical replay');

$s->dispute->status = 'needs_response';
// A canonical stale read cannot reopen a terminal outcome already recorded.
$gateway->webhook(eventRequest($stale, type: 'charge.dispute.updated'));
check(!$gateway->receiptReversalProjection($i, 'pi_return')[0]['needs_review'], 'A terminal dispute never regresses to open');
$s->dispute->status = 'warning_under_review';
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
same('A terminal dispute never regresses to inquiry', 'won', $gateway->receiptReversalProjection($i, 'pi_return')[0]['status']);

// Two cases on one invoice: staff get the earliest date with the case it belongs to.
foreach (['needs_response', 'warning_needs_response'] as $later) {
    [$i, $s] = $withPayment(2000, 20);
    $case = function (string $id, string $status, int $due) use ($gateway, $s, &$i): array {
        $s->dispute = (object) ['id' => $id, 'charge' => 'ch_return', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 500, 'created' => 1793400000,
            'status' => $status, 'evidence_details' => (object) ['due_by' => $due], 'balance_transactions' => []];
        $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
        return array_values(array_intersect_key($gateway->invoiceReversalSummary($i), ['evidence_due' => 0, 'evidence_case' => 0]));
    };
    $case('du_later', $later, 1794268799);
    same('The date and its case follow the reply owed first, beside a later ' . $later,
        ['inquiry due first' => [1794182399, 'du_first'], 'each its own date' => ['du_first' => 1794182399, 'du_later' => 1794268799],
            'inquiry answered' => [1794268799, 'du_later'], 'both answered' => [null, null]],
        ['inquiry due first' => $case('du_first', 'warning_needs_response', 1794182399), 'each its own date' => array_map(fn ($facts) => $facts['evidence_due'], $disputeFacts($i)),
            'inquiry answered' => $case('du_first', 'warning_under_review', 1794182399),
            'both answered' => $case('du_later', str_replace('needs_response', 'under_review', $later), 1794268799)]);
    $answered = $disputeFacts($i)['du_first']['reply_sent_at']; $case('du_first', $later === 'needs_response' ? 'won' : 'warning_closed', 1794182399);
    same('An answered inquiry keeps its reply time when it closes, and not when it is first seen as a decided dispute',
        [true, $later === 'needs_response' ? null : $answered], [$answered !== null, $disputeFacts($i)['du_first']['reply_sent_at']]);
}

foreach (['warning_needs_response', 'warning_under_review'] as $inquiry) {
    [$i, $s] = $withPayment(2000, 20);
    $s->dispute = (object) ['id' => 'du_inquiry', 'charge' => 'ch_return', 'payment_intent' => 'pi_return',
        'currency' => 'usd', 'amount' => 2000, 'created' => 1793400000, 'status' => $inquiry, 'evidence_details' => (object) ['due_by' => 1794182399],
        'balance_transactions' => []]; // Stripe takes nothing for an inquiry, so it shows no entries.
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
    $inquiryRow = $gateway->receiptReversalProjection($i, 'pi_return')[0];
    $return = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:inquiry', 500);
    same('An open inquiry lists its invoice', [$i->id], $gateway::openDisputes());
    $replyDue = fn () => [$gateway->invoiceReversalSummary($i)['evidence_due'], $gateway::evidenceDue()];
    foreach ([$inquiry, 'warning_under_review', $inquiry] as $s->dispute->status) {
        $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
        same('Staff see the date an inquiry is due while a reply is owed, and none once it is sent',
            $s->dispute->status === 'warning_needs_response' ? [1794182399, [$i->id => 1794182399]] : [null, []], $replyDue());
    }
    same('A dispute without balance entries has an unknown fee, not zero', ['du_inquiry' => null], $rowFees($i));
    check($inquiryRow['status'] === 'inquiry' && $inquiryRow['needs_review'] && $return['state'] === 'void' && !$s->posts,
        'Inquiry has its own state and still requires review/holds automatic returns without claiming money was taken');
    $normal = $GLOBALS['stripeHandler']; $interleaved = false; $committed = null; $counts = null;
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $gateway, $s, $returns, &$interleaved, &$committed, &$counts) {
        $answer = $normal($verb, $path, $data, $request);
        if (!$interleaved && $path === '/disputes/du_inquiry') {
            same('Dispute HTTP finishes before the owner transaction', 0, DB::transactionLevel());
            $interleaved = true; $answer = clone $answer;
            $s->dispute->status = 'needs_response';
            $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
            $committed = $returns()['pi_return:stripe:dispute:du_inquiry'];
            $counts = [count(audits()), count(notices())];
        }
        return $answer;
    };
    $settled = [payments(), moneyRows(), credits()];
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
    $GLOBALS['stripeHandler'] = $normal;
    $summary = $gateway->invoiceReversalSummary($i);
    check($interleaved && $returns()['pi_return:stripe:dispute:du_inquiry'] === $committed
        && $summary['totals']['open_disputes'] === 20.0 && $summary['totals']['net_received'] === 0.0
        && [count(audits()), count(notices())] === $counts && [payments(), moneyRows(), credits()] === $settled,
        'A delayed inquiry cannot replace an open dispute, overstate cash or repeat its notice');
    $reply = fn () => array_intersect_key($disputeFacts($i)['du_inquiry'], ['evidence_due' => 0, 'reply_sent_at' => 0]);
    same('An answered inquiry that becomes a dispute owes a new reply', ['reply_sent_at' => null, 'evidence_due' => 1794182399], $reply());
    Carbon::setTestNow($sent = now());
    $s->dispute->status = 'under_review'; $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
    Carbon::setTestNow($sent->copy()->addMinute()); $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
    Carbon::setTestNow();
    same("The dispute's own reply has its own time, which the next event keeps", ['reply_sent_at' => $sent->getTimestamp(), 'evidence_due' => null], $reply());
}

[$i, $s] = $withPayment(2000, 20);
$s->refunds['foreign'] = clone $foreign; $s->refunds['foreign']->status = 'succeeded';
$settled = [payments(), moneyRows()]; $inboxDown();
$gateway->webhook($request);
$inboxUp();
check(count($gateway->receiptReversalProjection($i, 'pi_return')) === 1 && count(audits()) === 1 && !notices() && DB::table('ae_stripe_outbox')->where('state', 'pending')->count() === 1
    && [payments(), moneyRows()] === $settled, 'Failed delivery preserves the reversal, original money and pending notice');
$gateway->retryChargeAttempts(); $gateway->webhook($request); $gateway->retryChargeAttempts();
check(count(audits()) === 1 && count(notices()) === 1 && DB::table('ae_stripe_outbox')->where('kind', 'like', '%reversal:%')->where('state', 'sent')->count() === 1, 'Recovery and replay deliver the committed reversal notice exactly once');

$s->refunds['foreign']->currency = 'eur';
rejects(fn () => $gateway->webhook($request), 'HTTP 409');
same('Changed refund currency cannot rebind a receipt', 'usd', $gateway->receiptReversalProjection($i, 'pi_return')[0]['currency']);
$s->refunds['foreign']->currency = 'usd';
$other = Gateway::create(['name' => 'Other', 'extension' => 'Other', 'type' => 'gateway', 'enabled' => true]);
InvoiceTransaction::where('transaction_id', 'pi_return')->update(['gateway_id' => $other->id]);
$auditCount = count(audits()); $gateway->webhook($request);
same('A receipt now owned by another gateway receives no finance writes', $auditCount, count(audits()));

// The success snapshot was made before the reversal. Check the very first Paid transition, before any retry.
$early = (object) ['id' => 're_early', 'payment_intent' => 'pi_return', 'charge' => 'ch_return', 'currency' => 'usd',
    'amount' => 2000, 'status' => 'succeeded', 'created' => 1793400000, 'metadata' => (object) []];
$before = $activations;
$orders = $freed = [];
$card = nativeAgreement(4, 'pm_early');
foreach (['full', 'partial', 'processing', 'pending', 'open', 'lost', 'both', 'inquiry', 'won'] as $order) {
    [$i, $s] = $setup(2000, 20);
    $success = eventRequest($s->intent);
    if ($order === 'full') seedRenewalSchedule($i, ['state' => RenewalState::Waiting, 'due_at' => time() - 1, 'retries' => 0]);
    if ($order === 'open') seedAutoPay($owner, $card->id);
    if ($order === 'processing') $gateway->webhook(eventRequest($s->intent, type: 'payment_intent.processing'));
    if (in_array($order, ['open', 'lost', 'both', 'inquiry', 'won'], true)) {
        $s->dispute = (object) (['id' => 'du_early', 'amount' => 800, 'status' => match ($order) {
            'lost', 'won' => $order, 'inquiry' => 'warning_needs_response', default => 'needs_response',
        },
            'balance_transactions' => [disputeEntry(-800), disputeEntry(300)]] + (array) $early);
        $event = eventRequest($s->dispute, type: 'charge.dispute.created');
    } else {
        $refund = $s->refunds['early'] = clone $early;
        if ($order === 'partial') $refund->amount = 500;
        if ($order === 'pending') $refund->status = 'pending';
        $event = eventRequest($refund, type: 'refund.created');
    }
    if ($order === 'both') $s->refunds['other'] = (object) (['amount' => 300] + (array) $early);
    if ($order === 'partial') {
        // A manual check is first to learn of the refund. No webhook has arrived.
        invoke($gateway, 'observeIntent', $i, \Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentFact::of($s->intent));
    } else {
        rejects(fn () => $gateway->webhook($event), 'HTTP 409');
        $gateway->webhook($success);
    }
    $facts = $gateway->receiptPostingFacts($i->fresh())['receipts']['pi_return'];
    $orders[$order] = [$i->fresh()->status, $activations - $before, $facts['refunded'], $facts['reservation'], $facts['loss']];
    if ($order === 'full') {
        $waiting = renewalSchedule($i)['state'] ?? null;
        $staffAlerts = count($noticesTo(99));
        $mail = $refundMails();
        DB::table('ae_stripe_renewals')->delete();
    }
    if ($order === 'open') $disputed = [autoPayRow($owner)['consented_at'], count($noticesTo(99)), count($noticesTo(7))];
    if ($order === 'partial') $note = [$i->fresh()->remaining, (float) $i->adjustmentNotes()->sum('amount')];
    $before = $activations;
    $gateway->webhook($event);
    $gateway->webhook($success);
    if ($order === 'both') $gateway->webhook(eventRequest($s->refunds['other'], type: 'refund.created'));
    $gateway->webhook($event);
    check(DB::table('audits')->where('event', 'ae_stripe_receipt_reversal')->count() === ($order === 'both' ? 2 : 1) && !$s->posts && !credits()
        && $i->transactions()->where('transaction_id', 'pi_return')->count() === 1, 'One payment and one audit per reversal after retries: ' . $order);
    if ($order === 'partial') same('A partial refund leaves a paid bill with a single credit note', [0.0, -5.0],
        [$i->fresh()->remaining, (float) $i->adjustmentNotes()->sole()->amount]);
    if (in_array($order, ['pending', 'open', 'lost', 'both'], true)) {
        if ($order === 'pending') $refund->status = 'failed';
        else $s->dispute->status = 'won';
        $gateway->webhook($event);
        $gateway->webhook($event);
        $freed[$order] = [$i->fresh()->status, $activations - $before];
        $before = $activations;
    }
}
same('Only available money may start a service on the first settlement', [
    'full' => ['pending', 0, 2000, 0, 0], 'partial' => ['paid', 1, 500, 0, 0],
    'processing' => ['pending', 0, 2000, 0, 0], 'pending' => ['pending', 0, 0, 2000, 0],
    'open' => ['pending', 0, 0, 800, 0], 'lost' => ['pending', 0, 0, 0, 500],
    'both' => ['pending', 0, 300, 800, 0], 'inquiry' => ['paid', 1, 0, 800, 0], 'won' => ['paid', 1, 0, 0, 0],
], $orders);
same('Releasing each hold pays once', array_fill_keys(['pending', 'open', 'lost', 'both'], ['paid', 1]), $freed);
same('The credit note is already there at settlement', [0.0, -5.0], $note);
same('A full refund stops the waiting retry, alerts staff and emails the customer', [RenewalState::Stopped, 1, 1], [$waiting, $staffAlerts, $mail]);
same('An early dispute turns off Auto Pay and tells staff and the customer', [null, 1, 1], $disputed);

// No refund was reported. A missing expansion must not make a normal payment depend on the list endpoint.
[$i, $s] = $setup(2000, 20);
$normal = $GLOBALS['stripeHandler'];
$lists = 0;
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, &$lists) {
    if ($path === '/refunds') {
        ++$lists;
        throw new StripeFixtureError(503);
    }
    $answer = $normal($verb, $path, $data, $request);
    if ($path === '/charges/ch_return') unset($answer->refunds);
    return $answer;
};
same('A normal charge without an expanded refund list still pays', [200, 'paid', 0],
    [$deliver($s)->getStatusCode(), $i->fresh()->status, $lists]);

// A pending partial refund that confirms after payment gets one note, just like a later refund.
[$i, $s] = $setup(2000, 20);
$part = $s->refunds[] = (object) (['amount' => 500, 'status' => 'pending'] + (array) $early);
$before = $activations;
$deliver($s);
$part->status = 'succeeded';
$confirmed = eventRequest($part, type: 'refund.updated');
$gateway->webhook($confirmed);
$gateway->webhook($confirmed);
same('Confirmation leaves a paid bill with no amount to collect again', ['paid', 1, 0.0, 5.0, -5.0],
    [$i->fresh()->status, $activations - $before, $i->fresh()->remaining, $refunded(), (float) $i->adjustmentNotes()->sole()->amount]);

// A zero refunded total does not settle the status of refunds missing from a truncated list.
[$i, $s] = $setup(2000, 20);
$s->refunds = [(object) (['status' => 'failed'] + (array) $early), (object) (['id' => 're_wait', 'status' => 'pending'] + (array) $early)];
$normal = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $s) {
    $answer = $normal($verb, $path, $data, $request);
    if ($path === '/charges/ch_return') $answer->refunds = ['data' => [$s->refunds[0]], 'has_more' => true];
    return $answer;
};
$before = $activations;
$deliver($s);
same('A pending full refund beyond the first page holds delivery', ['pending', 0, 2000],
    [$i->fresh()->status, $activations - $before, $gateway->receiptPostingFacts($i)['receipts']['pi_return']['reservation']]);

// A truncated expansion must never turn a full refund into a partial one. Read every page again.
[$i, $s] = $setup(2000, 20);
$s->refunds = [(object) (['amount' => 500] + (array) $early), (object) (['id' => 're_last', 'amount' => 1500] + (array) $early)];
$normal = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $s) {
    if ($path === '/refunds' && $verb === 'get') {
        $last = ($data['starting_after'] ?? '') === 're_early';
        return ['data' => [$s->refunds[(int) $last]], 'has_more' => !$last];
    }
    $answer = $normal($verb, $path, $data, $request);
    if ($path === '/charges/ch_return') $answer->refunds = ['data' => [$s->refunds[0]], 'has_more' => true];
    return $answer;
};
$before = $activations;
beforeWrite('ae_stripe_receipt_entries', function ($values) {
    if (($values['refund_id'] ?? null) === 're_last') throw new RuntimeException('Second refund unavailable');
});
rejects(fn () => $deliver($s), 'Second refund unavailable');
check(!payments() && !$returns() && !audits() && !$refundMails() && !DB::table('ae_stripe_receipts')->exists(),
    'A failed second refund rolls the whole payment back');
beforeWrite('ae_stripe_receipt_entries', null);
$deliver($s);
same('Both refunds count before any service starts', [20.0, 0, 2, []], [$refunded(), $activations - $before, count(audits()), $s->posts]);

foreach (['payment_intent' => 'pi_other', 'amount_refunded' => 1, 'disputed' => true] as $field => $value) {
    [$i, $s] = $setup(2000, 20);
    $normal = $GLOBALS['stripeHandler'];
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $field, $value) {
        $answer = $normal($verb, $path, $data, $request);
        if ($path === '/charges/ch_return') $answer->$field = $value;
        return $answer;
    };
    rejects(fn () => $deliver($s), 'HTTP 503');
    check(!payments() && !DB::table('ae_stripe_receipts')->exists(), 'No posting on incomplete charge evidence: ' . $field);
    $GLOBALS['stripeHandler'] = $normal;
    $deliver($s);
    same('Redelivery with complete evidence settles once', 'paid', $i->fresh()->status);
}

// Settlement records every refund and dispute it reads, so one it cannot trust stops the payment until Stripe's answer is complete.
$won = (object) (['id' => 'du_odd', 'status' => 'won'] + (array) $early);
foreach (['dispute listed twice' => ['disputes', [$won, $won]], 'dispute in another currency' => ['disputes', [(object) (['currency' => 'eur'] + (array) $won)]],
    'loss without an amount' => ['disputes', [(object) (['status' => 'lost'] + (array) $won)]],
    'failed refund without its charge' => ['refunds', [(object) (['status' => 'failed', 'charge' => null] + (array) $early)]]] as $name => [$list, $rows]) {
    [$i, $s] = $setup(2000, 20);
    $normal = $GLOBALS['stripeHandler'];
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $list, $rows) {
        if ($path === '/' . $list) return ['data' => $rows, 'has_more' => false];
        $answer = $normal($verb, $path, $data, $request);
        if ($path === '/charges/ch_return') [$answer->disputed, $answer->refunds] = [$list === 'disputes', ['data' => $list === 'refunds' ? $rows : [], 'has_more' => false]];
        return $answer;
    };
    rejects(fn () => $deliver($s), 'HTTP 503');
    check(!payments() && !DB::table('ae_stripe_receipts')->exists(), 'No posting on evidence we cannot trust: ' . $name);
    $GLOBALS['stripeHandler'] = $normal;
}

foreach (['paid', 'cancelled'] as $closed) {
    [$i, $s] = $setup(2000, 20);
    DB::table('invoices')->where('id', $i->id)->update(['status' => $closed]);
    $s->refunds[] = clone $early;
    $deliver($s);
    $deliver($s);
    same('A payment already returned in full needs no second return on a ' . $closed . ' invoice', [$closed, 20.0, [], []],
        [$i->fresh()->status, $refunded(), $s->posts, credits()]);
}

[$i, $s] = $setup(); $deliver($s); // Existing receipt retains cus_owner.
$i->user->properties()->updateOrCreate(['key' => 'stripe_id'], ['value' => 'cus_replacement']);
$s->dispute = (object) ['id' => 'dp_return', 'charge' => 'ch_return', 'payment_intent' => 'pi_return',
    'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response'];
$oldReceiptEvent = eventRequest($s->dispute, type: 'charge.dispute.created');
$gateway->webhook($oldReceiptEvent);
check($gateway->receiptReversalProjection($i, 'pi_return')[0]['customer'] === 'cus_owner',
    'Replacing the account Stripe customer cannot discard a dispute on its older receipt');
$s->intent->customer = 'cus_replacement';
rejects(fn () => $gateway->webhook($oldReceiptEvent), 'HTTP 409');
