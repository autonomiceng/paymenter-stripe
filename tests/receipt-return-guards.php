<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: runs on tests/native-app.php (real Paymenter models, listeners and SQLite).
use App\Helpers\ExtensionHelper;
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\ReceiptPresence;

require __DIR__ . '/Support/receipt-return-fixture.php';

[$presenceInvoice, $presenceStripe] = $setup();
check(!ReceiptPresence::hasForInvoice($presenceInvoice), 'A configured gateway alone is not a receipt');
$deliver($presenceStripe);
check(ReceiptPresence::hasForInvoice($presenceInvoice), 'A configured gateway receipt is present');
$nativeGateway->update(['enabled' => false]);
check(ReceiptPresence::hasForInvoice($presenceInvoice), 'Disabling the gateway does not hide the receipt');
$nativeGateway->update(['enabled' => true]);
DB::transaction(function () use ($presenceInvoice) {
    check(ReceiptPresence::hasForInvoice($presenceInvoice, locked: true) && holdsLock('ae_stripe_receipts')
        && DB::transactionLevel() === 1, 'Receipt presence retains the receipt lock in the caller transaction');
});
try {
    ReceiptPresence::hasForInvoice($presenceInvoice, locked: true);
    throw new RuntimeException('Locking receipt read escaped its transaction');
} catch (LogicException) {
    check(true, 'A locking receipt read requires the caller transaction');
}

// Deferred fields travel with Save in a single Livewire request, rather than rendering between each change.
$saveInvoice = fn ($page, array $updates, array $params = []) => $page->update(
    calls: [['method' => 'save', 'params' => $params, 'path' => '']], updates: $updates);

// Exercise the real action's validated-submit seam, with a provider whose refund method counts calls.
$guardCase = str_starts_with((string) getenv('PAY_OFFLINE_SUITE'), 'r3-') ? substr(getenv('PAY_OFFLINE_SUITE'), 3) : null;
if ($guardCase !== null && !in_array($guardCase, ['local', 'send', 'send-race', 'owned', 'retention', 'retention-db',
    'retention-user', 'binding-owner', 'binding-currency', 'binding-delete', 'message-owner', 'message-currency',
    'message-invoice-delete', 'message-user-delete', 'message-currency-delete', 'message-currency-bulk',
    'message-owned', 'message-owned-list', 'message-owned-bulk', 'message-owned-create',
    'gate-all', 'gate-edit-memo', 'gate-manual', 'gate-gateway', 'gate-credit', 'gate-note', 'gate-edit', 'gate-api', 'gate-ae', 'gate-current',
    'gate-outside', 'gate-closed', 'gate-paid-capture', 'gate-credit-action', 'gate-stale', 'gate-duplicate', 'gate-return-key', 'gate-checkout', 'gate-incoming',
    'gate-dispute-release', 'gate-credit-dispute', 'gate-credit-dispute-excess'], true)) throw new RuntimeException('Unknown native guard case: ' . $guardCase);
