<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: runs on tests/native-app.php (real Paymenter models, listeners and SQLite).
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, Credit, Gateway, Invoice, InvoiceTransaction, Notification};
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{DB, Schema};

// The fixture's symlinked app directory is outside Laravel's event discovery root.
foreach ([App\Events\InvoiceTransaction\Created::class, App\Events\InvoiceTransaction\Updated::class,
    App\Events\AdjustmentNote\Created::class, App\Events\AdjustmentNote\Updated::class] as $event) {
    if (!app('events')->hasListeners($event)) app('events')->listen($event, App\Listeners\InvoiceSettlementListener::class);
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
    foreach (['ae_stripe_outbox', 'ae_stripe_receipts', 'invoice_transactions', 'ae_stripe_receipt_entries', 'audits', 'notifications', 'credits', 'adjustment_notes', 'invoice_items', 'invoices'] as $table) DB::table($table)->delete();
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
            if ($path === '/charges/ch_return') return (object) ['id' => 'ch_return', 'payment_intent' => 'pi_return', 'customer' => 'cus_owner', 'currency' => $this->intent->currency];
            if ($this->dispute && $path === '/disputes/' . $this->dispute->id) return $this->dispute;
            if (str_starts_with($path, '/refunds/')) {
                foreach ($this->refunds as $refund) if ($path === '/refunds/' . $refund->id) return $refund;
            }
            if ($path === '/refunds' && $verb === 'get') return (object) ['data' => array_values($this->refunds), 'has_more' => false];
            if ($path !== '/refunds' || $verb !== 'post') throw new RuntimeException('Unexpected return fixture request: ' . $path);
            check(DB::transactionLevel() === 0 || DB::transactionLevel() === 1 && holdsScope('user:7'), 'Refund HTTP never runs in a caller transaction');
            $key = idempotencyKey($request);
            $stored = DB::table('ae_stripe_receipt_entries')->where('return_key', $key)->first();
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
$refunded = fn () => (float) DB::table('invoice_transactions')->where('transaction_id', 'pi_return')->value('refunded_amount');
$net = fn () => (float) DB::table('invoice_transactions')->where('status', 'succeeded')->selectRaw('SUM(amount - refunded_amount) as net')->value('net');
$status = fn ($i, $key = 'excess') => $gateway->receiptReturnStatus($i, 'pi_return', $key);
$inboxDown = fn () => beforeWrite('notifications', fn () => throw new RuntimeException('Inbox unavailable'));
$inboxUp = function () {
    beforeWrite('notifications', null);
    // Reach the next retry time without sleeping in these delivery recovery tests.
    DB::table('ae_stripe_outbox')->where('state', 'pending')->update(['next_at' => 0]);
};

if (getenv('PAY_NATIVE_SUITE') === 'receipt-reversals') { require __DIR__ . '/receipt-reversals.php'; return; }

// Exercise the real action's validated-submit seam, with a provider whose refund method counts calls.
$guardCase = str_starts_with((string) getenv('PAY_OFFLINE_SUITE'), 'r3-') ? substr(getenv('PAY_OFFLINE_SUITE'), 3) : null;
if ($guardCase !== null && !in_array($guardCase, ['local', 'send', 'send-race', 'owned', 'retention', 'retention-db',
    'retention-user', 'binding-owner', 'binding-currency', 'binding-delete', 'message-owner', 'message-currency',
    'message-invoice-delete', 'message-user-delete', 'message-currency-delete', 'message-currency-bulk',
    'message-owned', 'message-owned-list', 'message-owned-bulk', 'message-owned-create',
    'gate-all', 'gate-edit-memo', 'gate-manual', 'gate-gateway', 'gate-credit', 'gate-note', 'gate-edit', 'gate-api', 'gate-ae', 'gate-current',
    'gate-outside', 'gate-closed', 'gate-paid-capture', 'gate-credit-action', 'gate-stale', 'gate-duplicate', 'gate-return-key', 'gate-checkout', 'gate-incoming',
    'gate-dispute-release', 'gate-credit-dispute', 'gate-credit-dispute-excess'], true)) throw new RuntimeException('Unknown native guard case: ' . $guardCase);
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
        [$i, $s] = $setup(4000, 100); $deliver($s);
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
    [$i, $s] = $setup(2000, 20); $deliver($s);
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
        current($s->refunds)->status = $outcome; $gateway->retryReceiptReturns();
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
    [$i, $s] = $setup(2000, 40, 'eur'); $deliver($s);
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
        $page->set('data.' . $field, $value)->set('data.items.' . $itemKey . '.price', 50)
            ->set('data.due_at', '2030-01-01')->call('save');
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
        check($page->instance()->getAction('delete')->isDisabled() && filled($reason) && str_contains($page->html(), e($reason)),
            'Receipt invoice Delete is refused with a reason on its page');
    }
    if (!$guardCase || $guardCase === 'message-user-delete') {
        $page = Livewire\Livewire::test(App\Admin\Resources\UserResource\Pages\EditUser::class, ['record' => $owner->id]);
        $reason = Illuminate\Support\Facades\Gate::inspect('delete', $owner)->message();
        check($page->instance()->getAction('delete')->isDisabled() && filled($reason) && str_contains($page->html(), e($reason)),
            'Receipt customer Delete is refused with a reason on its page');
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
        check($refund->isHidden() && filled($table->getColumn('transaction_id')->record($payment)->getDescriptionBelow()),
            'Owned Refund is refused with a reason on its row');
        check($delete->isDisabled() && filled($table->getColumn('transaction_id')->record($payment)->getDescriptionBelow()),
            'Owned Delete is refused with a reason on its row');
    }
    if (!$guardCase || $guardCase === 'message-owned-list') {
        $payment = InvoiceTransaction::where('transaction_id', 'pi_return')->sole();
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceTransactions\Pages\ListInvoiceTransactions::class);
        $table = $page->instance()->getTable();
        $delete = $table->getRecordActions()[0]->record($payment)->livewire($page->instance());
        $reason = $table->getColumn('transaction_id')->record($payment)->getDescriptionBelow();
        check($delete->isDisabled() && filled($reason) && str_contains($page->html(), e($reason)),
            'Owned Delete is refused with a reason on the Transactions list');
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
        [$i, $s] = $setup(6000, 100); $deliver($s);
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
        $edit = function (bool $held) use ($path, $i, $staff) {
            if ($path === 'edit') {
                auth()->login($staff->fresh());
                Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id])
                    ->set('data.status', 'paid')->call('save');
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
        $gateway->retryReceiptReturns();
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
        [$i, $s] = $setup(6000, 100); $deliver($s);
        InvoiceTransaction::withoutEvents(fn () => ExtensionHelper::addPayment($i, null, 40));
        auth()->login($staff->fresh());
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
        $page->set('data.status', 'paid')->call('save', false);
        check($i->fresh()->status === 'paid', 'Funded form save commits Paid');
        $page->set('data.status', 'cancelled')->call('save', false);
        check($i->fresh()->status === 'cancelled', 'Same form can deliberately change its committed status again');
        auth()->login($owner);
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-current'], true)) {
        [$i, $s] = $setup(6000, 100); $deliver($s);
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
        $page->set('data.status', 'paid')->call('save');
        check($interleaved && $i->fresh()->status === 'paid' && $activations === $before,
            'Native Edit takes the locked status preimage and does not process the same Paid transition twice');
        auth()->login($owner);
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-credit-action'], true)) {
        [$i, $s] = $setup(6000, 100); $deliver($s);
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
        [$i, $s] = $setup(6000, 100); $deliver($s);
        auth()->login($staff->fresh());
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
        $before = $activations;
        ExtensionHelper::addPayment($i, null, 40);
        $page->set('data.due_at', now()->addDays(9)->toDateString())->call('save');
        check($i->fresh()->status === 'paid' && $activations === $before + 1, 'An unrelated stale Edit cannot undo Paid');
        auth()->login($owner);
    }
    foreach (['duplicate', 'return-key', 'normal'] as $case) {
        if ($guardCase && !in_array($guardCase, ['gate-all', 'gate-' . ($case === 'normal' ? 'return-key' : $case)], true)) continue;
        [$i, $s] = $setup(6000, 100); $deliver($s);
        $s->status = 'pending'; $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 2000);
        $before = $activations;
        $key = match ($case) { 'duplicate' => $s->intent->id, 'return-key' => $status($i, 'share')['key'], default => 'ordinary' };
        $i->transactions()->create(['amount' => 60, 'transaction_id' => $key, 'status' => 'succeeded']);
        check($i->fresh()->status === ($case === 'normal' ? 'paid' : 'pending')
            && $activations === $before + ($case === 'normal' ? 1 : 0), 'Only consistent receipt evidence can settle the invoice: ' . $case);
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-checkout'], true)) {
        [$i, $s] = $setup(6000, 100); $deliver($s);
        $refund = (object) ['id' => 're_open', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 2000, 'status' => 'pending', 'created' => 1793400000];
        $s->refunds['outside'] = $refund;
        $gateway->webhook(eventRequest($refund, type: 'refund.updated'));
        $reserve = new ReflectionMethod($gateway, 'reservePaymentAttempt');
        $quote = ['accepted_amount' => 6000, 'accepted_currency' => 'usd'];
        rejects(fn () => $reserve->invoke($gateway, $i, $quote, true),
            'A payment return is unresolved. Check the invoice payment history or contact support before paying again.');
        check(checkoutCommand($i) === null, 'No new payment command while an outside refund is pending');
        $refund->status = 'succeeded';
        $gateway->webhook(eventRequest($refund, type: 'refund.updated'));
        [$command, $earlier] = $reserve->invoke($gateway, $i, $quote, true);
        check(!$earlier && $command['params']['amount'] === 6000 && checkoutCommand($i)['key'] === $command['key'],
            'The same current quote can reserve a payment once the outside refund is confirmed');
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-incoming'], true)) {
        [$i, $s] = $setup(6000, 100); $deliver($s);
        $s->status = 'pending'; $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 2000);
        $before = $activations;
        $s->intent->id = 'pi_second'; $deliver($s);
        check(count($returns()) === 1 && $i->fresh()->status === 'paid' && $activations === $before + 1,
            'A received payment covering available debt is retained, not returned as native excess');
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-outside'], true)) {
        [$i, $s] = $setup(6000, 100); $deliver($s);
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
            [$i, $s] = $setup(6000, 100); $deliver($s);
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
            $edit()->set('data.status', 'pending')->call('save');
            check($i->fresh()->status === 'cancelled' && $activations === $before,
                'Staff cannot reopen a receipt-bound cancelled bill with zero debt: ' . $returnState);
            $note = $i->adjustmentNotes()->sole();
            $note->update(['description' => 'Review']);
            check($i->fresh()->status === 'cancelled' && $activations === $before, 'Editing the cancellation note cannot settle the closed bill');
            if ($returnState === 'pending') {
                $note->update(['status' => 'voided']);
                $i->adjustmentNotes()->create(['type' => 'debit', 'amount' => 10, 'status' => 'active']);
                $edit()->set('data.status', 'pending')->call('save');
                check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 10.0, 'Corrected debt can be reopened for review');
                ExtensionHelper::addPayment($i, null, 10);
                current($s->refunds)->status = 'succeeded'; $gateway->retryReceiptReturns();
                check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 100.0 && $activations === $before,
                    'A corrected reopened bill cannot spend a wholly reserved closed receipt');
            }
            auth()->login($owner);
        }
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-paid-capture'], true)) {
        [$i, $s] = $setup(10000, 100); $deliver($s);
        $s->intent->id = 'pi_paid_excess';
        $s->intent->amount = $s->intent->amount_received = 2000;
        $s->status = 'pending'; $deliver($s);
        $before = $activations;
        auth()->login($staff->fresh());
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
        $itemKey = array_key_first($page->get('data.items'));
        $page->set('data.items.' . $itemKey . '.price', 130)->set('data.status', 'pending')->call('save');
        ExtensionHelper::addPayment($i, null, 10);
        current($s->refunds)->status = 'succeeded'; $gateway->retryReceiptReturns();
        check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 20.0 && $activations === $before,
            'Paid capture reserved for return cannot settle increased reopened debt');
        auth()->login($owner);
    }
    Filament\Facades\Filament::setCurrentPanel($panel);
    $staffRole->update(['permissions' => $permissions]);
}

