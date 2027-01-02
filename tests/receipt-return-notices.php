<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt returns: who is told about a return, and what a refused key or an outage does to it.
// Loaded by tests/receipt-return-recovery.php on its fixture.
use App\Models\Invoice;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{DB, Schema};


$returnAudits = fn () => array_filter(audits(), fn ($audit) => $audit['event'] === 'ae_stripe_receipt_return');
// Who was told that Stripe refused the key: one entry per delivered gateway notice.
$accessNotices = fn () => DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_access_refused:staff')->where('state', 'sent')->pluck('recipient_id')->all();
foreach ([401, 503] as $outageStatus) {
    [$i, $s] = $setup(); $normal = $GLOBALS['stripeHandler'];
    $customerNotices = fn () => array_filter(notices(), fn ($n) => $n['user_id'] === $i->user_id);
    $GLOBALS['stripeHandler'] = fn ($verb, $path, $data, $request) => $path === '/refunds'
        ? throw new StripeFixtureError($outageStatus) : $normal($verb, $path, $data, $request);
    $deliver($s); invoke($gateway, 'retryReceiptReturns'); invoke($gateway, 'retryReceiptReturns');
    // Only a refused key tells staff, once, on the gateway notice.
    $access = $outageStatus === 401 ? [99] : [];
    same('HTTP ' . $outageStatus . ': the return stays due with nobody told about it', ['reserved', true, $access, count($access), 0],
        [$status($i)['state'], $returns()['pi_return:excess']['due_at'] !== null, $accessNotices(), count(notices()), count($returnAudits())]);
    $setReturn('pi_return:excess', ['updated_at' => time() - 86400]);
    invoke($gateway, 'retryReceiptReturns');
    $a = $status($i);
    check($a['state'] === 'review' && $returns()['pi_return:excess']['due_at'] !== null && !$customerNotices()
        && count($returnAudits()) === 1 && count(notices()) === count($access) + 1 && notices()[count($access)]['user_id'] === 99,
        'HTTP ' . $outageStatus . ': past the checking window the return audit and staff alert appear without a customer attention notice');
    $GLOBALS['stripeHandler'] = $normal; $s->intent->customer = 'cus_other'; // Access returns, but verification still holds the same review reason.
    invoke($gateway, 'retryReceiptReturns'); invoke($gateway, 'retryReceiptReturns');
    check($status($i)['state'] === 'review' && $status($i)['reason'] === $a['reason'] && count($customerNotices()) === 1,
        'A staff-only outage notice cannot suppress the customer notice when access returns with the same review state');
    $s->intent->customer = 'cus_owner'; invoke($gateway, 'retryReceiptReturns'); invoke($gateway, 'retryReceiptReturns');
    check($status($i)['state'] === 'refunded' && count($customerNotices()) === 2,
        'A later return state change sends its customer completion notice exactly once');
}

