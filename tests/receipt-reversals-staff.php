<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt reversals: which staff are told, fraud warnings and payments from before the move.
// Loaded by tests/receipt-reversals.php.
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction, Role, Service, User};
use Illuminate\Support\Facades\DB;

// The card issuer's fraud warning tells staff once and changes nothing else about the payment.
[$i, $s] = $withPayment(12000, 120);
$recorded = fn () => [payments(), moneyRows(), credits(), audits(), $returns(), $refunded(), $i->fresh()->status, count($s->posts)];
$settled = $recorded(); $shown = count(notices());
$warn = fn (array $values = []) => $gateway->webhook(eventRequest((object) ($values + ['id' => 'issfr_first', 'object' => 'radar.early_fraud_warning',
    'actionable' => true, 'charge' => 'ch_return', 'payment_intent' => 'pi_return', 'created' => 1793400000, 'fraud_type' => 'misc', 'livemode' => false]),
    type: 'radar.early_fraud_warning.created'));
$warn(); $warn();
$sent = array_slice(notices(), $shown);
check(count($sent) === 1 && $sent[0]['user_id'] === 99 && $sent[0]['url'] === url('/admin/invoice/invoices/' . $i->id . '/edit')
    && str_contains($sent[0]['body'], 'INV-12') && str_contains($sent[0]['body'], '$120.00'),
    'A redelivered fraud warning is one staff notice that names the payment and opens its invoice');
same('A fraud warning changes nothing about the payment', $settled, array_replace($recorded(), [3 => $settled[3]]));
$warned = fn () => array_values(array_filter($gateway::needsStaff(), fn (array $row): bool => $row['code'] === 'fraud_warning'));
same('Staff see the warned payment once, until they refund it', [['code' => 'fraud_warning', 'key' => 'issfr_first', 'invoice_id' => $i->id, 'amount' => '$120.00', 'due' => null, 'url' => url('/admin/invoice/invoices/' . $i->id . '/edit')]], $warned());
$today = now(); Illuminate\Support\Carbon::setTestNow($today->copy()->addDays(8));
same('After a week staff have decided to keep the payment', [], $warned());
Illuminate\Support\Carbon::setTestNow($today);
foreach ([['re_part', 500, 'succeeded', 1], ['re_failed', 11500, 'failed', 1], ['re_rest', 11500, 'succeeded', 0]] as [$warnedRefund, $minor, $ended, $left]) {
    $s->refunds['foreign'] = (object) (['id' => $warnedRefund, 'amount' => $minor, 'status' => $ended] + (array) $foreign);
    $gateway->webhook(eventRequest($s->refunds['foreign'], type: 'refund.created'));
    same("A warned payment stays with staff until all of it is refunded: $warnedRefund", $left, count($warned()));
}
$before = count(notices()); $warn(['id' => 'issfr_closed', 'actionable' => false]);
same('A closed warning tells staff nothing', $before, count(notices()));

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

// A reversal queued while the inbox is down goes out later, to whoever can still open the invoice then: staff whose
// access was revoked meanwhile get nothing, and staff who kept it are told in the same retry.
[$i, $s] = $withPayment(2000, 20);
$kept = User::forceCreate(['id' => 96, 'first_name' => 'Kept', 'last_name' => 'Staff', 'email' => 'staff96@example.test', 'password' => 'synthetic', 'role_id' => $staffRole->id]);
$s->refunds['foreign'] = clone $foreign; $s->refunds['foreign']->status = 'succeeded';
$inboxDown(); $gateway->webhook($request); $inboxUp();
$revoked = Role::create(['name' => 'Revoked', 'permissions' => ['admin.invoices.viewAny']]);
$staff->update(['role_id' => $revoked->id]);
try {
    invoke($gateway, 'retryPaymentNotices');
    check(array_column(notices(), 'user_id') === [96], 'A queued reversal reaches only staff who can still open the invoice when it is sent');
} finally { $staff->update(['role_id' => $staffRole->id]); $kept->delete(); $revoked->delete(); }