if ($guardCase) return;


// Each release path must commit its evidence even if Paymenter refuses the consequent Paid write.
$failedReleases = [];
foreach (['webhook', 'outside-list', 'allocation'] as $releasePath) {
    [$i, $s] = $setup(6000, 100); $deliver($s);
    if ($releasePath === 'outside-list') {
        $s->status = 'pending';
        $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 1000);
        $s->refunds['outside'] = (object) ['id' => 're_release', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 2000, 'status' => 'pending'];
        $gateway->webhook(eventRequest($s->refunds['outside'], type: 'refund.updated'));
        ExtensionHelper::addPayment($i, null, 50);
        $s->refunds['outside']->status = 'failed';
    } else {
        $s->dispute = (object) ['id' => 'du_release', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response'];
        if ($releasePath === 'allocation') {
            $s->intent->latest_charge->disputed = true;
            $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 2000);
        } else {
            $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
        }
        ExtensionHelper::addPayment($i, null, 40);
        $s->dispute->status = 'won';
        if ($releasePath === 'allocation') $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
    }
    check($i->fresh()->status === 'pending', 'Release fixture holds otherwise funded invoice: ' . $releasePath);
    $attempted = 0;
    beforeWrite('invoices', function ($values) use (&$attempted) {
        if (($values['status'] ?? null) !== 'paid') return;
        ++$attempted;
        throw new RuntimeException('Native Paid write refused');
    });
    try {
        if ($releasePath === 'webhook') $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
        else $gateway->retryReceiptReturns();
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'Native Paid write refused') throw $e;
    } finally { beforeWrite('invoices', null); }
    check($attempted > 0, 'Release attempted native Paid write: ' . $releasePath);
    $observed = match ($releasePath) {
        'webhook' => $returns()['pi_return:stripe:dispute:du_release']['state'] === 'won',
        'outside-list' => $returns()['pi_return:stripe:refund:re_release']['state'] === 'failed',
        'allocation' => $status($i, 'share')['state'] === 'void',
    };
    if (!$observed || $i->fresh()->status !== 'pending') $failedReleases[] = $releasePath;
}
check(!$failedReleases, 'Paid refusal must preserve each committed observation: ' . implode(', ', $failedReleases));

// A failure event commits while an older successful provider observation is in flight.
if (!getenv('PAY_PR95_CASE') || str_starts_with(getenv('PAY_PR95_CASE'), 'refund-generation')) {
    foreach ([false, true] as $alreadyRechecking) {
        if (getenv('PAY_PR95_CASE') && $alreadyRechecking !== (getenv('PAY_PR95_CASE') === 'refund-generation-set')) continue;
        [$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
        if ($alreadyRechecking) $setReturn('pi_return:excess', ['recheck' => true]);
        current($s->refunds)->status = 'succeeded';
        $normal = $GLOBALS['stripeHandler']; $interleaved = false;
        $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $gateway, $s, &$interleaved) {
            $answer = $normal($verb, $path, $data, $request);
            if (!$interleaved && $verb === 'get' && $path === '/refunds') {
                $interleaved = true; $answer = unserialize(serialize($answer));
                current($s->refunds)->status = 'failed';
                beforeWrite('ae_stripe_receipt_entries', function ($values) {
                    if (empty($values['recheck'])) return;
                    beforeWrite('ae_stripe_receipt_entries', null);
                    // The event commits its due work; its processor has not acquired the invoice yet.
                    beforeLock('invoices', fn () => throw new RuntimeException('Failure processor deferred'));
                });
                $gateway->webhook(eventRequest(current($s->refunds), type: 'refund.failed'));
            }
            return $answer;
        };
        $gateway->retryReceiptReturns();
        $GLOBALS['stripeHandler'] = $normal;
        check($interleaved && $status($i)['recheck'] && $status($i)['state'] === 'pending',
            'An older successful refund read preserves the newer failure recheck, including an already-set flag');
        $gateway->retryReceiptReturns(); $gateway->retryReceiptReturns();
        check($status($i)['state'] === 'credited' && credits()['7:usd'] === 10.0 && count($s->posts) === 1
            && count(payments()) === 2 && moneyRows()['credits'] === ['7:usd' => 1],
            'The durable failure recheck restores the customer money exactly once without another refund');
    }
}
if (getenv('PAY_PR95_CASE')) return;

