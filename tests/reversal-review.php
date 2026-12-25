<?php
use App\Models\{Credit, Role};
use Illuminate\Support\Facades\DB;

// Review decisions must never become money decisions.
[$i, $s] = $withPayment(1099, 10.99);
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

// A dispute on a refunded payment asks for a reply, not for a second look at the refund.
[$i, $s] = $withPayment(1099, 10.99);
$s->refunds['foreign'] = clone $foreign; $s->refunds['foreign']->status = 'succeeded';
$gateway->webhook($request);
$s->dispute = (object) ['id' => 'du_review', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100, 'status' => 'needs_response'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
same('An open dispute leaves a clean refund off the review list and asks only for its own reply', [['dispute' => true, 'refund' => false], []],
    [array_column($gateway->receiptReversalProjection($i, 'pi_return'), 'needs_review', 'kind'), $gateway::refundReviews()]);
$s->dispute->status = 'won';
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
check(!array_filter($gateway->receiptReversalProjection($i, 'pi_return'), fn ($item) => $item['needs_review']),
    'A won dispute automatically clears both itself and an otherwise clean refund');

// Staff press Refund on a payment Stripe already refunded and disputed, before either event reached us. The request sends
// nothing and ends by itself once the dispute is recorded, which leaves the resolved refund resolved.
$actorRole->update(['permissions' => ['admin.invoices.view', 'admin.invoices.update', 'admin.invoice_transactions.update']]);
[$i, $s] = $withPayment(1099, 10.99);
$actor->forceFill(['role_id' => $actorRole->id])->save(); $actor->unsetRelation('role');
$s->intent->latest_charge->disputed = true;
$s->refunds['foreign'] = clone $foreign; $s->refunds['foreign']->amount = 1099; $s->refunds['foreign']->status = 'succeeded';
$key = 'staff:' . Illuminate\Support\Str::uuid();
$gateway->refundPayment($i, $i->transactions()->sole()->id, $key, 1099, 'Duplicate service');
same('The recorded refund holds the staff request, and nothing is sent', ['review', []], [$status($i, $key)['state'], $s->posts]);
$s->dispute = (object) ['id' => 'du_held', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 1099, 'status' => 'needs_response'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
$refund = fn () => array_values(array_filter($gateway->receiptReversalProjection($i, 'pi_return'), fn ($item) => $item['kind'] === 'refund'))[0];
$work = $refund();
$gateway->resolveReceiptReversal($i, 'pi_return', $work['id'], $work['kind'], $work['review_key'], 'Stripe shows one refund.');
invoke($gateway, 'retryReceiptReturns');
same('The held request ends without a send and its resolved refund stays resolved', ['void', 'resolved', [], false],
    [$status($i, $key)['state'], $refund()['review_status'], $s->posts, in_array($i->id, $gateway::refundReviews())]);
