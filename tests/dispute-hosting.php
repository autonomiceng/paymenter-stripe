<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: what a dispute does to the hosting its payment bought and to the bill that replaces a lost payment.
use App\Jobs\Server\{SuspendJob, UnsuspendJob};
use App\Models\{BillingAgreement, Credit, Invoice, InvoiceTransaction, Product, Server, Service, User};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Artisan, DB, Queue};

require __DIR__ . '/Support/receipt-return-fixture.php';
config(['settings.cronjob_invoice' => 5]);
auth()->login($owner);
$other = User::forceCreate(['first_name' => 'Other', 'last_name' => 'Customer', 'email' => 'other@example.test', 'password' => 'synthetic']);

[$i, $s] = $withPayment(2000, 20);
// The paid invoice bills hosting on Auto Pay whose term ended yesterday, a service suspended before the dispute, a domain,
// and hosting with ten paid days left.
$card = BillingAgreement::create(['user_id' => 7, 'gateway_id' => $nativeGateway->id, 'name' => 'Visa **** 4242', 'type' => 'visa', 'expiry' => '2030-06-30', 'external_reference' => 'pm_dispute']);
seedAutoPay($owner, $card->id, columns: ['consented_at' => 1793400000]);
[$hosting, $held, $domain, $second, $moved] = [nativeService([$i]), nativeService(), nativeService(), nativeService(), nativeService()];
$moved->update(['user_id' => $other->id]); // Staff moved it to another customer after the invoice was paid.
$hosting->update(['billing_agreement_id' => $card->id, 'expires_at' => now()->subDay()]); $held->update(['status' => 'suspended']);
$second->update(['expires_at' => now()->addDays(10)]);
$registrar = Server::create(['name' => 'Domains', 'extension' => 'Domains', 'type' => 'server', 'enabled' => true]);
$domain->update(['product_id' => Product::create(['category_id' => $hosting->product->category_id, 'name' => 'Domain', 'slug' => 'dispute-domain', 'server_id' => $registrar->id])->id]);
foreach ([$held, $domain, $second, $moved] as $service) $i->items()->create(['quantity' => 1, 'price' => 0, 'description' => 'Fixture', 'reference_type' => Service::class, 'reference_id' => $service->id]);
$mails = fn () => DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_dispute_mail:open:customer')->count();
$s->dispute = (object) ['id' => 'dp_return', 'charge' => 'ch_return', 'payment_intent' => 'pi_return',
    'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response'];
$opened = eventRequest($s->dispute, type: 'charge.dispute.created');
$gateway->webhook($opened); $gateway->webhook($opened);
same('A dispute with no known deadline claims none', null, $gateway->invoiceReversalSummary($i)['evidence_due']);
$audits = audits();
check([$hosting->fresh()->status, $held->fresh()->status, $domain->fresh()->status, $moved->fresh()->status] === ['suspended', 'suspended', 'active', 'active']
    && $marked($hosting) && !$marked($held) && !$marked($domain) && end($audits)['new_values']['suspended'] === $hosting->label . ', ' . $second->label && $mails() === 1,
    'Open suspends the invoice\'s active hosting but not its domain or another customer\'s service and queues one email, which a replay does not repeat');
// Core's cron set to delete a suspended server the day its term ends: the held hosting, whose term ended yesterday, stays.
config(['settings.cronjob_order_terminate' => 0]); Artisan::call('app:cron-job'); config(['settings.cronjob_order_terminate' => null]);
check($hosting->fresh()->status === 'suspended' && $hosting->fresh()->expires_at === null && $gateway->accountDisputes($owner)[0]['state'] === 'open',
    'Open empties the held expiry, so a core cron run neither bills nor terminates the service');
// Staff restore the second hosting a month later, and core later suspends it again for an unpaid renewal.
Carbon::setTestNow(now()->addDays(30)); $second->fresh()->update(['status' => 'active']);
check($second->fresh()->expires_at->toDateString() === now()->addDays(10)->toDateString() && !$marked($second),
    'Leaving Suspended resumes today plus the paid days left at open and ends the hold');
$second->fresh()->update(['status' => 'suspended']); Carbon::setTestNow();
check($gateway->autoPayDefault($owner) === null && $hosting->fresh()->billing_agreement_id === null,
    'Open turns Auto Pay off for the account and unlinks its services');
same('The audit log says a dispute ended the consent, and names nobody', [[null, $card->id, ['reason' => 'disputed']]],
    array_map(fn ($row) => [$row['user_id'], $row['old_values']['card_id'], $row['new_values']],
        array_values(array_filter(audits(), fn ($row) => $row['event'] === 'ae_stripe_auto_pay_off'))));
$return = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:disputed', 500);
check($return['state'] === 'void' && !$s->posts && !credits(),
    'An observed dispute prevents a return even if the charge snapshot has not caught up');
$s->dispute->status = 'won';
$auditCount = count(audits()); $noticeCount = count(notices());
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
check(!$gateway->receiptReversalProjection($i, 'pi_return')[0]['needs_review'] && count(audits()) === $auditCount + 1
    && count(notices()) === $noticeCount + 1, 'A won dispute clears an existing work item and tells staff once');
