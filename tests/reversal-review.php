<?php
use App\Models\{Credit, Role};
use Illuminate\Support\Facades\DB;

// Review decisions must never become money decisions.
[$i, $s] = $setup(1099, 10.99); $deliver($s);
$s->refunds['foreign'] = clone $foreign; $s->refunds['foreign']->status = 'succeeded';
$gateway->webhook($request);
$work = $gateway->receiptReversalProjection($i, 'pi_return')[0];
check(!$work['needs_review'] && $work['review_status'] === 'cleared' && !in_array($i->id, $gateway::refundReviews()),
    'A completed external refund with no credit, pending return or dispute clears itself');
$calls = count($GLOBALS['stripeCalls']);
check($gateway->invoiceReversalReviews($i)['refund:'.$work['id']] === array_intersect_key($work,
    array_flip(['needs_review', 'review_status', 'review_key'])) && count($GLOBALS['stripeCalls']) === $calls,
    'The unlocked invoice display agrees with current review state without a provider call');

[$i, $s] = $setup(1200, 2); $s->status = 'failed'; $deliver($s);
Credit::where('user_id', 7)->update(['amount' => 0]); // Spent fallback credit is still a conflict.
$s->refunds['foreign'] = clone $foreign; $s->refunds['foreign']->status = 'succeeded';
$gateway->webhook($request);
$work = $gateway->receiptReversalProjection($i, 'pi_return')[0];
check($work['needs_review'] && in_array($i->id, $gateway::refundReviews()), 'A zero pooled balance does not clear a refund against spent receipt credit');
$actor = $owner;
$actorRole = Role::create(['name' => 'Invoice reviewer', 'permissions' => ['admin.invoices.view']]);
$actor->forceFill(['role_id' => $actorRole->id])->save(); $actor->unsetRelation('role');
$rejectedAudits = audits();
rejects(fn () => $gateway->resolveReceiptReversal($i, 'pi_return', $work['id'], $work['kind'], $work['review_key'], 'Checked in Stripe.'), 'HTTP 403');
$actorRole->update(['permissions' => ['admin.invoices.view', 'admin.invoices.update']]); $actor->unsetRelation('role');
rejects(fn () => $gateway->resolveReceiptReversal($i, 'pi_return', $work['id'], $work['kind'], $work['review_key'], '  '), 'HTTP 422');
rejects(fn () => $gateway->resolveReceiptReversal($i, 'pi_return', $work['id'], $work['kind'], str_repeat('0', 64), 'Checked in Stripe.'), 'HTTP 409');
// Same owner and currency: the payment must still belong to this exact invoice.
$otherInvoice = nativeInvoice(811, 2);
rejects(fn () => $gateway->resolveReceiptReversal($otherInvoice, 'pi_return', $work['id'], $work['kind'], $work['review_key'], 'Checked in Stripe.'), 'HTTP 409');
check(audits() === $rejectedAudits, 'Rejected permission, note, stale-key and wrong-invoice requests leave no audit row');
$money = fn () => serialize([array_map(fn ($entry) => array_diff_key($entry, ['resolved_key' => true]), $returns()),
    credits(), payments(), moneyRows(), $s->posts]);
$moneyBefore = $money();
$auditsBefore = count(audits());
$resolve = fn () => $gateway->resolveReceiptReversal($i, 'pi_return', $work['id'], $work['kind'], $work['review_key'], 'Checked spent credit and settled recovery in Stripe.');
$resolve(); $resolve();
$resolved = $gateway->receiptReversalProjection($i, 'pi_return')[0];
$audits = audits(); $audit = end($audits);
check(!$resolved['needs_review'] && $resolved['review_status'] === 'resolved' && $resolved['status'] === 'refunded'
    && $gateway->invoiceReversalReviews($i)['refund:'.$work['id']]['review_status'] === 'resolved' && !in_array($i->id, $gateway::refundReviews())
    && count($audits) === $auditsBefore + 1 && $audit['event'] === 'ae_stripe_reversal_resolved'
    && $audit['user_id'] === $actor->id && $audit['new_values']['stripe_id'] === $work['id']
    && str_contains($audit['new_values']['note'], 'spent credit')
    && $returns()[$storedKey]['resolved_key'] === $work['review_key'] && $money() === $moneyBefore,
    'Resolution records the key and required note without changing the evidence, credit or provider sends');
