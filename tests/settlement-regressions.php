<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: runs on tests/native-app.php (real Paymenter models, listeners and SQLite).
use App\Models\{Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use App\Listeners\InvoiceSettlementListener;
use Paymenter\Extensions\Gateways\AeStripe\ReceiptPresence;
use Paymenter\Extensions\Gateways\AeStripe\Contracts\ReceiptOwner;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;

// Each native payment write, as ExtensionHelper::addPayment saves one transaction per call.
$applications = 0;
InvoiceTransaction::saved(function () use (&$applications) { ++$applications; });
// Invoices that native listeners mark paid.
$activations = 0;
Invoice::updated(function ($invoice) use (&$activations) { if ($invoice->wasChanged('status') && $invoice->status === 'paid') ++$activations; });
$reset = function () use ($owner) {
    foreach (['ae_stripe_outbox', 'ae_stripe_receipt_entries', 'ae_stripe_receipts', 'invoice_transactions', 'audits', 'notifications', 'credits', 'adjustment_notes', 'invoice_items', 'invoices', 'services'] as $table) DB::table($table)->delete();
    $owner->properties()->where('key', '!=', 'stripe_id')->delete();
};

(function () use ($gateway, $reset) {
    $reset();
    $invoice = nativeInvoice(112, 20, 'USD');
    $intent = (object) ['id' => 'pi_received', 'status' => 'succeeded', 'amount' => 2000,
        'amount_received' => 1250, 'currency' => 'usd', 'customer' => 'cus_owner',
        'metadata' => (object) ['invoice_id' => $invoice->id, 'ae_stripe_gateway' => '1']];
    $GLOBALS['stripeHandler'] = function ($verb, $path) use ($intent) {
        if ($verb === 'get' && $path === '/payment_intents/' . $intent->id) {
            check(DB::transactionLevel() === 0 || holdsLock('ae_stripe_locks'), 'Return verification also serializes on the receipt owner');
            return $intent;
        }
        throw new RuntimeException('Unexpected settlement request: ' . $path);
    };

    $gateway->webhook(eventRequest($intent));
    check(payments()['112:pi_received']['amount'] === 12.5,
        'Successful payment records received amount instead of intended amount');
    $intent->id = 'pi_processing_received';
    $intent->amount_received = 0;
    $gateway->webhook(eventRequest($intent, type: 'payment_intent.processing'));
    check(payments()['112:pi_processing_received']['amount'] === 20.0,
        'Processing payment keeps its intended amount before settlement');
    $gateway->webhook(eventRequest($intent, type: 'payment_intent.payment_failed'));
    check(payments()['112:pi_processing_received']['amount'] === 20.0,
        'Failed payment keeps its intended amount before settlement');
    $intent->amount_received = 1250;
    $gateway->webhook(eventRequest($intent));
    check(payments()['112:pi_processing_received']['amount'] === 12.5,
        'Processing payment updates to the actual received amount on success');
    $intent->id = 'pi_zero_received';
    $intent->amount_received = 0;
    $gateway->webhook(eventRequest($intent));
    check(payments()['112:pi_zero_received']['amount'] === 0.0,
        'A zero received amount never falls back to the intended amount');
})();

// A settlement chosen as a deadlock victim runs again. MariaDB rolls back the whole transaction with SQLSTATE 40001 when
// the payment insert waits on a neighbouring invoice's balance lock in a cycle; the rerun pays once and retires the attempt.
(function () use ($gateway, $reset, $owner, &$applications) {
    $reset();
    $victims = 0;
    beforeWrite('invoice_transactions', function ($values, $sql) use (&$victims) {
        if ($victims <= 0 || !str_starts_with($sql, 'insert')) return;
        --$victims;
        throw new Illuminate\Database\QueryException('mysql', $sql, [],
            new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
    });
    $settle = function (callable $deliver) {
        try { $deliver(); return true; } catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); }
    };
    try {
        $invoice = nativeInvoice(431, 20, 'USD');
        $intent = (object) ['id' => 'pi_deadlock_victim', 'status' => 'succeeded', 'amount' => 2000, 'amount_received' => 2000,
            'currency' => 'usd', 'customer' => 'cus_owner', 'metadata' => (object) ['invoice_id' => '431', 'ae_stripe_gateway' => '1']];
        seedCheckoutCommand($invoice, ['key' => 'checkout_victim', 'intent_id' => $intent->id]);
        $before = $applications;
        $victims = 1;
        $result = $settle(fn () => invoke($gateway, 'recordIntentPayment', $intent, 'succeeded', false));
        check($result === true && $victims === 0 && $applications === $before + 1
            && moneyRows()['payments'] === ['431:' . $intent->id => 1] && checkoutCommand($invoice) === null,
            'A deadlocked PaymentIntent settlement runs again, pays once and retires its attempt: ' . var_export($result, true));
        invoke($gateway, 'recordIntentPayment', $intent, 'succeeded', false);
        check($applications === $before + 1 && moneyRows()['payments'] === ['431:' . $intent->id => 1], 'A repeated delivery after the rerun records nothing more');
    } finally {
        beforeWrite('invoice_transactions', null);
    }
})();

