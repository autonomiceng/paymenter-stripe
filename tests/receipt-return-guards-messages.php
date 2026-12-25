<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt return guards on staff pages: the same native actions and keys, with a visible reason on refusal.
// Loaded by tests/receipt-return-guards.php.
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction};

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
