<?php
// Reuse the return fixture: these events must never create a second return or debit.
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction, Role, Service, User};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;

require __DIR__ . '/Support/receipt-return-fixture.php';

// batch3-click/stripe-replay-open.json: invoice 47 received 1099, external refund 100 USD cents.
[$i, $s] = $withPayment(1099, 10.99);
$foreign = (object) ['id' => 're_123456789012345678901234', 'object' => 'refund', 'livemode' => false, 'payment_intent' => 'pi_return', 'charge' => 'ch_return',
    'currency' => 'usd', 'amount' => 100, 'created' => 1793400000, 'status' => 'succeeded', 'metadata' => (object) []];
$s->refunds['foreign'] = $foreign;
$request = eventRequest($foreign, type: 'refund.created');
$gateway->webhook($request); $gateway->webhook($request);
$updated = eventRequest($foreign, type: 'refund.updated');
$gateway->webhook($updated); $gateway->webhook($updated);
$reversals = $gateway->receiptReversalProjection($i, 'pi_return');
check($refunded() === 1.0 && $i->fresh()->remaining === 0.0 && count(payments()) === 1 && (float) $i->adjustmentNotes()->sole()->amount === -1.0,
    'An outside refund of a paid invoice records its cash and one credit note across replays, without a signed refund');
check(count($reversals) === 1 && $reversals[0]['id'] === $foreign->id && !$reversals[0]['needs_review']
    && $reversals[0]['amount_minor'] === 100 && count(audits()) === 1 && count(notices()) === 1,
    'Captured USD 1 refund created/updated replays persist one work item, audit and staff alert within the existing schema');
$notice = notices()[0]; $audit = audits()[0];
check($notice['body'] === '$1.00 refunded on invoice INV-12.'
    && $notice['user_id'] === 99
    && $audit['new_values']['customer'] === 'cus_owner',
    'Refund bell uses the invoice number while the invoice audit retains reconciliation details');
$storedKey = 'pi_return:stripe:refund:'.$foreign->id;
same('External refund stores the canonical Stripe creation date', 1793400000, $returns()[$storedKey]['provider_created_at']);
// A fixed old recorded time: a rewrite with time() in the same second would otherwise match.
$setReturn($storedKey, ['provider_created_at' => null, 'updated_at' => 1700000000]);
same('Replay fixture starts from a fixed recorded time', 1700000000, $returns()[$storedKey]['updated_at']);
$gateway->webhook($updated);
check($returns()[$storedKey]['provider_created_at'] === 1793400000
    && $returns()[$storedKey]['updated_at'] === 1700000000
    && count(audits()) === 1 && count(notices()) === 1,
    'Same-state replay fills an old row date without moving recorded time or repeating audit/notice');
$return = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:foreign', 500);
check($return['state'] === 'void' && !$s->posts && !credits(),
    'A foreign refund observation cannot become an allocation or permit another return');
$s->refunds['foreign']->status = 'failed';
$s->refunds['foreign']->created = 1793489520;
$gateway->webhook(eventRequest($foreign, type: 'refund.failed'));
$auditCount = count(audits()); $gateway->webhook($request); // Old succeeded delivery after canonical failure.
$failedWork = $gateway->receiptReversalProjection($i, 'pi_return')[0];
$notices = notices(); $notice = end($notices); $audits = audits(); $audit = end($audits)['new_values'];
// Its credit note stays while staff resolve the refund in Stripe; a retried refund reuses it.
check($failedWork['review_status'] === 'needs_review' && $audit['needs_review'] && $notice['user_id'] === 99
    && $notice['title'] === 'Refund failed' && str_starts_with($notice['body'], '$1.00 refund failed on invoice INV-12.')
    && str_contains($notice['body'], 'may not have their money') && str_starts_with($audit['next_step'], 'Refund of $1.00 failed')
    && !credits() && !$s->posts && count(audits()) === $auditCount && $refunded() === 0.0 && $i->fresh()->remaining === -1.0,
    'A failed outside refund on a payment with a voided return needs review of its own amount, moves no money, and a stale success event cannot reopen it');
same('A later canonical status change never moves the original provider date', 1793400000, $returns()[$storedKey]['provider_created_at']);
$resolve($i, $failedWork, 'Retried the refund in Stripe.');
// Staff retry the refund in Stripe and the cancelled return is requested again: neither reopens the resolved review.
$s->refunds['retry'] = (object) ['id' => 're_retry', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100,
    'created' => 1793489600, 'status' => 'succeeded', 'metadata' => (object) []];
$gateway->webhook(eventRequest($s->refunds['retry'], type: 'refund.created'));
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:foreign', 500);
check(array_column($gateway->receiptReversalProjection($i, 'pi_return'), 'review_status', 'id')[$foreign->id] === 'resolved' && !credits() && !$s->posts, 'A resolved failed refund review stays resolved after a later refund and a repeated return request');

// Outside refunds fail before a return is voided: each failed refund then needs its own review, notified once.
[$i, $s] = $withPayment(2000, 20);
foreach (['re_early' => 500, 're_split' => 300] as $id => $amount) {
    $s->refunds[$id] = (object) ['id' => $id, 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => $amount,
        'created' => 1793400000, 'status' => 'failed', 'metadata' => (object) []];
    $gateway->webhook(eventRequest($s->refunds[$id], type: 'refund.failed'));
}
$before = array_column($gateway->receiptReversalProjection($i, 'pi_return'), 'review_status', 'id');
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:late', 500);
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:later', 200);
$work = array_column($gateway->receiptReversalProjection($i, 'pi_return'), null, 'id');
$flagged = array_map(fn ($n) => explode(' refund failed', $n['body'])[0], array_filter(notices(), fn ($n) => $n['title'] === 'Refund failed' && str_contains($n['body'], 'mark it resolved')));
sort($flagged);
check($before == ['re_early' => 'cleared', 're_split' => 'cleared'] && $returns()['pi_return:domains:later']['state'] === 'void'
    && $work['re_early']['review_status'] === 'needs_review' && $work['re_split']['review_status'] === 'needs_review'
    && str_starts_with($work['re_early']['next_step'], 'Refund of $5.00 failed') && str_starts_with($work['re_split']['next_step'], 'Refund of $3.00 failed')
    && $flagged === ['$3.00', '$5.00'] && !array_filter(notices(), fn ($n) => $n['user_id'] !== 99) && !credits() && !$s->posts,
    'A return voided after outside refunds failed puts each failed refund under review with one staff notice of its own amount');
$resolve($i, $work['re_early'], 'Added account credit after checking Stripe.');
check(array_column($gateway->receiptReversalProjection($i, 'pi_return'), 'review_status', 'id') == ['re_early' => 'resolved', 're_split' => 'needs_review']
    && !credits() && !$s->posts, 'Resolving one failed refund review leaves the other refund under review');

// An older HTTP response arrives after a second delivery commits the later refund state.
foreach ([['pending', 'succeeded', 'refunded'], ['pending', 'failed', 'failed'], ['succeeded', 'failed', 'failed']] as [$older, $newer, $expected]) {
    [$i, $s] = $withPayment(2000, 20);
    $s->refunds['foreign'] = (object) ['id' => 're_delayed', 'payment_intent' => 'pi_return',
        'currency' => 'usd', 'amount' => 500, 'created' => 1793400000, 'status' => $older, 'metadata' => (object) []];
    $normal = $GLOBALS['stripeHandler']; $committed = null; $interleaved = false;
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $gateway, $s, $newer, $expected, $returns, &$committed, &$interleaved) {
        $answer = $normal($verb, $path, $data, $request);
        if (!$interleaved && $path === '/refunds/re_delayed') {
            same('Canonical refund HTTP runs before the owner transaction', 0, DB::transactionLevel());
            $interleaved = true; $answer = clone $answer;
            $s->refunds['foreign']->status = $newer;
            $response = $gateway->webhook(eventRequest($s->refunds['foreign'], type: 'refund.updated'));
            $committed = $returns()['pi_return:stripe:refund:re_delayed'];
            check($response->getStatusCode() === 200 && $committed['state'] === $expected && $committed['due_at'] === null,
                'The later canonical refund response commits and is acknowledged first');
        }
        return $answer;
    };
    $settled = [payments(), moneyRows(), credits()];
    $response = $gateway->webhook(eventRequest($s->refunds['foreign'], type: 'refund.created'));
    $GLOBALS['stripeHandler'] = $normal;
    $summary = $gateway->invoiceReversalSummary($i);
    check($interleaved && $response->getStatusCode() === 200
        && $returns()['pi_return:stripe:refund:re_delayed'] === $committed
        && $refunded() === ($expected === 'refunded' ? 5.0 : 0.0)
        && $summary['totals'] === ['refunded' => $expected === 'refunded' ? 5.0 : 0.0,
            'open_disputes' => 0.0, 'lost_disputes' => 0.0, 'net_received' => $expected === 'refunded' ? 15.0 : 20.0]
        && count(audits()) === 1 && count(notices()) === 1 && !$s->posts
        && notices()[0]['title'] === ($expected === 'refunded' ? 'Refund sent' : 'Refund failed')
        && [payments(), moneyRows(), credits()] === $settled,
        'Delayed ' . $older . ' refund response preserves the committed ' . $newer . ' observation, cash totals and single notice');
}

