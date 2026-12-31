<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: runs on tests/native-app.php (real Paymenter models, listeners and SQLite).
use App\Models\Invoice;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;

// The fixture's symlinked app directory is outside Laravel's event discovery root.
foreach ([App\Events\InvoiceTransaction\Created::class, App\Events\InvoiceTransaction\Updated::class,
    App\Events\AdjustmentNote\Created::class, App\Events\AdjustmentNote\Updated::class] as $event) {
    if (!app('events')->hasListeners($event)) app('events')->listen($event, App\Listeners\InvoiceSettlementListener::class);
}

/** One balance entry of a dispute: money withdrawn is negative, money reinstated positive. */
function disputeEntry(int $amount, int $fee = 0): object
{
    return (object) ['amount' => $amount, 'fee' => $fee, 'net' => $amount - $fee, 'currency' => 'usd', 'exchange_rate' => null];
}
$returns = fn () => tableRows('ae_stripe_receipt_entries', ['payment_intent_id', 'allocation_key']);
$setReturn = function (string $key, array $values) {
    [$payment, $allocation] = explode(':', $key, 2);
    DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', $payment)->where('allocation_key', $allocation)->update($values);
};
// Native paid processing: count each invoice that becomes paid.
$activations = 0;
Invoice::updated(function ($invoice) use (&$activations) { if ($invoice->wasChanged('status') && $invoice->status === 'paid') ++$activations; });
$setup = function ($amount = 2000, $total = 10, $currency = 'usd') use ($owner, $nativeGateway) {
    beforeWrite('ae_stripe_receipt_entries', null); beforeWrite('notifications', null);
    foreach (['ae_stripe_outbox', 'ae_stripe_receipt_entries', 'ae_stripe_receipts', 'invoice_transactions', 'audits', 'notifications', 'credits', 'adjustment_notes', 'invoice_items', 'invoices',
        'ae_stripe_service_holds', 'service_upgrades', 'services'] as $table) DB::table($table)->delete();
    $owner->properties()->where('key', '!=', 'stripe_id')->delete();
    $owner->properties()->updateOrCreate(['key' => 'stripe_id'], ['value' => 'cus_owner']);
    $owner->forceFill(['role_id' => null])->save();
    $nativeGateway->update(['enabled' => true]);
    $invoice = nativeInvoice(810, $total, strtoupper($currency), 'INV-12');
    $stripe = new class($amount, $currency) {
        public $refunds = [], $posts = [], $lose = false, $drop = false, $failWrite = false, $status = 'succeeded', $marker = null;
        public $intent, $dispute;
        public function __construct($amount, $currency) {
            $this->intent = (object) ['id' => 'pi_return', 'status' => 'succeeded', 'amount' => $amount, 'amount_received' => $amount,
                'currency' => $currency, 'customer' => 'cus_owner', 'latest_charge' => (object) ['id' => 'ch_return', 'disputed' => false],
                'metadata' => (object) ['invoice_id' => '810', 'ae_stripe_gateway' => '1']];
        }
        public function request($verb, $path, $data, $request) {
            if ($path === '/payment_intents/' . $this->intent->id) return $this->intent;
            if ($path === '/charges/ch_return' && ($data['expand'] ?? []) === ['refunds']) {
                same('Check available money before locking the invoice', 0, DB::transactionLevel());
                $refunds = array_filter($this->refunds, fn ($r) => ($r->payment_intent ?? null) === $this->intent->id);
                $amount = array_sum(array_map(fn ($r) => $r->status === 'succeeded' ? $r->amount : 0, $refunds));
                return (object) ['id' => 'ch_return', 'payment_intent' => $this->intent->id, 'customer' => $this->intent->customer,
                    'currency' => $this->intent->currency, 'paid' => true, 'amount_captured' => $this->intent->amount_received,
                    'amount_refunded' => $amount, 'refunded' => $amount === $this->intent->amount_received, 'disputed' => ($this->dispute->payment_intent ?? null) === $this->intent->id,
                    'refunds' => ['data' => array_values($refunds), 'has_more' => false]];
            }
            if ($path === '/disputes' && isset($data['payment_intent'])) return ['data' => array_filter([$this->dispute]), 'has_more' => false];
            if ($path === '/charges/ch_return') return (object) ['id' => 'ch_return', 'payment_intent' => 'pi_return', 'refunded' => $this->intent->latest_charge->refunded ?? false, 'disputed' => $this->intent->latest_charge->disputed ?? false, 'customer' => 'cus_owner', 'currency' => $this->intent->currency];
            // Stripe withdraws the disputed amount when the dispute opens; a case with other entries sets its own.
            if ($this->dispute && $path === '/disputes/' . $this->dispute->id) return (object) ((array) $this->dispute + ['balance_transactions' => [disputeEntry(-$this->dispute->amount)]]);
            if (str_starts_with($path, '/refunds/')) {
                foreach ($this->refunds as $refund) if ($path === '/refunds/' . $refund->id) return $refund;
            }
            if ($path === '/refunds' && $verb === 'get') return (object) ['data' => array_values($this->refunds), 'has_more' => false];
            if ($path !== '/refunds' || $verb !== 'post') throw new RuntimeException('Unexpected return fixture request: ' . $path);
            check(DB::transactionLevel() === 0 || DB::transactionLevel() === 1 && holdsScope('user:7'), 'Refund HTTP never runs in a caller transaction');
            $key = idempotencyKey($request);
            $stored = DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', $data['payment_intent'])->where('kind', 'allocation')->get()
                ->first(fn ($row) => invoke($GLOBALS['gateway'], 'returnKey', $row->payment_intent_id, $row->allocation_key, (int) $row->amount_minor) === $key);
            check(!empty($stored->sent_at), 'First-send marker survives outside the external-write transaction');
            $this->marker = $stored->sent_at;
            $this->posts[] = [$key, $data];
            if ($this->drop) throw new ConnectionException('Not sent');
            $this->refunds[$key] ??= (object) ['id' => 're_' . count($this->refunds), 'payment_intent' => $data['payment_intent'],
                'amount' => $data['amount'], 'currency' => $this->intent->currency, 'metadata' => (object) $data['metadata'],
                'created' => 1793400000, 'status' => $this->status];
            if ($this->lose) { $this->lose = false; throw new ConnectionException('Lost response'); }
            return $this->refunds[$key];
        }
    };
    $GLOBALS['stripeHandler'] = fn ($verb, $path, $data, $request) => $stripe->request($verb, $path, $data, $request);
    return [$invoice, $stripe];
};
$deliver = fn ($s) => $gateway->webhook(eventRequest($s->intent));
/**
 * Rows of a bill in one state, copied. $reach takes the first bill there through the gateway and says what that must have
 * left; later cases insert the same rows. Rows of any other table are not copied, so $reach may leave none there.
 */