check([$hosting->fresh()->status, $held->fresh()->status, $second->fresh()->status] === ['active', 'suspended', 'suspended'] && !$marked($hosting)
    && $hosting->fresh()->expires_at->toDateString() === now()->toDateString() && $gateway->accountDisputes($owner)[0]['state'] === 'won'
    && $gateway->autoPayDefault($owner) === null && $mails() === 1,
    'Won with no other dispute open or billed unsuspends only what is still held, from today, leaves Auto Pay off and sends no second email');

// A panel's payload hook saves each hosting job in the transaction that changes the status. With no hook the job waits for the commit.
$saves = false;
Queue::createPayloadUsing(function ($connection, $queue, $payload) use (&$saves) {
    if ($saves && in_array($payload['displayName'], [SuspendJob::class, UnsuspendJob::class], true)) $payload['data']['command']->beforeCommit();
    return [];
});
foreach ([true, false] as $saves) {
    [$i, $s] = $withPayment(2000, 20);
    $kept = nativeService([$i]); config(['queue.default' => 'database']);
    foreach (['needs_response' => SuspendJob::class, 'won' => UnsuspendJob::class] as $outcome => $job) {
        $s->dispute = (object) ['id' => 'du_jobs', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => $outcome];
        $record = fn () => $gateway->webhook(eventRequest($s->dispute, type: $outcome === 'won' ? 'charge.dispute.closed' : 'charge.dispute.created'));
        $queued = fn () => DB::table('jobs')->where('payload->displayName', $job)->count();
        // The recording's last write is its notice, so the job is dispatched by then and nothing is committed.
        $inside = null; $stops = true;
        beforeWrite('ae_stripe_outbox', function () use (&$inside, &$stops, $queued) {
            if (DB::transactionLevel() > 0) $inside = $queued();
            if ($stops) throw new RuntimeException('Recording stopped');
        });
        rejects($record, 'Recording stopped'); $stopped = [$inside, $queued()];
        $stops = false; $inside = null; $record(); beforeWrite('ae_stripe_outbox', null);
        same(class_basename($job) . ($saves ? ' is saved with the status and rolls back with it' : ' waits for the commit'), [[(int) $saves, 0], 1, $outcome === 'won' ? 'active' : 'suspended'],
            [$stopped, $queued(), $kept->fresh()->status]);
        DB::table('jobs')->delete();
    }
    config(['queue.default' => 'sync']);
}
$saves = false;