// A rate limit on a refund already on its way changes nothing, however old the refund, and the next read settles it.
[$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
$setReturn('pi_return:excess', ['sent_at' => time() - 3 * 86400]);
$before = [$status($i), count(notices()), count(audits())];
$normal = $GLOBALS['stripeHandler']; $GLOBALS['stripeHandler'] = fn () => throw new StripeFixtureError(429);
invoke($gateway, 'retryReceiptReturns');
same('A rate limited check leaves a pending refund as it was', $before, [$status($i), count(notices()), count(audits())]);
$GLOBALS['stripeHandler'] = $normal; current($s->refunds)->status = 'succeeded'; invoke($gateway, 'retryReceiptReturns');
check($status($i)['state'] === 'refunded' && count($s->posts) === 1 && count($returnAudits()) === 2, 'The next read settles the refund without another send or a review');

// A key that can read refunds but not send one is refused inside the payment lock.
[$i, $s] = $setup(); $normal = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = fn ($verb, $path, $data, $request) => $verb === 'post' ? throw new StripeFixtureError(403) : $normal($verb, $path, $data, $request);
$deliver($s); invoke($gateway, 'retryReceiptReturns');
same('A key refused on the refund send tells staff once', ['reserved', [99], 1], [$status($i)['state'], $accessNotices(), count(notices())]);

// A dispute or refund event read with a refused key raises the same single notice.
[$i, $s] = $withPayment(2000, 20);
$normal = $GLOBALS['stripeHandler']; $GLOBALS['stripeHandler'] = fn () => throw new StripeFixtureError(401);
foreach (['charge.dispute.created', 'refund.updated'] as $type) rejects(fn () => $gateway->webhook(eventRequest((object) ['id' => 'du_refused',
    'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 500, 'status' => 'needs_response'], type: $type)), 'Stripe request failed');
same('A refused key found by events tells staff once', [[99], 1], [$accessNotices(), count(notices())]);
$GLOBALS['stripeHandler'] = $normal;

foreach ([new ConnectionException('Offline'), new StripeFixtureError(401)] as $outage) {
    [$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
    $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:outage', 1000);
    $setReturn('pi_return:excess', ['due_at' => 1]);
    $setReturn('pi_return:domains:outage', ['due_at' => 2]);
    $calls = 0; $GLOBALS['stripeHandler'] = function () use (&$calls, $outage) { ++$calls; throw $outage; };
    invoke($gateway, 'retryReceiptReturns');
    check($calls === 1 && $returns()['pi_return:domains:outage']['due_at'] === 2,
        'Receipt sweep stops its indexed due batch after the first connection or authentication failure');
}

foreach ([['usd', 1050, 50], ['jpy', 20, 10], ['ugx', 2000, 1000]] as [$currency, $received, $excess]) {
    [$i, $s] = $setup($received, 10, $currency); $deliver($s);
    check($status($i)['state'] === 'refunded' && $s->posts[0][1]['amount'] === $excess, 'Return amount uses Stripe minor units for ' . $currency);
}

// Mail stays off until here; its queue entries are written either way.
config(['settings.mail_disable' => false]);
check(!str_contains((new Paymenter\Extensions\Gateways\AeStripe\Notices\NoticeMail('Fixture', '{{ 6 * 7 }} @php echo 6 * 7; @endphp', '/', 'Open'))->render(), '42'),
    'A name in a notice is never run as a template');

[$i, $s] = $withPayment(2000, 20);
$header = (array) DB::table('ae_stripe_receipts')->first();
DB::table('ae_stripe_receipts')->delete(); // A native payment with no AE Stripe receipt.
$handler = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = function (...$args) use ($handler) {
    check(DB::transactionLevel() === 0 || DB::transactionLevel() === 1 && holdsScope('user:7'), 'Every return request runs outside the caller transaction');
    return $handler(...$args);
};
$underCallerLocks = fn (callable $work) => $gateway->withReceiptScope((int) $i->user_id, function () use ($i, $work) {
    $i->user()->lockForUpdate()->firstOrFail();
    $current = Invoice::whereKey($i->id)->lockForUpdate()->firstOrFail();
    $current->items()->orderBy('id')->lockForUpdate()->get();
    return $work($current);
});
rejects(fn () => $underCallerLocks(fn ($current) => $gateway->allocateReceiptReturn($current, 'pi_return', 'domains:old:1', 500)), 'HTTP 409');
check(!$returns() && !$s->posts, 'A payment without a receipt record is refused and leaves no allocation');
$gateway->withReceiptScope((int) $i->user_id, fn () => DB::table('ae_stripe_receipts')->insert($header));
$underCallerLocks(function ($current) use ($gateway, $s) {
    $a = $gateway->allocateReceiptReturn($current, 'pi_return', 'domains:old:1', 500);
    check($a['state'] === 'reserved' && !$s->posts, 'Nested Domains transaction reserves before external I/O');
});
check($status($i, 'domains:old:1')['state'] === 'refunded' && count($s->posts) === 1, 'A nested reservation is refunded after the caller commits');
try {
    $underCallerLocks(function ($current) use ($gateway) {
        $gateway->allocateReceiptReturn($current, 'pi_return', 'domains:rollback', 500);
        throw new RuntimeException('Caller rolled back');
    });
} catch (RuntimeException $e) { check($e->getMessage() === 'Caller rolled back', 'Domains caller controls its transaction'); }
check($status($i, 'domains:rollback') === null && count($s->posts) === 1, 'A rolled-back caller reservation cannot send a refund');

// Customer completion mail uses a durable recipient entry and a real after-commit database queue.
config(['queue.default' => 'database',
    'queue.connections.database.connection' => 'sqlite', 'queue.connections.database.after_commit' => true]);
Illuminate\Support\Facades\Mail::fake();
$drainReturnMail = function () {
    foreach (DB::table('jobs')->orderBy('id')->pluck('id') as $id) {
        $job = Illuminate\Support\Facades\Queue::pop();
        check($job !== null, 'A retained database job can be consumed');
        $job->fire(); $job->delete();
    }
};
$mailRows = fn () => DB::table('ae_stripe_outbox')->whereIn('kind',
    ['ae_stripe_return_mail:refunded:customer', 'ae_stripe_return_mail:credited:customer']);
[$i, $s] = $withPayment(2000, 20);
DB::table('email_logs')->delete();
beforeWrite('jobs', function () {
    check(DB::transactionLevel() === 0, 'The queue refuses insertion after the notice transaction commits');
    throw new RuntimeException('Queue insertion unavailable');
});
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:queue-failure', 2000);
check($status($i, 'domains:queue-failure')['state'] === 'refunded' && count($s->posts) === 1
    && count(notices()) === 1 && DB::table('jobs')->count() === 0
    && $mailRows()->where('state', 'pending')->count() === 1,
    'Queue insertion failure preserves a pending completion email after refund and bell delivery commit');
beforeWrite('jobs', null); $inboxUp();
$nativeGateway->update(['enabled' => false]);
$callsBeforePausedNotices = count($GLOBALS['stripeCalls']);
$gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
check(count($GLOBALS['stripeCalls']) === $callsBeforePausedNotices, 'Paused collection retries completion mail without provider calls');

check(DB::table('jobs')->count() === 2, 'Repeated recovery can queue duplicate jobs for the same retained mail entry');
$drainReturnMail();
check(Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class, fn ($mail) =>
    $mail->hasTo($owner->email) && str_contains($mail->mail['body'], '$20.00')
    && str_contains(strip_tags($mail->mail['body']), e($i->number))
    && str_contains($mail->mail['body'], e(route('invoices.show', $i))))->count() === 1
    && $mailRows()->where('state', 'sent')->where('payload', '{}')->count() === 1
    && DB::table('email_logs')->where('user_id', $owner->id)->where('status', 'sent')->whereNotNull('sent_at')->count() === 1
    && count($s->posts) === 1 && count(notices()) === 1,
    'Recovered queue jobs send one customer email for the return without repeating money or the bell item');
$nativeGateway->update(['enabled' => true]);

// The mail worker is stopped. A full batch of undelivered email must leave the next turn to a later dashboard notice.
[$i, $s] = $setup();
$notice = ['recipient_id' => $i->user_id, 'payload' => json_encode(['user_id' => $i->user_id, 'invoice_id' => $i->id,
    'title' => 'Fixture', 'body' => 'Fixture', 'url' => route('invoices.show', $i)])];
DB::table('ae_stripe_outbox')->insert(array_map(fn ($n) => $notice + ['source' => (string) $n, 'kind' => 'ae_stripe_return_mail:refunded:customer', 'next_at' => 1], range(1, 100)));
DB::table('ae_stripe_outbox')->insert($notice + ['source' => 'later', 'kind' => 'ae_stripe_payment_refused:customer', 'next_at' => 2]);
invoke($gateway, 'retryPaymentNotices'); invoke($gateway, 'retryPaymentNotices');
same('A stopped mail worker does not block the next dashboard notice', [100, 1], [$mailRows()->where('state', 'pending')->count(), count($noticesTo($i->user_id))]);
DB::table('jobs')->delete();

Illuminate\Support\Facades\Mail::fake();
[$i, $s] = $setup(); $deliver($s); $drainReturnMail();
check(Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class)->count() === 1,
    'A completed return sends its first completion email');
$normal = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = fn () => throw new ConnectionException('Provider temporarily unreachable');
try {
    $gateway->webhook(eventRequest(clone current($s->refunds), type: 'refund.updated'));
    throw new RuntimeException('A refund webhook returns a retryable error during a provider outage');
} catch (\Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException $e) {
    check($e->error->unknown && $e->error->status === null, 'A refund webhook defers when the provider did not answer');
}
$duringOutage = $status($i)['state'];
$GLOBALS['stripeHandler'] = $normal;
invoke($gateway, 'retryReceiptReturns'); $drainReturnMail();
$completions = array_filter(audits(), fn ($audit) => $audit['event'] === 'ae_stripe_receipt_return' && $audit['new_values']['state'] === 'refunded');
same('An outage replay keeps the refund complete and recovery leaves one completion record', ['refunded', 1], [$duringOutage, count($completions)]);
check($status($i)['state'] === 'refunded' && count($s->posts) === 1
    && Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class)->count() === 1
    && $mailRows()->count() === 1,
    'Replay recovery reuses the completed allocation mail entry without a second completion email');
current($s->refunds)->status = 'failed';
$gateway->webhook(eventRequest(clone current($s->refunds), type: 'refund.failed'));
$drainReturnMail();
check($status($i)['state'] === 'credited'
    && Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class)->count() === 2
    && $mailRows()->count() === 2,
    'A real later change to account credit sends one different completion email');
// Hosting and a domain on one invoice with a debit note, and the domain's order is cancelled: Domains credits the line's
// share of the adjusted bill, and the email of the refund of that share names the domain. Another amount does not.
Illuminate\Support\Facades\Mail::fake();
[$i, $s] = $setup(3499, 20);
$domain = nativeService();
$registrar = App\Models\Server::create(['name' => 'Domains', 'extension' => 'Domains', 'type' => 'server', 'enabled' => true]);
$domain->update(['product_id' => App\Models\Product::create(['category_id' => $domain->product->category_id,
    'name' => 'Domain', 'slug' => 'returned-domain', 'server_id' => $registrar->id])->id]);
$domain->properties()->create(['key' => 'domain', 'value' => 'returned.example']);
$i->items()->create(['quantity' => 1, 'price' => 10.99, 'description' => 'Registration', 'reference_type' => App\Models\Service::class, 'reference_id' => $domain->id]);
$i->adjustmentNotes()->create(['type' => 'debit', 'amount' => 4]);
$deliver($s);
// These are the words Domains writes and stored notes keep: it has the same check. Changing them on one side loses the domain's name.
$line = $i->items()->max('id');
$i->adjustmentNotes()->create(['type' => 'credit', 'amount' => -12.41, 'description' => "Waived domain line #$line"]);
$domain->fresh()->update(['status' => 'cancelled']);
same('The words of a stored credit note identify the cancelled domain line', $line,
    Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal::cancelledOrder($i->fresh(), 1241, 'USD')?->id);
foreach (['domains:part' => 500, 'domains:line' => 1241] as $key => $minor) $gateway->allocateReceiptReturn($i->fresh(), 'pi_return', $key, $minor);
$drainReturnMail();
// The title and the sentence without the button, as an inbox shows them.
$sentences = Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class)->map(fn ($mail) => strstr($mail->mail['body'], '<a ', true))->all();
$told = array_map(fn ($sentence) => str_contains($sentence, 'returned.example'), $sentences);
same('Only the refund of exactly the cancelled domain\'s share names the domain', [false, true], $told);
check(str_contains($sentences[0], e($i->number)), 'A refund that names no order names its invoice in the sentence');
check(!array_filter(['$12.41', 'returned.example', e($i->number)], fn ($fact) => !str_contains($sentences[1], $fact)),
    'The refund of a cancelled order names its amount, domain and invoice in the sentence');
// Staff moved the service to another customer. Its present domain is that customer's, so the invoice's own words name it.
foreach (['hosting' => true, 'a cancelled domain' => false] as $what => $isHosting) {
    Illuminate\Support\Facades\Mail::fake();
    [$i, $s] = $withPayment(2000, 20);
    $moved = nativeService();
    if (!$isHosting) $moved->update(['product_id' => $domain->product_id]);
    $moved->properties()->create(['key' => 'domain', 'value' => 'private.example']);
    $i->items()->first()->update(['description' => 'As it was billed', 'reference_type' => App\Models\Service::class, 'reference_id' => $moved->id]);
    $moved->fresh()->update(['user_id' => 99] + ($isHosting ? [] : ['status' => 'cancelled']));
    $gateway->allocateReceiptReturn($i->fresh(), 'pi_return', 'domains:moved', 2000);
    $drainReturnMail();
    $told = implode(' ', [...array_column($noticesTo($owner->id), 'body'), ...Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class)->map(fn ($mail) => $mail->mail['body'])]);
    same("A refund of $what that another customer has now says what was billed", [true, false],
        [substr_count($told, 'As it was billed') >= 2, str_contains($told, 'private.example')]);
}
// A staff refund of the whole invoice in every state it can reach: each notice says the amount and the invoice.
Illuminate\Support\Facades\Mail::fake();
[$i, $s] = $withPayment(2000, 20);
DB::table('ae_stripe_transaction_methods')->updateOrInsert(['invoice_transaction_id' => $i->transactions()->sole()->id], ['label' => 'Visa **** 4242']);
$s->status = 'pending';
$permissions = $staffRole->permissions;
$staffRole->update(['permissions' => [...$permissions, 'admin.invoice_transactions.update']]);
auth()->login($staff);
$gateway->refundPayment($i, $i->transactions()->sole()->id, 'staff:' . Illuminate\Support\Str::uuid(), 2000, 'Duplicate service');
auth()->logout();
$staffRole->update(['permissions' => $permissions]);
foreach (['requires_action', 'succeeded', 'failed'] as $stripeSays) {
    current($s->refunds)->status = $stripeSays;
    $gateway->webhook(eventRequest(clone current($s->refunds), type: $stripeSays === 'failed' ? 'refund.failed' : 'refund.updated'));
}
$drainReturnMail();
$told = $noticesTo($owner->id);
$mailed = Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class)->map(fn ($mail) => strstr($mail->mail['body'], '<a ', true))->all();
same('Pending, review, sent and credited are each told once, and the last two by email', [4, 2], [count($told), count($mailed)]);
foreach ([...array_map(fn ($notice) => $notice['title'] . ' ' . $notice['body'], $told), ...$mailed] as $sentence) check(str_contains($sentence, '$20.00') && str_contains($sentence, $i->number),
    'Every refund notice names its amount and invoice: ' . $sentence);
