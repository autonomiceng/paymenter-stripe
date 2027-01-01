<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt reversals: what a lost dispute holds, books and bills beside refunds, fees and money given back.
// Loaded by tests/receipt-reversals.php.
use App\Jobs\Server\{SuspendJob, UnsuspendJob};
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction, Role, Service, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;

// The whole payment was refunded and the bank then took it again: that loss is held, booked and billed in full.
[$i, $s] = $withPayment(12000, 120);
$hosting = nativeService([$i]); $hosting->update(['expires_at' => now()->addDays(10)]); $term = $hosting->fresh()->getRawOriginal('expires_at');
Credit::create(['user_id' => $owner->id, 'currency_code' => 'USD', 'amount' => 50]);
$s->refunds['full'] = (object) ['id' => 're_full', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 12000, 'status' => 'succeeded'];
$gateway->webhook(eventRequest($s->refunds['full'], type: 'refund.created'));
$s->dispute = (object) ['id' => 'du_again', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 12000, 'status' => 'needs_response',
    'balance_transactions' => [disputeEntry(-12000, 1500)]];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
$disputeMail = fn ($hosting) => str_replace($hosting->label, '', collect($noticesTo(7))->sole(fn ($notice) => str_starts_with($notice['title'], 'Payment disputed'))['body']);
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
    check(DomainsRenewal::paymentFacts($bill)['paysForDomain'], "With $case, the bill stays out of automatic refunds");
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
        same("Money given back $case is one item for staff to settle", ['returned:du_part:8000'], array_column(array_filter($gateway->openReviews($i->fresh()), fn (array $item): bool => str_contains($item['key'], 'du_part')), 'key'));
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
$hosting = nativeService([$i]);
config(['queue.default' => 'database']);
$gateway->webhook($closed); $gateway->webhook($closed);
config(['queue.default' => 'sync']);
same('A first report with nothing kept leaves hosting running without server jobs', ['active', false, 0],
    [$hosting->fresh()->status, $marked($hosting), DB::table('jobs')->whereIn('payload->displayName', [SuspendJob::class, UnsuspendJob::class])->count()]);
DB::table('jobs')->delete();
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