// A refund made in the Stripe Dashboard emails the customer once, when Stripe confirms it.
foreach (['failed' => 0, 'succeeded' => 1] as $outcome => $mails) {
    [$i, $s] = $withPayment(2000, 20);
    $fact = fn () => $gateway->receiptPostingFacts($i->fresh())['receipts']['pi_return'];
    $s->refunds['dashboard'] = (object) ['id' => 're_dashboard', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 500,
        'created' => 1793400000, 'status' => 'pending', 'metadata' => (object) []];
    $gateway->webhook(eventRequest($s->refunds['dashboard'], type: 'refund.created'));
    same('A pending Dashboard refund emails nobody, is listed as on its way and the payment waits for it', [0, [$i->id], false], [$refundMails(), $gateway::pendingRefundInvoices(), $fact()['final']]);
    $s->refunds['dashboard']->status = $outcome;
    foreach (['refund.updated', 'refund.updated', 'refund.created'] as $type) $gateway->webhook(eventRequest($s->refunds['dashboard'], type: $type));
    same("A $outcome Dashboard refund's emails, however often Stripe sends it, and it is no longer on its way", [$mails, []], [$refundMails(), $gateway::pendingRefundInvoices()]);
    // The rest cannot be refunded here, so staff can read why.
    check($fact()['refundable_minor'] === 0 && !$fact()['final'] && $fact()['refund_refusal'], "After a $outcome Dashboard refund the refusal is shown");
}
$s->refunds['rest'] = (object) (['id' => 're_rest', 'amount' => 1500] + (array) $s->refunds['dashboard']);
$gateway->webhook(eventRequest($s->refunds['rest'], type: 'refund.created'));
check($refundMails() === 2 && $fact()['final'], 'Refunding the rest in Stripe emails once more and leaves nothing to refund');
// A return the whole Dashboard refund already paid is the same refund.
[$i, $s] = $withPayment(2000, 20);
$s->refunds['whole'] = (object) ['id' => 're_whole', 'payment_intent' => 'pi_return', 'charge' => 'ch_return', 'currency' => 'usd', 'amount' => 2000,
    'created' => 1793400000, 'status' => 'succeeded', 'metadata' => (object) []];
$s->intent->latest_charge->amount_refunded = 2000;
$gateway->webhook(eventRequest($s->refunds['whole'], type: 'refund.created'));
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:matched', 2000);
same('A return matched to a Dashboard refund sends no second email', 1, $refundMails());

// Captured invoice 53: a du_ dispute for 1200 USD cents, closed lost. Reuse spent-credit coverage.
[$i, $s] = $setup(1200, 2); $s->status = 'failed'; $deliver($s);
Credit::where('user_id', 7)->update(['amount' => 0]); // The customer has already spent all fallback credit.
// Use a non-midnight expiry to catch loss of paid hours during a suspension.
Carbon::setTestNow(now()->startOfSecond()); $paidThrough = now()->addDays(10)->setTime(8, 11, 33);
$lostHosting = nativeService([$i]); $lostHosting->update(['expires_at' => $paidThrough]);
$noExpiry = nativeService(); $i->items()->create(['quantity' => 1, 'price' => 0, 'description' => 'Fixture', 'reference_type' => Service::class, 'reference_id' => $noExpiry->id]);
config(['settings.cronjob_invoice' => 5]);
$s->dispute = (object) ['id' => 'du_123456789012345678901234', 'object' => 'dispute', 'livemode' => false,
    'charge' => 'ch_return', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 1200,
    'status' => 'needs_response', 'created' => 1793400001, 'evidence_details' => (object) ['due_by' => 1794182399], 'metadata' => (object) []];
unset($s->dispute->payment_intent); // Stripe can identify a dispute through its charge alone.
$event = eventRequest($s->dispute, type: 'charge.dispute.created');
$before = [count(audits()), count($noticesTo(99)), count($s->posts), payments(), $i->refresh()->status, moneyRows()];
$callCount = count($GLOBALS['stripeCalls']); $shown = count($noticesTo(7));
$gateway->webhook($event); $gateway->webhook($event);
check(!array_filter(array_slice($GLOBALS['stripeCalls'], $callCount), fn ($call) => $call[0] !== 'get'),
    'Dispute observation makes no provider money writes');
$work = $gateway->receiptReversalProjection($i, 'pi_return')[0];
check($work['status'] === 'open' && $work['needs_review'] && $work['credited_minor'] === 1000
    && $work['credit_balance_minor'] === 0 && $work['user_id'] === 7 && $work['customer'] === 'cus_owner'
    && $work['amount_minor'] === 1200 && count(audits()) === $before[0] + 1
    && count($noticesTo(99)) === $before[1] + 1,
    'A duplicate dispute after spent credit identifies the customer, reversal, credited amount and current balance once');
same('The summary gives staff the evidence deadline', 1794182399, $gateway->invoiceReversalSummary($i)['evidence_due']);
$rowFees = fn ($invoice) => array_column($gateway->invoiceReversalHistory($invoice), 'fee_minor', 'id');
same('A replayed dispute shows the customer one dashboard notice', $shown + 1, count($noticesTo(7)));
// A dispute open before deadlines were stored gets one on its next event; the replay audits, notifies and emails nothing.
$disputeRow = fn () => DB::table('ae_stripe_receipt_entries')->where('kind', 'dispute')->where('dispute_id', $s->dispute->id);
// What Stripe says of each dispute itself, by its ID.
$disputeFacts = fn ($invoice) => array_map(fn ($row) => array_intersect_key($row, ['dispute_reason' => 0, 'reply_sent_at' => 0, 'evidence_due' => 0]),
    array_column(array_filter($gateway->invoiceReversalSummary($invoice)['rows'], fn ($row) => $row['kind'] === 'dispute'), null, 'id'));
same('A dispute Stripe gave no reason has none, and its own due date',
    [$s->dispute->id => ['dispute_reason' => null, 'reply_sent_at' => null, 'evidence_due' => 1794182399]], $disputeFacts($i));
$s->dispute->reason = 'a_reason_stripe_adds_later';
$disputeRow()->update(['evidence_due_at' => null]); $outbox = DB::table('ae_stripe_outbox')->count(); $gateway->webhook($event);
same('A later event fills in the missing reason, in whatever word Stripe sends', 'a_reason_stripe_adds_later', $disputeFacts($i)[$s->dispute->id]['dispute_reason']);
check($gateway->invoiceReversalSummary($i)['evidence_due'] === 1794182399 && $gateway::evidenceDue()[$i->id] === 1794182399 && count(audits()) === $before[0] + 1
    && count($noticesTo(99)) === $before[1] + 1 && DB::table('ae_stripe_outbox')->count() === $outbox, 'An open dispute replay stores a missing evidence deadline and nothing else');
$audits = audits(); $audit = end($audits)['new_values']; $notices = $noticesTo(99);
check(($audit['stripe_id'] ?? null) === $s->dispute->id && !array_key_exists('id', $audit) && $work['id'] === $s->dispute->id,
    'Invoice reversal audits retain the full Stripe ID without the native integer ID cast, while receipt readers keep id');
