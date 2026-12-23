<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: runs on tests/native-app.php (real Paymenter models, listeners and SQLite).
use App\Helpers\ExtensionHelper;
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\ReceiptPresence;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Payer, PaymentRequest, RenewalState, Rules};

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

// Staff pages use the same native actions and database keys, with a visible reason on refusal.
if (!$guardCase || str_starts_with((string) $guardCase, 'message-')) {
    [$i, $s] = $withPayment(2000, 40, 'eur');
    $permissions = $staffRole->permissions;
    $staffRole->update(['permissions' => [...$permissions, 'admin.invoices.delete', 'admin.users.viewAny',
        'admin.users.view', 'admin.users.update', 'admin.users.delete', 'admin.currencies.viewAny', 'admin.currencies.view',
        'admin.currencies.update', 'admin.currencies.delete', 'admin.currencies.deleteAny', 'admin.invoice_transactions.viewAny',
        'admin.invoice_transactions.view', 'admin.invoice_transactions.update', 'admin.invoice_transactions.delete',
        'admin.invoice_transactions.deleteAny', 'admin.invoice_transactions.create']]);
    auth()->login($staff->fresh());
    $panel = Filament\Facades\Filament::getCurrentPanel();
    Filament\Facades\Filament::setCurrentPanel('admin');
    $mailbox = app(Filament\Notifications\NotificationMailbox::class);
    $notified = function () use ($mailbox) {
        $mailbox->flush();
        return (bool) array_filter($mailbox->pull(), fn ($notice) => filled($notice['body'] ?? null) && ($notice['status'] ?? null) === 'danger');
    };
    $invoicePage = fn () => Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
    foreach (['message-owner' => ['user_id', $staff->id], 'message-currency' => ['currency_code', 'USD']] as $case => [$field, $value]) {
        if ($guardCase && $guardCase !== $case) continue;
        $notified();
        $before = $i->fresh();
        $items = $before->items()->get()->toArray();
        $balance = $before->remaining;
        $page = $invoicePage();
        $itemKey = array_key_first($page->get('data.items'));
        $itemWrites = 0;
        beforeWrite('invoice_items', function () use (&$itemWrites) { ++$itemWrites; });
        $updates = ['data.items.' . $itemKey . '.price' => 50, 'data.due_at' => '2030-01-01'];
        if ($field === 'user_id') $page->set('data.' . $field, $value); // The user selector is live.
        else $updates = ['data.' . $field => $value] + $updates;
        $saveInvoice($page, $updates);
        beforeWrite('invoice_items', null);
        check($itemWrites === 0, 'Receipt-bound change refused before item writes: ' . $field);
        $after = $i->fresh();
        check($after->$field === $before->$field && $notified(), 'Receipt-bound invoice edit refused with a staff message: ' . $field);
        check($after->items()->get()->toArray() === $items && $after->remaining === $balance
            && $after->due_at->equalTo($before->due_at), 'Refused invoice edit leaves items, balance and due date unchanged: ' . $field);
    }
    if (!$guardCase || $guardCase === 'message-invoice-delete') {
        $page = $invoicePage();
        $reason = Illuminate\Support\Facades\Gate::inspect('delete', $i)->message();
        check($page->instance()->getAction('delete')->isDisabled() && filled($reason), 'Receipt invoice Delete is refused with a reason');
    }
    if (!$guardCase || $guardCase === 'message-user-delete') {
        $page = Livewire\Livewire::test(App\Admin\Resources\UserResource\Pages\EditUser::class, ['record' => $owner->id]);
        $reason = Illuminate\Support\Facades\Gate::inspect('delete', $owner)->message();
        check($page->instance()->getAction('delete')->isDisabled() && filled($reason), 'Receipt customer Delete is refused with a reason');
    }
    if (!$guardCase || $guardCase === 'message-currency-delete') {
        $notified();
        $page = Livewire\Livewire::test(App\Admin\Resources\CurrencyResource\Pages\EditCurrency::class, ['record' => 'EUR']);
        $page->callAction('delete');
        check(App\Models\Currency::find('EUR') && $notified(), 'Currency Delete retains the currency and shows a refusal');
    }
    if (!$guardCase || $guardCase === 'message-currency-bulk') {
        $notified();
        $page = Livewire\Livewire::test(App\Admin\Resources\CurrencyResource\Pages\ListCurrencies::class);
        $page->callTableBulkAction('delete', ['EUR']);
        check(App\Models\Currency::find('EUR') && $notified(), 'Bulk Delete retains receipt currency and shows a refusal');
    }
    if (!$guardCase || $guardCase === 'message-owned') {
        $payment = InvoiceTransaction::where('transaction_id', 'pi_return')->sole();
        $manager = new App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager;
        $manager->ownerRecord = $i;
        $table = $manager->table(Filament\Tables\Table::make($manager));
        [$refund, $delete] = $table->getRecordActions();
        $refund->record($payment)->livewire($manager); $delete->record($payment)->livewire($manager);
        check($refund->isHidden(), 'Owned Refund is refused on its row');
        check($delete->isDisabled(), 'Owned Delete is refused on its row');
    }
    if (!$guardCase || $guardCase === 'message-owned-list') {
        $payment = InvoiceTransaction::where('transaction_id', 'pi_return')->sole();
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceTransactions\Pages\ListInvoiceTransactions::class);
        $table = $page->instance()->getTable();
        $delete = $table->getRecordActions()[0]->record($payment)->livewire($page->instance());
        check($delete->isDisabled(), 'Owned Delete is refused on the Transactions list');
    }
    if (!$guardCase || in_array($guardCase, ['message-owned-bulk', 'message-owned-create'], true)) {
        $payment = InvoiceTransaction::where('transaction_id', 'pi_return')->sole();
        $manager = fn () => Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager::class,
            ['ownerRecord' => $i, 'pageClass' => App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class]);
        if (!$guardCase || $guardCase === 'message-owned-bulk') {
            $notified();
            $manager()->callTableBulkAction('delete', [$payment]);
            check($payment->fresh() && $notified(), 'Bulk Delete retains owned payment and shows a refusal');
        }
        if (!$guardCase || $guardCase === 'message-owned-create') {
            $notified();
            $createdPage = $manager()->callTableAction('create', null, ['gateway' => ['name' => $nativeGateway->id], 'transaction_id' => 'manual_staff', 'amount' => 1, 'fee' => 0]);
            // Paymenter saves the manual row before saving its gateway relationship. The guard must still prevent AE ownership.
            check($createdPage->instance() && !InvoiceTransaction::where('transaction_id', 'manual_staff')->where('gateway_id', $nativeGateway->id)->exists()
                && $notified(), 'Native Create refuses AE Stripe ownership with a staff message');
        }
    }
    auth()->login($owner);
    Filament\Facades\Filament::setCurrentPanel($panel);
    $staffRole->update(['permissions' => $permissions]);
}

