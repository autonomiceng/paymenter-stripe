<?php
// Reuse the return fixture: these events must never create a second return or debit.
use Illuminate\Support\Facades\DB;

require __DIR__ . '/Support/receipt-return-fixture.php';
$nativeGateway->settings()->create(['key' => 'stripe_secret_key', 'value' => $gateway->config('stripe_secret_key')]); // As core has it.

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

require __DIR__ . '/receipt-reversals-disputes.php';
require __DIR__ . '/receipt-reversals-losses.php';
require __DIR__ . '/receipt-reversals-events.php';
require __DIR__ . '/receipt-reversals-staff.php';
require __DIR__ . '/receipt-reversals-lists.php';