// A staff refund quote uses the same receipt budget and holds as the send path.
[$i, $s] = $setup(); $deliver($s);
$quote = fn () => $gateway->receiptRefundable($i, 'pi_return');
$blocked = function ($block) use ($quote) {
    $result = $quote();
    check($result['amount_minor'] === 0 && $result['block'] === $block && filled($result['reason']),
        'Refund quote explains why no amount is available: ' . $block);
};
$before = [count($GLOBALS['stripeCalls']), $returns(), audits(), notices()];
check($quote() === ['amount_minor' => 1000, 'block' => null, 'reason' => null]
    && [count($GLOBALS['stripeCalls']), $returns(), audits(), notices()] === $before, 'Refund quote reads local facts without changing them');
$nativeGateway->update(['enabled' => false]); $blocked('gateway_off');
rejects(fn () => $gateway->allocateReceiptReturn($i, 'pi_return', 'staff:quote', 500), 'HTTP 409');
check($returns() === $before[1], 'A stale staff quote cannot reserve while the gateway is disabled');
$nativeGateway->update(['enabled' => true]);
$s->dispute = (object) ['id' => 'du_quote', 'charge' => 'ch_return', 'payment_intent' => 'pi_return',
    'currency' => 'usd', 'amount' => 500, 'status' => 'needs_response'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
$blocked('open_dispute');
$s->dispute->status = 'won'; $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
$s->status = 'pending'; $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 500);
$blocked('review_pending');
$s->refunds[array_key_last($s->refunds)]->status = 'succeeded'; $gateway->retryReceiptReturns();
check($quote()['amount_minor'] === 500, 'A completed partial return leaves only the unallocated amount');
$gateway->allocateReceiptReturn($i, 'pi_return', 'share2', 500);
$s->refunds[array_key_last($s->refunds)]->status = 'succeeded'; $gateway->retryReceiptReturns();
$blocked('nothing_left');

[$i, $s] = $setup(2000, 20); $deliver($s);
$staff = App\Models\User::findOrFail(99);
$staffKey = 'staff:12345678-1234-4234-8234-123456789012';
$return = $gateway->allocateReceiptReturn($i, 'pi_return', $staffKey, 500, staffActor: $staff, staffReason: 'Duplicate order');
$recorded = audits();
$gateway->allocateReceiptReturn($i, 'pi_return', $staffKey, 500, staffActor: $staff, staffReason: 'Changed reason');
$reservations = array_values(array_filter($recorded, fn ($audit) => $audit['event'] === 'ae_stripe_receipt_return'
    && ($audit['new_values']['state'] ?? null) === 'reserved'));
check(count($reservations) === 1 && $reservations[0]['user_id'] === 99
    && $reservations[0]['new_values']['staff_reason'] === 'Duplicate order'
    && $reservations[0]['new_values']['allocation'] === $staffKey
    && $reservations[0]['new_values']['amount_minor'] === 500
    && $return['state'] === 'refunded' && audits() === $recorded && count($s->posts) === 1,
    'Staff reservation audits the original actor and reason once without repeating money or rewriting the decision');

[$i, $s] = $setup(); $before = $activations; $deliver($s); $deliver($s); $gateway->retryReceiptReturns();
check($i->fresh()->status === 'paid' && $activations === $before + 1, 'A funded excess settles the invoice exactly once');
$a = $status($i);
check($a['provider_created_at'] === 1793400000, 'Owned refund response supplies its provider creation date');
check($a['state'] === 'refunded' && $a['amount_minor'] === 1000 && count($s->refunds) === 1 && count($s->posts) === 1,
    'Duplicate success and scheduled retries return only the excess once');
check(payments()['810:pi_return']['amount'] === 20.0 && $refunded() === 10.0 && $i->fresh()->remaining === 0.0 && count(payments()) === 1
    && !credits() && count(notices()) === 1, 'Native receipt, return adjustment and customer notice remain distinct and deduplicated');
check(moneyRows() === ['payments' => ['810:pi_return' => 1], 'credits' => []],
    'Duplicate success stores one raw receipt row, its native confirmed refund and no credit row');
