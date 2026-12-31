<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt reversals: a dispute from its opening and evidence to a lost bill and its payment. Loaded by tests/receipt-reversals.php.
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction, Role, Service, User};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// A scheduled check discovers IDs only. A live reply can land after Stripe prepared the page.
[$i, $s] = $withPayment(2000, 20);
$continuity = $nativeGateway->settings()->create(['key' => 'ae_stripe_webhook_continuity', 'encrypted' => true,
    'value' => json_encode(['account' => 'acct_fixture', 'mode' => 'test'])]);
$job = collect(\Illuminate\Support\Facades\Schedule::events())->firstWhere('description', 'ae-stripe:receipt-returns');
$run = fn () => $job->run(app());
$s->dispute = (object) ['id' => 'du_live', 'payment_intent' => 'pi_return', 'livemode' => false, 'status' => 'under_review',
    'amount' => 2000, 'currency' => 'usd', 'evidence_details' => (object) ['due_by' => 1794182399]];
nativeInvoice(811);
$later = clone $s->intent; $later->id = 'pi_wait'; $later->latest_charge = 'ch_wait';
$later->metadata = (object) ['invoice_id' => '811', 'ae_stripe_gateway' => '1'];
$pages = []; $reads = [];
Carbon::setTestNow(now());
$since = now()->subMonthsNoOverflow(12)->getTimestamp();
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($gateway, $s, $later, &$pages, &$reads) {
    if ($path === '/disputes') {
        $pages[] = [$data['created']['gte'] ?? null, $data['starting_after'] ?? null];
        if (count($pages) === 1) {
            $stale = clone $s->dispute; $stale->status = 'needs_response';
            $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
            return ['has_more' => true, 'data' => [$stale, ['id' => 'du_closed', 'status' => 'lost']]];
        }
        if (count($pages) === 2) throw new StripeFixtureError(503);
        return ['has_more' => false, 'data' => [['id' => 'du_wait', 'status' => 'needs_response'], ['id' => 'du_other', 'status' => 'warning_under_review']]];
    }
    if (str_starts_with($path, '/disputes/')) $reads[] = basename($path);
    if ($path === '/charges/ch_wait') return StripeHttp::charge($later);
    if ($path === '/payment_intents/pi_wait') return $later;
    if ($path === '/disputes/du_wait') return ['id' => 'du_wait', 'charge' => ['id' => 'ch_wait', 'payment_intent' => 'pi_wait'], 'status' => 'needs_response',
        'amount' => 2000, 'currency' => 'usd', 'livemode' => false, 'balance_transactions' => [disputeEntry(-2000)]];
    if ($path === '/disputes/du_other') return ['id' => 'du_other', 'status' => 'warning_under_review', 'amount' => 500, 'currency' => 'usd', 'livemode' => false];
    return $s->request($verb, $path, $data, $request);
};
$run();
same('One page, a fresh read after the live event and no restored deadline or repeated notice',
    [[[$since, null]], ['du_live', 'du_live'], [810], [], 1], [$pages, $reads, $gateway::openDisputes(), $gateway::evidenceDue(), count($noticesTo(99))]);
Carbon::setTestNow(now()->addMinutes(5));
$run(); $run();
same('A failed page resumes after the last case with the original cutoff', [[$since, null], [$since, 'du_closed'], [$since, 'du_closed']], $pages);
check(count($noticesTo(99)) === 2 && str_contains($noticesTo(99)[1]['url'], 'du_other'), 'A waiting payment alerts nobody and does not block a different inquiry');
$gateway->webhook(eventRequest($later));
$run();
same('Only the waiting case returns and reaches the settled payment once', [['du_live', 'du_live', 'du_wait', 'du_other', 'du_wait'], [810, 811], 3],
    [$reads, $gateway::openDisputes(), count($noticesTo(99))]);
$calls = count($GLOBALS['stripeCalls']);
$run();
same('A completed check makes no further requests', $calls, count($GLOBALS['stripeCalls']));