check(!str_contains(end($notices)['body'], 'cus_owner')
    && $audit['credited_minor'] === 1000,
    'Staff reconciliation details stay in the invoice audit rather than the bell');
// Submitted evidence keeps the dispute open with its money held, but nothing is due, so it leaves the staff queue.
$firstSeen = now();
$s->dispute->status = 'under_review'; $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
check($gateway->receiptReversalProjection($i, 'pi_return')[0]['status'] === 'open' && !isset($gateway::evidenceDue()[$i->id])
    && $gateway->invoiceReversalSummary($i)['evidence_due'] === null, 'A dispute with its evidence submitted stays open and has no evidence due');
Carbon::setTestNow($firstSeen->copy()->addMinute()); $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
Carbon::setTestNow($firstSeen);
same('Submitted evidence has the time it was first seen sent, which the next event keeps',
    ['dispute_reason' => 'a_reason_stripe_adds_later', 'reply_sent_at' => $firstSeen->getTimestamp(), 'evidence_due' => null], $disputeFacts($i)[$s->dispute->id]);
same('An open dispute lists its invoice', [$i->id], $gateway::openDisputes());
$s->dispute->status = 'lost';
$s->dispute->created = 1793489520;
$s->dispute->balance_transactions = [disputeEntry(-1200, 1500)];
foreach (['charge.dispute.updated', 'charge.dispute.closed'] as $type) {
    $closed = eventRequest($s->dispute, type: $type);
    $gateway->webhook($closed); $gateway->webhook($closed);
}
same('A lost dispute moves its invoice from the open list to the lost one', [[], [$i->id]], [$gateway::openDisputes(), $gateway::lostDisputeInvoices()]);
check($gateway->receiptReversalProjection($i, 'pi_return')[0]['status'] === 'lost' && credits()['7:usd'] === 0.0 && $gateway->receiptPostingFacts($i)['receipts']['pi_return']['final']
    && count(audits()) === $before[0] + 2 && count($noticesTo(99)) === $before[1] + 2
    && count($s->posts) === $before[2] && count(payments()) === 3 && $net() === -10.0 && $i->refresh()->status === $before[4],
    'Losing a chargeback retains finance work without debiting spent credit, refunding again or changing invoice status, and no refund applies');
same('Dispute provider creation date survives a later loss', 1793400001, $returns()['pi_return:stripe:dispute:'.$s->dispute->id]['provider_created_at']);
$s->dispute->balance_transactions[0]->fee = 2000; $gateway->webhook($closed);
check((float) DB::table('invoice_transactions')->where('transaction_id', 'ae-loss-' . hash('sha256', 'pi_return:stripe:dispute:' . $s->dispute->id))->value('fee') === 15.0
    && $gateway->invoiceReversalSummary($i)['dispute_fees'] === 15.0, 'A lost dispute records the dispute fee once, on its loss row and in the summary');
$bill = Invoice::where('id', '!=', $i->id)->sole();
$told = $noticesTo(99);
check(str_contains(end($told)['body'], Paymenter\Extensions\Gateways\AeStripe\Notices\Staff::invoiceLabel($bill)), 'The loss names the invoice that bills it again');
check($bill->status === 'pending' && $bill->total === 12.0 && $bill->items()->whereNotNull('reference_type')->doesntExist()
    && $bill->due_at->toDateString() === now()->addDays(5)->toDateString() && $lostHosting->fresh()->status === 'suspended'
    && $lostHosting->fresh()->expires_at->toDateString() === $bill->due_at->toDateString(),
    'Lost bills the lost amount once, on a plain invoice due after the configured notice, and the held service expires on that date');
check($gateway->accountDisputes($owner) === [['invoice_id' => $i->id, 'dispute' => 'stripe:dispute:' . $s->dispute->id,
    'amount_minor' => 1200, 'state' => 'lost', 'bill_invoice_id' => $bill->id]], 'The account read reports the loss with its unpaid bill');
// A loss whose bill staff deleted asks for nothing more: nothing is left to review and the dispute is closed.
$disputeRow()->update(['bill_invoice_id' => 0]);
same('A loss whose bill is gone has nothing left to review', 'cleared', $gateway->receiptReversalProjection($i, 'pi_return')[0]['review_status']);
same('A loss whose bill is gone is closed on the account', 'closed', $gateway->accountDisputes($owner)[0]['state']);
$disputeRow()->update(['bill_invoice_id' => $bill->id]);
Carbon::setTestNow(now()->addSeconds(209)); App\Helpers\ExtensionHelper::addPayment($bill, null, 12);
same('Payment restores the original expiry to the second', $paidThrough->copy()->addSeconds(209)->format('Y-m-d H:i:s'),
    $lostHosting->fresh()->getRawOriginal('expires_at'));
check($bill->fresh()->status === 'paid' && $lostHosting->fresh()->status === 'active' && !$marked($lostHosting)
    && $gateway->accountDisputes($owner)[0]['state'] === 'closed',
    'Payment restores the service and closes the dispute');
Carbon::setTestNow();
check($noExpiry->fresh()->status === 'active' && $noExpiry->fresh()->expires_at === null, 'A held service with no expiry before the dispute has none after its bill is paid');
auth()->login($owner);

// The whole payment was refunded and the bank then took it again: that loss is held, booked and billed in full.
[$i, $s] = $withPayment(12000, 120);
$hosting = nativeService([$i]); $hosting->update(['expires_at' => now()->addDays(10)]); $term = $hosting->fresh()->getRawOriginal('expires_at');
Credit::create(['user_id' => $owner->id, 'currency_code' => 'USD', 'amount' => 50]);
$s->refunds['full'] = (object) ['id' => 're_full', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 12000, 'status' => 'succeeded'];
$gateway->webhook(eventRequest($s->refunds['full'], type: 'refund.created'));
$s->dispute = (object) ['id' => 'du_again', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 12000, 'status' => 'needs_response',
    'balance_transactions' => [disputeEntry(-12000, 1500)]];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
$disputeMail = fn ($hosting) => str_replace($hosting->label, '', array_column($noticesTo(7), 'body', 'title')['Payment disputed']);
$refundedMail = $disputeMail($hosting);
$receipt = fn () => $gateway->receiptPostingFacts($i->fresh())['receipts']['pi_return'];
same('A dispute opened after a full refund holds its full amount', ['refunded' => 120.0, 'open_disputes' => 120.0, 'lost_disputes' => 0.0, 'net_received' => -120.0],
    $gateway->invoiceReversalSummary($i)['totals']);
same('The open dispute is reserved beyond the refund and leaves nothing to refund', [12000, 0], [$receipt()['reservation'], $receipt()['refundable_minor']]);
same('An open dispute already shows the fee Stripe took', 15.0, $gateway->invoiceReversalSummary($i)['dispute_fees']);
$s->dispute->status = 'lost';
$closed = eventRequest($s->dispute, type: 'charge.dispute.closed');
$gateway->webhook($closed); $settled = [payments(), moneyRows(), credits(), Invoice::count()]; $gateway->webhook($closed);
same('A lost dispute after a full refund books the whole loss', ['refunded' => 120.0, 'open_disputes' => 0.0, 'lost_disputes' => 120.0, 'net_received' => -120.0],
    $gateway->invoiceReversalSummary($i)['totals']);
$bill = Invoice::where('id', '!=', $i->id)->sole();
check($net() === -120.0 && $gateway->invoiceReversalSummary($i)['dispute_fees'] === 15.0 && $bill->total === 120.0 && $bill->remaining === 120.0
    && $hosting->fresh()->status === 'suspended' && $gateway->accountDisputes($owner)[0]['state'] === 'lost',
    'The loss and its fee are recorded, billed once and keep the hosting suspended');
check([$receipt()['loss'], $receipt()['refundable_minor'], $receipt()['final'], $receipt()['invalid']] === [12000, 0, true, false]
    && [payments(), moneyRows(), credits(), Invoice::count()] === $settled && credits() === ['7:usd' => 50.0],
    'Its replay moves nothing, no refund applies and credit the invoice did not buy stays');
