<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt reversals: which staff are told, where the notice links, fraud warnings and payments from before the move.
// Loaded by tests/receipt-reversals.php.
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction, Role, Service, User};
use Illuminate\Support\Facades\DB;

// Every staff invoice notice must open Paymenter's clustered invoice resource.
[$i, $s] = $withPayment(1099, 10.99);
foreach (['refund' => 're_notice', 'dispute' => 'du_notice'] as $kind => $id) {
    $object = (object) ['id' => $id, 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100,
        'status' => $kind === 'refund' ? 'succeeded' : 'needs_response', 'metadata' => (object) []];
    if ($kind === 'refund') $s->refunds['foreign'] = $object;
    else $s->dispute = $object;
    $gateway->webhook(eventRequest($object, type: $kind === 'refund' ? 'refund.created' : 'charge.dispute.created'));
}
$links = array_column($noticesTo(99), 'url');
[$i, $s] = $setup();
$s->intent->latest_charge->disputed = true; $deliver($s);
invoke($gateway, 'withPaymentLock', $i, function ($user, $invoice) use ($gateway, $s) {
    seedCheckoutCommand($invoice, ['key' => 'notice-review', 'state' => 'hold', 'reason' => 'Unknown payment']);
    invoke($gateway, 'recordPaymentReview', $invoice, $s->intent, 'currency mismatch');
});
invoke($gateway, 'sendAttemptReview', $i);
$links = array_merge($links, array_column(array_filter(notices(), fn ($notice) => $notice['user_id'] !== $i->user_id), 'url'));
check($links === array_fill(0, 5, url('/admin/invoice/invoices/' . $i->id . '/edit')),
    'Refund, dispute, return, checkout and charge recovery notices open the native staff invoice page');

// The card issuer's fraud warning tells staff once and changes nothing else about the payment.
[$i, $s] = $withPayment(12000, 120);
$recorded = fn () => [payments(), moneyRows(), credits(), audits(), $returns(), $refunded(), $i->fresh()->status, count($s->posts)];
$settled = $recorded(); $shown = count(notices());
$warn = fn (array $values = []) => $gateway->webhook(eventRequest((object) ($values + ['id' => 'issfr_first', 'object' => 'radar.early_fraud_warning',
    'actionable' => true, 'charge' => 'ch_return', 'payment_intent' => 'pi_return', 'created' => 1793400000, 'fraud_type' => 'misc', 'livemode' => false]),
    type: 'radar.early_fraud_warning.created'));
$warn(['id' => 'issfr_closed', 'actionable' => false]);
same('A warning on a payment already refunded or disputed tells staff nothing', $shown, count(notices()));
foreach (['refunded', 'disputed'] as $since) {
    $s->intent->latest_charge->{$since} = true;
    $warn(['id' => 'issfr_' . $since]);
    $s->intent->latest_charge->{$since} = false;
}
same('A warning delivered late, after the payment was refunded or disputed, tells staff nothing', $shown, count(notices()));
$other = Gateway::create(['name' => 'Other', 'extension' => 'Other', 'type' => 'gateway', 'enabled' => true]);
$ours = InvoiceTransaction::where('transaction_id', 'pi_return')->value('gateway_id');
InvoiceTransaction::where('transaction_id', 'pi_return')->update(['gateway_id' => $other->id]);
$warn(['id' => 'issfr_foreign']);
same('A warning on another gateway\'s payment tells staff nothing', $shown, count(notices()));
InvoiceTransaction::where('transaction_id', 'pi_return')->update(['gateway_id' => $ours]);
$other->forceDelete();
$warn(); $warn();
$sent = array_slice(notices(), $shown);
check(count($sent) === 1 && $sent[0]['user_id'] === 99 && $sent[0]['url'] === url('/admin/invoice/invoices/' . $i->id . '/edit')
    && str_contains($sent[0]['body'], 'INV-12') && str_contains($sent[0]['body'], '$120.00'),
    'A redelivered fraud warning is one staff notice that names the payment and opens its invoice');
same('A fraud warning changes nothing about the payment', $settled, $recorded());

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

// A Stripe refund on a payment the bundled gateway took before the move: claimed once when it matches, else one staff notice.
$bundled = Gateway::create(['name' => 'Stripe', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => true]);
$bundled->delete();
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
}
// A pre-move payment already partly refunded is never claimed: its dispute opening and later loss each tell staff once.
[$i, $s] = $setup(2000, 20);
$i->transactions()->create(['gateway_id' => $bundled->id, 'amount' => 20, 'refunded_amount' => 5, 'transaction_id' => 'pi_return', 'status' => 'succeeded']);
$s->intent->metadata = (object) ['invoice_id' => '810'];
$s->dispute = (object) ['id' => 'dp_premove', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 1500, 'status' => 'needs_response'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
$openingRecipients = array_column(notices(), 'user_id');
$s->dispute->status = 'lost';
foreach (['charge.dispute.closed', 'charge.dispute.closed', 'charge.dispute.updated'] as $type) $gateway->webhook(eventRequest($s->dispute, type: $type));
check($openingRecipients === [99] && array_column(notices(), 'user_id') === [99, 99]
    && payments()['810:pi_return']['gateway'] === null && $refunded() === 5.0 && !audits() && !$returns() && !DB::table('ae_stripe_receipts')->exists(),
    'A lost dispute on an unclaimed pre-move payment tells staff apart from its opening, once across retries, and records nothing');
$bundled->forceDelete();
