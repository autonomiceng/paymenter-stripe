<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: who is told about a return, by dashboard notice and email, and what a refused key or an outage says.
use App\Models\Invoice;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{DB, Schema};

require __DIR__ . '/Support/receipt-return-fixture.php';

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

foreach ([['usd', 1050, 50, '$0.50'], ['jpy', 20, 10, '¥10'], ['ugx', 2000, 1000, 'USh10']] as [$currency, $received, $excess, $display]) {
    [$i, $s] = $setup($received, 10, $currency); $deliver($s);
    check($status($i)['state'] === 'refunded' && $s->posts[0][1]['amount'] === $excess, 'Return amount uses Stripe minor units for ' . $currency);
    check(str_contains(notices()[0]['body'], $display), 'Refund notice uses currency display precision for ' . $display);
}

// Mail stays off until a case reads it; its queue entries are written either way.
config(['settings.mail_disable' => false]);
$returnMail = fn () => strip_tags(DB::table('email_logs')->where('user_id', 7)->orderByDesc('id')->value('body'));
[$i, $s] = $setup(1500, 15); $s->status = 'failed'; $i->items()->update(['description' => 'example.com registration']); $deliver($s);
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:whole', 1500);
check(str_contains($returnMail(), 'example.com registration') && !str_contains(collect(notices())->firstWhere('title', 'Added to account credit')['body'], 'example.com'),
    'A whole-invoice account credit mail names the refunded item; the bell stays short');
[$i, $s] = $setup(1500, 15); $s->status = 'failed'; $i->items()->update(['description' => 'example.com registration', 'price' => 10]);
$i->items()->create(['quantity' => 1, 'price' => 5, 'description' => 'example.net registration']); $deliver($s);
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:one-line', 500);
check($status($i, 'domains:one-line')['state'] === 'credited' && !preg_match('/example\.(com|net)/', $returnMail()),
    'A refund of one line of a multi-item invoice names no item, since the return does not record its lines');
[$i, $s] = $setup(4500, 45); $s->status = 'failed'; $i->items()->update(['description' => 'example.com registration', 'price' => 20]);
$i->items()->create(['quantity' => 1, 'price' => 10, 'description' => 'example.net registration']);
$i->adjustmentNotes()->create(['type' => 'debit', 'amount' => 15, 'description' => 'Fixture debit', 'status' => 'active']); $deliver($s);
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:items-sum', 3000);
check($status($i, 'domains:items-sum')['state'] === 'credited' && !preg_match('/example\.(com|net)/', $returnMail()),
    'A refund equal to the items but not the whole payment names no item when a debit note was also paid');
// The owner's return says the order was cancelled; a staff refund does not. The card is the one the payment recorded.
$permissions = $staffRole->permissions; $staffRole->update(['permissions' => [...$permissions, 'admin.invoice_transactions.update']]);
$registrar = App\Models\Server::create(['name' => 'Domains', 'extension' => 'Domains', 'type' => 'server', 'enabled' => true]);
$card = fn ($payment) => DB::table('ae_stripe_transaction_methods')->updateOrInsert(['invoice_transaction_id' => $payment], ['label' => 'Visa **** 4242']);
$staffRefund = function ($i, $payment) use ($gateway, $owner) {
    auth()->login(App\Models\User::findOrFail(99));
    $gateway->refundPayment($i, $payment, 'staff:' . Illuminate\Support\Str::uuid(), 1500, 'Customer asked for it'); auth()->login($owner);
};
// A renewal line has no service. Its owner returns it only once cancelled; staff can refund one that still stands.
$named = [];
foreach (['cancelled', 'staff'] as $case) {
    [$i, $s] = $setup(1500, 15); $i->items()->update(['description' => 'example.org renewal']); $deliver($s);
    $payment = $i->transactions()->where('transaction_id', 'pi_return')->value('id'); $card($payment);
    if ($case === 'staff') $staffRefund($i, $payment); else $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:renewal', 1500);
    $named[$case] = [str_contains($returnMail(), 'example.org renewal'), str_contains($returnMail(), 'cancelled')];
}
same('The refund mail of a renewal names its line, and says it was cancelled only when its owner returned it', ['cancelled' => [true, true], 'staff' => [true, false]], $named);
foreach (['cancelled' => ['cancelled', 'domains:order'], 'active' => ['active', 'domains:order'], 'staff' => ['cancelled', null]] as $case => [$state, $key]) {
    [$i, $s] = $withPayment(1500, 15);
    $domain = nativeService([$i]); $domain->product->update(['server_id' => $registrar->id]);
    $domain->properties()->create(['name' => 'Domain', 'key' => 'domain', 'value' => 'example.net']); $domain->update(['status' => $state]);
    $payment = $i->transactions()->where('transaction_id', 'pi_return')->value('id');
    $card($payment);
    if ($key) $gateway->allocateReceiptReturn($i, 'pi_return', $key, 1500);
    else $staffRefund($i, $payment);
    same("A refund names the card, and either its cancelled order's domain or its line: $case", [true, $case === 'cancelled', $case !== 'cancelled'],
        [str_contains($returnMail(), '4242'), str_contains($returnMail(), 'example.net'), str_contains($returnMail(), 'Fixture')]);
    $domain->product->update(['server_id' => null]);
}
$registrar->delete(); $staffRole->update(['permissions' => $permissions]);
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
    && substr_count(strip_tags($mail->mail['body']), e($i->number)) === 1
    && str_contains($mail->mail['body'], e(route('invoices.show', $i))))->count() === 1
    && $mailRows()->where('state', 'sent')->where('payload', '{}')->count() === 1
    && DB::table('email_logs')->where('user_id', $owner->id)->where('status', 'sent')->whereNotNull('sent_at')->count() === 1
    && count($s->posts) === 1 && count(notices()) === 1,
    'Recovered queue jobs send one customer email for the return without repeating money or the bell item');