$stays = fn ($hosting, $term) => [$hosting->fresh()->status, $hosting->fresh()->getRawOriginal('expires_at') === $term, $marked($hosting)];
same('After a full refund the billed loss leaves the hosting suspended at its paid-through date', ['suspended', true, false], $stays($hosting, $term));
check($gateway::paymentReturned($hosting->fresh()), 'Hosting whose whole payment was refunded is reported as returned');
same('The billed loss leaves nothing to review on the refund', 'cleared', $gateway->invoiceReversalReviews($i)['refund:re_full']['review_status']);
$audits = audits();
same('The loss audit names the hosting that stays suspended', $hosting->label, end($audits)['new_values']['kept_suspended'] ?? null);
App\Helpers\ExtensionHelper::addPayment($bill, null, 120);
check($stays($hosting, $term) === ['suspended', true, false] && $gateway->accountDisputes($owner)[0]['state'] === 'closed', 'Paying that bill closes the dispute and does not restart the hosting');
$s->dispute->status = 'won'; $s->dispute->balance_transactions[] = disputeEntry(12000);
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
same('A won dispute keeps the fee Stripe does not return', 15.0, $gateway->invoiceReversalSummary($i)['dispute_fees']);
same('That fee is on the dispute row and on no refund row', ['du_again' => 1500], $rowFees($i));
check($gateway->invoiceReversalSummary($i)['totals'] === ['refunded' => 120.0, 'open_disputes' => 0.0, 'lost_disputes' => 0.0, 'net_received' => 0.0]
    && $gateway->invoiceReversalReviews($i)['dispute:du_again']['bill_paid_minor'] === 12000, 'A later win reverses the whole loss and flags the paid bill');
