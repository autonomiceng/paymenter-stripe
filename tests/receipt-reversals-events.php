<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt reversals: stale and late events, a failed delivery and a receipt that changed since it was paid.
// Loaded by tests/receipt-reversals.php.
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction, Role, Service, User};
use Illuminate\Support\Carbon;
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

[$i, $s] = $setup(2000, 20);
$s->refunds['foreign'] = clone $foreign; $s->refunds['foreign']->status = 'succeeded';
rejects(fn () => $gateway->webhook($request), 'HTTP 409');
$deliver($s); $gateway->webhook($request);
same('An event delivered before local settlement retries against the eventual native receipt', 1, count($gateway->receiptReversalProjection($i, 'pi_return')));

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