$copied = function (string $state, array $bill, Closure $reach) use ($setup, $gateway) {
    static $left = [];
    $tables = ['ae_stripe_receipts', 'ae_stripe_receipt_entries', 'invoice_transactions', 'adjustment_notes'];
    $state .= ' ' . json_encode($bill);
    [$invoice, $stripe] = $setup(...$bill);
    if (!isset($left[$state])) {
        $reach($invoice, $stripe);
        check(!$stripe->posts && !$stripe->refunds && !DB::table('ae_stripe_outbox')->exists() && !DB::table('notifications')->exists()
            && !DB::table('credits')->exists(), 'A copied bill has sent no money and told nobody');
        foreach ($tables as $table) $rows[$table] = DB::table($table)->get()->map(fn ($row) => array_diff_key((array) $row, ['id' => true]))->all();
        $left[$state] = [$rows, DB::table('invoices')->value('status')];
    } else {
        [$rows, $billStatus] = $left[$state];
        $gateway->withReceiptScope(7, function () use ($rows, $billStatus) {
            foreach ($rows as $table => $copies) if ($copies) DB::table($table)->insert($copies);
            DB::table('invoices')->update(['status' => $billStatus]);
        });
    }
    return [$invoice, $stripe];
};
/** A bill with a received payment no larger than its total. An overpayment also sends a refund: use $setup and $deliver. */
$withPayment = fn (int $amount, float $total, string $currency = 'usd') => $copied('paid', [$amount, $total, $currency], fn ($i, $s) => $deliver($s));
$refunded = fn () => (float) DB::table('invoice_transactions')->where('transaction_id', 'pi_return')->value('refunded_amount');
$net = fn () => (float) DB::table('invoice_transactions')->where('status', 'succeeded')->selectRaw('SUM(amount - refunded_amount) as net')->value('net');
$status = fn ($i, $key = 'excess') => $gateway->receiptReturnStatus($i, 'pi_return', $key);
$inboxDown = fn () => beforeWrite('notifications', fn () => throw new RuntimeException('Inbox unavailable'));
$inboxUp = function () {
    beforeWrite('notifications', null);
    // Reach the next retry time without sleeping in these delivery recovery tests.
    DB::table('ae_stripe_outbox')->where('state', 'pending')->update(['next_at' => 0]);
};
$noticesTo = fn (int $id) => array_values(array_filter(notices(), fn ($notice) => $notice['user_id'] === $id));
$marked = fn ($service) => DB::table('ae_stripe_service_holds')->where('service_id', $service->id)->exists();
$loss = fn ($id) => DB::table('invoice_transactions')->where('transaction_id', 'ae-loss-' . hash('sha256', 'pi_return:stripe:dispute:' . $id))->first();
// Emails queued to the customer about a confirmed refund.
$refundMails = fn () => DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_return_mail:refunded:customer')->where('recipient_id', 7)->count();
// A role that may resolve a review, lent to the customer's own account for one call.
$reviewer = App\Models\Role::create(['name' => 'Refund reviewer', 'permissions' => ['admin.invoices.view', 'admin.invoices.update']]);
$resolve = function ($i, $work, $note) use ($gateway, $owner, $reviewer) {
    $owner->forceFill(['role_id' => $reviewer->id])->save(); $owner->unsetRelation('role');
    $gateway->resolveReceiptReversal($i, 'pi_return', $work['id'], $work['kind'], $work['review_key'], $note);
    $owner->forceFill(['role_id' => null])->save(); $owner->unsetRelation('role');
};