$r = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:failed:1', 1000);
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:failed:1', 1000);
check($r['state'] === 'refunded' && count($s->refunds) === 2, 'Domains and excess share one receipt budget and immutable allocations');
rejects(fn () => $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:failed:2', 1), 'HTTP 409');
rejects(fn () => $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:failed:1', 900), 'HTTP 409');
$gateway->withReceiptScope((int) $i->user_id, fn () => DB::table('ae_stripe_receipt_entries')->insert(['payment_intent_id'=>'pi_return','kind'=>'dispute','allocation_key'=>'stripe:dispute:synthetic_loss','state'=>'lost','amount_minor'=>1000,'updated_at'=>1]));
check(method_exists($gateway, 'receiptLedgerProjection') && method_exists($gateway, 'receiptReversalProjection'), 'Gateway offers plain receipt reads');
$lockedAt = count(lockLog());
$ledger = DB::transaction(fn () => $gateway->receiptLedger($i));
$reversals = $gateway->receiptReversals($i, 'pi_return');
check(in_array('ae_stripe_receipt_entries', array_slice(lockLog(), $lockedAt), true) && in_array('ae_stripe_locks', array_slice(lockLog(), $lockedAt), true), 'Locked reads retain receipt and payment locks');
$plainAt = count(lockLog());
check([DB::transaction(fn () => $gateway->receiptLedgerProjection($i)), $gateway->receiptReversalProjection($i, 'pi_return')] === [$ledger, $reversals]
    && count(lockLog()) === $plainAt, 'Projection preserves the ledger and reversal review without locks inside a transaction');


[$i, $s] = $setup(); $normal = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $s) {
    $answer = $normal($verb, $path, $data, $request);
    return $verb === 'post' && $path === '/refunds' && count($s->posts) === 1 ? null : $answer;
};
$deliver($s); $GLOBALS['stripeHandler'] = $normal;
check($status($i)['state'] === 'review' && count($s->posts) === 1 && !credits() && count(payments()) === 1,
    'A non-object refund response stops the send pass and leaves the receipt in review');

[$i, $s] = $setup(); $s->lose = true; $deliver($s);
check($status($i)['state'] === 'review' && count($s->refunds) === 1 && !credits(), 'A lost refund response cannot create spendable credit');
$setReturn('pi_return:excess', ['sent_at' => time() - 3 * 86400]);
$gateway->retryReceiptReturns(); $deliver($s);
check($status($i)['state'] === 'refunded' && count($s->posts) === 1 && count($s->refunds) === 1, 'Refund metadata recovers a lost response even after key expiry without another send');

[$i, $s] = $setup(); $s->drop = true; $deliver($s);
$key = $status($i)['key']; $s->drop = false; $gateway->retryReceiptReturns();
check($status($i)['state'] === 'refunded' && count($s->posts) === 2 && $s->posts[0][0] === $key && $s->posts[1][0] === $key,
    'An unsent refund retries the exact payment, amount and idempotency key');

[$i, $s] = $setup(); $s->drop = true; $deliver($s);
$setReturn('pi_return:excess', ['sent_at' => time() - 86400]);
$s->drop = false; $gateway->retryReceiptReturns();
check($status($i)['state'] === 'review' && count($s->posts) === 1 && !credits(), 'An expired unknown send stops with a resolution path instead of a duplicate refund or credit');

[$i, $s] = $setup(); $s->status = 'pending'; $deliver($s); $gateway->retryReceiptReturns();
check($status($i)['state'] === 'pending' && !credits() && count($s->posts) === 1, 'A pending refund never becomes account credit');
current($s->refunds)->status = 'failed';
current($s->refunds)->created = 1793489520;
$gateway->retryReceiptReturns(); $deliver($s);
check($status($i)['state'] === 'credited' && credits()['7:usd'] === 10.0 && count($s->posts) === 1,
    'A proven failed refund becomes account credit exactly once');
check($status($i)['provider_created_at'] === 1793400000, 'A later failed refund response cannot move the stored creation date');

foreach (['succeeded', 'failed'] as $remoteStatus) {
    [$i, $s] = $setup(); $s->status = $remoteStatus;
    beforeWrite('ae_stripe_receipt_entries', function ($a) {
        if (!in_array($a['state'] ?? '', ['refunded', 'credited'], true)) return;
        beforeWrite('ae_stripe_receipt_entries', null);
        throw new RuntimeException('Commit interrupted after remote refund');
    });
    $deliver($s);
    check($status($i)['state'] === 'review' && !credits() && count(payments()) === 1,
        'Interrupted local settlement rolls back credit and the return adjustment');
    check(moneyRows() === ['payments' => ['810:pi_return' => 1], 'credits' => []],
        'Rollback leaves only the raw receipt row and no credit row');
    $marker = $returns()['pi_return:excess']['sent_at'];
    check($marker !== null && $marker === $s->marker && count($s->posts) === 1,
        'Interrupted settlement keeps the exact first-send marker committed before the ' . $remoteStatus . ' refund');
    // A fixed older marker cannot match a rewrite made in the same second.
    $setReturn('pi_return:excess', ['sent_at' => $marker = $marker - 60]);
    $gateway->retryReceiptReturns(); $deliver($s);
    check(count($s->posts) === 1 && count(payments()) === ($remoteStatus === 'failed' ? 2 : 1)
        && $refunded() === ($remoteStatus === 'failed' ? 0.0 : 10.0)
        && ($remoteStatus === 'failed' ? credits()['7:usd'] === 10.0 : !credits()),
        'Recovery reconciles the remote outcome after local rollback and completes only once');
    check(moneyRows() === ['payments' => (['810:pi_return' => 1] + ($remoteStatus === 'failed' ? ['810:' . $status($i)['key'] => 1] : [])),
        'credits' => $remoteStatus === 'failed' ? ['7:usd' => 1] : []],
        'Recovery adds one raw adjustment row and at most one credit row');
    check($returns()['pi_return:excess']['sent_at'] === $marker, 'Recovery keeps the first-send marker unchanged');
}

foreach (['succeeded', 'failed'] as $remoteStatus) {
    [$i, $s] = $setup(); $s->status = $remoteStatus;
    beforeWrite('ae_stripe_receipt_entries', function ($a) {
        if (!in_array($a['state'] ?? '', ['refunded', 'credited'], true)) return;
        beforeWrite('ae_stripe_receipt_entries', null);
        afterNextCommit(fn () => throw new PDOException('Lost commit acknowledgement'));
    });
    $deliver($s); $gateway->retryReceiptReturns(); $deliver($s);
    check($status($i)['state'] === ($remoteStatus === 'failed' ? 'credited' : 'refunded')
        && count($s->posts) === 1 && count(payments()) === ($remoteStatus === 'failed' ? 2 : 1)
        && $refunded() === ($remoteStatus === 'failed' ? 0.0 : 10.0)
        && ($remoteStatus === 'failed' ? credits()['7:usd'] === 10.0 : !credits()),
        'A lost commit acknowledgement preserves a completed return instead of crediting it twice');
    check(moneyRows() === ['payments' => (['810:pi_return' => 1] + ($remoteStatus === 'failed' ? ['810:' . $status($i)['key'] => 1] : [])),
        'credits' => $remoteStatus === 'failed' ? ['7:usd' => 1] : []],
        'A lost commit acknowledgement stores one raw adjustment row and at most one credit row');
}

[$i, $s] = $setup(); $s->intent->latest_charge->disputed = true; $deliver($s); $gateway->retryReceiptReturns();
check($status($i)['state'] === 'review' && !$s->posts && !credits() && count(notices()) === 2,
    'A disputed receipt surfaces the invoice and Stripe path without refunding or crediting it');

[$i, $s] = $setup(); $s->refunds['external'] = (object) ['id' => 're_external', 'amount' => 1000]; $deliver($s);
check($status($i)['state'] === 'review' && !$s->posts && !credits(), 'Unallocated external returns cannot cause duplicate reimbursement');

// Staff refund a closed-invoice receipt in Stripe while its return waits for a retry.
$heldClosedReturn = function () use ($setup, $deliver) {
    [$i, $s] = $setup(); $i->update(['status' => 'cancelled']); $normal = $GLOBALS['stripeHandler'];
    $GLOBALS['stripeHandler'] = fn ($verb, $path, $data, $request) => $path === '/refunds'
        ? throw new StripeFixtureError(503) : $normal($verb, $path, $data, $request);
    $deliver($s); $GLOBALS['stripeHandler'] = $normal;
    return [$i, $s];
};
$outsideRefund = function ($s, $id, $amount) use ($gateway) {
    $s->refunds[$id] = (object) ['id' => $id, 'payment_intent' => 'pi_return', 'charge' => 'ch_return', 'currency' => 'usd',
        'amount' => $amount, 'status' => 'succeeded', 'metadata' => (object) [], 'created' => 1793400000];
    $s->intent->latest_charge->amount_refunded = $amount;
    $gateway->webhook(eventRequest($s->refunds[$id], type: 'refund.created'));
    $gateway->retryReceiptReturns();
};
[$i, $s] = $heldClosedReturn(); $outsideRefund($s, 're_whole', 2000);
$a = $status($i);
check($a['state'] === 'refunded' && $a['refund_id'] === 're_whole' && $a['sent_at'] === null && !$s->posts && !credits()
    && count(payments()) === 1 && $net() === 0.0 && $i->refresh()->status === 'cancelled'
    && $returns()['pi_return:excess']['due_at'] === null && !$gateway->receiptReversals($i, 'pi_return')[0]['needs_review'],
    'One Stripe refund of the whole closed receipt completes its return and native pair without a send');
$s->refunds['re_whole']->status = 'failed'; $s->intent->latest_charge->amount_refunded = 0;
$gateway->webhook(eventRequest($s->refunds['re_whole'], type: 'refund.failed'));
check($status($i)['state'] === 'review' && $returns()['pi_return:excess']['due_at'] !== null && !$s->posts && !credits(),
    'A later failure of that refund reopens the return without a send or credit');
[$i, $s] = $heldClosedReturn(); $outsideRefund($s, 're_whole', 2000);
$posted = payments();
$s->refunds['re_whole']->status = 'failed'; // The failure event has not arrived yet.
$s->refunds['re_second'] = (object) (['id' => 're_second', 'status' => 'succeeded'] + (array) $s->refunds['re_whole']);
beforeWrite('ae_stripe_receipt_entries', function ($values) {
    if (empty($values['recheck'])) return;
    beforeWrite('ae_stripe_receipt_entries', null);
    beforeLock('invoices', fn () => throw new RuntimeException('Recheck processor deferred'));
});
$gateway->webhook(eventRequest($s->refunds['re_second'], type: 'refund.created'));
beforeWrite('ae_stripe_receipt_entries', null);
check($status($i)['state'] === 'review' && $returns()['pi_return:excess']['due_at'] !== null
    && payments() === $posted && !$s->posts && !credits(),
    'Recording another outside refund reopens a completed return immediately without moving money');

// That refund fails while a retry matches it: the failure is recorded before (by a webhook, or by another retry that
// lists it), or after, the retry settles (by a webhook, or by a retry that listed it before that settlement, with the
// return's generation unchanged or newer). Last, the failure stays unseen while a second refund is recorded.
foreach (['before', 'listed', 'after', 'listed after', 'listed after a newer generation', 'second'] as $order) {
    [$i, $s] = $heldClosedReturn(); $normal = $GLOBALS['stripeHandler']; $interleaved = false;
    $s->refunds['re_late'] = (object) ['id' => 're_late', 'payment_intent' => 'pi_return', 'charge' => 'ch_return', 'currency' => 'usd',
        'amount' => 2000, 'status' => 'succeeded', 'metadata' => (object) [], 'created' => 1793400000];
    $s->intent->latest_charge->amount_refunded = 2000;
    $fail = function () use ($s) { $s->refunds['re_late']->status = 'failed'; $s->intent->latest_charge->amount_refunded = 0; };
    $listedAfter = str_starts_with($order, 'listed after');
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $gateway, $s, $order, $fail, $listedAfter, $setReturn, &$interleaved) {
        $answer = $normal($verb, $path, $data, $request);
        if (!$interleaved && $listedAfter && $verb === 'get' && $path === '/refunds') {
            // Another retry that read the refund as succeeded settles first; this retry's list shows the failure.
            $interleaved = true; $gateway->retryReceiptReturns(); $fail();
            if ($order !== 'listed after') $setReturn('pi_return:excess', ['recheck_generation' => 9]);
            // As above, defer the failure's processor to see what the observation commit itself changed.
            beforeWrite('ae_stripe_receipt_entries', function ($values) {
                if (empty($values['recheck'])) return;
                beforeWrite('ae_stripe_receipt_entries', null);
                beforeLock('invoices', fn () => throw new RuntimeException('Failure processor deferred'));
            });
        } elseif (!$interleaved && $order !== 'after' && $verb === 'get' && $path === '/refunds') {
            // The retry has read the refund as succeeded; the failure commits before its settlement lock.
            $interleaved = true; $answer = unserialize(serialize($answer)); $fail();
            if ($order === 'listed') $gateway->retryReceiptReturns();
            elseif ($order === 'before') $gateway->webhook(eventRequest($s->refunds['re_late'], type: 'refund.failed'));
            else {
                $s->refunds['re_second'] = (object) (['id' => 're_second', 'status' => 'succeeded'] + (array) $s->refunds['re_late']);
                $s->intent->latest_charge->amount_refunded = 2000;
                $gateway->webhook(eventRequest($s->refunds['re_second'], type: 'refund.created'));
            }
        } elseif (!$interleaved && $order === 'after' && $path === '/refunds/re_late') {
            // The failure event has missed the unmatched ID; the retry settles before the failure is recorded.
            $interleaved = true; $gateway->retryReceiptReturns(); $fail(); $answer = $s->refunds['re_late'];
        }
        return $answer;
    };
    if ($order !== 'after') $gateway->retryReceiptReturns();
    else $gateway->webhook(eventRequest((object) (['status' => 'failed'] + (array) $s->refunds['re_late']), type: 'refund.failed'));
    $GLOBALS['stripeHandler'] = $normal;
    check($interleaved && $status($i)['state'] === 'review' && $returns()['pi_return:excess']['due_at'] !== null && !$s->posts && !credits()
        && count(payments()) === 1
        && (!$listedAfter || $returns()['pi_return:stripe:refund:re_late']['state'] === 'failed'),
        'A matched refund that fails ' . ([
            'listed' => 'before the retry settles, seen only in a refund list,', 'listed after' => 'after the retry settles, seen only in a refund list,',
            'listed after a newer generation' => 'after the retry settles and the return changes, seen only in a refund list,',
            'second' => 'unseen while a second refund is recorded',
        ][$order] ?? $order . ' the retry settles') . ' leaves the return due and in review without a send or credit');
}
// A retry commits its send reservation; before it sends, a whole Stripe refund is matched and then fails, or has failed
// and only another retry's refund list shows it, or another retry lists it, rolls back its settlement and it then fails.
foreach (['matched', 'listed', 'interrupted'] as $seen) {
    [$i, $s] = $setup(); $i->update(['status' => 'cancelled']); $interleaved = false;
    beforeWrite('ae_stripe_receipt_entries', function ($a) use ($gateway, $s, $outsideRefund, $seen, &$interleaved) {
        if ($interleaved || empty($a['sent_at'])) return;
        $interleaved = true;
        afterNextCommit(function () use ($gateway, $s, $outsideRefund, $seen) {
            if ($seen === 'matched') $outsideRefund($s, 're_stale', 2000);
            else $s->refunds['re_stale'] = (object) ['id' => 're_stale', 'payment_intent' => 'pi_return', 'charge' => 'ch_return',
                'currency' => 'usd', 'amount' => 2000, 'metadata' => (object) [], 'status' => 'succeeded'];
            if ($seen === 'interrupted') {
                $s->intent->latest_charge->amount_refunded = 2000;
                // The one-shot settlement write fault above, on the allocation only.
                beforeWrite('ae_stripe_receipt_entries', function ($a) {
                    if (($a['kind'] ?? null) !== 'allocation' || ($a['state'] ?? null) !== 'refunded') return;
                    beforeWrite('ae_stripe_receipt_entries', null);
                    throw new RuntimeException('Commit interrupted after remote refund');
                });
                $gateway->retryReceiptReturns();
            }
            $s->refunds['re_stale']->status = 'failed'; $s->intent->latest_charge->amount_refunded = 0;
            if ($seen === 'matched') $gateway->webhook(eventRequest($s->refunds['re_stale'], type: 'refund.failed'));
            elseif ($seen === 'listed') $gateway->retryReceiptReturns();
        });
    });
    $deliver($s); beforeWrite('ae_stripe_receipt_entries', null);
    check($interleaved && $status($i)['state'] === 'review' && $returns()['pi_return:excess']['due_at'] !== null && !$s->posts && !credits()
        && isset($returns()['pi_return:stripe:refund:re_stale']) && count(payments()) === 1 && $refunded() === ($seen === 'interrupted' ? 20.0 : 0.0),
        'A send reserved before an outside refund is ' . ($seen === 'interrupted' ? 'listed by a retry whose settlement rolls back' : $seen)
        . ' is never sent, even after that refund fails');
}