if (!$guardCase) {
    [$i, $s] = $withPayment(2000, 20);
    $payment = $i->transactions()->sole();
    $key = 'staff:' . Illuminate\Support\Str::uuid();
    $next = 'staff:' . Illuminate\Support\Str::uuid();
    $refund = fn ($key, $minor) => $gateway->refundPayment($i, $payment->id, $key, $minor, '  Duplicate service  ');
    $facts = fn () => $gateway->receiptPostingFacts($i)['receipts'][$payment->transaction_id];
    auth()->login($staff);
    rejects(fn () => $refund($key, 1200), 'HTTP 403');
    $permissions = $staffRole->permissions;
    $staffRole->update(['permissions' => [...$permissions, 'admin.invoice_transactions.update']]);
    rejects(fn () => $gateway->allocateReceiptReturn($i, $payment->transaction_id, $key, 1200), 'HTTP 409');
    $nativeGateway->update(['enabled' => false]);
    rejects(fn () => $refund($key, 1200), 'HTTP 409');
    $nativeGateway->update(['enabled' => true]);
    rejects(fn () => $gateway->refundPayment($i, $payment->id, $key, 1200, '  '), 'HTTP 422');
    check(!$returns() && !$s->posts, 'Unauthorized, disabled or unexplained requests cannot reserve staff refunds');
    $first = $refund($key, 1200);
    $gateway->webhook(eventRequest(current($s->refunds), type: 'refund.updated'));
    $note = $i->adjustmentNotes()->sole();
    check($first['state'] === 'refunded' && $refunded() === 12.0 && $i->fresh()->status === 'paid'
        && $i->fresh()->remaining === 0.0 && (float) $note->amount === -12.0
        && $note->description === "Refund for transaction #$payment->id, to the payment method"
        && $facts()['refundable_minor'] === 800 && $facts()['refund_refusal'] === null,
        'Partial refund reduces the limit and posts one credit note for the paid invoice, even when its webhook repeats');
    check($refund($key, 1200) === $first, 'Same request returns the allocation even above the new maximum');
    rejects(fn () => $refund($key, 500), 'HTTP 409');
    rejects(fn () => $refund($next, 801), 'HTTP 422');
    $requests = array_values(array_filter(audits(), fn ($row) => $row['event'] === 'ae_stripe_staff_refund'));
    check(count($requests) === 1 && $requests[0]['user_id'] === $staff->id && $requests[0]['auditable_id'] === $i->id
        && $requests[0]['new_values'] === ['transaction_id' => $payment->id, 'allocation' => $key, 'amount_minor' => 1200, 'reason' => 'Duplicate service']
        && count($s->posts) === 1 && $s->posts[0][0] === $first['key'] && count($returns()) === 1
        && !str_contains(json_encode([$s->posts, notices(), $first, $gateway->invoiceReversalHistory($i)]), 'Duplicate service'),
        'Only the first reservation records staff and reason, with one send and no public reason');

    $s->intent->latest_charge->disputed = true; // Stripe keeps this flag after closure.
    $s->dispute = (object) ['id' => 'du_staff', 'payment_intent' => $payment->transaction_id,
        'currency' => 'usd', 'amount' => 500, 'status' => 'needs_response'];
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
    check($facts()['refundable_minor'] === 0 && $facts()['refund_refusal'] && !$facts()['final'], 'An open dispute blocks even a smaller refund until it closes');
    $s->dispute->status = 'won';
    $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
    check($facts()['refundable_minor'] === 800, 'Winning the dispute restores the unreturned amount');
    $afterWin = $refund($next, 800);
    check($afterWin['state'] === 'refunded' && count($s->posts) === 2 && $s->posts[1][1]['amount'] === 800 && $facts()['final'],
        'Staff can send the remaining refund after a win while the charge still has its disputed flag, and no refund applies after it');

    $failed = reset($s->refunds);
    $failed->status = 'failed';
    $cardWording = $note->fresh()->description;
    $gateway->webhook(eventRequest($failed, type: 'refund.failed'));
    $shared = $note->fresh();
    check($i->adjustmentNotes()->count() === 2 && (float) $shared->amount === -12.0 && $shared->description !== $cardWording,
        'A confirmed refund that becomes credit updates the destination on its original note');

    // An outside refund stands alone here. No pending allocation or general hold explains the refusal.
    [$i, $s] = $withPayment(2000, 20);
    $payment = $i->transactions()->sole();
    $outside = $s->refunds['outside'] = (object) ['id' => 're_outside', 'payment_intent' => $payment->transaction_id,
        'currency' => 'usd', 'amount' => 200, 'status' => 'failed', 'metadata' => (object) []];
    $gateway->webhook(eventRequest($outside, type: 'refund.failed'));
    rejects(fn () => $gateway->refundPayment($i, $payment->id, $next, 100, 'Unused service'), 'HTTP 409');
    $blocked = $gateway->receiptPostingFacts($i)['receipts'][$payment->transaction_id];
    check(!$blocked['hold'] && $blocked['refundable_minor'] === 0 && $blocked['refund_refusal'] && !$blocked['final'] && !$s->posts,
        'A failed outside refund still prevents a new staff refund, and staff can read why');

    [$i, $s] = $withPayment(2000, 20);
    $payment = $i->transactions()->sole();
    $s->status = 'pending';
    $reserve = fn ($rollback) => $gateway->withReceiptScope($i->user_id, function () use ($gateway, $i, $payment, $key, $rollback, $s) {
        $i->user()->lockForUpdate()->firstOrFail();
        $current = Invoice::whereKey($i->id)->lockForUpdate()->firstOrFail();
        $current->items()->orderBy('id')->lockForUpdate()->get();
        $result = $gateway->refundPayment($current, $payment->id, $key, 500, 'Unused service');
        check($result['state'] === 'reserved' && !$s->posts, 'The caller still owns the commit before a refund can be sent');
        if ($rollback) throw new RuntimeException('Caller rolled back');
    });
    rejects(fn () => $reserve(true), 'Caller rolled back');
    check(!$returns() && !audits() && !$s->posts, 'Rollback discards the refund, staff decision and send');
    $reserve(false);
    $pending = $status($i, $key);
    $blocked = $gateway->receiptPostingFacts($i)['receipts'][$payment->transaction_id];
    check($pending['state'] === 'pending' && count($s->posts) === 1 && $blocked['refundable_minor'] === 0 && $blocked['refund_refusal'] && !$blocked['final'],
        'Commit sends once and a pending partial refund blocks another request until it finishes');
    $failed = current($s->refunds);
    $failed->status = 'failed';
    $gateway->webhook(eventRequest($failed, type: 'refund.failed'));
    $gateway->webhook(eventRequest($failed, type: 'refund.failed'));
    $staffNotices = array_values(array_filter(notices(), fn ($notice) => $notice['user_id'] === $staff->id));
    $note = $i->adjustmentNotes()->sole();
    check((float) $note->amount === -5.0 && $note->description === "Refund for transaction #$payment->id, as account credit" && $i->fresh()->remaining === 0.0,
        'A refund settled as account credit posts one credit note for the paid invoice, even when its webhook repeats');
    check($status($i, $key)['state'] === 'credited' && credits()['7:usd'] === 5.0 && count($s->posts) === 1
        && count($staffNotices) === 1 && str_contains($staffNotices[0]['body'], '$5.00')
        && !str_contains($staffNotices[0]['body'], $payment->transaction_id) && !str_contains($staffNotices[0]['body'], $failed->id)
        && $staffNotices[0]['url'] === invoke($gateway, 'adminInvoiceUrl', $i),
        'Definitive failure credits once and alerts authorized staff once with the amount and invoice link only');
    check(count(array_filter(notices(), fn ($notice) => $notice['user_id'] === $owner->id)) === 2
        && DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_return_mail:credited:customer')->where('recipient_id', $owner->id)->count() === 1,
        'The customer receives pending and credited notices with one completion email');
    auth()->login($owner);
    $staffRole->update(['permissions' => $permissions]);
}