$setReturn('pi_return:excess', ['updated_at' => $returns()['pi_return:excess']['updated_at'] + 300]);
check(!$gateway->receiptReversalProjection($i, 'pi_return')[0]['needs_review'],
    'Refreshing an allocation retry or notification timestamp does not reopen unchanged financial facts');
$resolve();
$blocked = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:after-resolution', 1);
check($blocked['state'] === 'void', 'Staff resolution cannot release the money-return hold');
// Changed local evidence invalidates the old decision, including changes outside the reversal itself.
$setReturn('pi_return:excess', ['amount_minor' => 999]);
check($gateway->receiptReversalProjection($i, 'pi_return')[0]['needs_review'], 'New allocation evidence reopens a manually resolved case');
rejects($resolve, 'HTTP 409');

// An unsettled sibling is not proof of a clean final refund.
[$i, $s] = $setup(1099, 10.99); $deliver($s);
$s->refunds['foreign'] = clone $foreign; $s->refunds['foreign']->status = 'succeeded';
$gateway->webhook($request);
$s->dispute = (object) ['id' => 'du_review', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100, 'status' => 'needs_response'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
check($gateway->receiptReversalProjection($i, 'pi_return')[0]['needs_review'], 'An unresolved dispute keeps the refund under review');
$s->dispute->status = 'won';
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
check(!array_filter($gateway->receiptReversalProjection($i, 'pi_return'), fn ($item) => $item['needs_review']),
    'A won dispute automatically clears both itself and an otherwise clean refund');

// Staff press Refund on a payment Stripe already refunded and disputed, before either event reached us. Resolving the
// recorded refund ends the request it held. A request that may have been sent keeps its own review.
$actorRole->update(['permissions' => ['admin.invoices.view', 'admin.invoices.update', 'admin.invoice_transactions.update']]);
foreach ([false, true] as $sent) {
    [$i, $s] = $setup(1099, 10.99); $deliver($s);
    $actor->forceFill(['role_id' => $actorRole->id])->save(); $actor->unsetRelation('role');
    $key = 'staff:' . Illuminate\Support\Str::uuid();
    $press = fn () => $gateway->refundPayment($i, $i->transactions()->sole()->id, $key, 1099, 'Duplicate service');
    if ($sent) { $s->drop = true; $press(); } // The send got no answer.
    $s->intent->latest_charge->disputed = true;
    $s->refunds['foreign'] = clone $foreign; $s->refunds['foreign']->amount = 1099; $s->refunds['foreign']->status = 'succeeded';
    if ($sent) $gateway->webhook(eventRequest($s->refunds['foreign'], type: 'refund.created')); else $press();
    $work = $gateway->receiptReversalProjection($i, 'pi_return')[0];
    $held = $status($i, $key);
    check($work['needs_review'] && $held['state'] === 'review' && ($held['sent_at'] !== null) === $sent && count($s->posts) === (int) $sent,
        'The recorded refund and the staff request it holds both need review');
    $effects = fn () => [notices(), $refunded(), $i->fresh()->remaining, credits(), moneyRows(), $s->posts];
    $before = $effects();
    $resolve = fn () => $gateway->resolveReceiptReversal($i, 'pi_return', $work['id'], $work['kind'], $work['review_key'], 'Stripe shows one refund.');
    $resolve(); $resolve();
    $shown = array_column($gateway->invoiceReversalHistory($i), 'status'); sort($shown);
    same('Resolving a refund ends only a held request that sent nothing', [$sent ? 'review' : 'void', $sent ? ['refunded', 'review'] : ['refunded'], $sent],
        [$status($i, $key)['state'], $shown, $gateway->receiptPostingFacts($i)['hold']]);
    check(!in_array($i->id, $gateway::refundReviews()) && $effects() === $before, 'The resolution stands, moves no money and sends no notice');
}