[$i, $s] = $heldClosedReturn(); $outsideRefund($s, 're_partial', 500);
$a = $status($i);
check($a['state'] === 'review' && str_contains($a['reason'], 're_partial') && $returns()['pi_return:excess']['due_at'] !== null
    && !$s->posts && !credits() && count(payments()) === 1 && $refunded() === 5.0, 'A partial outside refund posts only the confirmed cash, holding the rest');

// The pending return fails on a dispute that is later won; staff then refund the receipt in Stripe.
[$i, $s] = $setup(); $i->update(['status' => 'cancelled']); $s->status = 'pending'; $deliver($s);
current($s->refunds)->status = 'failed'; current($s->refunds)->failure_reason = 'charge_for_pending_refund_disputed';
$s->intent->latest_charge->disputed = true;
$s->dispute = (object) ['id' => 'dp_won', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 2000, 'status' => 'won'];
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
$gateway->webhook(eventRequest(current($s->refunds), type: 'refund.failed'));
check($status($i)['state'] === 'review' && !credits() && count(payments()) === 1 && $refunded() === 0.0, 'A won dispute alone does not credit or refund the receipt');
$outsideRefund($s, 're_after_win', 2000);
$a = $status($i);
check($a['state'] === 'refunded' && $a['refund_id'] === 're_after_win' && count($s->posts) === 1 && !credits()
    && count(payments()) === 1 && $net() === 0.0,
    'After a won dispute, one Stripe refund of the whole receipt completes the refused return');

