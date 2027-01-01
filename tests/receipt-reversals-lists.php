<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt reversals: invoice and account lists read what each reads alone.
// Loaded by tests/receipt-reversals.php.
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction, Role, Service, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, RenewalState};

// An invoice's money and reviews read the same alone, in an unsorted list and under the locks that settle them.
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
    // SQLite keeps ids that differ only in case apart. MariaDB does not: ledger-id-copies in mariadb-locks-ledger.php.
    'id in another case' => [20, fn ($id) => $pay($id, 2000, $id < 920 ? 'pi_case' : 'PI_CASE')],
];
$ids = [];
foreach ([900, 920] as $copy => $first) {
    // Every invoice first: a lost dispute's new bill takes the next free id.
    foreach (array_keys($shapes) as $n => $shape) $ids[$shape][] = nativeInvoice($first + $n, $shapes[$shape][0], $shape === 'yen' ? 'JPY' : 'USD')->id;
    foreach ($shapes as $shape => [, $make]) { $s->refunds = []; $make($ids[$shape][$copy], 'pi_' . $ids[$shape][$copy]); }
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
}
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
same('The sidebar counts only the failed refunds', $ids['failed refund'], $gateway::refundReviews());

// Read both owners' invoices after the move, including a refund and dispute on one payment and an invoice without receipts.
nativeInvoice(940); $pay(940, 2000, 'pi_940'); $refund(500); $dispute('pi_940', 2000, 'needs_response');
nativeInvoice(941);
$invoices = Invoice::orderByDesc('id')->limit(30)->get();
// Put the batch boundary within the paid invoices so each group needs the gateway read.
$extended = collect(range(1001, 1025))->map(fn ($id) => nativeInvoice($id))->concat($invoices);
$measure = function ($read, $invoices) {
    DB::flushQueryLog(); DB::enableQueryLog();
    try { return [$read($invoices), count(DB::getQueryLog())]; } finally { DB::disableQueryLog(); }
};
foreach ([
    'history' => [$gateway->invoiceReversalHistory(...), $gateway->invoiceReversalHistoryFor(...), 1],
    'summary' => [$gateway->invoiceReversalSummary(...), $gateway->invoiceReversalSummaryFor(...), 3],
] as $name => [$one, $many, $queries]) {
    $alone = $extended->mapWithKeys(fn ($invoice) => [$invoice->id => $one($invoice)])->all();
    [, $small] = $measure($many, $invoices->take(3));
    [, $large] = $measure($many, $invoices);
    [$batch, $reads] = $measure($many, $extended);
    same("Each invoice keeps its reversal $name in input order across batches", $alone, $batch);
    same("Three and thirty invoices take the same reads for reversal $name", [$queries, $queries], [$small, $large]);
    same("Reversal $name reads each group of up to 50 invoices separately",
        [55, (int) ceil(count($extended) / 50) * $queries], [count($batch), $reads]);
}

// A renewal stays with staff once Auto Pay gives up on it, until it is paid or closed. The customer turning Auto Pay off tells nobody.
$row = fn (string $code): array => array_values(array_map(fn (array $row): array => [$row['invoice_id'], $row['amount']],
    array_filter($gateway::needsStaff(), fn (array $row): bool => $row['code'] === $code)));