// A persistent failure on the first page must not hide an older inquiry from staff.
$continuity->update(['value' => json_encode(['account' => 'acct_older', 'mode' => 'test'])]);
$GLOBALS['stripeHandler'] = fn ($verb, $path, $data) => match ($path) {
    '/disputes' => ($data['starting_after'] ?? null) === 'du_stuck'
        ? ['has_more' => false, 'data' => [['id' => 'du_older', 'status' => 'warning_under_review']]]
        : ['has_more' => true, 'data' => [['id' => 'du_stuck', 'status' => 'needs_response']]],
    '/disputes/du_stuck' => throw new StripeFixtureError(503),
    '/disputes/du_older' => ['id' => 'du_older', 'status' => 'warning_under_review', 'amount' => 500, 'currency' => 'usd', 'livemode' => false],
};
$run(); $run(); $run();
check(str_contains($noticesTo(99)[3]['url'] ?? '', 'du_older'), 'An unreadable dispute does not hide the next page from staff');

// A key refusal leaves the whole page queued, the refused case last. Even ten unsettled cases must leave room for discovery.
$continuity->update(['value' => json_encode(['account' => 'acct_fixture', 'mode' => 'live'])]);
$batch = array_map(fn ($n) => ['id' => 'du_' . $n, 'status' => 'under_review'], range(1, 10));
$nextNine = array_column(array_slice($batch, 1), 'id');
$work = []; $refused = false;
$refusals = fn () => array_values(array_filter($gateway::needsStaff(), fn (array $row): bool => $row['code'] === 'access_refused'));
$GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($batch, &$work, &$refused) {
    if ($path === '/disputes') {
        $work[] = $data['limit'];
        return isset($data['starting_after']) ? ['has_more' => false, 'data' => [['id' => 'du_gone', 'status' => 'needs_response']]]
            : ['has_more' => true, 'data' => $batch];
    }
    if ($path === '/payment_intents/pi_pending') return ['id' => 'pi_pending', 'metadata' => ['invoice_id' => '812', 'ae_stripe_gateway' => '1']];
    $work[] = basename($path);
    if (!$refused) { $refused = true; throw new StripeFixtureError(403); }
    if ($path === '/disputes/du_gone') throw new StripeFixtureError(404, ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing']]);
    return ['id' => basename($path), 'payment_intent' => 'pi_pending', 'status' => 'under_review'];
};
$run();
same('Live mode gets its own check and the first permission refusal stops it', [10, 'du_1'], $work);
same('Staff see what the key may not do', [['get disputes']], array_column($refusals(), 'requests'));
$work = [];
$run();
same('List one new case before checking the nine waiting cases', [1, ...$nextNine, 'du_gone'], $work);
same('The same request working again ends it', [], $refusals());
$work = [];
$GLOBALS['stripeHandler'] = function ($verb, $path) use (&$work) {
    $work[] = basename($path);
    return ['id' => basename($path), 'status' => 'won'];
};
$run(); $run();
same('Waiting cases rotate behind the refused case and the missing one is gone', ['du_1', ...$nextNine], $work);

// A check that an older version finished, or left halfway, kept no reply date of a payment without a receipt here.
$elsewhere = fn (string $id, string $status) => ['id' => $id, 'status' => $status, 'amount' => 500, 'currency' => 'usd', 'livemode' => false,
    'evidence_details' => ['due_by' => 1794182399]];
$due = fn () => array_column(array_filter($gateway::needsStaff(), fn (array $row): bool => $row['code'] === 'dispute_reply_due'), 'key');
foreach (['finished' => ['done' => 'live:acct_fixture'],
    'halfway' => ['scope' => 'live:acct_fixture', 'since' => $since, 'after' => 'du_finished', 'more' => true, 'waiting' => ['du_kept' => true]]] as $left => $scan) {
    $nativeGateway->settings()->where('key', 'ae_stripe_dispute_scan')->first()->update(['value' => json_encode($scan)]);
    $GLOBALS['stripeHandler'] = fn ($verb, $path, $data) => $path !== '/disputes' ? $elsewhere(basename($path), 'needs_response')
        : ['has_more' => false, 'data' => isset($data['starting_after']) ? [] : [$elsewhere('du_' . $left, 'needs_response')]];
    $run();
    $calls = count($GLOBALS['stripeCalls']);
    $run();
    same("A check an older version left $left runs once more", [true, $calls], [in_array('du_' . $left, $due(), true), count($GLOBALS['stripeCalls'])]);
}
check(in_array('du_kept', $due(), true), 'A case that still waited is checked too');

// Stripe answers a read, and before that answer is saved a later one says the dispute is over.
$bankSays = 'needs_response';
$GLOBALS['stripeHandler'] = function ($verb, $path) use ($elsewhere, &$bankSays) { return $elsewhere(basename($path), $bankSays); };
/** Delivers an event whose answer from Stripe is still on its way while $meanwhile runs, a moment later. */
$overtaken = function (object $dispute, callable $meanwhile) use ($gateway): void {
    $handler = $GLOBALS['stripeHandler'];
    $GLOBALS['stripeHandler'] = function ($verb, $path, ...$rest) use ($handler, $meanwhile) {
        $answer = unserialize(serialize($handler($verb, $path, ...$rest)));
        if (!str_starts_with($path, '/disputes/')) return $answer;
        $GLOBALS['stripeHandler'] = $handler;
        Carbon::setTestNow(now()->addMicrosecond());
        $meanwhile();
        return $answer;
    };
    $gateway->webhook(eventRequest($dispute, type: 'charge.dispute.updated'));
};
foreach (['never seen before' => 'du_new', 'already on the list' => 'du_kept'] as $what => $id) {
    $bankSays = 'needs_response'; $told = count(notices());
    $overtaken((object) $elsewhere($id, $bankSays), function () use ($gateway, $elsewhere, $id, &$bankSays) {
        $bankSays = 'won'; $gateway->webhook(eventRequest((object) $elsewhere($id, $bankSays), type: 'charge.dispute.closed'));
    });
    same("An older answer puts no closed dispute on the staff list and alerts nobody: $what", [false, 0], [in_array($id, $due(), true), count(notices()) - $told]);
}
$continuity->delete();
Carbon::setTestNow();

// A bundled payment can reach this webhook both before and after the move.
[$i, $s] = $setup(2000, 20);
$bundled = Gateway::create(['name' => 'Stripe', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => true]);
$i->transactions()->create(['gateway_id' => $bundled->id, 'amount' => 20, 'transaction_id' => 'pi_return', 'status' => 'succeeded']);
$s->intent->metadata = (object) ['invoice_id' => '810'];
$s->dispute = (object) ['id' => 'du_move', 'payment_intent' => 'pi_return', 'charge' => 'ch_return', 'livemode' => false,
    'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response'];
$opening = eventRequest($s->dispute, type: 'charge.dispute.created');
$gateway->webhook($opening);
same('A bundled payment gets no unknown payment notice before the move', [], notices());
$bundled->delete();
$gateway->webhook($opening);
same('After the move the receipt reports the dispute once', [1, 'AeStripe'], [count($noticesTo(99)), payments()['810:pi_return']['gateway']]);
$bundled->forceDelete();

// An imported charge without a PaymentIntent. The bank disputes only part of it.
[$i, $s] = $setup(2000, 20);
$i->transactions()->create(['amount' => 20, 'transaction_id' => 'ch_return', 'status' => 'succeeded']);
$hosting = nativeService([$i]); $paid = payments();
$charge = (object) ['id' => 'ch_return', 'payment_intent' => null, 'amount' => 2000, 'currency' => 'usd'];
$s->dispute = (object) ['id' => 'du_import', 'charge' => $charge->id, 'livemode' => false, 'amount' => 500, 'currency' => 'usd',
    'status' => 'warning_needs_response', 'evidence_details' => (object) ['due_by' => 1794182399]];
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($s, $charge) {
    if ($path === '/charges/ch_return') return $charge;
    $reply = $s->request($verb, $path, $data, $request);
    if (in_array('charge', $data['expand'] ?? [], true)) $reply->charge = $charge;
    return $reply;
};
$opening = eventRequest($s->dispute, type: 'charge.dispute.created');
$gateway->webhook($opening); $gateway->webhook($opening);
same('An inquiry on an imported charge reaches invoice staff once', [99], array_column(notices(), 'user_id'));
$notice = notices()[0];
check(str_contains($notice['url'], $s->dispute->id), 'Staff can open the inquiry in Stripe');
check(str_contains($notice['body'], $i->number) && str_contains($notice['body'], '5.00'),
    'Staff see the imported invoice and the disputed part of the payment');
$s->dispute->status = 'needs_response';
$s->dispute->evidence_details->due_by = 1794268799;
$escalation = eventRequest($s->dispute, type: 'charge.dispute.updated');
$gateway->webhook($escalation); $gateway->webhook($escalation);
same('An inquiry that becomes a dispute alerts staff once for the new evidence deadline', [99, 99], array_column(notices(), 'user_id'));
$s->dispute->status = 'lost';
$closed = eventRequest($s->dispute, type: 'charge.dispute.closed');
$gateway->webhook($closed); $gateway->webhook($closed); $gateway->webhook($opening);
same('The loss alerts staff once more, without billing or suspending the imported account',
    [[99, 99, 99], $paid, 1, 'active', []], [array_column(notices(), 'user_id'), payments(), Invoice::count(), $hosting->fresh()->status, $returns()]);

// A different site on the same Stripe account. A late opening must not ask for evidence after the loss.
$s->intent->metadata = (object) [];
$charge->id = 'ch_elsewhere'; $charge->payment_intent = $s->intent->id;
$s->dispute = (object) ['id' => 'du_elsewhere', 'charge' => $charge->id, 'payment_intent' => $charge->payment_intent,
    'livemode' => true, 'amount' => 2000, 'currency' => 'usd', 'status' => 'needs_response'];
$late = eventRequest($s->dispute, type: 'charge.dispute.created');
$s->dispute->status = 'lost';
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
$gateway->webhook($late);
same('A loss seen first on an unknown payment reaches staff just once', [99, 99, 99, 99], array_column(notices(), 'user_id'));
check(str_contains(notices()[3]['url'], $s->dispute->id), 'Staff can open the other dispute in Stripe');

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
$owed = fn () => array_map(fn (array $row): array => [$row['code'], $row['key'], $row['invoice_id'], $row['due'], $row['at_stripe']], $gateway::needsStaff());
same('Staff see the dispute with its reply date', [['dispute_reply_due', $s->dispute->id, $i->id, 1794182399, false]], $owed());
// Submitted evidence keeps the dispute open with its money held, but nothing is due, so it leaves the staff queue. An
// answer from before the reply, saved after it, brings no due date back.
$sayLater = fn (string $status, int $due = 1794182399) => function () use ($gateway, $s, $status, $due) {
    [$s->dispute->status, $s->dispute->evidence_details->due_by] = [$status, $due];
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
};
$overtaken($s->dispute, $sayLater('under_review'));
$firstSeen = now();
check($gateway->receiptReversalProjection($i, 'pi_return')[0]['status'] === 'open' && !isset($gateway::evidenceDue()[$i->id])
    && $gateway->invoiceReversalSummary($i)['evidence_due'] === null, 'A dispute with its evidence submitted stays open and has no evidence due');
same('A dispute with its evidence submitted needs nobody', [], $owed());
$disputeRow()->update(['sent_at' => $firstSeen = $firstSeen->getTimestamp() - 60]); $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
same('Submitted evidence has the time it was first seen sent, which the next event keeps',
    ['dispute_reason' => 'a_reason_stripe_adds_later', 'reply_sent_at' => $firstSeen, 'evidence_due' => null], $disputeFacts($i)[$s->dispute->id]);
// The bank asks once more on the same dispute, with an older answer on its way each time.
$overtaken($s->dispute, $sayLater('needs_response', 1794268799));
same('A second request for evidence keeps its due date', [1794268799], array_column($owed(), 3));
$overtaken($s->dispute, $sayLater('needs_response', 1794355199));
same('A moved due date is not moved back', [1794355199], array_column($owed(), 3));
$overtaken($s->dispute, $sayLater('under_review'));
same('The second reply needs nobody', [], $owed());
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