// The refund can reach us after the dispute opened, or after its loss was billed. Neither a paid bill nor a win restarts the hosting.
foreach (['lost before the refund' => ['lost', null], 'lost after the refund' => [null, 'lost'], 'won after the refund' => [null, 'won']] as $case => [$before, $after]) {
    [$i, $s] = $withPayment(12000, 120);
    $hosting = nativeService([$i]); $hosting->update(['expires_at' => now()->addDays(10)]); $term = $hosting->fresh()->getRawOriginal('expires_at');
    $s->dispute = (object) ['id' => 'du_order', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 12000, 'status' => 'needs_response'];
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
    check($disputeMail($hosting) !== $refundedMail, 'Only the notice of a dispute on a payment not yet refunded says the suspension waits for the dispute');
    $close = function (?string $status) use ($gateway, $s) {
        if ($status) { $s->dispute->status = $status; $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed')); }
    };
    $close($before);
    $s->refunds['full'] = (object) ['id' => 're_full', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 12000, 'status' => 'succeeded'];
    $gateway->webhook(eventRequest($s->refunds['full'], type: 'refund.created'));
    $close($after);
    $bill = Invoice::where('id', '!=', $i->id)->first();
    same("Dispute $case: the bill asks for what Stripe kept", $after === 'won' ? null : 120.0, $bill?->total);
    if ($bill) App\Helpers\ExtensionHelper::addPayment($bill, null, 120);
    same("Dispute $case: the hosting stays suspended at its paid-through date", ['suspended', true, false], $stays($hosting, $term));
}

// Our own refund was still pending when the bank took the payment back. Its completion releases the hosting before the bill is paid.
[$i, $s] = $withPayment(12000, 120);
$hosting = nativeService([$i]); $hosting->update(['expires_at' => now()->addDays(10)]); $term = $hosting->fresh()->getRawOriginal('expires_at');
$s->status = 'pending'; $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:own', 12000);
check($gateway::pendingRefundInvoices() === [$i->id] && !$gateway::paymentReturned($hosting->fresh()), 'A refund on its way lists its invoice and is not yet money returned');
$s->dispute = (object) ['id' => 'du_own', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 12000, 'status' => 'lost'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
$own = array_values($s->refunds)[0]; $gateway->webhook(eventRequest($own, type: 'refund.updated'));
same('Our own refund in review is on the staff list', ['review', [$i->id]], [$status($i, 'domains:own')['state'], $gateway::refundReviews()]);
same('Our own refund in review is still on its way until Stripe confirms it', [$i->id], $gateway::pendingRefundInvoices());
$own->status = 'succeeded'; $gateway->webhook(eventRequest($own, type: 'refund.updated'));
$kept = array_column(array_column(audits(), 'new_values'), 'kept_suspended');
same('A confirmed refund is no longer on its way, even while staff still review it', ['review', []], [$status($i, 'domains:own')['state'], $gateway::pendingRefundInvoices()]);
same('Our own refund completing after the loss keeps the hosting suspended at its paid-through date and says so', [['suspended', true, false], [$hosting->label]], [$stays($hosting, $term), $kept]);

// The host's dispute fee is a second line on the bill, once, and only when Stripe charged a fee for the dispute.
foreach (['a fee set' => ['25.00', 1500, [120.0, 25.0]], 'no fee set' => ['', 1500, [120.0]], 'a fee set but none from Stripe' => ['25.00', 0, [120.0]]] as $case => [$setting, $charged, $lines]) {
    $gateway->config['stripe_dispute_fee'] = $setting;
    [$i, $s] = $withPayment(12000, 120); $hosting = nativeService([$i]);
    $s->dispute = (object) ['id' => 'du_fee', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 12000, 'status' => 'needs_response',
        'balance_transactions' => [disputeEntry(-12000, $charged)]];
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
    same("With $case, an open dispute bills nothing", 1, Invoice::count());
    $s->dispute->status = 'lost'; $s->dispute->balance_transactions[] = disputeEntry(0, $charged);
    $closed = eventRequest($s->dispute, type: 'charge.dispute.closed');
    $gateway->webhook($closed); $gateway->webhook($closed);
    $bill = Invoice::where('id', '!=', $i->id)->sole(); $audits = audits();
    same("With $case, a replayed loss bills these lines once", [$lines, array_sum($lines)], [$bill->items()->orderBy('id')->pluck('price')->map(fn ($price) => (float) $price)->all(), $bill->total]);
    $amount = fn (string $fact): ?float => isset(end($audits)['new_values'][$fact]) ? (float) preg_replace('/[^0-9.]/', '', end($audits)['new_values'][$fact]) : null;
    same("With $case, the audit keeps the customer's fee apart from Stripe's", [$lines[1] ?? null, (float) ($charged * 2 / 100)], [$amount('dispute_fee'), $amount('stripe_fee')]);
    check(DomainsRenewal::paysForDomain($bill), "With $case, the bill stays out of automatic refunds");
    App\Helpers\ExtensionHelper::addPayment($bill, null, 120);
    same("With $case, paying the loss alone restarts the hosting only when that is the whole bill", count($lines) > 1 ? 'suspended' : 'active', $hosting->fresh()->status);
    if (count($lines) > 1) App\Helpers\ExtensionHelper::addPayment($bill, null, 25);
    same("With $case, the paid bill restarts the hosting and closes the dispute", ['active', 'closed'], [$hosting->fresh()->status, $gateway->accountDisputes($owner)[0]['state']]);
    $s->dispute->status = 'won'; $s->dispute->balance_transactions[] = disputeEntry(12000);
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
    same("With $case, a late win asks staff to check all that was paid on the bill", (int) (array_sum($lines) * 100), $gateway->invoiceReversalReviews($i)['dispute:du_fee']['bill_paid_minor']);
}
$gateway->config['stripe_dispute_fee'] = null;

// The bank disputes the whole payment after a $40 refund, and Stripe puts the refunded part back: only what it kept is lost.
foreach (['before the close', 'after the close, bill unpaid', 'after the close, bill paid', 'after the close, bill cancelled'] as $case) {
    [$i, $s] = $withPayment(12000, 120); $hosting = nativeService([$i]);
    $s->refunds['part'] = (object) ['id' => 're_part', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 4000, 'status' => 'succeeded'];
    $gateway->webhook(eventRequest($s->refunds['part'], type: 'refund.created'));
    $s->dispute = (object) ['id' => 'du_part', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 12000, 'status' => 'needs_response',
        'balance_transactions' => [disputeEntry(-12000, 1500)]];
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
    $s->dispute->status = 'lost'; $billed = 120.0;
    if ($case === 'before the close') {
        // Stripe can also lower the amount of the same dispute.
        $s->dispute->balance_transactions[] = disputeEntry(4000); $s->dispute->amount = 8000; $billed = 80.0;
    }
    $closed = eventRequest($s->dispute, type: 'charge.dispute.closed');
    $gateway->webhook($closed);
    $bill = Invoice::where('id', '!=', $i->id)->sole();
    same("Refunded money given back $case: the bill asks for what Stripe kept then", [$billed, -$billed], [$bill->total, (float) $loss('du_part')->amount]);
    if ($case !== 'before the close') {
        if ($case === 'after the close, bill paid') {
            App\Helpers\ExtensionHelper::addPayment($bill, null, 120);
            same('After a partial refund, paying the bill restarts the hosting', 'active', $hosting->fresh()->status);
        }
        if ($case === 'after the close, bill cancelled') $bill->update(['status' => 'cancelled']);
        $alerts = count($noticesTo(99)); $audited = count(audits()); $issued = [$bill->fresh()->total, $bill->fresh()->remaining];
        $s->dispute->balance_transactions[] = disputeEntry(4000);
        $given = eventRequest($s->dispute, type: 'charge.dispute.funds_reinstated');
        $gateway->webhook($given); $gateway->webhook($given); $gateway->webhook($closed);
        $label = Paymenter\Extensions\Gateways\AeStripe\Notices\Staff::invoiceLabel($bill); $told = $noticesTo(99);
        same("Money given back $case is audited once and tells staff once", [$alerts + 1, $audited + 1], [count($told), count(audits())]);
        same("Money given back $case names the amount, and the bill unless it was cancelled", [true, $case !== 'after the close, bill cancelled'],
            [str_contains(end($told)['body'], '$40.00'), str_contains(end($told)['body'], $label)]);
        same('The issued bill does not change by itself', $issued, [$bill->fresh()->total, $bill->fresh()->remaining]);
    }
    same("Refunded money given back $case: the books match Stripe", ['refunded' => 40.0, 'open_disputes' => 0.0, 'lost_disputes' => 80.0, 'net_received' => 0.0],
        $gateway->invoiceReversalSummary($i)['totals']);
    check((float) $loss('du_part')->amount === -80.0 && !$gateway->receiptPostingFacts($i)['invalid'] && Invoice::count() === 2 && $gateway->invoiceReversalSummary($i)['dispute_fees'] === 15.0,
        "Refunded money given back $case leaves one loss row, one bill and the fee");
}
// The bill is the original invoice, which takes no dispute fee: money given back lowers its balance at once, which can leave an overpayment.
$gateway->config['stripe_dispute_fee'] = '25.00';
[$i, $s] = $withPayment(6000, 100);
$s->dispute = (object) ['id' => 'du_original', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 6000, 'status' => 'lost', 'balance_transactions' => [disputeEntry(-6000, 1500)]];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
App\Helpers\ExtensionHelper::addPayment($i, null, 80);
$s->dispute->balance_transactions[] = disputeEntry(4000);
$given = eventRequest($s->dispute, type: 'charge.dispute.funds_reinstated');
$gateway->webhook($given); $gateway->webhook($given);
$told = $noticesTo(99);
same('Money given back on the original invoice settles it and tells staff once, with the amount', ['paid', 120.0, 2, true],
    [$i->fresh()->status, $net(), count($told), str_contains(end($told)['body'], '$40.00')]);
$gateway->config['stripe_dispute_fee'] = null;

// Everything given back is no loss, and a loss Stripe shows no entries for is refused until it does.
[$i, $s] = $withPayment(2000, 20);
$s->dispute = (object) ['id' => 'du_none', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => 'lost', 'balance_transactions' => []];
$closed = eventRequest($s->dispute, type: 'charge.dispute.closed');
rejects(fn () => $gateway->webhook($closed), 'HTTP 409');
check(!$returns() && Invoice::count() === 1, 'A loss without balance entries records nothing');
$s->dispute->balance_transactions = [disputeEntry(-2000), disputeEntry(2000)];
$gateway->webhook($closed); $gateway->webhook($closed);
check($returns()['pi_return:stripe:dispute:du_none']['state'] === 'lost' && Invoice::count() === 1 && !$loss('du_none') && $net() === 20.0
    && $gateway->accountDisputes($owner)[0]['state'] === 'closed', 'A loss of which Stripe kept nothing is closed with no bill');
same('A dispute Stripe charged nothing for has a known fee of zero', ['du_none' => 0], $rowFees($i));

// The bank's exchange rate can make a dispute larger than its payment. It is held and billed like any other.
[$i, $s] = $withPayment(10000, 100);
$s->dispute = (object) ['id' => 'du_above', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 10786, 'status' => 'needs_response'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
same('A dispute above its payment is held in full', ['refunded' => 0.0, 'open_disputes' => 107.86, 'lost_disputes' => 0.0, 'net_received' => -7.86],
    $gateway->invoiceReversalSummary($i)['totals']);
$s->dispute->status = 'lost'; $closed = eventRequest($s->dispute, type: 'charge.dispute.closed');
$gateway->webhook($closed); $gateway->webhook($closed);
same('A lost dispute above its payment is billed in full', [107.86, -7.86, false],
    [Invoice::where('id', '!=', $i->id)->sole()->total, round($net(), 2), $gateway->receiptPostingFacts($i)['invalid']]);

// Staff cancel a dispute bill that the customer part paid with account credit, as a panel cancellation does: the credit goes back then, and a later win adds none.
[$i, $s] = $withPayment(10000, 100);
$s->dispute = (object) ['id' => 'du_waived', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 10000, 'status' => 'lost'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
$bill = Invoice::where('id', '!=', $i->id)->sole();
App\Helpers\ExtensionHelper::addPayment($bill, null, 40, isCreditTransaction: true); $paid = $bill->transactions()->sole();
App\Helpers\ExtensionHelper::addPayment($bill, null, -40, transactionId: 'staff-cancel-return:' . $paid->id, isCreditTransaction: true);
Credit::create(['user_id' => $owner->id, 'currency_code' => 'USD', 'amount' => 40]);
$bill->fresh()->update(['status' => 'cancelled']);
$s->dispute->status = 'won'; $won = eventRequest($s->dispute, type: 'charge.dispute.closed');
$gateway->webhook($won); $gateway->webhook($won);
same('A win after staff cancelled the bill does not return its credit again', ['7:usd' => 40.0], credits());

// A lost account credit top-up is billed in full and its credit left alone: the pooled balance does not say which payment bought what is unused.
[$i, $s] = $setup(10000, 100); $i->items()->update(['reference_type' => Credit::class]); $deliver($s);
Credit::where('user_id', $owner->id)->update(['amount' => 40]);
$s->dispute = (object) ['id' => 'du_topup', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 10000, 'status' => 'lost'];
$closed = eventRequest($s->dispute, type: 'charge.dispute.closed');
$gateway->webhook($closed); $gateway->webhook($closed);
$bill = Invoice::where('id', '!=', $i->id)->sole();
same('A lost top-up is billed in full once and leaves the account credit alone', [100.0, 100.0, 'pending', ['7:usd' => 40.0]], [$bill->total, $bill->remaining, $bill->status, credits()]);

// Each lost dispute posts its own amount, whatever was refunded before or fails later.
[$i, $s] = $withPayment(10000, 100);
$s->refunds['re_overlap'] = (object) ['id' => 're_overlap', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 3000, 'status' => 'succeeded'];
$gateway->webhook(eventRequest($s->refunds['re_overlap'], type: 'refund.created'));
foreach (['du_b' => 10000, 'du_a' => 4000] as $id => $amount) {
    $s->dispute = (object) ['id' => $id, 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => $amount, 'status' => 'lost'];
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
}
check($refunded() === 30.0 && (float) $loss('du_a')->amount === -40.0 && (float) $loss('du_b')->amount === -100.0
    && $net() === -70.0 && $i->fresh()->remaining === 140.0 && (float) $i->adjustmentNotes()->sole()->amount === -30.0
    && $gateway->invoiceReversalSummary($i)['overlap'],
    'Each loss posts in full beside the refund; only the refund takes a credit note');
$lossId = $loss('du_b')->id;
rejects(fn () => InvoiceTransaction::findOrFail($lossId)->delete(), 'HTTP 403');
$s->refunds['re_overlap']->status = 'failed';
$gateway->webhook(eventRequest($s->refunds['re_overlap'], type: 'refund.failed'));
$gateway->webhook(eventRequest($s->refunds['re_overlap'], type: 'refund.failed'));
check($refunded() === 0.0 && (float) $loss('du_b')->amount === -100.0 && $loss('du_b')->id === $lossId
    && count(payments()) === 3 && $net() === -40.0 && !credits(),
    'Canonical refund failure leaves the losses alone, with no extra cash posting or credit on replay');

// A failed outside refund can release enough funding to pay the invoice beside its losses.
[$i, $s] = $withPayment(6000, 100);
$s->refunds['overlap'] = (object) ['id' => 're_overlap', 'payment_intent' => 'pi_return',
    'currency' => 'usd', 'amount' => 3000, 'status' => 'succeeded'];
$gateway->webhook(eventRequest($s->refunds['overlap'], type: 'refund.created'));
foreach (['du_a' => 3000, 'du_b' => 1000] as $id => $amount) {
    $s->dispute = (object) ['id' => $id, 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => $amount, 'status' => 'lost'];
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
}
App\Helpers\ExtensionHelper::addPayment($i, null, 80);
check($refunded() === 30.0 && (float) $loss('du_a')->amount === -30.0 && (float) $loss('du_b')->amount === -10.0
    && $net() === 70.0 && $i->fresh()->status === 'pending', 'The refund and both losses leave the invoice short before the refund fails');
$lossId = $loss('du_a')->id;
$attempted = 0;
beforeWrite('invoices', function ($values) use (&$attempted) {
    if (($values['status'] ?? null) !== 'paid') return;
    ++$attempted;
    throw new RuntimeException('Native Paid write refused');
});
$s->refunds['overlap']->status = 'failed';
try {
    $gateway->webhook(eventRequest($s->refunds['overlap'], type: 'refund.failed'));
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'Native Paid write refused') throw $e;
} finally { beforeWrite('invoices', null); }
check($attempted > 0, 'The released refund attempts native Paid');
check($returns()['pi_return:stripe:refund:re_overlap']['state'] === 'failed'
    && $refunded() === 0.0 && $loss('du_a')->id === $lossId && (float) $loss('du_a')->amount === -30.0
    && (float) $loss('du_b')->amount === -10.0 && $net() === 100.0
    && $i->fresh()->remaining === 0.0 && $i->fresh()->status === 'pending' && count(payments()) === 4 && !credits(),
    'Paid refusal preserves the failed refund and both loss postings with no remaining debt');

// Equal gross receipts have different spendable shares after one loss.
[$i, $s] = $withPayment(10000, 200);
$s->intent->id = 'pi_second'; $deliver($s);
$s->dispute = (object) ['id' => 'du_share', 'payment_intent' => 'pi_second',
    'currency' => 'usd', 'amount' => 7000, 'status' => 'lost'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
$readFacts = fn ($i) => DB::transaction(fn () => $gateway->receiptPostingFacts(
    \Paymenter\Extensions\Gateways\AeStripe\NativeMoneyGuard::lockedInvoice($i->id), locked: true));
$facts = $readFacts($i);
$first = $facts['receipts']['pi_return']; $second = $facts['receipts']['pi_second'];
$key = 'ae-loss-' . hash('sha256', 'pi_second:stripe:dispute:du_share');
check($facts['authoritative'] && !$facts['invalid'] && !$facts['hold'] && $net() === 130.0
    && $first['receipt_id'] === InvoiceTransaction::where('transaction_id', 'pi_return')->sole()->id
    && $second['receipt_id'] === InvoiceTransaction::where('transaction_id', 'pi_second')->sole()->id
    && $first['gross'] === 10000 && $first['actual'] === 0 && $second['gross'] === 10000
    && $second['refunded'] === 0 && $second['credit'] === 0 && $second['loss'] === 7000
    && $second['actual'] === 7000 && $second['reservation'] === 0
    && $second['movements'][$key] === [-7000, false]
    && $second['dispute_losses']['stripe:dispute:du_share'] === ['key' => $key, 'amount_minor' => 7000],
    'Verified native receipt facts attribute the posted loss only to its original receipt');
$advisory = $gateway->receiptPostingFacts($i);
check(!$advisory['authoritative'] && $advisory['receipts'] === $facts['receipts'],
    'An unlocked read exposes the same local facts but does not authorize money');
DB::table('invoice_transactions')->where('transaction_id', $key)->update(['amount' => -60]);
$broken = $readFacts($i);
check($broken['invalid'] && $broken['hold'] && !$broken['receipts']['pi_return']['invalid']
    && $broken['receipts']['pi_second']['invalid'], 'A mismatched native loss invalidates its receipt and invoice authority');

DB::table('invoice_transactions')->where('transaction_id', $key)->update(['amount' => -70]);
$s->intent->id = 'pi_return';
$s->refunds['outside'] = (object) ['id' => 're_share', 'payment_intent' => 'pi_return',
    'currency' => 'usd', 'amount' => 2000, 'status' => 'pending'];
$gateway->webhook(eventRequest($s->refunds['outside'], type: 'refund.updated'));
$pending = $readFacts($i);
check(!$pending['invalid'] && $pending['hold'] && $pending['receipts']['pi_return']['reservation'] === 2000
    && $pending['receipts']['pi_second']['reservation'] === 0, 'Pending cash reserves only its original receipt');
$s->refunds['outside']->status = 'succeeded';
$gateway->webhook(eventRequest($s->refunds['outside'], type: 'refund.updated'));
$completed = $readFacts($i)['receipts']['pi_return'];
check(!$completed['invalid'] && $completed['refunded'] === 2000 && $completed['reservation'] === 0
    && $completed['confirmed_refunds'] === ['refund:re_share' => 2000], 'Confirmed cash replaces its reservation');

[$i, $s] = $setup(1200, 2); $s->status = 'failed'; $deliver($s);
$credited = $readFacts($i)['receipts']['pi_return']; $return = $status($i);
check(!$credited['invalid'] && $credited['credit'] === 1000 && $credited['refunded'] === 0
    && $credited['movements'][$return['key']] === [-1000, true]
    && $credited['credit_allocations']['excess'] === ['key' => $return['key'], 'credit_id' => $return['credit_id'], 'amount_minor' => 1000],
    'Posted credit retains its original receipt, allocation and native movement identity');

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

// Every staff invoice notice must open Paymenter's clustered invoice resource.
[$i, $s] = $withPayment(1099, 10.99);
foreach (['refund' => 're_notice', 'dispute' => 'du_notice'] as $kind => $id) {
    $object = (object) ['id' => $id, 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100,
        'status' => $kind === 'refund' ? 'succeeded' : 'needs_response', 'metadata' => (object) []];
    if ($kind === 'refund') $s->refunds['foreign'] = $object;
    else $s->dispute = $object;
    $gateway->webhook(eventRequest($object, type: $kind === 'refund' ? 'refund.created' : 'charge.dispute.created'));
}
$links = array_column($noticesTo(99), 'url');
[$i, $s] = $setup();
$s->intent->latest_charge->disputed = true; $deliver($s);
invoke($gateway, 'withPaymentLock', $i, function ($user, $invoice) use ($gateway, $s) {
    seedCheckoutCommand($invoice, ['key' => 'notice-review', 'state' => 'hold', 'reason' => 'Unknown payment']);
    invoke($gateway, 'recordPaymentReview', $invoice, $s->intent, 'currency mismatch');
});
invoke($gateway, 'sendAttemptReview', $i);
$links = array_merge($links, array_column(array_filter(notices(), fn ($notice) => $notice['user_id'] !== $i->user_id), 'url'));
check($links === array_fill(0, 5, url('/admin/invoice/invoices/' . $i->id . '/edit')),
    'Refund, dispute, return, checkout and charge recovery notices open the native staff invoice page');

// The card issuer's fraud warning tells staff once and changes nothing else about the payment.
[$i, $s] = $withPayment(12000, 120);
$recorded = fn () => [payments(), moneyRows(), credits(), audits(), $returns(), $refunded(), $i->fresh()->status, count($s->posts)];
$settled = $recorded(); $shown = count(notices());
$warn = fn (array $values = []) => $gateway->webhook(eventRequest((object) ($values + ['id' => 'issfr_first', 'object' => 'radar.early_fraud_warning',
    'actionable' => true, 'charge' => 'ch_return', 'payment_intent' => 'pi_return', 'created' => 1793400000, 'fraud_type' => 'misc', 'livemode' => false]),
    type: 'radar.early_fraud_warning.created'));
$warn(['id' => 'issfr_closed', 'actionable' => false]);
same('A warning on a payment already refunded or disputed tells staff nothing', $shown, count(notices()));
foreach (['refunded', 'disputed'] as $since) {
    $s->intent->latest_charge->{$since} = true;
    $warn(['id' => 'issfr_' . $since]);
    $s->intent->latest_charge->{$since} = false;
}
same('A warning delivered late, after the payment was refunded or disputed, tells staff nothing', $shown, count(notices()));
$other = Gateway::create(['name' => 'Other', 'extension' => 'Other', 'type' => 'gateway', 'enabled' => true]);
$ours = InvoiceTransaction::where('transaction_id', 'pi_return')->value('gateway_id');
InvoiceTransaction::where('transaction_id', 'pi_return')->update(['gateway_id' => $other->id]);
$warn(['id' => 'issfr_foreign']);
same('A warning on another gateway\'s payment tells staff nothing', $shown, count(notices()));
InvoiceTransaction::where('transaction_id', 'pi_return')->update(['gateway_id' => $ours]);
$other->forceDelete();
$warn(); $warn();
$sent = array_slice(notices(), $shown);
check(count($sent) === 1 && $sent[0]['user_id'] === 99 && $sent[0]['url'] === url('/admin/invoice/invoices/' . $i->id . '/edit')
    && str_contains($sent[0]['body'], 'INV-12') && str_contains($sent[0]['body'], '$120.00'),
    'A redelivered fraud warning is one staff notice that names the payment and opens its invoice');
same('A fraud warning changes nothing about the payment', $settled, $recorded());

// A staff role without access to the destination must not receive invoice details.
[$i, $s] = $withPayment(1099, 10.99);
$restricted = [];
foreach ([98 => ['admin.invoices.viewAny', 'admin.invoices.view'], 97 => ['admin.invoices.view', 'admin.invoices.update']] as $id => $permissions) {
    $role = Role::create(['name' => 'Limited ' . $id, 'permissions' => $permissions]);
    $restricted[] = User::forceCreate(['id' => $id, 'first_name' => 'Limited', 'last_name' => (string) $id, 'email' => 'staff' . $id . '@example.test', 'password' => 'synthetic', 'role_id' => $role->id]);
}
$s->refunds['foreign'] = clone $foreign; $s->refunds['foreign']->status = 'succeeded';
$gateway->webhook($request);
check(array_column(notices(), 'user_id') === [99], 'Only staff who can open the invoice edit destination receive a reversal notice');
foreach ($restricted as $limited) { $role = $limited->role; $limited->delete(); $role->delete(); }

// A Stripe refund on a payment the bundled gateway took before the move: claimed once when it matches, else one staff notice.
$bundled = Gateway::create(['name' => 'Stripe', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => true]);
$bundled->delete();
foreach (['cus_owner' => true, 'cus_other' => false] as $customer => $claimed) {
    [$i, $s] = $setup(2000, 20);
    $i->transactions()->create(['gateway_id' => $bundled->id, 'amount' => 20, 'transaction_id' => 'pi_return', 'status' => 'succeeded']);
    $s->intent->customer = $customer; $s->intent->metadata = (object) ['invoice_id' => '810'];
    $s->refunds['foreign'] = (object) ['id' => 're_premove', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 500,
        'created' => 1793400000, 'status' => 'succeeded', 'metadata' => (object) []];
    foreach (['refund.created', 'refund.created', 'refund.updated'] as $type) $gateway->webhook(eventRequest($s->refunds['foreign'], type: $type));
    $titles = array_column(notices(), 'title');
    check($claimed ? payments()['810:pi_return']['gateway'] === 'AeStripe' && $refunded() === 5.0 && count(audits()) === 1
            && array_keys($returns()) === ['pi_return:stripe:refund:re_premove'] && $titles === ['Refund sent']
        : payments()['810:pi_return']['gateway'] === null && $refunded() === 0.0 && !audits() && !$returns()
            && !DB::table('ae_stripe_receipts')->exists() && $titles === ['Stripe refund not recorded'] && notices()[0]['user_id'] === 99,
        $claimed ? 'A matching refund on a pre-move payment is claimed and recorded once' : 'A mismatched refund on a pre-move payment records nothing and tells staff once');
}
// A pre-move payment already partly refunded is never claimed: its dispute opening and later loss each tell staff once.
[$i, $s] = $setup(2000, 20);
$i->transactions()->create(['gateway_id' => $bundled->id, 'amount' => 20, 'refunded_amount' => 5, 'transaction_id' => 'pi_return', 'status' => 'succeeded']);
$s->intent->metadata = (object) ['invoice_id' => '810'];
$s->dispute = (object) ['id' => 'dp_premove', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 1500, 'status' => 'needs_response'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
$openingRecipients = array_column(notices(), 'user_id');
$s->dispute->status = 'lost';
foreach (['charge.dispute.closed', 'charge.dispute.closed', 'charge.dispute.updated'] as $type) $gateway->webhook(eventRequest($s->dispute, type: $type));
check($openingRecipients === [99] && array_column(notices(), 'user_id') === [99, 99]
    && payments()['810:pi_return']['gateway'] === null && $refunded() === 5.0 && !audits() && !$returns() && !DB::table('ae_stripe_receipts')->exists(),
    'A lost dispute on an unclaimed pre-move payment tells staff apart from its opening, once across retries, and records nothing');
$bundled->forceDelete();

// An invoice's money and reviews read the same alone, in an unsorted list and under the locks that settle them, and a
// list of twenty takes as many queries as one invoice.
[, $s] = $setup();
$template = (array) $s->intent;
$pay = function (int $invoice, int $minor, string $payment, string $currency = 'usd') use ($s, $deliver, $template) {
    $s->intent = (object) (['id' => $payment, 'amount' => $minor, 'amount_received' => $minor, 'currency' => $currency,
        'metadata' => (object) ['invoice_id' => (string) $invoice, 'ae_stripe_gateway' => '1']] + $template);
    $deliver($s);
};
$refund = function (int $minor, string $state = 'succeeded') use ($s, $gateway) {
    $s->refunds['outside'] = (object) ['id' => 're_' . $s->intent->id, 'payment_intent' => $s->intent->id, 'currency' => $s->intent->currency,
        'amount' => $minor, 'created' => 1793400000, 'status' => $state, 'metadata' => (object) []];
    $gateway->webhook(eventRequest($s->refunds['outside'], type: 'refund.updated'));
};
$dispute = function (string $payment, int $minor, string $state) use ($s, $gateway) {
    $s->dispute = (object) ['id' => 'du_' . $payment, 'payment_intent' => $payment, 'currency' => 'usd', 'amount' => $minor, 'status' => $state];
    $gateway->webhook(eventRequest($s->dispute, type: $state === 'needs_response' ? 'charge.dispute.created' : 'charge.dispute.closed'));
};
$shapes = [
    'paid' => [20, fn ($id, $pi) => $pay($id, 2000, $pi)],
    'split' => [20, function ($id, $pi) use ($pay) { $pay($id, 1200, $pi); $pay($id, 800, $pi . 'b'); }],
    'refunded' => [20, function ($id, $pi) use ($pay, $refund) { $pay($id, 2000, $pi); $refund(2000); }],
    'partly refunded' => [20, function ($id, $pi) use ($pay, $refund) { $pay($id, 2000, $pi); $refund(500); }],
    'failed refund' => [20, function ($id, $pi) use ($pay, $refund, $gateway) {
        $pay($id, 2000, $pi); $refund(500, 'failed');
        $gateway->allocateReceiptReturn(Invoice::find($id), $pi, 'domains:late', 500);
    }],
    'disputed' => [20, function ($id, $pi) use ($pay, $dispute) { $pay($id, 2000, $pi); $dispute($pi, 2000, 'needs_response'); }],
    'lost' => [20, function ($id, $pi) use ($pay, $dispute) { $pay($id, 2000, $pi); $dispute($pi, 2000, 'lost'); }],
    'won' => [20, function ($id, $pi) use ($pay, $dispute, $s) {
        $pay($id, 2000, $pi); $dispute($pi, 2000, 'lost');
        $disputed = $s->intent;
        $pay((int) DB::table('ae_stripe_receipt_entries')->where('dispute_id', 'du_' . $pi)->value('bill_invoice_id'), 2000, $pi . 'bill');
        $s->intent = $disputed; $dispute($pi, 2000, 'won');
    }],
    'won on its own bill' => [100, function ($id, $pi) use ($pay, $dispute) {
        $pay($id, 6000, $pi); $dispute($pi, 6000, 'lost');
        App\Helpers\ExtensionHelper::addPayment(Invoice::find($id), null, 75);
        $dispute($pi, 6000, 'won');
    }],
    'credited' => [2, function ($id, $pi) use ($pay, $s) { $s->status = 'failed'; $pay($id, 1200, $pi); $s->status = 'succeeded'; }],
    'yen' => [20, function ($id, $pi) use ($pay, $refund) { $pay($id, 20, $pi, 'jpy'); $refund(5); }],
    // Another listed invoice keeps a failed try under this payment's id.
    'failed copy elsewhere' => [20, function ($id, $pi) use ($pay, &$ids) {
        $pay($id, 2000, $pi);
        $copy = InvoiceTransaction::where('transaction_id', $pi)->sole()->replicate()->fill(['invoice_id' => $ids['paid'][$id < 920 ? 0 : 1], 'status' => 'failed']);
        $copy->saveQuietly();
    }],
    // SQLite keeps ids that differ only in case apart. MariaDB does not: ledger-id-copies in mariadb-locks.php.
    'id in another case' => [20, fn ($id) => $pay($id, 2000, $id < 920 ? 'pi_case' : 'PI_CASE')],
];
$queries = 0; DB::listen(function () use (&$queries) { ++$queries; });
$cost = function (callable $read) use (&$queries) { $before = $queries; $read(); return $queries - $before; };
$sidebar = $ids = [];
foreach ([900, 920] as $copy => $first) {
    // Every invoice first: a lost dispute's new bill takes the next free id.
    foreach (array_keys($shapes) as $n => $shape) $ids[$shape][] = nativeInvoice($first + $n, $shapes[$shape][0], $shape === 'yen' ? 'JPY' : 'USD')->id;
    foreach ($shapes as $shape => [, $make]) { $s->refunds = []; $make($ids[$shape][$copy], 'pi_' . $ids[$shape][$copy]); }
    $sidebar[] = $cost($gateway::refundReviews(...));
}
$order = [...array_reverse(array_column($ids, 1)), ...array_column($ids, 0)];
$list = array_map(fn ($id) => Invoice::find($id), $order);
$reads = ['facts' => $gateway->receiptPostingFactsFor(...), 'ledger' => $gateway->receiptLedgerProjectionFor(...),
    'reviews' => fn ($invoices) => invoke($gateway, 'invoiceReversalReviewsFor', $invoices)];
$listed = array_map(fn ($read) => $read($list), $reads);
$single = $locked = [];
foreach ($list as $invoice) {
    $single['facts'][$invoice->id] = $gateway->receiptPostingFacts($invoice);
    $single['ledger'][$invoice->id] = $gateway->receiptLedgerProjection($invoice);
    $single['reviews'][$invoice->id] = $gateway->invoiceReversalReviews($invoice);
    invoke($gateway, 'withPaymentLock', $invoice, function ($user, $current) use ($gateway, &$locked) {
        $locked['facts'][$current->id] = ['authoritative' => false] + $gateway->receiptPostingFacts($current, locked: true);
        $locked['ledger'][$current->id] = $gateway->receiptLedger($current);
        $locked['reviews'][$current->id] = [];
        foreach ($locked['ledger'][$current->id] as $row) if ($row['kind'] !== 'allocation') {
            $locked['reviews'][$current->id][$row['kind'] . ':' . ($row['refund_id'] ?? $row['dispute_id'])] = invoke($gateway, 'reversalReview', $current, (object) $row, $row);
        }
    });
}
foreach ($reads as $answer => $read) {
    same("A list gives each invoice the $answer it has alone, in the list's order", $single[$answer], $listed[$answer]);
    same("The $answer read without a lock match the locked reads", $locked[$answer], $listed[$answer]);
    $won = array_search($ids['won'][0], $order, true);
    same("The $answer of one invoice and of twenty take the same queries", $cost(fn () => $read([$list[$won]])), $cost(fn () => $read(array_slice($list, -20))));
}
same('Asking for refund reviews takes the same queries, however many invoices were refunded', $sidebar[0], $sidebar[1]);
$money = fn ($shape) => array_map(fn ($field) => array_sum(array_column($listed['facts'][$ids[$shape][0]]['receipts'], $field)), ['gross', 'refunded', 'credit', 'loss', 'reservation']);
same('The list holds each kind of invoice', ['paid' => [2000, 0, 0, 0, 0], 'split' => [2000, 0, 0, 0, 0], 'refunded' => [2000, 2000, 0, 0, 0],
    'partly refunded' => [2000, 500, 0, 0, 0], 'failed refund' => [2000, 0, 0, 0, 0], 'disputed' => [2000, 0, 0, 0, 2000], 'lost' => [2000, 0, 0, 2000, 0],
    'won' => [2000, 0, 0, 0, 0], 'won on its own bill' => [6000, 0, 0, 0, 0], 'credited' => [1200, 0, 1000, 0, 0], 'yen' => [20, 5, 0, 0, 0],
    'failed copy elsewhere' => [2000, 0, 0, 0, 0], 'id in another case' => [2000, 0, 0, 0, 0]],
    array_combine(array_keys($shapes), array_map($money, array_keys($shapes))));
$asks = array_keys(array_filter($listed['reviews'], fn ($reviews) => array_filter(array_column($reviews, 'needs_review'))));
$expected = array_merge($ids['failed refund'], $ids['disputed'], $ids['won'], $ids['won on its own bill']);
sort($asks); sort($expected);
same('Staff review only the failed refund, the open dispute and what was paid twice', $expected, $asks);
// The second copy's payments go to another customer. Each account's disputes read the same alone and beside the others.
$gateway->withReceiptScope($staff->id, function () use ($ids, $staff) {
    DB::statement('PRAGMA defer_foreign_keys = ON'); // A receipt and its invoice name the same customer.
    foreach (['ae_stripe_receipts' => 'invoice_id', 'invoices' => 'id'] as $table => $key) DB::table($table)->whereIn($key, array_column($ids, 1))->update(['user_id' => $staff->id]);
});
$accounts = [$staff, $restricted[0], $owner];
$alone = [];
foreach ($accounts as $account) $alone[$account->id] = $gateway->accountDisputes($account);
same("A list gives each account the disputes it has alone, in the list's order", $alone, $gateway->accountDisputesFor($accounts));
$disputed = fn (int $copy) => [[$ids['disputed'][$copy], 'open'], [$ids['lost'][$copy], 'lost'], [$ids['won'][$copy], 'won'], [$ids['won on its own bill'][$copy], 'won']];
same('Each account has only its own disputes, and one without any has none', [$disputed(1), [], $disputed(0)],
    array_values(array_map(fn ($rows) => array_map(fn ($row) => [$row['invoice_id'], $row['state']], $rows), $alone)));
same('The disputes of one account and of three take one query', [1, 1], [$cost(fn () => $gateway->accountDisputes($owner)), $cost(fn () => $gateway->accountDisputesFor($accounts))]);
same('The sidebar counts only the failed refunds', $ids['failed refund'], $gateway::refundReviews());
nativeInvoice(960, 20, 'USD');
$pay(960, 800, 'pi_960b'); $refund(100, 'pending');
$pay(960, 1200, 'pi_960'); $refund(500, 'pending');
DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'pi_960b')->update(['kind' => 'damaged']);
same('A damaged entry on another payment does not hide a refund staff must review', [...$ids['failed refund'], 960], $gateway::refundReviews());

require __DIR__ . '/reversal-review.php';