$waiting = function (int $id, array $authority) {
    $first = time() - 8 * 86400;
    seedRenewalSchedule(nativeInvoice($id), ['state' => RenewalState::Waiting, 'due_at' => $first, 'authority' => $authority + ['timing' => ['first_at' => $first], 'stop_at' => time() - 86400]]);
};
foreach ([970, 971, 972] as $id) $waiting($id, []);
Attempt::moveSchedule(Invoice::find(972), RenewalState::Stopped);
$gateway->retryChargeAttempts();
same('A renewal whose first automatic payment never happened needs staff', [[970, '$20.00'], [971, '$20.00']], $row('renewal_missed'));
App\Helpers\ExtensionHelper::addProcessingPayment(Invoice::find(970), null, 20, null, 'ach_970');
Invoice::find(971)->update(['status' => 'cancelled']);
same('It ends once it is cancelled, or while another payment is on its way', [], $row('renewal_missed'));
foreach ([973, 974] as $id) {
    $waiting($id, ['failed_intent_sha256' => hash('sha256', "pi_$id"), 'timing' => ['first_at' => 0], 'stop_at' => time() + 86400]);
    $invoice = Invoice::find($id);
    invoke($gateway, 'withPaymentLock', $invoice, fn ($user, $current) => invoke($gateway, 'stopRetry', $user, $current, "pi_$id", 'stolen_card'));
}
same('A renewal whose tries a later look at its payment ended needs staff', [[973, '$20.00'], [974, '$20.00']], $row('renewal_stopped'));
$since = array_column(array_filter($gateway::needsStaff(), fn (array $row): bool => $row['code'] === 'renewal_stopped'), 'since', 'invoice_id');
check(array_keys($since) === [973, 974] && abs(min($since) - time()) < 60, 'A host can tell when Auto Pay gave up: ' . json_encode($since));
DB::table('ae_stripe_outbox')->where('source', hash('sha256', 'pi_973'))->update(['state' => 'skipped', 'sent_at' => 100]);
same('A notice nobody could get tells nobody', [null], array_values(array_column(array_filter($gateway::needsStaff(), fn (array $row): bool => $row['invoice_id'] === 973), 'since')));
App\Helpers\ExtensionHelper::addPayment(Invoice::find(973), null, 20, null, 'transfer');
same('It ends once the invoice is paid another way', [[974, '$20.00']], $row('renewal_stopped'));

// A won dispute asks what to give back when its loss was paid again, or its invoice was cancelled, until staff mark it resolved.
$won = fn (): array => array_values(array_filter($row('dispute_won_review'), fn (array $row): bool => $row[0] < 920));
same('Staff decide what goes back of a won dispute that was paid again', [[$ids['won'][0], '$20.00'], [$ids['won on its own bill'][0], '$35.00']], $won());
nativeInvoice(975); $pay(975, 2000, 'pi_975'); $dispute('pi_975', 2000, 'needs_response');
Invoice::find(975)->update(['status' => 'cancelled']); $dispute('pi_975', 2000, 'won');
same('The amount says whose money it is: the bank gave it back, or the customer paid it again', [[$ids['won'][0], '$20.00', true], [$ids['won on its own bill'][0], '$35.00', true], [975, '$20.00', false]],
    array_values(array_map(fn (array $row): array => [$row['invoice_id'], $row['amount'], $row['paid_again']],
        array_filter($gateway::needsStaff(), fn (array $row): bool => $row['code'] === 'dispute_won_review' && ($row['invoice_id'] < 920 || $row['invoice_id'] === 975)))));
$viewer = auth()->user();
auth()->login($staff);
$case = Invoice::find($ids['won'][0]);
$gateway->resolveReceiptReversal($case, 'pi_' . $case->id, 'du_pi_' . $case->id, 'dispute', current($gateway->invoiceReversalReviews($case))['review_key'], 'Returned as credit');
same('It ends once staff mark it resolved', [[$ids['won on its own bill'][0], '$35.00']], $won());
auth()->login($viewer);

// What needs staff takes the same reads whatever its number of rows, and a refused key is on it until the key changes.
$held = fn (int $id) => seedCheckoutCommand(nativeInvoice($id, 60), ['state' => 'hold', 'amount_minor' => 6000]);
$held(951);
[, $few] = $measure(fn () => $gateway::needsStaff(), null);
$held(952); nativeInvoice(953); $pay(953, 2000, 'pi_953'); $dispute('pi_953', 2000, 'needs_response');
[$needs, $more] = $measure(fn () => $gateway::needsStaff(), null);
same('Staff see each payment on hold with its amount', [['checkout_951', 951, '$60.00'], ['checkout_952', 952, '$60.00']],
    array_values(array_map(fn (array $row): array => [$row['key'], $row['invoice_id'], $row['amount']], array_filter($needs, fn (array $row): bool => $row['code'] === 'charge_unknown'))));
same('More rows need no more reads', $few, $more);
$handler = $GLOBALS['stripeHandler'] ?? null;
$GLOBALS['stripeHandler'] = fn () => throw new StripeFixtureError(401);
beforeWrite('audits', fn () => throw new RuntimeException('Audit unavailable')); // The notice fails; what Stripe refused is still known.
try { $gateway->webhook(eventRequest((object) ['id' => 'du_953x', 'payment_intent' => 'pi_953', 'status' => 'needs_response'], type: 'charge.dispute.updated')); } catch (Throwable) {}
beforeWrite('audits', null);
$GLOBALS['stripeHandler'] = $handler;
$access = Paymenter\Extensions\Gateways\AeStripe\Stripe\RefusedAccess::class;
$refuse = fn (string $key, int $status, string $request) => $access::mark(new Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException(
    Paymenter\Extensions\Gateways\AeStripe\Stripe\ErrorRead::ofReply(
        Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\PermissionException::factory('Refused', $status, null, ['error' => ['type' => 'invalid_request_error']])), $request, $access::fingerprint($key)));