(function () use ($gateway, $owner, $nativeGateway) {
    require __DIR__ . '/Support/receipt-return-fixture.php';
    foreach (['refund', 'allocation'] as $kind) {
        [$invoice, $stripe] = $setup(2000, 20);
        $deliver($stripe);
        if ($kind === 'allocation') {
            $stripe->status = 'failed';
            $gateway->allocateReceiptReturn($invoice, $stripe->intent->id, 'return', 500);
            $refund = current($stripe->refunds);
        } else {
            $refund = $stripe->refunds['outside'] = (object) ['id' => 're_outside', 'payment_intent' => $stripe->intent->id,
                'currency' => 'usd', 'amount' => 500, 'status' => 'succeeded'];
        }
        $request = eventRequest($refund, type: 'refund.updated');
        $gateway->webhook($request);
        $gateway->webhook($request);
        $note = $invoice->adjustmentNotes()->sole();
        $entry = DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', $stripe->intent->id)->where('kind', $kind)->sole();
        check(($entry->note_id ?? null) === $note->id, 'A return links its one credit note to the posting entry across replay');
        $facts = fn () => $gateway->receiptPostingFacts($invoice)['receipts'][$stripe->intent->id];
        same('The receipt reports its active refund note in minor units', 500, $facts()['cash_notes_minor'] ?? null);
        $note->update(['status' => 'voided']);
        same('A voided refund note drops out of the receipt facts', 0, $facts()['cash_notes_minor']);
    }

    [$invoice, $stripe] = $setup(10000, 100);
    $deliver($stripe);
    $intentId = $stripe->intent->id;
    $gateway->allocateReceiptReturn($invoice, $intentId, 'first', 2000);
    $note = $invoice->adjustmentNotes()->sole();
    $stripe->status = 'pending';
    $gateway->allocateReceiptReturn($invoice, $intentId, 'second', 3000);
    [$first, $second] = array_values($stripe->refunds);
    $first->status = 'failed';
    $gateway->webhook(eventRequest($first, type: 'refund.failed'));
    $facts = $gateway->receiptPostingFacts($invoice)['receipts'][$intentId];
    same('Credit replaces the first refund without taking another note while the second is pending',
        [2000, 3000, 1, $note->id], [$facts['credit'], $facts['reservation'], $invoice->adjustmentNotes()->count(), $returns()[$intentId . ':first']['note_id']]);
    $second->status = 'succeeded';
    $gateway->webhook(eventRequest($second, type: 'refund.updated'));
    same('Both returns keep their full notes on the receipt', 5000, $gateway->receiptPostingFacts($invoice)['receipts'][$intentId]['cash_notes_minor']);

    // Staff waive the sole line and reserve a return, then refund directly in Stripe before the return sends.
    [$invoice, $stripe] = $setup(780, 7.80);
    $deliver($stripe);
    $intentId = $stripe->intent->id;
    invoke($gateway, 'withPaymentLock', $invoice, function ($user, $current) use ($intentId) {
        $current->adjustmentNotes()->create(['type' => 'credit', 'amount' => -7.80]);
        $receipt = Ledger::readReceipt($user, $intentId);
        Ledger::reserveReceiptReturn($receipt, 'return', 780);
        Ledger::writeAllocation($user, $intentId, $receipt, 'return');
    });
    $refund = $stripe->refunds['outside'] = (object) ['id' => 're_after_waiver', 'payment_intent' => $intentId,
        'currency' => 'usd', 'amount' => 680, 'status' => 'succeeded'];
    $gateway->webhook(eventRequest($refund, type: 'refund.updated'));
    same('The outside refund records the cash returned', 6.80, $refunded());
    same('A refund after the sole line was waived keeps the invoice total at zero', 0.0, $invoice->fresh()->total);
    check($invoice->adjustmentNotes()->count() === 1, 'A fully waived invoice needs no refund note');
})();