$nativeGateway->update(['enabled' => true]);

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
// An email given up after eight attempts keeps the customer's dashboard notice and tells staff once.
$staffRole->update(['permissions' => [...$staffRole->permissions, 'admin.email_logs.viewAny', 'admin.email_logs.view']]);
$alerts = fn () => array_values(array_filter(notices(), fn ($notice) => $notice['user_id'] === 99 && str_contains($notice['url'], '/admin/email-logs/')));
$mailDown = new class(Illuminate\Support\Facades\Mail::getFacadeRoot()->manager) extends Illuminate\Support\Testing\Fakes\MailFake {
    public function send($view, array $data = [], $callback = null) { throw new RuntimeException('Mail unavailable'); }
};
foreach (['refund', 'account'] as $case) {
    [$i, $s] = $setup(); DB::table('jobs')->delete();
    $mailUp = Illuminate\Support\Facades\Mail::fake(); Illuminate\Support\Facades\Mail::swap($mailDown); DB::table('email_logs')->delete();
    if ($case === 'refund') $deliver($s);
    else invoke($gateway, 'queueNoticeAndMail', ['kind' => 'ae_stripe_auto_pay_mail:on', 'source' => 'user_7_on_1'],
        ['user_id' => 7, 'title' => 'Account fixture', 'body' => 'Fixture', 'url' => '/']);
    $posts = count($s->posts);
    for ($n = 1; $n <= 8; ++$n) {
        check(!$alerts(), 'Staff hear nothing while the email can still be sent');
        $inboxUp(); invoke($gateway, 'retryPaymentNotices'); $drainReturnMail();
    }
    $inboxUp(); invoke($gateway, 'retryPaymentNotices'); $drainReturnMail();
    Illuminate\Support\Facades\Mail::swap($mailUp);
    $alert = $alerts()[0] ?? null;
    $unsent = json_decode(DB::table('ae_stripe_outbox')->where('state', 'failed')->sole()->payload)->title;
    $log = App\Models\EmailLog::sole();
    check(count($alerts()) === 1 && str_contains($alert['body'], $unsent) && $alert['url'] === url('/admin/email-logs/' . $log->id)
        && [$log->status, $log->to, $log->error] === ['failed', $owner->email, 'Mail unavailable'],
        'Staff learn once which email failed, with a link to its address and error in Email logs: ' . $case);
    check(count(array_filter(notices(), fn ($notice) => $notice['user_id'] === 7 && $notice['title'] === $unsent)) === 1
        && count($s->posts) === $posts,
        'The dashboard notice arrives without the email, the failed entry keeps its words and no refund repeats: ' . $case);
}
$setup(); $inboxDown();
invoke($gateway, 'queuePaymentNotices', ['kind' => 'ae_stripe_mail_failed', 'source' => '1'],
    invoke($gateway, 'staffPaymentNotices', 'invoice', ['title' => 'Fixture', 'body' => 'Fixture', 'url' => '/']));
for ($n = 1; $n < 8; ++$n) { $inboxUp(); $inboxDown(); invoke($gateway, 'retryPaymentNotices'); }
same('A staff notice that fails for good queues no other', ['failed'], DB::table('ae_stripe_outbox')->pluck('state')->all());
$inboxUp();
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