// A Stripe refund on a payment the bundled gateway took before the move: claimed once when it matches, else one staff notice.
$bundled = Gateway::create(['name' => 'Stripe', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => true]);
$bundled->delete();
DB::table('ae_stripe_payment_reviews')->delete(); // The losses above left theirs on the same invoice.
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
    $open = fn (): array => collect($gateway->openReviews($i->fresh()))->pluck('key')->sort()->values()->all();
    same('Staff settle a refund that was not recorded, and it is listed once', $claimed ? [] : ['refund:re_premove:1'], $open());
}
$asks = fn (): array => array_map(fn (array $row): array => [$row['invoice_id'], $row['count'], $row['kind']], array_values(array_filter($gateway::needsStaff(), fn (array $row): bool => $row['code'] === 'open_reviews')));
$viewer = auth()->user();
rejects(fn () => $gateway->resolveReview($i, 'refund:re_premove:1', 'Recorded'), 'HTTP 403');
auth()->login(User::find(99));
$money = [payments(), credits(), $refunded(), count($s->posts)];
$gateway->resolveReview($i, 'refund:re_premove:1', 'Recorded on the invoice'); $gateway->resolveReview($i, 'refund:re_premove:1', 'Pressed twice');
same('Mark resolved moves no money and is recorded once', [$money, [], [], 1], [[payments(), credits(), $refunded(), count($s->posts)], $open(), $asks(), App\Models\Audit::where('event', 'ae_stripe_review_resolved')->count()]);
$gateway->webhook(eventRequest($s->refunds['foreign'], type: 'refund.updated'));
$s->refunds['foreign'] = (object) (['id' => 're_second', 'status' => 'pending'] + (array) $s->refunds['foreign']);
$gateway->webhook(eventRequest($s->refunds['foreign'], type: 'refund.created'));
same('A repeated event does not open it again, and another refund is a new item', [['refund:re_second:0'], [[810, 1, 'refund']]], [$open(), $asks()]);
// Staff looked while it was pending. Each later state asks once more, in place of the one before.
$seen = $rows = [];
$turns = function (string $status) use ($gateway, $s, $open, &$seen, &$rows): void {
    $s->refunds['foreign']->status = $status;
    foreach ([1, 2] as $delivery) $gateway->webhook(eventRequest($s->refunds['foreign'], type: 'refund.updated'));
    $seen[] = [$status, $open()];
    $rows[] = array_column(array_filter($gateway::needsStaff(), fn (array $row): bool => $row['code'] === 'open_reviews'), 'key')[0] ?? null;
};
$gateway->resolveReview($i, 'refund:re_second:0', 'Still pending'); $told = count(notices());
foreach (['pending', 'succeeded', 'pending'] as $reported) $turns($reported);
rejects(fn () => $gateway->resolveReview($i, 'refund:re_second:0', 'From a page opened before'), 'HTTP 409');
$gateway->resolveReview($i, 'refund:re_second:1', 'Recorded');
foreach (['succeeded', 'failed', 'succeeded'] as $reported) $turns($reported);
same('A refund staff settled while pending comes back once when it succeeds, and once when it then fails', [[['pending', []], ['succeeded', ['refund:re_second:1']], ['pending', ['refund:re_second:1']],
    ['succeeded', []], ['failed', ['refund:re_second:2']], ['succeeded', ['refund:re_second:2']]], $told + 2], [$seen, count(notices())]);
check(count(array_unique(array_filter($rows))) === 2 && $rows[1] === $rows[2] && $rows[4] === $rows[5], 'Each state is a row of its own, also within one second');

// A payment this gateway did not start: staff record it, or settle it elsewhere and say so.
$foreignPayment = fn (string $id) => $gateway->webhook(eventRequest((object) (['id' => $id, 'metadata' => (object) ['invoice_id' => '810']] + (array) $s->intent)));
$unfinished = fn (string $id) => invoke($gateway, 'withPaymentLock', $i, fn ($user, $current) => Paymenter\Extensions\Gateways\AeStripe\Payments\Reviews::recordPaymentReview($current,
    (object) (['id' => $id, 'amount_received' => 0] + (array) $s->intent), 'Unfinished Stripe checkout ' . $id, unfinishedCheckout: true));