// Native settlement listens to fee-only transaction updates as well as gross receipts.
$settlementEvents = 0;
foreach ([App\Events\InvoiceTransaction\Created::class, App\Events\InvoiceTransaction\Updated::class] as $event) {
    if (!app('events')->hasListeners($event)) app('events')->listen($event, App\Listeners\InvoiceSettlementListener::class);
    app('events')->listen($event, function () use (&$settlementEvents) { ++$settlementEvents; });
}
foreach (['draft', 'cancelled', 'paid'] as $closedStatus) {
    $reset();
    $invoice = nativeInvoice(490, 10);
    $invoice->update(['status' => $closedStatus]);
    $intent = (object) ['id' => 'pi_fee_' . $closedStatus, 'status' => 'succeeded', 'amount' => 2000, 'amount_received' => 2000,
        'currency' => 'usd', 'customer' => 'cus_owner', 'latest_charge' => (object) ['id' => 'ch_fee', 'disputed' => false, 'balance_transaction' => (object) ['fee' => 60, 'currency' => 'usd']],
        'metadata' => (object) ['invoice_id' => 490, 'ae_stripe_gateway' => '1']];
    $refund = null; $posts = 0;
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($intent, &$refund, &$posts) {
        if ($path === '/payment_intents/' . $intent->id) return $intent;
        if ($path === '/charges/ch_fee') return ['id' => 'ch_fee', 'payment_intent' => $intent->id, 'customer' => 'cus_owner', 'currency' => 'usd'];
        if ($path === '/refunds' && $verb === 'get') return ['data' => $refund ? [$refund] : [], 'has_more' => false];
        if ($path === '/refunds' && $verb === 'post') {
            ++$posts;
            return $refund = (object) ['id' => 're_fee', 'payment_intent' => $intent->id, 'amount' => $data['amount'],
                'currency' => 'usd', 'metadata' => (object) $data['metadata'], 'status' => 'pending'];
        }
        throw new RuntimeException('Unexpected fee fixture request');
    };
    $before = $activations; $events = $settlementEvents;
    $gateway->webhook(eventRequest($intent));
    $return = fn () => $gateway->receiptReturnStatus($invoice, $intent->id, 'excess');
    check($return()['state'] === 'pending' && $invoice->fresh()->status === $closedStatus && $settlementEvents === $events,
        'Late gross payment cannot fire settlement on a nonpending invoice');
    $gateway->webhook(eventRequest((object) ['payment_intent' => $intent->id, 'id' => 'ch_fee', 'balance_transaction' => 'bt_fee'], type: 'charge.updated'));
    check((float) InvoiceTransaction::where('transaction_id', $intent->id)->sole()->fee === 0.60
        && $invoice->fresh()->status === $closedStatus && $activations === $before && $settlementEvents === $events,
        'Fee-only update cannot settle a nonpending invoice with a held return');
    $refund->status = 'succeeded';
    invoke($gateway, 'retryReceiptReturns');
    check($return()['state'] === 'refunded' && $posts === 1 && $invoice->fresh()->status === $closedStatus
        && $activations === $before && $settlementEvents === $events, 'Whole return completes without triggering native settlement');
}

// Settlement guard presence must describe the live registrations, not an old boot flag.
// A real install discovers the native listener for all four events.
foreach ([App\Events\AdjustmentNote\Created::class, App\Events\AdjustmentNote\Updated::class] as $event) {
    if (!app('events')->hasListeners($event)) app('events')->listen($event, InvoiceSettlementListener::class);
}
check($gateway instanceof ReceiptOwner && method_exists(ReceiptOwner::class, 'refundPayment'),
    'The configured gateway implements the receipt owner contract including staff refunds');
check(ReceiptPresence::settlementGuardActive(), 'Both native settlement guards are installed after boot');
check(!ReceiptPresence::hasForInvoice(nativeInvoice(491)) && ReceiptPresence::settlementGuardActive(),
    'A booted guard does not require an invoice to have a receipt');
$listener = InvoiceSettlementListener::class;
$binding = app()->getBindings()[$listener]['concrete'];
app()->bind($listener, fn () => new InvoiceSettlementListener);
check(!ReceiptPresence::settlementGuardActive(), 'Replacing the actual settlement listener disables the guard');
app()->bind($listener, $binding);
check(ReceiptPresence::settlementGuardActive(), 'Restoring the guarded listener restores the guard');
$noteUpdated = App\Events\AdjustmentNote\Updated::class;
$registered = app('events')->getRawListeners()[$noteUpdated];
app('events')->forget($noteUpdated);
check(!ReceiptPresence::settlementGuardActive(), 'A missing native settlement event registration disables the guard');
foreach ($registered as $entry) app('events')->listen($noteUpdated, $entry);
check(ReceiptPresence::settlementGuardActive(), 'Restoring the event registration restores the guard');
$event = 'eloquent.updating: ' . Invoice::class;
$dispatcher = Invoice::getEventDispatcher();
$dispatcher->forget($event);
$dispatcher->listen($event, fn (Invoice $invoice) => null);
check(!ReceiptPresence::settlementGuardActive(), 'An unrelated updating hook is not the settlement guard');
// A fresh request after gateway deletion no longer installs the AE guards, but the receipt remains.
DB::table('extensions')->where('id', $nativeGateway->id)->update(['deleted_at' => now()]);
app()->bind($listener, fn () => new InvoiceSettlementListener);
check(ReceiptPresence::hasForInvoice($invoice) && !ReceiptPresence::settlementGuardActive(),
    'Deleting the gateway leaves retained receipts but no active guard in an unbooted request');