// A refund does not itself forgive a live charge. Native manual actions cannot alter owned receipts.
[$i, $s] = $setup(10000, 100); $deliver($s);
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:waive', 3000);
$payment = InvoiceTransaction::where('transaction_id', 'pi_return')->sole();
check($i->fresh()->remaining === 30.0 && $i->fresh()->status === 'paid' && !$gateway->supportsRefunds(),
    'Cash refund leaves live debt and native gateway refund disabled');
rejects(fn () => ExtensionHelper::refundLocally($payment, 1), 'HTTP 403');
try { ExtensionHelper::refund($payment, 1); throw new LogicException('Gateway refund accepted'); }
catch (RuntimeException) { check($refunded() === 30.0 && count($s->posts) === 1, 'Native gateway refund fails without changing the receipt'); }
$permissions = $staffRole->permissions;
$staffRole->update(['permissions' => [...$permissions, 'admin.invoice_transactions.update', 'admin.invoice_transactions.delete']]);
$panel = Filament\Facades\Filament::getCurrentPanel();
Filament\Facades\Filament::setCurrentPanel('admin');
$other = ExtensionHelper::addPayment(nativeInvoice(812, 1), null, 1, null, 'manual');
$gate = Illuminate\Support\Facades\Gate::forUser($staff->fresh());
check($gate->allows('update', $other) && $gate->allows('delete', $other)
    && $gate->denies('update', $payment), 'Unmanaged invoices retain native transaction authorization');
Filament\Facades\Filament::setCurrentPanel($panel);
$staffRole->update(['permissions' => $permissions]);
$note = ['type' => 'credit', 'amount' => -30];
$calls = count($GLOBALS['stripeCalls']);
try { $gateway->pay($i, 30); throw new LogicException('Paid invoice was chargeable'); }
catch (App\Exceptions\DisplayException) { check(count($GLOBALS['stripeCalls']) === $calls, 'Positive paid balance cannot start another payment'); }
$waiver = $i->adjustmentNotes()->create($note);
check($i->fresh()->total === 70.0 && $i->fresh()->remaining === 0.0 && $refunded() === 30.0 && $i->adjustmentNotes()->count() === 1,
    'One waiver and one confirmed refund close the live share without duplicating debt or cash');
$waiver->update(['status' => 'voided']);
$waiver->delete();
check($i->fresh()->total === 100.0 && $refunded() === 30.0, 'Native note changes do not change the cash record');

[$i, $s] = $setup(4000, 100); $deliver($s); $outsideRefund($s, 're_partial', 1000);
invoke($gateway, 'withPaymentLock', $i, fn ($user, $current) => $current->adjustmentNotes()->create(['type' => 'credit', 'amount' => -15]));
$balance = invoke($gateway, 'withPaymentLock', $i, fn ($user, $current) => invoke($gateway, 'paymentBalance', $current));
check($i->fresh()->remaining === 55.0 && $balance === 5500 && $i->fresh()->status === 'pending',
    'Checkout quotes current native bill less note and net receipt');

// A cancellation waives the bill once, while confirmed outside return clears just its partial deposit.
[$i, $s] = $setup(4000, 100); $deliver($s);
$i->refresh()->update(['status' => 'cancelled']);
$outsideRefund($s, 're_deposit', 4000);
check($i->fresh()->total === 0.0 && $i->fresh()->remaining === 0.0 && $refunded() === 40.0
    && count(payments()) === 1 && $i->adjustmentNotes()->count() === 1, 'Cancelled deposit refund clears native balance without a second credit note');

// Reversal evidence ends only a caller allocation that has never been sent.
foreach (['lost', 'won', 'open', 'foreign'] as $reversal) {
    foreach ([false, true] as $sent) {
        [$i, $s] = $setup(2000, 20); $deliver($s);
        $key = 'domains:void';
        if ($sent) {
            $s->drop = true;
            $gateway->allocateReceiptReturn($i, 'pi_return', $key, 2000);
            $marker = $status($i, $key)['sent_at'];
            check($marker !== null, 'An uncertain send has a committed marker');
        }
        if ($reversal === 'foreign') {
            $s->refunds['external'] = (object) ['id' => 're_external', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100, 'status' => 'succeeded'];
            $event = eventRequest($s->refunds['external'], type: 'refund.created');
        } else {
            $s->dispute = (object) ['id' => 'dp_return', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100,
                'status' => $reversal === 'open' ? 'needs_response' : $reversal];
            $s->intent->latest_charge->disputed = true;
            $event = eventRequest($s->dispute, type: 'charge.dispute.updated');
        }
        $a = $gateway->allocateReceiptReturn($i, 'pi_return', $key, 2000);
        check($a['state'] === ($reversal === 'foreign' && !$sent ? 'void' : 'review') && ($returns()['pi_return:' . $key]['due_at'] === null) === ($a['state'] === 'void')
            && count($gateway->receiptReversals($i, 'pi_return')) === (int) ($reversal === 'foreign') && count($s->posts) === (int) $sent && !credits(),
            'Remote-only ' . $reversal . ' holds the reservation until it is recorded; a refund list records a foreign refund like its webhook');
        $gateway->webhook($event);
        if (in_array($reversal, ['lost', 'open'], true)) $s->intent->latest_charge->disputed = false;
        $gateway->retryReceiptReturns();
        $a = $status($i, $key);
        $observations = $gateway->receiptReversals($i, 'pi_return');
        check(count($observations) === 1 && $observations[0]['status'] === ($reversal === 'foreign' ? 'refunded' : $reversal)
            && $observations[0]['amount_minor'] === 100, 'The caller sees the recorded reversal when reading the return outcome');
        check($a['state'] === ($sent ? 'review' : 'void') && $a['sent_at'] === ($sent ? $marker : null)
            && count($s->posts) === (int) $sent && !credits() && count(payments()) === ($reversal === 'lost' ? 2 : 1), 'Reversal ' . $reversal . ' voids only an unsent caller allocation');
        if ($sent) continue;
        $calls = count($GLOBALS['stripeCalls']);
        $gateway->retryReceiptReturns();
        check($gateway->allocateReceiptReturn($i, 'pi_return', $key, 2000) === $a && count($GLOBALS['stripeCalls']) === $calls
            && $returns()['pi_return:' . $key]['due_at'] === null, 'Void is terminal across sweep, status and same-key allocation');
        $replacement = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:replacement', 2000);
        check($replacement['state'] === 'void' && !$s->posts && !credits(), 'Void releases the full reserved capacity without moving money');
    }
}

// A recorded reversal is not proof of a different, as-yet-unrecorded reversal.
[$i, $s] = $setup(2000, 20); $deliver($s);
foreach (['first', 'second'] as $suffix) {
    $s->refunds[$suffix] = (object) ['id' => 're_' . $suffix, 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100, 'status' => 'succeeded'];
}
$gateway->webhook(eventRequest($s->refunds['first'], type: 'refund.created'));
$s->intent->latest_charge->disputed = true;
$s->dispute = (object) ['id' => 'dp_return', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100, 'status' => 'needs_response'];
$key = 'domains:multiple-reversals';
$a = $gateway->allocateReceiptReturn($i, 'pi_return', $key, 2000);
check($a['state'] === 'review' && $returns()['pi_return:' . $key]['due_at'] !== null && !$s->posts && !credits()
    && count($gateway->receiptReversals($i, 'pi_return')) === 2, 'Recorded refunds, one recorded from the refund list, cannot stand in for an unrecorded dispute');
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
$gateway->retryReceiptReturns();
check($status($i, $key)['state'] === 'void' && count($gateway->receiptReversals($i, 'pi_return')) === 3 && !$s->posts && !credits(),
    'Void leaves all the recorded reversals visible to the caller');

// A sibling finishes while the first worker is reading Stripe, after its snapshot was taken.
[$i, $s] = $setup(2000, 20); $deliver($s);
$normal = $GLOBALS['stripeHandler']; $interleaved = false;
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($normal, $gateway, $i, &$interleaved) {
    if (!$interleaved && $verb === 'get' && $path === '/refunds') {
        $interleaved = true;
        $sibling = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:sibling', 1000);
        check($sibling['state'] === 'refunded', 'Sibling refund commits before the first worker lists refunds');
    }
    return $normal($verb, $path, $data, $request);
};
$a = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:first', 1000);
$GLOBALS['stripeHandler'] = $normal;
check($interleaved && $a['state'] === 'refunded' && count($s->posts) === 2 && !credits()
    && !$gateway->receiptReversals($i, 'pi_return'), 'Locked current ownership permits both legitimate sibling returns');