$refusals = fn () => array_values(array_map(fn (array $row): array => [$row['key'], $row['requests']], array_filter($gateway::needsStaff(), fn (array $row): bool => $row['code'] === 'access_refused')));
same('Staff see that Stripe refuses the whole key', [['key', []]], $refusals());
$access::forget();
same('Saving the gateway ends it', [], $refusals());
$refuse('rk_test_replaced', 401, 'get payment_intents');
same('A late refusal of a replaced key says nothing about the new one', [], $refusals());
$saved = Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings::savedSecretKey();
$refuse($saved, 403, 'post refunds');
$access::worked('post refunds', 'rk_test_replaced');
same('What a replaced key may do ends no refusal of the new one', [['permission', ['post refunds']]], $refusals());
$access::worked('post refunds', $saved);
same('The refused request working again ends it', [], $refusals());
// Stripe refuses another request just after a success read the refusals.
$refuse($saved, 403, 'post refunds');
$late = fn () => $refuse($saved, 403, 'get disputes');
Illuminate\Support\Facades\Event::listen(Illuminate\Cache\Events\CacheHit::class, function () use (&$late) {
    [$run, $late] = [$late, null];
    if ($run) $run();
});
$access::worked('post refunds', $saved);
same('A success ends only its own refusal, not one that came meanwhile', [['permission', ['get disputes']]], $refusals());
$access::forget();

// An invoice without a receipt can be deleted while its debit is on hold.
$charges = fn () => array_values(array_map(fn (array $row): array => [$row['key'], $row['invoice_id'], $row['amount'], $row['url']],
    array_filter($gateway::needsStaff(), fn (array $row): bool => $row['code'] === 'charge_unknown')));
$kept = $charges()[1];
DB::table('ae_stripe_attempts')->where('invoice_id', 951)->update(['intent_id' => 'pi_951', 'request' => '{"create":{"currency":"usd"}}']);
same('A payment on hold keeps the store\'s price style', '$60.00', $charges()[0][2]);
// Staff can change the currency of an invoice that has no receipt yet.
DB::table('invoices')->where('id', 951)->update(['currency_code' => 'JPY']);
same('It keeps the currency it was charged in', '60.00 USD', $charges()[0][2]);
Invoice::find(951)->delete();
same('A payment on hold whose invoice was deleted leads to Stripe and hides no other row',
    [['checkout_951', null, '60.00 USD', 'https://dashboard.stripe.com/payments/pi_951'], $kept], $charges());
// The week starts when it was deleted, however old the charge was by then.
DB::table('ae_stripe_attempts')->where('invoice_id', 951)->update(['created_at' => time() - 30 * 86400]);
same('An old charge without a recorded deletion has ended', [$kept], $charges());
foreach (['invoice' => [Invoice::class, 951], 'customer' => [App\Models\User::class, DB::table('ae_stripe_attempts')->where('invoice_id', 951)->value('user_id')]] as $what => [$model, $id]) {
    $audit = DB::transaction(fn () => DB::table('audits')->insertGetId(['event' => 'deleted', 'auditable_type' => (new $model)->getMorphClass(), 'auditable_id' => $id, 'old_values' => '[]', 'new_values' => '[]', 'created_at' => now()]));
    same("An old charge stays when its $what was just deleted", ['checkout_951', 'checkout_952'], array_column($charges(), 0));
    DB::table('audits')->where('id', $audit)->update(['created_at' => now()->subDays(8)]);
    same("It ends a week after its $what was deleted, since nobody can release it here", [$kept], $charges());
}

nativeInvoice(960, 20, 'USD');
$pay(960, 800, 'pi_960b'); $refund(100, 'pending');
$pay(960, 1200, 'pi_960'); $refund(500, 'pending');
DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'pi_960b')->update(['kind' => 'damaged']);
same('A damaged entry on another payment does not hide a refund staff must review', [...$ids['failed refund'], 960], $gateway::refundReviews());

require __DIR__ . '/reversal-review.php';