if (!$guardCase || in_array($guardCase, ['local', 'send', 'send-race'], true)) {
    $provider = new class([]) extends App\Classes\Extension\Gateway {
        public static int $refunds = 0;
        public function pay(Invoice $invoice, $total) {}
        public function supportsRefunds(): bool { return true; }
        public function refund(InvoiceTransaction $transaction, $amount): bool { ++self::$refunds; return true; }
    };
    class_alias(get_class($provider), 'Paymenter\\Extensions\\Gateways\\RefundFixture\\RefundFixture');
    $foreign = Gateway::create(['name' => 'Foreign', 'extension' => 'RefundFixture', 'type' => 'gateway', 'enabled' => true]);
    $permissions = $staffRole->permissions;
    $staffRole->update(['permissions' => [...$permissions, 'admin.invoice_transactions.update', 'admin.invoice_transactions.delete']]);
    $panel = Filament\Facades\Filament::getCurrentPanel();
    Filament\Facades\Filament::setCurrentPanel('admin');
    auth()->login($staff->fresh());
    $actionFor = function ($record) {
        $manager = new App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager;
        $action = $manager->table(Filament\Tables\Table::make($manager))->getRecordActions()[0]->record($record);
        $action->livewire($manager);
        return $action;
    };
    $submit = function ($action, bool $send) {
        // Filament sets the validated form data, dispatches ActionCalling, then invokes the callback.
        $action->data(['amount' => 60, 'refund_via_gateway' => $send]);
        $action->callBefore();
        $action->call();
    };
    if (!$guardCase || $guardCase === 'local') {
        [$i, $s] = $withPayment(4000, 100);
        $mixed = ExtensionHelper::addPayment($i, 'RefundFixture', 60, null, 'foreign_payment');
        $payment = InvoiceTransaction::where('transaction_id', 'pi_return')->sole();
        $action = $actionFor($mixed);
        $gate = Illuminate\Support\Facades\Gate::forUser($staff->fresh());
        check($action->isEnabled() && $gate->allows('update', $mixed) && $gate->allows('delete', $mixed)
            && $gate->denies('delete', $payment), 'Native local refund remains authorized on the foreign payment');
        $submit($action, false);
        check((float) $mixed->fresh()->refunded_amount === 60.0 && $i->fresh()->total === 40.0
            && $i->fresh()->remaining === 0.0 && $i->adjustmentNotes()->count() === 1 && $provider::$refunds === 0,
            'Native local refund commits one foreign cash record and its note without a provider send');
    }
    if (!$guardCase || in_array($guardCase, ['send', 'send-race'], true)) {
        foreach ($guardCase ? [$guardCase === 'send-race'] : [false, true] as $settleAfterMount) {
            [$i, $s] = $setup(4000, 100);
            $mixed = ExtensionHelper::addPayment($i, 'RefundFixture', 60, null, 'foreign_payment');
            $action = $actionFor($mixed);
            check($action->isEnabled(), 'Native refund is available when staff opens the foreign refund form');
            if ($settleAfterMount) $deliver($s);
            $mailbox = app(Filament\Notifications\NotificationMailbox::class); $mailbox->flush(); $mailbox->pull();
            $refused = false;
            try { $submit($action, true); } catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                $refused = $e->getStatusCode() === 403;
            } catch (Filament\Support\Exceptions\Halt) { $refused = true; }
            check($refused && $provider::$refunds === 0 && (float) $mixed->fresh()->refunded_amount === 0.0
                && $i->adjustmentNotes()->count() === 0 && $mailbox->hasPendingNotifications(),
                'Native send never reaches the provider and shows staff a refusal, even across first AE settlement');
        }
    }
    auth()->login($owner);
    Filament\Facades\Filament::setCurrentPanel($panel);
    $staffRole->update(['permissions' => $permissions]);
}
if (!$guardCase || $guardCase === 'owned') {
    [$i, $s] = $withPayment(2000, 20);
    $payment = InvoiceTransaction::where('transaction_id', 'pi_return')->sole();
    rejects(fn () => $payment->update(['amount' => 1]), 'HTTP 403');
    rejects(fn () => $payment->fresh()->update(['gateway_id' => null]), 'HTTP 403');
    $manual = ExtensionHelper::addPayment(nativeInvoice(812, 1), null, 1, null, 'manual');
    rejects(fn () => $manual->update(['gateway_id' => $nativeGateway->id]), 'HTTP 403');
    rejects(fn () => ExtensionHelper::addPayment($i, 'AeStripe', 1, null, 'manual_ae'), 'HTTP 403');
    rejects(fn () => invoke($gateway, 'withPaymentLock', $i, fn () => $payment->fresh()->delete()), 'HTTP 403');
    $nativeGateway->delete();
    rejects(fn () => $payment->fresh()->update(['refunded_amount' => 1]), 'HTTP 403');
    $nativeGateway->restore();
    check($i->fresh()->remaining === 0.0 && $i->adjustmentNotes()->count() === 0, 'Native edits cannot replace owned money evidence');
}
if (!$guardCase || in_array($guardCase, ['retention', 'retention-db', 'retention-user', 'binding-owner', 'binding-currency', 'binding-delete'], true)) {
    foreach (['succeeded', 'failed'] as $outcome) {
        [$i, $s] = $setup(currency: 'eur'); $i->update(['status' => 'cancelled']); $s->status = 'pending'; $deliver($s);
        $permissions = $staffRole->permissions;
        $staffRole->update(['permissions' => [...$permissions, 'admin.invoices.delete', 'admin.users.delete']]);
        $gate = Illuminate\Support\Facades\Gate::forUser($staff->fresh());
        $emptyInvoice = nativeInvoice(812, 1);
        if (!in_array($guardCase, ['retention-db', 'retention-user'], true)) check($gate->denies('delete', $i)
            && $gate->denies('delete', $owner) && $gate->allows('delete', $emptyInvoice) && $gate->allows('delete', $staff),
            'Native Delete authorization retains receipt-bound invoices and customers, not unrelated invoices');
        foreach ($guardCase === 'retention-user' ? [['users', $owner->id]] : [['invoices', $i->id], ['users', $owner->id]] as [$table, $id]) {
            try {
                DB::table($table)->where('id', $id)->delete();
                throw new LogicException('Receipt-bound ' . $table . ' deletion accepted');
            } catch (Illuminate\Database\QueryException) { check(true, 'Database refuses receipt-bound deletion'); }
        }
        try {
            DB::table('ae_stripe_receipts')->where('intent_id', $s->intent->id)->delete();
            throw new LogicException('Receipt deletion accepted with a pending return');
        } catch (Illuminate\Database\QueryException $e) {
            check($e->getCode() === '23000', 'The pending return retains its receipt');
        }
        $writes = [
            'binding-owner' => fn () => DB::table('invoices')->where('id', $i->id)->update(['user_id' => $staff->id]),
            'binding-currency' => fn () => DB::table('invoices')->where('id', $i->id)->update(['currency_code' => 'USD']),
            'binding-delete' => fn () => DB::table('currencies')->where('code', 'EUR')->delete(),
        ];
        foreach ($writes as $case => $write) {
            if (str_starts_with((string) $guardCase, 'binding-') && $guardCase !== $case) continue;
            try { $write(); throw new LogicException('Receipt-bound ' . $case . ' accepted'); }
            catch (Illuminate\Database\QueryException) { check(true, 'Database refuses ' . $case); }
        }
        $i->fresh()->update(['due_at' => '2030-01-01']);
        check($i->fresh()->due_at->format('Y-m-d') === '2030-01-01', 'Unrelated invoice edit saves');
        $staffRole->update(['permissions' => $permissions]);
        current($s->refunds)->status = $outcome; invoke($gateway, 'retryReceiptReturns');
        if ($outcome === 'failed') {
            $posting = InvoiceTransaction::where('is_credit_transaction', true)->sole();
            rejects(fn () => $posting->delete(), 'HTTP 403');
        }
        check($status($i)['state'] === ($outcome === 'failed' ? 'credited' : 'refunded')
            && $net() === 0.0 && count($s->posts) === 1 && $i->fresh()->user_id === $owner->id
            && ($outcome === 'failed' ? credits()['7:eur'] === 20.0 && Credit::sole()->currency_code === 'EUR' : !credits()),
            'Refused parent deletes retain the reserved return through refund or credit');
    }
}

require __DIR__ . '/receipt-return-guards-messages.php';

require __DIR__ . '/receipt-return-guards-writes.php';