[$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
// Deliberately corrupt the binding outside database constraints to exercise recovery.
Schema::withoutForeignKeyConstraints(fn () => DB::table('invoices')->where('id', $i->id)->update(['currency_code' => 'EUR'])); $i->refresh();
current($s->refunds)->status = 'failed'; $gateway->retryReceiptReturns();
check($status($i)['state'] === 'review' && !credits() && count(payments()) === 1,
    'A changed native currency cannot credit or adjust the wrong currency');

[$i, $s] = $setup();
$normal = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = fn ($verb, $path, $data, $request) => $path === '/refunds' ? (object) ['data' => [], 'has_more' => true] : $normal($verb, $path, $data, $request);
$deliver($s);
check($status($i)['state'] === 'review' && $status($i)['sent_at'] === null && !$s->posts && !credits(),
    'Incomplete history cannot start the replay timer, send money or create credit');
$GLOBALS['stripeHandler'] = $normal; $gateway->retryReceiptReturns();
check($status($i)['state'] === 'refunded' && count($s->posts) === 1, 'Restoring readable history automatically returns the reserved excess');

[$i, $s] = $setup(); $inboxDown(); $deliver($s); $inboxUp();
$gateway->retryReceiptReturns();
$gateway->retryChargeAttempts();
check($status($i)['state'] === 'refunded' && count($s->posts) === 1 && count(notices()) === 1,
    'Notification failure retries the notice without repeating the completed return');

[$i, $s] = $setup(); $s->status = 'failed'; $inboxDown(); $deliver($s); $inboxUp();
// The invoice row is unavailable to the sweep, then restored with the same identity.
$invoiceRow = (array) DB::table('invoices')->where('id', $i->id)->first();
Schema::disableForeignKeyConstraints(); DB::table('invoices')->where('id', $i->id)->delete();
$gateway->retryReceiptReturns();
$held = $returns()['pi_return:excess'];
DB::table('invoices')->insert($invoiceRow); Schema::enableForeignKeyConstraints();
$deliver($s); $gateway->retryReceiptReturns(); $gateway->retryChargeAttempts();
check(credits()['7:usd'] === 10.0 && $held['state'] === 'credited' && $held['due_at'] === null
    && $status($i)['state'] === 'credited' && count($s->posts) === 1 && count(notices()) === 2,
    'An unavailable invoice cannot erase completed credit or add it twice when its binding is restored');
$staffNotices = array_values(array_filter(notices(), fn ($notice) => $notice['user_id'] === 99));
check(count($staffNotices) === 1 && $staffNotices[0]['url'] === invoke($gateway, 'adminInvoiceUrl', $i)
    && !str_contains($staffNotices[0]['body'], $s->intent->id),
    'A definite failure alerts invoice staff once without exposing the payment ID in the bell');

foreach (['succeeded', 'failed'] as $later) {
    [$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
    current($s->refunds)->status = $later; $inboxDown();
    $gateway->retryReceiptReturns(); $inboxUp();
    $gateway->retryReceiptReturns();
    $gateway->retryChargeAttempts();
    $sent = array_values(array_filter(notices(), fn ($notice) => $notice['user_id'] === $i->user_id));
    check(count($sent) === 2 && str_contains(end($sent)['body'], $later === 'failed' ? 'account credit' : 'original payment method'),
        'A pending notice cannot hide a completion notice after settlement crashes; sweep alone recovers it');
}

[$i, $s] = $setup(); $deliver($s);
check(!array_filter($owner->properties()->pluck('key')->all(), fn ($key) => str_starts_with($key, 'ae_stripe_receipt_')),
    'Native customer profile properties contain no receipt history or return reasons');
$firstKey = $status($i)['key']; current($s->refunds)->status = 'failed';
$failed = clone current($s->refunds);
$gateway->webhook(eventRequest($failed, type: 'refund.failed'));
$gateway->webhook(eventRequest($failed, type: 'refund.failed'));
$gateway->webhook(eventRequest($failed, type: 'refund.updated'));
$a = $status($i);
check($a['state'] === 'credited' && $a['key'] === $firstKey && credits()['7:usd'] === 10.0
    && count($s->posts) === 1 && count(payments()) === 2 && count(notices()) === 3,
    'An already-notified successful refund can later fail and become credit once, with the same adjustment');
check(payments()['810:' . $firstKey]['is_credit_transaction'] && $refunded() === 0.0 && $i->fresh()->remaining === 0.0, 'Credit fallback posts a keyed credit transfer');
$owner->properties()->updateOrCreate(['key' => 'ae_stripe_receipt_pi_return'], ['value' => json_encode(['allocations' => ['excess' => ['state' => 'pending']]])]);
$gateway->retryReceiptReturns(); $deliver($s);
check(credits()['7:usd'] === 10.0 && count($s->posts) === 1,
    'A stale stock-admin property write cannot overwrite the authoritative credit-once row');
$owner->properties()->where('key', 'ae_stripe_receipt_pi_return')->delete();
$cash = fn () => (float) DB::table('invoice_transactions')->where('status', 'succeeded')->where('is_credit_transaction', false)->selectRaw('SUM(amount - refunded_amount) as cash')->value('cash');
check($cash() === 20.0, 'Credit fallback preserves all cash received in native revenue');
$next = nativeInvoice(811, 10);
DB::transaction(fn () => ExtensionHelper::addPayment($next, null, 10.0, null, 'credit_spend', isCreditTransaction: true));
check($cash() === 20.0, 'Later account-credit spending does not double-count cash revenue');

[$i, $s] = $setup(); $deliver($s);
check($refunded() === 10.0 && count(payments()) === 1 && $cash() === 10.0, 'A cash refund is recorded on the original receipt and lowers cash revenue');
current($s->refunds)->status = 'failed'; current($s->refunds)->failure_reason = 'charge_for_pending_refund_disputed';
$gateway->webhook(eventRequest(current($s->refunds), type: 'refund.failed'));
$gateway->retryReceiptReturns();
check($status($i)['state'] === 'review' && !credits() && count(payments()) === 1 && $refunded() === 0.0,
    'A later disputed refund is held and surfaced without credit or a second adjustment');

[$i, $s] = $setup(); $i->update(['status' => 'cancelled']); $s->status = 'pending';
$before = $activations;
$deliver($s); $i->update(['status' => 'pending']); $deliver($s);
check(count(payments()) === 1 && $refunded() === 0.0 && $i->refresh()->status === 'pending' && $activations === $before,
    'Reopening an invoice cannot spend a closed receipt already reserved for a whole return');
current($s->refunds)->status = 'succeeded'; $gateway->retryReceiptReturns(); $deliver($s);
check($status($i)['state'] === 'refunded' && count($s->posts) === 1 && count(payments()) === 1
    && $net() === 0.0 && $i->refresh()->status === 'pending'
    && $activations === $before, 'A reopened invoice retains one whole return without paid processing');

foreach (['succeeded', 'failed'] as $outcome) {
    [$i, $s] = $setup(); $i->update(['status' => 'cancelled']); $s->status = 'pending';
    $before = $activations;
    $deliver($s); $deliver($s);
    check($status($i)['amount_minor'] === 2000 && $status($i)['state'] === 'pending' && count(payments()) === 1 && $refunded() === 0.0
        && !credits() && $i->refresh()->status === 'cancelled', 'Closed-invoice gross receipt is recorded while its full return is pending');
    current($s->refunds)->status = $outcome; $gateway->retryReceiptReturns(); $deliver($s); $gateway->retryChargeAttempts();
    check($status($i)['state'] === ($outcome === 'failed' ? 'credited' : 'refunded') && $net() === 0.0 && $i->fresh()->remaining === 0.0
        && count(payments()) === ($outcome === 'failed' ? 2 : 1) && count($s->posts) === 1 && $i->refresh()->status === 'cancelled'
        && $activations === $before, 'Whole closed-invoice receipt returns once without native paid events, activation or Domains late-money funding');
    check($outcome === 'failed' ? credits()['7:usd'] === 20.0 : !credits(), 'Closed receipt fallback credits only a proved failed refund');
}

foreach ([401, 503] as $outageStatus) {
    [$i, $s] = $setup(); $normal = $GLOBALS['stripeHandler'];
    $customerNotices = fn () => array_filter(notices(), fn ($n) => $n['user_id'] === $i->user_id);
    $GLOBALS['stripeHandler'] = fn ($verb, $path, $data, $request) => $path === '/refunds'
        ? throw new StripeFixtureError($outageStatus) : $normal($verb, $path, $data, $request);
    $deliver($s);
    $a = $status($i);
    check($a['state'] === 'review' && $returns()['pi_return:excess']['due_at'] !== null && !$customerNotices()
        && count(audits()) === 1 && count(notices()) === 1 && notices()[0]['user_id'] === 99,
        'HTTP ' . $outageStatus . ': a Stripe access outage records the return audit and staff alert without a customer attention notice');
    $GLOBALS['stripeHandler'] = $normal; $s->intent->customer = 'cus_other'; // Access returns, but verification still holds the same review reason.
    $gateway->retryReceiptReturns(); $gateway->retryReceiptReturns();
    check($status($i)['state'] === 'review' && $status($i)['reason'] === $a['reason'] && count($customerNotices()) === 1,
        'A staff-only outage notice cannot suppress the customer notice when access returns with the same review state');
    $s->intent->customer = 'cus_owner'; $gateway->retryReceiptReturns(); $gateway->retryReceiptReturns();
    check($status($i)['state'] === 'refunded' && count($customerNotices()) === 2,
        'A later return state change sends its customer completion notice exactly once');
}

foreach ([new ConnectionException('Offline'), new StripeFixtureError(401), new StripeFixtureError(403)] as $outage) {
    [$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
    $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:outage', 1000);
    $setReturn('pi_return:excess', ['due_at' => 1]);
    $setReturn('pi_return:domains:outage', ['due_at' => 2]);
    $calls = 0; $GLOBALS['stripeHandler'] = function () use (&$calls, $outage) { ++$calls; throw $outage; };
    $gateway->retryReceiptReturns();
    check($calls === 1 && $returns()['pi_return:domains:outage']['due_at'] === 2,
        'Receipt sweep stops its indexed due batch after the first connection or authentication failure');
}

foreach ([['jpy', 20, 10, 10], ['ugx', 2000, 10, 1000]] as [$currency, $received, $total, $excess]) {
    [$i, $s] = $setup($received, $total, $currency); $deliver($s);
    check($status($i)['state'] === 'refunded' && $s->posts[0][1]['amount'] === $excess, 'Return amount uses Stripe minor units for ' . $currency);
}

foreach ([['usd', 1050, 10, '0.50 USD'], ['usd', 2000, 10, '10.00 USD'], ['jpy', 20, 10, '10 JPY'],
    ['isk', 2000, 10, '10 ISK'], ['ugx', 2000, 10, '10 UGX']] as [$currency, $received, $total, $display]) {
    [$i, $s] = $setup($received, $total, $currency); $deliver($s);
    check(str_contains(notices()[0]['body'], 'A payment of ' . $display . ' has been returned'),
        'Refund notice uses currency display precision for ' . $display);
}

[$i, $s] = $setup(2000, 20); $deliver($s);
DB::table('ae_stripe_receipts')->delete(); // A native payment with no AE Stripe receipt yet.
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
check(!$returns(), 'An unproved historical receipt leaves no allocation');
$prepared = $gateway->prepareReceiptReturn($i, 'pi_return');
rejects(fn () => $underCallerLocks(fn ($current) => $gateway->allocateReceiptReturn($current, 'pi_return', 'domains:old:1', 2001, $prepared)), 'HTTP 409');
check(!$returns(), 'Excess demand leaves no historical receipt allocation');
$underCallerLocks(function ($current) use ($gateway, $s, $prepared) {
    $a = $gateway->allocateReceiptReturn($current, 'pi_return', 'domains:old:1', 500, $prepared);
    check($a['state'] === 'reserved' && !$s->posts, 'Nested Domains transaction reserves before external I/O');
});
check($status($i, 'domains:old:1')['state'] === 'refunded' && count($s->posts) === 1, 'A verified pre-upgrade receipt is adopted and refunded after the caller commits');
try {
    $underCallerLocks(function ($current) use ($gateway) {
        $gateway->allocateReceiptReturn($current, 'pi_return', 'domains:rollback', 500);
        throw new RuntimeException('Caller rolled back');
    });
} catch (RuntimeException $e) { check($e->getMessage() === 'Caller rolled back', 'Domains caller controls its transaction'); }
check($status($i, 'domains:rollback') === null && count($s->posts) === 1, 'A rolled-back caller reservation cannot send a refund');

// Customer completion mail uses a durable recipient entry and a real after-commit database queue.
config(['settings.mail_disable' => false, 'queue.default' => 'database',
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
[$i, $s] = $setup(2000, 20); $deliver($s);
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
    $mail->hasTo($owner->email) && str_contains($mail->mail['body'], '20.00 USD')
    && str_contains($mail->mail['body'], 'original payment method')
    && str_contains($mail->mail['body'], e(route('invoices.show', $i))))->count() === 1
    && $mailRows()->where('state', 'sent')->count() === 1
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
$gateway->webhook(eventRequest(clone current($s->refunds), type: 'refund.updated'));
check($status($i)['state'] === 'review', 'A replay during an outage retains the temporary review state');
$GLOBALS['stripeHandler'] = $normal;
$gateway->retryReceiptReturns(); $drainReturnMail();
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
// New staff instructions within one state are delivered once without repeating customer notices or mail.
if (!getenv('PAY_OUTBOX_CASE') || getenv('PAY_OUTBOX_CASE') === 'reason') {
    [$i, $s] = $setup(); $s->status = 'pending'; $deliver($s);
    $baseline = count(notices());
    current($s->refunds)->status = 'requires_action';
    $gateway->retryReceiptReturns(); $gateway->retryReceiptReturns();
    $sent = array_slice(notices(), $baseline);
    check(array_column($sent, 'user_id') === [99],
        'Changed same-state return instructions reach staff once per detail without repeating the customer notice');
    check(count($s->posts) === 1 && !credits() && $status($i)['state'] === 'pending',
        'Instruction notices cannot change the return money or state');
}

// A failed bell delivery and an accepted mail job must both recheck the invoice owner on retry.
if (!getenv('PAY_OUTBOX_CASE') || getenv('PAY_OUTBOX_CASE') === 'recipient') {
    foreach (['return', 'refusal', 'legacy'] as $case) {
        Illuminate\Support\Facades\Mail::fake(); DB::table('email_logs')->delete();
        [$i, $s] = $setup(); $inboxDown();
        if ($case === 'return') $deliver($s);
        else {
            $audit = invoke($gateway, 'withPaymentLock', $i, fn () => Audit::create([
                'event' => 'ae_stripe_payment_refused', 'auditable_type' => $i->getMorphClass(), 'auditable_id' => $i->id,
                'old_values' => [], 'new_values' => ['notice_sent' => false, 'notice_source' => 'ownership-' . $case,
                    'notices' => [['user_id' => 7, 'title' => 'Payment not completed', 'body' => 'Fixture', 'url' => route('invoices.show', $i)]]]]));
            if ($case === 'legacy') $gateway->backfillPaymentNotices();
            else DB::transaction(fn () => invoke($gateway, 'queuePaymentNotices', $audit, $audit->new_values['notices']));
        }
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