foreach (['pi_foreign', 'pi_recorded'] as $id) $unfinished($id);
same('A checkout that can still succeed is an item', ['checkout:pi_foreign', 'checkout:pi_recorded', 'refund:re_second:2'], $open());
$i->transactions()->create(['amount' => 5, 'transaction_id' => 'pi_recorded', 'status' => 'succeeded']);
foreach (['pi_foreign', 'pi_foreign', 'pi_elsewhere'] as $id) $foreignPayment($id);
same('An invoice has one row for all it has open', [[[810, 3, null]], ['pi_elsewhere', 'pi_foreign', 'refund:re_second:2']], [$asks(), $open()]);
$i->transactions()->create(['amount' => 5, 'transaction_id' => 'pi_foreign', 'status' => 'succeeded']);
same('It ends once staff record the payment', ['pi_elsewhere', 'refund:re_second:2'], $open());
$gateway->resolveReview($i, 'pi_elsewhere', 'Refunded in Stripe'); $foreignPayment('pi_elsewhere');
same('A payment staff settled is neither listed nor recorded later', [['refund:re_second:2'], false], [$open(), InvoiceTransaction::where('transaction_id', 'pi_elsewhere')->exists()]);
auth()->logout();
if ($viewer) auth()->login($viewer);
// A pre-move payment already partly refunded is never claimed: its dispute opening and later loss each tell staff once.
DB::table('ae_stripe_payment_reviews')->delete();
[$i, $s] = $setup(2000, 20);
$i->transactions()->create(['gateway_id' => $bundled->id, 'amount' => 20, 'refunded_amount' => 5, 'transaction_id' => 'pi_return', 'status' => 'succeeded']);
$s->intent->metadata = (object) ['invoice_id' => '810'];
$s->dispute = (object) ['id' => 'dp_premove', 'livemode' => false, 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 1500, 'status' => 'needs_response',
    'evidence_details' => (object) ['due_by' => 1794182399]];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
$openingRecipients = array_column(notices(), 'user_id');
$owed = array_map(fn (array $row): array => [$row['code'], $row['key'], $row['amount'], $row['invoice_id'], $row['at_stripe'], str_contains($row['url'], 'dashboard.stripe.com')], $gateway::needsStaff());
$s->dispute->status = 'lost';
foreach (['charge.dispute.closed', 'charge.dispute.closed', 'charge.dispute.updated'] as $type) $gateway->webhook(eventRequest($s->dispute, type: $type));
check($openingRecipients === [99] && array_column(notices(), 'user_id') === [99, 99]
    && payments()['810:pi_return']['gateway'] === null && $refunded() === 5.0 && !$returns()
    && array_unique(array_column(audits(), 'event')) === ['ae_stripe_other_dispute'] && !DB::table('ae_stripe_receipts')->exists(),
    'A lost dispute on an unclaimed pre-move payment tells staff apart from its opening, once across retries, and records nothing');
same('A dispute without a receipt waits for a reply until it is decided, and its loss for staff to settle it', [[['dispute_reply_due', 'dp_premove', '$15.00', $i->id, true, true]], ['open_reviews'], ['dispute:dp_premove']],
    [$owed, array_column($gateway::needsStaff(), 'code'), array_column($gateway->openReviews($i), 'key')]);
$s->dispute->id = 'dp_stale';
Paymenter\Extensions\Gateways\AeStripe\Notices\NeedsStaff::keep('ae_stripe_other_dispute', 'dp_stale', [], (time() + 60) * 1000000, fn () => null);
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
same('A loss read before a newer answer that was kept asks nobody', ['dispute:dp_premove'], array_column($gateway->openReviews($i), 'key'));
$rowKey = fn (): string => array_values(array_filter($gateway::needsStaff(), fn (array $row): bool => $row['code'] === 'open_reviews'))[0]['key'];
$item = (array) DB::table('ae_stripe_payment_reviews')->where('intent_id', 'dispute:dp_premove')->first();
$rowKeys = [$rowKey()];
foreach ([['dispute:' . str_repeat('a', 247), 0], ['dispute:older', -1]] as [$key, $later]) {
    DB::table('ae_stripe_payment_reviews')->insert(['intent_id' => $key, 'created_at' => $item['created_at'] + $later] + $item);
    $rowKeys[] = $rowKey();
}
check($rowKeys[0] !== $rowKeys[1] && $rowKeys[1] === $rowKeys[2] && strlen($rowKeys[1]) < 80, 'Another item of the same second is a new row, an older one is not, and a long name fits: ' . json_encode($rowKeys));
$bundled->forceDelete();