// The host's own hook keeps one of two held services off after the win, as when staff suspended it.
[$i, $s] = $withPayment(2000, 20);
$kept = nativeService([$i]); $off = nativeService(); $keepsOff = $off->id;
$i->items()->create(['quantity' => 1, 'price' => 0, 'description' => 'Fixture', 'reference_type' => Service::class, 'reference_id' => $off->id]);
Service::updating(function ($service) use (&$keepsOff) { if ($service->id === $keepsOff) $service->status = 'suspended'; });
$s->dispute = (object) ['id' => 'du_off', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
config(['queue.default' => 'database']); $s->dispute->status = 'won';
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed')); config(['queue.default' => 'sync']); $keepsOff = null;
$audits = audits();
$facts = end($audits)['new_values'];
same('The win records both outcomes and queues only the service that resumed', ['active', 'suspended', $kept->label, $off->label, 1],
    [$kept->fresh()->status, $off->fresh()->status, $facts['unsuspended'] ?? null, $facts['not_resumed'] ?? null,
        DB::table('jobs')->where('payload->displayName', UnsuspendJob::class)->count()]);
DB::table('jobs')->delete();

// What the dispute email promises follows what happened: only hosting is suspended, and only an open dispute can be withdrawn.
foreach (['open' => 'needs_response', 'prevented' => 'prevented'] as $kind => $status) foreach ([true, false] as $hosts) {
    [$i, $s] = $withPayment(2000, 20);
    $kept = $hosts ? nativeService([$i]) : null;
    $s->dispute = (object) ['id' => 'du_words', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => $status,
        'payment_method_details' => (object) ['type' => 'card', 'card' => (object) ['case_type' => 'resolution']]];
    config(['queue.default' => 'database']);
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
    config(['queue.default' => 'sync']);
    $words = json_decode(DB::table('ae_stripe_outbox')->where('kind', "ae_stripe_dispute_mail:$kind:customer")->value('payload'), true);
    check(str_contains($words['title'], '$20.00') && str_contains($words['title'], (string) $i->number), "The $kind dispute email gives the amount and the invoice in its subject");
    check($words['body'] !== '' && str_contains($words['body'], ' is suspended while the payment is disputed') === ($hosts && $kind === 'open')
        && ($kept === null || str_contains($words['body'], $kept->label)), "The $kind dispute email names suspended hosting, and says something without any");
    same("The $kind dispute email tells the host's view whether the account is held", $kind === 'open', $words['held']);
    same("The $kind dispute email offers a new invoice only for suspended hosting", $kind === 'prevented' && $hosts, str_contains($words['more'], 'new invoice'));
    same("The $kind dispute email mentions the bank only while the dispute is open", $kind === 'open', str_contains($words['more'], 'withdraw the dispute'));
    DB::table('jobs')->delete();
}
// Hosting that is off already, by an earlier dispute, an unpaid bill or staff, stays off. The email never says that nothing is suspended.
foreach (['suspended' => true, 'active' => false] as $before => $off) {
    [$i, $s] = $withPayment(2000, 20);
    $kept = nativeService([$i]);
    $kept->update(['status' => $before]);
    $s->dispute = (object) ['id' => 'du_already', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response',
        'payment_method_details' => (object) ['type' => 'card', 'card' => (object) ['case_type' => 'resolution']]];
    config(['queue.default' => 'database']);
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
    config(['queue.default' => 'sync']);
    $body = json_decode(DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_dispute_mail:open:customer')->latest('id')->value('payload'), true)['body'];
    check($kept->fresh()->status === 'suspended' && str_contains($body, $kept->label) && !str_contains($body, 'No service')
        && str_contains($body, 'stays suspended') === $off, "A dispute on $before hosting tells its customer: $body");
    DB::table('jobs')->delete();
}

// Lost with no open recorded: staff cancel the bill or credit all of it, which closes the dispute, so nothing holds the service any more.
foreach (['cancelled', 'paid'] as $closed) {
    [$i, $s] = $withPayment(2000, 20);
    $kept = nativeService([$i]); $kept->update(['expires_at' => now()->addDays(10)]);
    $s->dispute = (object) ['id' => 'du_cancelled', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => 'lost'];
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
    $bill = Invoice::where('id', '!=', $i->id)->sole();
    if ($closed === 'cancelled') $bill->update(['status' => 'cancelled']);
    else $bill->adjustmentNotes()->create(['type' => 'credit', 'amount' => -20, 'description' => 'Fixture']);
    check($bill->fresh()->status === $closed && $kept->fresh()->status === 'active' && $kept->fresh()->expires_at->toDateString() === now()->addDays(10)->toDateString()
        && $gateway->accountDisputes($owner)[0]['state'] === 'closed', "A bill $closed with no payment closes the dispute and resumes the service with its paid days");
}

// A bank can reverse its loss decision after the customer has started or completed payment of the replacement bill.
foreach (['unpaid', 'some credit', 'retained win', 'credit', 'card and credit', 'card'] as $payment) {
    [$i, $s] = $withPayment(2000, 20);
    $kept = nativeService([$i]); $kept->update(['expires_at' => now()->addDays(10)]);
    $s->dispute = (object) ['id' => 'du_late', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => 'lost'];
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
    $bill = Invoice::where('id', '!=', $i->id)->sole();
    $used = match ($payment) { 'some credit', 'retained win', 'card and credit' => 701, 'credit' => 2000, default => 0 };
    if ($used) {
        Credit::create(['user_id' => $owner->id, 'currency_code' => 'USD', 'amount' => 3]);
        App\Helpers\ExtensionHelper::addPayment($bill, null, $used / 100, isCreditTransaction: true);
    }
    $cash = str_starts_with($payment, 'card') ? 2000 - $used : 0;
    if ($cash) {
        $original = $s->intent;
        $replacement = $s->intent = (object) (['id' => 'pi_replacement', 'amount' => $cash, 'amount_received' => $cash,
            'metadata' => (object) ['invoice_id' => (string) $bill->id, 'ae_stripe_gateway' => '1']] + (array) $original);
        $deliver($s);
        $s->intent = $original;
    }
    if ($payment === 'retained win') {
        // Older versions cleared the loss, leaving a payable bill, its credit payment and the link to the dispute.
        $setReturn('pi_return:stripe:dispute:du_late', ['state' => 'won']);
        InvoiceTransaction::whereKey($loss('du_late')->id)->update(['amount' => 0]);
    }
    $s->dispute->status = 'won';
    $won = eventRequest($s->dispute, type: 'charge.dispute.closed');
    $gateway->webhook($won); $gateway->webhook($won);
    $s->dispute->status = 'lost';
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
    $s->dispute->status = 'won';
    $bill->refresh();
    $work = $gateway->receiptReversalProjection($i, 'pi_return')[0];
    $review = $gateway->invoiceReversalReviews($i)['dispute:du_late'];
    $alerts = $noticesTo(99); $alert = end($alerts);
    check($bill->status === ($cash + $used === 2000 ? 'paid' : 'cancelled') && $bill->remaining === 0.0
        && $i->fresh()->status === 'paid' && $i->fresh()->remaining === 0.0 && $kept->fresh()->status === 'active' && !$marked($kept)
        && $gateway->accountDisputes($owner)[0]['state'] === 'won' && count($alerts) === 2 && count(audits()) === 2 && !$s->posts,
        "Late win ($payment) closes collection, releases hosting and notifies staff once without sending money");
    check(($used ? credits() === ['7:usd' => 3 + $used / 100.0] : !credits()) && $net() === 20 + $cash / 100.0
        && $review['needs_review'] === (bool) $cash && $work['needs_review'] === $review['needs_review'],
        "Late win ($payment) restores only the credit spent and flags any collected cash");
    if (!$cash) continue;
    check(str_contains($alert['body'], Paymenter\Extensions\Gateways\AeStripe\Notices\Staff::invoiceLabel($bill)) && str_contains($work['next_step'], number_format($cash / 100, 2))
        && $alert['user_id'] === 99 && $review['review_key'] === $work['review_key'], 'Staff can identify the second payment and its bill');
    if ($used) {
        $s->intent = $replacement;
        $permissions = $reviewer->permissions;
        $reviewer->update(['permissions' => [...$permissions, 'admin.invoice_transactions.update']]);
        $owner->forceFill(['role_id' => $reviewer->id])->save();
        $charge = $bill->transactions()->where('transaction_id', $replacement->id)->sole();
        $refundKey = 'staff:' . Illuminate\Support\Str::uuid();
        $refund = fn () => $gateway->refundPayment($bill, $charge->id, $refundKey, $cash, 'Dispute won');
        $result = $refund();
        check($result['state'] === 'refunded' && $refund() === $result && count($s->posts) === 1 && $net() === 20.0
            && $bill->fresh()->remaining === 0.0 && !$gateway->invoiceReversalReviews($i)['dispute:du_late']['needs_review'],
            'Refunding the replacement card charge once clears the review and balances both invoices');
        $reviewer->update(['permissions' => $permissions]);
        continue;
    }
    $resolve($i, $work, 'Checked the return with billing.');
    $gateway->webhook($won);
    check($gateway->receiptReversalProjection($i, 'pi_return')[0]['review_status'] === 'resolved'
        && count($noticesTo(99)) === 2 && count(audits()) === 3, 'Replaying a late win preserves the staff resolution');
}

// A partial payment was lost on a pending invoice. Only collections above the original $100 need review.
foreach ([20 => 0, 75 => 3500, 100 => 6000] as $collected => $excess) {
    [$i, $s] = $withPayment(6000, 100);
    $s->dispute = (object) ['id' => 'du_same', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 6000, 'status' => 'lost'];
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
    App\Helpers\ExtensionHelper::addPayment($i, null, $collected);
    $s->dispute->status = 'won';
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
    $work = $gateway->receiptReversalProjection($i, 'pi_return')[0];
    $alerts = $noticesTo(99); $alert = end($alerts);
    check(Invoice::count() === 1 && $i->fresh()->remaining === 40.0 - $collected && $i->fresh()->status === ($excess ? 'paid' : 'pending')
        && ($work['bill_paid_minor'] ?? 0) === $excess && $work['needs_review'] === (bool) $excess
        && (!$excess || str_contains($alert['body'], number_format($excess / 100, 2))) && count($alerts) === 2 && !$s->posts,
        "A win after collecting $collected on the original bill flags only the overpayment and keeps any balance due");
}

// Two receipts restore one invoice balance. The surplus can exceed either win.
foreach ([60 => 2000, 100 => 6000] as $collected => $excess) {
    [$i, $s] = $setup(3000, 100);
    $cards = [$s->intent->id, $s->intent->id . '2'];
    foreach ($cards as $payment) {
        $s->intent->id = $payment;
        $deliver($s);
    }
    foreach (['lost', 'won'] as $state) {
        if ($state === 'won') App\Helpers\ExtensionHelper::addPayment($i, null, $collected);
        foreach ($cards as $index => $payment) {
            $s->intent->id = $payment;
            $s->dispute = (object) ['id' => 'du_pair' . $index, 'payment_intent' => $payment,
                'currency' => 'usd', 'amount' => 3000, 'status' => $state];
            $event = eventRequest($s->dispute, type: 'charge.dispute.closed');
            $gateway->webhook($event);
            if ($state === 'won') $gateway->webhook($event);
        }
    }
    $reviews = $gateway->invoiceReversalReviews($i);
    $projections = array_map(fn ($payment) => $gateway->receiptReversalProjection($i, $payment)[0], $cards);
    $events = array_column(audits(), 'new_values');
    check(count($events) === 4 && array_column($events, 'status') === ['lost', 'lost', 'won', 'won']
        && array_column($events, 'bill_paid_minor') === ($collected === 60 ? [2000] : [3000, 6000])
        && count($noticesTo(99)) === 4 && !$s->posts, 'Each win records its invoice surplus and alerts staff once on replay');
    check($i->fresh()->status === 'paid' && array_column($reviews, 'bill_paid_minor') === [$excess]
        && array_sum(array_column($reviews, 'needs_review')) === 1 && array_column($projections, 'bill_paid_minor') === [$excess]
        && array_sum(array_column($projections, 'needs_review')) === 1, 'Two wins on different cards leave one review for the full invoice surplus');
    foreach ($cards as $index => $payment) {
        $s->intent->id = $payment;
        $s->refunds[$index] = (object) ['id' => 're_pair' . $index, 'payment_intent' => $payment,
            'currency' => 'usd', 'amount' => $excess / 2, 'status' => 'succeeded'];
        $gateway->webhook(eventRequest($s->refunds[$index], type: 'refund.created'));
    }
    check($i->fresh()->remaining === 0.0 && !array_column($gateway->invoiceReversalReviews($i), 'bill_paid_minor')
        && !$s->posts, 'Confirmed returns clear the shared surplus without another payout');
}

// The payment of a replacement bill, or of a plan upgrade, pays for hosting that neither line names directly.
[$i, $s] = $withPayment(2000, 20);
$kept = nativeService([$i]); $kept->update(['expires_at' => now()->addDays(10)]);
$original = $s->intent;
foreach (['first' => null, 'second' => 'pi_replacement', 'third' => 'pi_replacement2'] as $round => $payment) {
    if ($payment) {
        $s->intent = (object) (['id' => $payment, 'metadata' => (object) ['invoice_id' => (string) $bill->id, 'ae_stripe_gateway' => '1']] + (array) $original);
        $deliver($s);
        check($kept->fresh()->status === 'active' && !$marked($kept) && !$gateway::paymentReturned($kept), "Paying the bill of the $round round's earlier loss restarts the hosting");
    }
    $s->dispute = (object) ['id' => 'du_' . $round, 'payment_intent' => $payment ?? 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response'];
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
    check($kept->fresh()->status === 'suspended' && $marked($kept) && $kept->fresh()->expires_at === null, "A dispute on the $round payment suspends the hosting it paid for");
    $s->dispute->status = 'lost';
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
    $bill = Invoice::latest('id')->first();
    check($kept->fresh()->status === 'suspended' && $bill->status === 'pending' && str_contains($bill->items()->first()->description, $kept->product->name),
        "Losing the $round dispute keeps the hosting suspended and its bill names the hosting");
}
// The replacement payment is itself refunded in full and disputed: whatever the bank decides, it pays for no hosting. Only
// what the bank left on the first payment can.
foreach ([['won', 2000, 'suspended'], ['lost', 2000, 'suspended'], ['won', 1000, 'active']] as [$outcome, $minor, $ends]) {
    [$i, $s] = $withPayment(2000, 20); $original = $s->intent;
    $kept = nativeService([$i]); $kept->update(['expires_at' => now()->addDays(10)]);
    $take = function (string $id, string $payment, string $status) use ($gateway, $s, $minor) {
        $s->dispute = (object) ['id' => $id, 'payment_intent' => $payment, 'currency' => 'usd', 'amount' => $minor, 'status' => $status];
        $gateway->webhook(eventRequest($s->dispute, type: $status === 'needs_response' ? 'charge.dispute.created' : 'charge.dispute.closed'));
    };
    $take('du_one', 'pi_return', 'lost');
    $bill = Invoice::latest('id')->first();
    $s->intent = (object) (['id' => 'pi_again', 'amount' => $minor, 'amount_received' => $minor, 'metadata' => (object) ['invoice_id' => (string) $bill->id, 'ae_stripe_gateway' => '1']] + (array) $original);
    $deliver($s); $paid = $kept->fresh()->status;
    $s->refunds['again'] = (object) ['id' => 're_again', 'payment_intent' => 'pi_again', 'currency' => 'usd', 'amount' => $minor, 'status' => 'succeeded'];
    $gateway->webhook(eventRequest($s->refunds['again'], type: 'refund.created'));
    $take('du_two', 'pi_again', 'needs_response'); $take('du_two', 'pi_again', $outcome);
    if ($outcome === 'lost') App\Helpers\ExtensionHelper::addPayment(Invoice::latest('id')->first(), null, $minor / 100);
    check($paid === 'active' && $kept->fresh()->status === $ends && !$marked($kept) && $gateway::paymentReturned($kept->fresh()) === ($ends === 'suspended'),
        "A refunded replacement of $minor whose dispute is $outcome leaves the hosting $ends");
}
// Staff moved the unpaid bill to another customer, whose own payment of it the bank then takes.
[$i, $s] = $withPayment(2000, 20); $original = $s->intent;
$kept = nativeService([$i]); $kept->update(['expires_at' => now()->addDays(10)]);
$s->dispute = (object) ['id' => 'du_moved', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => 'lost'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
$bill = Invoice::latest('id')->first(); $kept->fresh()->update(['status' => 'active']);
$stranger = User::forceCreate(['first_name' => 'New', 'last_name' => 'Owner', 'email' => 'new-owner@example.com', 'password' => 'synthetic']);
$stranger->properties()->create(['key' => 'stripe_id', 'value' => 'cus_stranger']);
$bill->update(['user_id' => $stranger->id]);
$s->intent = (object) (['id' => 'pi_stranger', 'customer' => 'cus_stranger', 'metadata' => (object) ['invoice_id' => (string) $bill->id, 'ae_stripe_gateway' => '1']] + (array) $original);
$deliver($s);
$s->dispute = (object) ['id' => 'du_stranger', 'payment_intent' => 'pi_stranger', 'currency' => 'usd', 'amount' => 2000, 'status' => 'lost'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
$last = Invoice::latest('id')->first();
check($last->user_id === $stranger->id && $kept->fresh()->status === 'active' && !str_contains($last->items()->first()->description, $kept->product->name),
    'A dispute on a bill moved to another customer neither suspends nor names the first customer\'s hosting');
[$i, $s] = $withPayment(2000, 20);
$kept = nativeService(); $upgrade = App\Models\ServiceUpgrade::create(['service_id' => $kept->id, 'plan_id' => $kept->plan_id, 'product_id' => $kept->product_id, 'invoice_id' => $i->id, 'status' => 'completed']);
$i->items()->update(['reference_type' => App\Models\ServiceUpgrade::class, 'reference_id' => $upgrade->id]);
$s->dispute = (object) ['id' => 'du_upgrade', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
check($kept->fresh()->status === 'suspended' && $marked($kept), 'A dispute on a paid plan upgrade suspends the upgraded hosting');

// Two disputes on one payment: the hold is the account's, so it lasts until neither is open nor has an unpaid bill.
[$i, $s] = $withPayment(2000, 20);
$kept = nativeService([$i]); $kept->update(['expires_at' => now()->addDays(10)]);
$disputed = function ($id, $status) use (&$s) {
    return $s->dispute = (object) ['id' => $id, 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 1000, 'status' => $status];
};
foreach (['du_first', 'du_second'] as $id) $gateway->webhook(eventRequest($disputed($id, 'needs_response'), type: 'charge.dispute.created'));
$gateway->webhook(eventRequest($disputed('du_first', 'lost'), type: 'charge.dispute.closed'));
check($kept->fresh()->status === 'suspended' && $kept->fresh()->expires_at === null && $marked($kept),
    'Ending one of two open disputes on a service keeps it held with no expiry');
$gateway->webhook(eventRequest($disputed('du_second', 'lost'), type: 'charge.dispute.closed'));
[$billA, $billB] = Invoice::where('id', '!=', $i->id)->orderBy('id')->get()->all();
App\Helpers\ExtensionHelper::addPayment($billA, null, 10); $afterOne = [$kept->fresh()->status, $kept->fresh()->expires_at?->toDateString()];
App\Helpers\ExtensionHelper::addPayment($billB, null, 10);
check($afterOne === ['suspended', $billB->due_at->toDateString()] && $kept->fresh()->status === 'active' && !$marked($kept)
    && $kept->fresh()->expires_at->toDateString() === now()->addDays(10)->toDateString(),
    'Paying one of two loss bills keeps the service held to the other\'s due date; paying both resumes it with its paid days');
// The second dispute opens after the first was lost: core must not terminate the service at that loss's due date meanwhile.
[$i, $s] = $withPayment(2000, 20); $kept = nativeService([$i]);
$gateway->webhook(eventRequest($disputed('du_first', 'lost'), type: 'charge.dispute.closed')); $due = $kept->fresh()->expires_at;
$gateway->webhook(eventRequest($disputed('du_second', 'needs_response'), type: 'charge.dispute.created'));
check($due !== null && $kept->fresh()->expires_at === null && $marked($kept), 'A second dispute empties the expiry that the first loss\'s bill set');

[$i, $s] = $withPayment(2000, 20);
$s->dispute = (object) ['id' => 'du_prevented', 'charge' => 'ch_return', 'payment_intent' => 'pi_return',
    'currency' => 'usd', 'amount' => 2000, 'status' => 'prevented'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
$return = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:prevented', 500);
check(!$gateway->receiptReversalProjection($i, 'pi_return')[0]['needs_review'] && $return['state'] === 'refunded'
    && $gateway->invoiceReversalSummary($i)['totals']['open_disputes'] === 0.0,
    'A prevented dispute holds no money and no return: its refund arrives as its own refund');

// Prevention refunds the cardholder (resolution) or blocks the dispute (block), with or without open recorded first.
foreach ([['resolution', true], ['resolution', false], ['block', false]] as [$case, $opened]) {
    [$i, $s] = $withPayment(2000, 20);
    seedAutoPay($owner, $card->id, columns: ['consented_at' => 1793400000]);
    $kept = nativeService([$i]); $kept->update(['expires_at' => now()->addDays(10)]); $paidThrough = $kept->fresh()->expires_at->toDateString();
    $s->dispute = (object) ['id' => 'du_' . $case . (int) $opened, 'charge' => 'ch_return', 'payment_intent' => 'pi_return', 'currency' => 'usd',
        'amount' => 2000, 'status' => 'needs_response', 'evidence_details' => (object) ['due_by' => 1794182399]];
    if ($opened) $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
    check(!$opened || $kept->fresh()->status === 'suspended' && $gateway->invoiceReversalSummary($i)['evidence_due'] === 1794182399,
        'The summary gives an open dispute\'s evidence due date');
    // Prevention arrives days after the dispute opened; the queue keeps what the recording dispatches.
    Carbon::setTestNow(now()->addDays(3)); config(['queue.default' => 'database']);
    $s->dispute->status = 'prevented';
    $s->dispute->payment_method_details = (object) ['type' => 'card', 'card' => (object) ['case_type' => $case]];
    $prevented = eventRequest($s->dispute, type: 'charge.dispute.updated');
    $gateway->webhook($prevented); $gateway->webhook($prevented);
    $jobs = DB::table('jobs')->where('payload', 'like', '%SuspendJob%')->count(); DB::table('jobs')->delete(); config(['queue.default' => 'sync']); Carbon::setTestNow();
    check(!$opened || $jobs === 0, 'Prevention after open queues no suspend or unsuspend job for the service open already holds');
    check($kept->fresh()->status === ($case === 'block' ? 'active' : 'suspended') && $kept->fresh()->expires_at->toDateString() === $paidThrough
        && ($gateway->autoPayDefault($owner) !== null) === ($case === 'block')
        && DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_dispute_mail:prevented:customer')->count() === ($case === 'block' ? 0 : 1)
        && $gateway->invoiceReversalSummary($i)['evidence_due'] === null, match (true) {
            $opened => 'Prevention that refunds after open ends the hold but keeps the service suspended with its paid days, and Auto Pay stays off',
            $case === 'block' => 'A blocked dispute changes nothing: the sale stands and Auto Pay stays on',
            default => 'A prevention refund suspends the service with its paid-through date for core to terminate, turns Auto Pay off and queues one email, which a replay does not repeat',
        });
    $s->refunds['prevention'] = (object) ['id' => 're_prevention', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => 'succeeded'];
    if ($case === 'resolution') $gateway->webhook(eventRequest($s->refunds['prevention'], type: 'refund.created'));
    same('The refund of a prevented dispute sends its one refund email', $case === 'resolution' ? 1 : 0, $refundMails());
}

// Tomorrow's renewal run must leave a payment returned in full alone, even with Auto Pay still on.
[$i, $s] = $setup(2000, 20);
seedAutoPay($owner, $card->id);
$renewing = nativeService([$i]);
$renewing->update(['expires_at' => now()->addDays(2), 'billing_agreement_id' => $card->id]);
$s->refunds[] = (object) ['id' => 're_early', 'payment_intent' => 'pi_return', 'charge' => 'ch_return', 'currency' => 'usd',
    'amount' => 2000, 'status' => 'succeeded', 'created' => time()];
$before = $activations;
$deliver($s);
$requests = count($GLOBALS['stripeCalls']);
Carbon::setTestNow(now()->addDay());
Artisan::call('app:cron-job');
$gateway->retryChargeAttempts();
Carbon::setTestNow();
check($gateway->autoPayDefault($owner) && $i->fresh()->status === 'pending' && $activations === $before
    && $renewing->invoices()->count() === 1 && count($GLOBALS['stripeCalls']) === $requests,
    'Neither the daily run nor recovery charges the refunded renewal again');

// The daily job can cancel an unpaid order. Staff can also cancel a bill after delivery.
foreach (['delivered', 'flagged', 'clear', 'partial', 'lost', 'excess', 'two wins', 'already cancelled'] as $case) {
    [$i, $s] = $setup($case === 'excess' ? 3000 : 2000, 20);
    $service = nativeService([$i]);
    if ($case === 'delivered') {
        $deliver($s);
        same('The invoice was paid before staff cancelled it', 'paid', $i->fresh()->status);
        $i->fresh()->update(['status' => 'cancelled']);
    } else {
        $service->update(['status' => 'pending']);
    }
    $before = $activations;
    $amount = $case === 'two wins' ? 1000 : 2000;
    $s->dispute = (object) ['id' => 'du_expired', 'charge' => 'ch_return', 'payment_intent' => 'pi_return',
        'amount' => $amount, 'currency' => 'usd', 'status' => $case === 'lost' ? 'lost' : 'needs_response',
        'balance_transactions' => [disputeEntry(-$amount)]];
    if ($case === 'partial') $s->refunds[] = (object) ['id' => 're_part', 'charge' => 'ch_return', 'payment_intent' => 'pi_return',
        'currency' => 'usd', 'amount' => 500, 'status' => 'succeeded', 'created' => time()];
    if ($case === 'delivered') {
        $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
    } elseif ($case !== 'already cancelled') {
        $deliver($s);
        if ($case === 'two wins') {
            $second = clone $s->dispute;
            $second->id = 'du_second';
            $first = $s->dispute;
            $s->dispute = $second;
            $gateway->webhook(eventRequest($second, type: 'charge.dispute.created'));
            $s->dispute = $first;
        }
        check($i->fresh()->status === 'pending' && $service->fresh()->status === 'pending', 'The disputed order waits for payment');
    }
    if ($case !== 'delivered') {
        Carbon::setTestNow(now()->addDays(8));
        Artisan::call('app:cron-job');
        check($i->fresh()->status === 'cancelled' && $service->fresh()->status === 'cancelled', 'The unpaid order expires as usual');
    }
    Carbon::setTestNow(now()->addMonths(2));
    $s->intent->latest_charge->disputed = $case === 'flagged';
    foreach ($case === 'two wins' ? [$first, $second] : [$s->dispute] as $dispute) {
        $s->dispute = $dispute;
        $dispute->status = 'won';
        $dispute->balance_transactions[] = disputeEntry($amount);
        $alerts = count($noticesTo(99));
        if ($case === 'already cancelled') $deliver($s);
        $win = eventRequest($dispute, type: 'charge.dispute.closed');
        $gateway->webhook($win);
        if ($case !== 'delivered') same("The win leaves expired hosting cancelled: $case", 'cancelled', $service->fresh()->status);
        $gateway->webhook($win);
        if ($case !== 'delivered') same("Replaying the win leaves expired hosting cancelled: $case", 'cancelled', $service->fresh()->status);
        $work = collect($gateway->receiptReversalProjection($i->fresh(), 'pi_return'))->firstWhere('id', $dispute->id);
        $available = $case === 'partial' ? '$15.00' : ($case === 'two wins' && $dispute === $first ? '$10.00' : '$20.00');
        $staff = $noticesTo(99);
        check(!$s->posts && $work['needs_review'] && str_contains($work['next_step'], $available)
            && count($staff) === $alerts + 1 && str_contains(end($staff)['body'], $available),
            'Each win on a cancelled bill asks staff to check the available amount once: ' . $case);
    }
    $resolve($i->fresh(), $work, 'Checked the service and payment.');
    $gateway->webhook($win);
    $deliver($s);
    invoke($gateway, 'retryReceiptReturns');
    Carbon::setTestNow();
    same('Workers do not repeat the staff alert: ' . $case, $alerts + 1, count($noticesTo(99)));
    $return = $gateway->receiptReturnStatus($i, 'pi_return', 'excess');
    same('A cancelled bill stays closed after staff review and replay: ' . $case, ['resolved', $case === 'excess' ? 1000 : null, [], 'cancelled', 0],
        [$gateway->invoiceReversalReviews($i->fresh())['dispute:' . $dispute->id]['review_status'], $return['amount_minor'] ?? null,
            $s->posts, $i->fresh()->status, $activations - $before]);
}

// A bank inquiry reserves a refund decision but only an open dispute takes cash.
$won = (object) ['id' => 'du_won', 'charge' => 'ch_return', 'payment_intent' => 'pi_return',
    'currency' => 'usd', 'amount' => 800, 'status' => 'won'];
$otherCase = clone $won;
$otherCase->id = 'du_other'; $otherCase->amount = 600;
$winTexts = function ($invoice, string $amount) use ($gateway, $noticesTo) {
    $work = collect($gateway->receiptReversalProjection($invoice, 'pi_return'))->firstWhere('status', 'won');
    $wins = collect(array_column(audits(), 'new_values'))->where('status', 'won');
    $bodies = array_column($noticesTo(99), 'body');
    same("One win notice, reversal and audit show $amount", [1, true, 1, true],
        [count(array_filter($bodies, fn ($body) => str_contains($body, $amount))), str_contains($work['next_step'], $amount),
            $wins->count(), str_contains($wins->first()['next_step'], $amount)]);
};
foreach (['needs_response' => 14.0, 'warning_needs_response' => 20.0] as $status => $net) {
    $otherCase->status = $status;
    foreach ([[$won, $otherCase], [$otherCase, $won]] as $cases) {
        [$i, $s] = $setup(2000, 20);
        $i->update(['status' => 'cancelled']);
        $s->dispute = $won;
        $normal = $GLOBALS['stripeHandler'];
        $GLOBALS['stripeHandler'] = fn ($verb, $path, $data, $request) => $path === '/disputes'
            ? ['data' => $cases, 'has_more' => false] : $normal($verb, $path, $data, $request);
        $deliver($s);
        $GLOBALS['stripeHandler'] = $normal;
        same("Cash after a win alongside $status in either order", $net, $gateway->invoiceReversalSummary($i)['totals']['net_received']);
        $facts = $gateway->receiptPostingFacts($i)['receipts']['pi_return'];
        same("Both kinds of open case still block refunds: $status", [600, 0, []], [$facts['reservation'], $facts['refundable_minor'], $s->posts]);
        $winTexts($i, '$' . number_format($net, 2));
    }
}

// Separate deliveries report what was known at the win. A later change has its own record.
foreach ([true, false] as $winFirst) {
    [$i, $s] = $withPayment(2000, 20);
    $i->update(['status' => 'cancelled']);
    $win = eventRequest($won, type: 'charge.dispute.closed');
    if ($winFirst) {
        $s->dispute = $won;
        $gateway->webhook($win);
        $winTexts($i, '$20.00');
    }
    $s->dispute = $otherCase;
    $otherCase->status = 'warning_needs_response';
    $gateway->webhook(eventRequest($otherCase, type: 'charge.dispute.created'));
    same('The inquiry leaves the cash intact', 20.0, $gateway->invoiceReversalSummary($i)['totals']['net_received']);
    $otherCase->status = 'needs_response';
    $gateway->webhook(eventRequest($otherCase, type: 'charge.dispute.updated'));
    same('The inquiry becoming a dispute takes cash once', 14.0, $gateway->invoiceReversalSummary($i)['totals']['net_received']);
    $s->dispute = $won;
    if (!$winFirst) $gateway->webhook($win);
    $records = fn () => [notices(), audits(), $returns()['pi_return:stripe:dispute:du_won']['reason']];
    $before = $records();
    $gateway->webhook($win);
    same('Replaying the win preserves the original records', $before, $records());
    $winTexts($i, $winFirst ? '$20.00' : '$14.00');
}