// Exercise the native write boundary, with real staff actions and native payment events.
if (!$guardCase || str_starts_with($guardCase ?? '', 'gate-')) {
    $permissions = $staffRole->permissions;
    $staffRole->update(['permissions' => [...$permissions,
        'admin.invoice_transactions.viewAny', 'admin.invoice_transactions.view', 'admin.invoice_transactions.create',
        'admin.adjustment_notes.viewAny', 'admin.adjustment_notes.view', 'admin.adjustment_notes.create', 'admin.adjustment_notes.update']]);
    $panel = Filament\Facades\Filament::getCurrentPanel();
    Filament\Facades\Filament::setCurrentPanel('admin');
    foreach (['manual', 'gateway', 'credit', 'note', 'edit', 'api', 'ae'] as $path) {
        if ($guardCase && $guardCase !== 'gate-all' && $guardCase !== 'gate-' . $path) continue;
        [$i, $s] = $withPayment(6000, 100);
        $s->status = 'pending';
        $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 2000);
        $before = $activations;
        $staffPage = fn ($class) => Livewire\Livewire::test($class,
            ['ownerRecord' => $i, 'pageClass' => App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class]);
        $foreign = Gateway::firstOrCreate(['extension' => 'OtherFixture'], ['name' => 'Other', 'type' => 'gateway', 'enabled' => true]);
        $pay = function ($amount) use ($path, $i, $s, $deliver, $staffPage, $foreign, $owner, $staff) {
            if ($path === 'note' || $path === 'manual') {
                auth()->login($staff->fresh());
                if ($path === 'note') {
                    $notesPage = $staffPage(App\Admin\Resources\InvoiceResource\RelationManagers\AdjustmentNotesRelationManager::class);
                    $note = $i->adjustmentNotes()->first();
                    $notesPage->callTableAction($note ? 'edit' : 'create', $note,
                        ['type' => 'credit', 'amount' => (float) ($note?->amount ?? 0) - $amount, 'status' => 'active']);
                } else {
                    $staffPage(App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager::class)
                        ->callTableAction('create', null, ['amount' => $amount, 'fee' => 0]);
                }
            } elseif ($path === 'ae') {
                auth()->login($owner);
                $s->intent->id = 'pi_more_' . $amount;
                $s->intent->amount = $s->intent->amount_received = $amount * 100;
                $deliver($s);
            } else {
                ExtensionHelper::addPayment($i, $path === 'gateway' ? $foreign->extension : null, $amount, null, null, isCreditTransaction: $path === 'credit');
            }
        };
        $edit = function (bool $held) use ($path, $i, $staff, $saveInvoice) {
            if ($path === 'edit') {
                auth()->login($staff->fresh());
                $saveInvoice(Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]),
                    ['data.status' => 'paid']);
            } else {
                $request = App\Http\Requests\Api\Admin\Invoices\UpdateInvoiceRequest::create('/api/v1/admin/invoices/' . $i->id, 'PATCH', ['status' => 'paid']);
                $request->setContainer(app())->setRedirector(app('redirect'));
                $request->attributes->set('api_key_permissions', ['admin.invoices.update']);
                $request->validateResolved();
                $route = app('router')->getRoutes()->getByName('api.v1.admin.invoices.update');
                $update = fn () => $route->getController()->update($request, $i->fresh());
                if ($held) rejects($update, 'HTTP 409');
                else check($update()->response()->getStatusCode() === 200, 'Funded staff API update succeeds');
            }
        };
        if (in_array($path, ['edit', 'api'])) {
            // Fill native debt without events; only the explicit status write may settle this invoice.
            InvoiceTransaction::withoutEvents(fn () => ExtensionHelper::addPayment($i, null, 40));
            $mailbox = app(Filament\Notifications\NotificationMailbox::class);
            $mailbox->flush();
            $mailbox->pull();
            $edit(true);
        } else $pay(40);
        check($i->fresh()->status === 'pending' && $activations === $before && $i->fresh()->remaining === 0.0,
            'Held native settlement preserves payment or note without marking Paid: ' . $path);
        if ($path === 'edit') {
            $mailbox->flush();
            check((bool) array_filter($mailbox->pull(), fn ($notice) => filled($notice['body'] ?? null) && $notice['status'] === 'danger'),
                'Refused Paid edit tells staff how to resolve the hold');
        }
        // When the real return completes, the same path can settle using enough actual money.
        current($s->refunds)->status = 'succeeded';
        // Keep the provider fixture on the original receipt for the return poll.
        if ($path === 'ae') { $s->intent->id = 'pi_return'; $s->intent->amount = $s->intent->amount_received = 6000; }
        invoke($gateway, 'retryReceiptReturns');
        check($i->fresh()->remaining === 20.0 && $i->fresh()->status === 'pending', 'Return leaves the held invoice with its actual debt: ' . $path);
        $writes = 0;
        beforeWrite('invoices', function ($values) use (&$writes, $path) {
            if (($values['status'] ?? null) !== 'paid') return;
            check(holdsLock('invoices') && holdsLock('invoice_items') && holdsLock('adjustment_notes')
                && holdsLock('invoice_transactions') && holdsLock('ae_stripe_receipt_entries'), 'Paid SQL retains the current money locks: ' . $path);
            ++$writes;
        });
        if (in_array($path, ['edit', 'api'])) {
            InvoiceTransaction::withoutEvents(fn () => ExtensionHelper::addPayment($i, null, 20));
            $edit(false);
        } else $pay(20);
        beforeWrite('invoices', null);
        check($i->fresh()->status === 'paid' && $writes === 1 && $activations === $before + 1, 'Funded native settlement completes once: ' . $path);
        auth()->login($owner);
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-edit-memo'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        InvoiceTransaction::withoutEvents(fn () => ExtensionHelper::addPayment($i, null, 40));
        auth()->login($staff->fresh());
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
        $saveInvoice($page, ['data.status' => 'paid'], [false]);
        check($i->fresh()->status === 'paid', 'Funded form save commits Paid');
        $saveInvoice($page, ['data.status' => 'cancelled'], [false]);
        check($i->fresh()->status === 'cancelled', 'Same form can deliberately change its committed status again');
        auth()->login($owner);
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-current'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        InvoiceTransaction::withoutEvents(fn () => ExtensionHelper::addPayment($i, null, 40));
        auth()->login($staff->fresh());
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
        $before = $activations;
        $interleaved = false;
        // Another valid settlement commits after hydration, just before this save takes the row lock.
        beforeLock('invoices', function () use ($i, &$interleaved) {
            DB::table('invoices')->where('id', $i->id)->update(['status' => 'paid']);
            $interleaved = true;
        });
        $saveInvoice($page, ['data.status' => 'paid']);
        check($interleaved && $i->fresh()->status === 'paid' && $activations === $before,
            'Native Edit takes the locked status preimage and does not process the same Paid transition twice');
        auth()->login($owner);
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-credit-action'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        $s->status = 'pending'; $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 3000);
        ExtensionHelper::addPayment($i, null, 60);
        $credit = App\Models\Credit::create(['user_id' => $owner->id, 'currency_code' => 'USD', 'amount' => 5]);
        $page = new App\Livewire\Invoices\Show;
        $page->invoice = $i->fresh(); $page->selectedMethod = 'credit';
        try { $page->processPayment(); } catch (App\Exceptions\DisplayException) {}
        check((float) $credit->fresh()->amount === 5.0 && $i->fresh()->status === 'pending'
            && $i->transactions()->count() === 2, 'A held payment cannot increase spendable account credit');
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-stale'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        auth()->login($staff->fresh());
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
        $before = $activations; $due = (string) $i->fresh()->due_at;
        ExtensionHelper::addPayment($i, null, 40);
        $saveInvoice($page, ['data.due_at' => now()->addDays(9)->toDateString()]);
        check($i->fresh()->status === 'paid' && $activations === $before + 1, 'An unrelated stale Edit cannot undo Paid');
        check((string) $i->fresh()->due_at === $due, 'The refused stale Edit leaves the due date as it was');
        auth()->login($owner);
    }
    foreach (['duplicate', 'return-key', 'normal'] as $case) {
        if ($guardCase && !in_array($guardCase, ['gate-all', 'gate-' . ($case === 'normal' ? 'return-key' : $case)], true)) continue;
        [$i, $s] = $withPayment(6000, 100);
        $s->status = 'pending'; $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 2000);
        $before = $activations;
        $key = match ($case) { 'duplicate' => $s->intent->id, 'return-key' => $status($i, 'share')['key'], default => 'ordinary' };
        $i->transactions()->create(['amount' => 60, 'transaction_id' => $key, 'status' => 'succeeded']);
        check($i->fresh()->status === ($case === 'normal' ? 'paid' : 'pending')
            && $activations === $before + ($case === 'normal' ? 1 : 0), 'Only consistent receipt evidence can settle the invoice: ' . $case);
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-checkout'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        $refund = (object) ['id' => 're_open', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 2000, 'status' => 'pending', 'created' => 1793400000];
        $s->refunds['outside'] = $refund;
        $gateway->webhook(eventRequest($refund, type: 'refund.updated'));
        $reserve = fn (...$args) => invoke($gateway, 'reserveCommand', ...$args);
        $quote = new PaymentRequest(Payer::Form, acceptedAmount: 6000, acceptedCurrency: 'usd');
        rejects(fn () => $reserve($i, $quote), Rules::REVIEW);
        check(checkoutCommand($i) === null, 'No new payment command while an outside refund is pending');
        // A list and Pay refuse the same invoices, in the same words.
        $list = ['return open' => $i, 'dispute open' => nativeInvoice(829, 100)];
        $returned = $s->intent;
        $s->intent = (object) (['id' => 'pi_disputed', 'metadata' => (object) ['invoice_id' => '829', 'ae_stripe_gateway' => '1']] + (array) $returned);
        $deliver($s);
        $s->dispute = (object) ['id' => 'du_open', 'payment_intent' => 'pi_disputed', 'currency' => 'usd', 'amount' => 6000, 'status' => 'needs_response'];
        $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
        [$s->intent, $s->dispute] = [$returned, null];
        foreach (['unpaid' => null, 'next try planned' => null, 'bank check open' => ['state' => 'action', 'step' => 1, 'sent_at' => 1793400000, 'intent_id' => 'pi_open'],
            'staff check a payment' => ['state' => 'hold', 'intent_id' => 'pi_held'], 'staff check a payment without an id' => ['state' => 'hold']] as $name => $attempt) {
            $list[$name] = nativeInvoice(830 + count($list), 60);
            if ($attempt) seedCheckoutCommand($list[$name], $attempt + ['amount_minor' => 6000]);
        }
        seedRenewalSchedule($list['next try planned'], ['state' => RenewalState::Waiting, 'due_at' => time() + 86400]);
        $stripe = $GLOBALS['stripeHandler'];
        $intent = fn (string $name, string $id) => ['id' => $id, 'status' => 'requires_action', 'amount' => 6000, 'amount_received' => 0, 'currency' => 'usd',
            'customer' => 'cus_owner', 'client_secret' => $id . '_secret', 'metadata' => ['invoice_id' => (string) $list[$name]->id, 'ae_stripe_gateway' => '1']];
        $GLOBALS['stripeHandler'] = fn ($verb, $path, ...$rest) => match ($path) {
            '/payment_intents/pi_open' => $intent('bank check open', 'pi_open'),
            '/payment_intents/pi_held' => $intent('staff check a payment', 'pi_held'),
            '/customers/cus_owner' => ['id' => 'cus_owner'],
            '/customer_sessions' => ['client_secret' => 'cuss_test'],
            default => $stripe($verb, $path, ...$rest),
        };
        $pays = fn () => array_filter(array_map(function ($invoice) use ($gateway) {
            try { $gateway->pay($invoice, 60); } catch (App\Exceptions\DisplayException $e) { return $e->getMessage(); }
        }, $list));
        $listed = fn () => array_filter(array_map(fn ($invoice) => $gateway->cardRefusals($list)[$invoice->id] ?? null, $list));
        same('A list names the invoices that take no card until staff check a payment', array_fill_keys(['return open', 'dispute open',
            'staff check a payment', 'staff check a payment without an id'], Rules::REVIEW), $listed());
        same('Pay refuses the same invoices in the same words', $listed(), $pays());
        $queries = 0; DB::listen(function () use (&$queries) { ++$queries; });
        $cost = function (array $invoices) use ($gateway, &$queries) { $before = $queries; $gateway->cardRefusals($invoices); return $queries - $before; };
        same('One invoice and a list take the same queries', $cost([$i]), $cost($list));
        $held = $listed(); $nativeGateway->update(['enabled' => false]);
        same('A pause of all payments adds no invoice to the list', $held, $listed());
        same('Pay says the pause itself', array_fill_keys(array_keys($list), Rules::PAUSED), $pays());
        $nativeGateway->update(['enabled' => true]);
        $GLOBALS['stripeHandler'] = $stripe;
        $refund->status = 'succeeded';
        $gateway->webhook(eventRequest($refund, type: 'refund.updated'));
        $reservation = $reserve($i, $quote); [$command, $earlier] = [$reservation->command, $reservation->earlier];
        check(!$earlier && $command->amount_minor === 6000 && checkoutCommand($i)['key'] === $command->key,
            'The same current quote can reserve a payment once the outside refund is confirmed');
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-incoming'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        $s->status = 'pending'; $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 2000);
        $before = $activations;
        $s->intent->id = 'pi_second'; $deliver($s);
        check(count($returns()) === 1 && $i->fresh()->status === 'paid' && $activations === $before + 1,
            'A received payment covering available debt is retained, not returned as native excess');
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-outside'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        $s->refunds['outside'] = (object) ['id' => 're_outside_pending', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 2000, 'status' => 'pending', 'created' => 1793400000];
        $gateway->webhook(eventRequest($s->refunds['outside'], type: 'refund.updated'));
        $before = $activations;
        ExtensionHelper::addPayment($i, null, 40);
        check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 0.0 && $activations === $before,
            'Outside refund pending holds native settlement without discarding the payment');
        $s->refunds['outside']->status = 'succeeded';
        $gateway->webhook(eventRequest($s->refunds['outside'], type: 'refund.updated'));
        check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 20.0, 'Outside return records real cash and leaves debt pending');
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-dispute-release'], true)) {
        foreach (['won', 'lost'] as $outcome) {
            [$i, $s] = $withPayment(6000, 100);
            $s->dispute = (object) ['id' => 'du_release', 'payment_intent' => $s->intent->id,
                'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response'];
            $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
            $before = $activations;
            ExtensionHelper::addPayment($i, null, 40);
            check($i->fresh()->status === 'pending' && $activations === $before, 'Open dispute holds otherwise funded invoice');
            $s->dispute->status = $outcome;
            $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
            $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
            check($i->fresh()->status === ($outcome === 'won' ? 'paid' : 'pending')
                && $activations === $before + ($outcome === 'won' ? 1 : 0)
                && $i->fresh()->remaining === ($outcome === 'won' ? 0.0 : 20.0),
                'Dispute closure settles only verified funding, once: ' . $outcome);
        }
        [$i, $s] = $withPayment(6000, 100);
        $s->dispute = (object) ['id' => 'du_lowered', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response'];
        $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
        ExtensionHelper::addPayment($i, null, 50); $held = $i->fresh()->status;
        $s->dispute->amount = 1000;
        $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
        same('An open dispute lowered to what was overpaid settles the invoice', ['pending', 'paid'], [$held, $i->fresh()->status]);
    }
    foreach (['credit-dispute', 'credit-dispute-excess'] as $case) {
        if ($guardCase && !in_array($guardCase, ['gate-all', 'gate-' . $case], true)) continue;
        [$i, $s] = $setup(6000, 100);
        $i->update(['status' => 'cancelled']); $s->status = 'failed'; $deliver($s);
        check($status($i)['state'] === 'credited' && $net() === 0.0 && credits()['7:usd'] === 60.0,
            'The late receipt has been returned in account credit, not cash');
        $i->adjustmentNotes()->sole()->update(['status' => 'voided']);
        DB::transaction(fn () => $i->fresh()->update(['status' => 'pending']));
        $s->dispute = (object) ['id' => 'du_after_credit', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 6000, 'status' => 'needs_response'];
        $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
        $before = $activations;
        if ($case === 'credit-dispute-excess') {
            $s->intent->id = 'pi_second'; $s->intent->amount = $s->intent->amount_received = 12000;
            $deliver($s);
            check(count($returns()) === 2 && count($s->posts) === 1 && $net() === 120.0,
                'An in-flight capture uses available debt and does not return unproved excess after credit');
            check($i->fresh()->status === 'pending' && $activations === $before, 'The captured funds cannot cover a possible independent loss');
        } else {
            ExtensionHelper::addPayment($i, null, 100);
            check($i->fresh()->status === 'pending' && $net() === 100.0 && $activations === $before,
                'Independent cash exposure after posted credit holds native Paid');
            $s->dispute->status = 'lost';
            $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
            check($net() === 40.0 && $i->fresh()->status === 'pending', 'The loss posts independently of credit');
            ExtensionHelper::addPayment($i, null, 60);
            check($i->fresh()->status === 'paid' && $activations === $before + 1, 'Covering the resolved loss settles once');
        }
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-closed'], true)) {
        foreach (['pending', 'succeeded'] as $returnState) {
            [$i, $s] = $setup(10000, 100);
            $i->update(['status' => 'cancelled']);
            $s->status = $returnState; $deliver($s);
            $before = $activations;
            auth()->login($staff->fresh());
            $edit = fn () => Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
            $saveInvoice($edit(), ['data.status' => 'pending']);
            check($i->fresh()->status === 'cancelled' && $activations === $before,
                'Staff cannot reopen a receipt-bound cancelled bill with zero debt: ' . $returnState);
            $note = $i->adjustmentNotes()->sole();
            $note->update(['description' => 'Review']);
            check($i->fresh()->status === 'cancelled' && $activations === $before, 'Editing the cancellation note cannot settle the closed bill');
            if ($returnState === 'pending') {
                $note->update(['status' => 'voided']);
                $i->adjustmentNotes()->create(['type' => 'debit', 'amount' => 10, 'status' => 'active']);
                $saveInvoice($edit(), ['data.status' => 'pending']);
                check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 10.0, 'Corrected debt can be reopened for review');
                ExtensionHelper::addPayment($i, null, 10);
                current($s->refunds)->status = 'succeeded'; invoke($gateway, 'retryReceiptReturns');
                check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 100.0 && $activations === $before,
                    'A corrected reopened bill cannot spend a wholly reserved closed receipt');
            }
            auth()->login($owner);
        }
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-paid-capture'], true)) {
        [$i, $s] = $withPayment(10000, 100);
        $s->intent->id = 'pi_paid_excess';
        $s->intent->amount = $s->intent->amount_received = 2000;
        $s->status = 'pending'; $deliver($s);
        $before = $activations;
        auth()->login($staff->fresh());
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
        $itemKey = array_key_first($page->get('data.items'));
        $saveInvoice($page, ['data.items.' . $itemKey . '.price' => 130, 'data.status' => 'pending']);
        ExtensionHelper::addPayment($i, null, 10);
        current($s->refunds)->status = 'succeeded'; invoke($gateway, 'retryReceiptReturns');
        check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 20.0 && $activations === $before,
            'Paid capture reserved for return cannot settle increased reopened debt');
        auth()->login($owner);
    }
    Filament\Facades\Filament::setCurrentPanel($panel);
    $staffRole->update(['permissions' => $permissions]);
}