$item = rtrim($i->items()->first()->description, '.');
check(str_contains($mailed[0], '4242') && str_contains($mailed[0], e($item)) && str_contains($mailed[1], e($item)),
    'A refund of the whole invoice names the card it went to, and what was billed');
// New staff instructions within one state are delivered once without repeating customer notices or mail.
if (!getenv('PAY_OUTBOX_CASE') || getenv('PAY_OUTBOX_CASE') === 'reason') {
    [$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
    $baseline = count(notices()); $reviews = [$gateway::refundReviews()];
    current($s->refunds)->status = 'requires_action';
    invoke($gateway, 'retryReceiptReturns'); invoke($gateway, 'retryReceiptReturns');
    $gateway->webhook(eventRequest(clone current($s->refunds), type: 'refund.updated'));
    $sent = array_slice(notices(), $baseline);
    check(array_column($sent, 'user_id') === [$owner->id, 99]
        && DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_receipt_return:review:customer')->where('recipient_id', $owner->id)->count() === 1,
        'A pending refund that needs staff action tells the customer once that it needs review and staff once per detail, even when replayed');
    check(count($s->posts) === 1 && !credits() && $status($i)['state'] === 'pending',
        'Instruction notices cannot change the return money or state');
    $reviews[] = $gateway::refundReviews();
    current($s->refunds)->status = 'succeeded'; invoke($gateway, 'retryReceiptReturns');
    same('A refund that waits for staff at Stripe is in the review list until it settles', [[], [$i->id], []], [...$reviews, $gateway::refundReviews()]);
}

// A failed bell delivery and an accepted mail job must both recheck the invoice owner on retry.
if (!getenv('PAY_OUTBOX_CASE') || getenv('PAY_OUTBOX_CASE') === 'recipient') {
    foreach (['return', 'refusal'] as $case) {
        Illuminate\Support\Facades\Mail::fake(); DB::table('email_logs')->delete();
        [$i, $s] = $setup(); $inboxDown();
        if ($case === 'return') $deliver($s);
        else invoke($gateway, 'withPaymentLock', $i, fn () => invoke($gateway, 'queueRefusalNotice', $i, 'Fixture', 'ownership-' . $case));
        check(DB::table('ae_stripe_outbox')->where('state', 'pending')->exists(), 'Recipient check starts with undelivered work');
        // Simulate out-of-band rebinding for a receipt, and a normal reassignment before any receipt.
        if ($case === 'return') Schema::withoutForeignKeyConstraints(fn () => DB::table('invoices')->where('id', $i->id)->update(['user_id' => 99]));
        else $i->update(['user_id' => 99]);
        $i->refresh(); $inboxUp();
        invoke($gateway, 'retryPaymentNotices'); $drainReturnMail(); invoke($gateway, 'retryPaymentNotices');
        check(!notices() && Illuminate\Support\Facades\Mail::sent(App\Mail\SystemMail::class)->isEmpty()
            && DB::table('email_logs')->count() === 0 && !DB::table('ae_stripe_outbox')->where('state', 'sent')->exists(),
            'Reassigned invoice skips old-owner bell and queued mail delivery: ' . $case);
    }
}
config(['queue.default' => 'sync']);
