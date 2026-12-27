<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt return guards on staff pages: the same native actions and keys refuse receipt-bound writes, and the
// actions staff must not use are unavailable. Loaded by tests/receipt-return-guards.php.
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;

// Staff pages use the same native actions and database keys.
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
    $invoicePage = fn () => Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
    foreach (['message-owner' => ['user_id', $staff->id], 'message-currency' => ['currency_code', 'USD']] as $case => [$field, $value]) {
        if ($guardCase && $guardCase !== $case) continue;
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
        check($after->$field === $before->$field, 'Receipt-bound invoice edit refused: ' . $field);
        check($after->items()->get()->toArray() === $items && $after->remaining === $balance
            && $after->due_at->equalTo($before->due_at), 'Refused invoice edit leaves items, balance and due date unchanged: ' . $field);
    }
    if (!$guardCase || $guardCase === 'message-invoice-delete') {
        $page = $invoicePage();
        check($page->instance()->getAction('delete')->isDisabled(), 'Receipt invoice Delete is refused');
    }
    if (!$guardCase || $guardCase === 'message-user-delete') {
        $page = Livewire\Livewire::test(App\Admin\Resources\UserResource\Pages\EditUser::class, ['record' => $owner->id]);
        check($page->instance()->getAction('delete')->isDisabled(), 'Receipt customer Delete is refused');
    }
    if (!$guardCase || $guardCase === 'message-currency-delete') {
        $page = Livewire\Livewire::test(App\Admin\Resources\CurrencyResource\Pages\EditCurrency::class, ['record' => 'EUR']);
        $page->callAction('delete');
        check((bool) App\Models\Currency::find('EUR'), 'Currency Delete retains the receipt currency');
    }
    if (!$guardCase || $guardCase === 'message-currency-bulk') {
        $page = Livewire\Livewire::test(App\Admin\Resources\CurrencyResource\Pages\ListCurrencies::class);
        $page->callTableBulkAction('delete', ['EUR']);
        check((bool) App\Models\Currency::find('EUR'), 'Bulk Delete retains the receipt currency');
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
        // Rows of AE Stripe, of the Stripe gateway its move removed, and of none.
        $removed = Gateway::create(['name' => 'Stripe', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => false]);
        $removed->delete();
        $reads = [];
        foreach ([1, 3] as $copies) {
            $first = InvoiceTransaction::max('id') + 1;
            foreach (range(1, $copies) as $_) foreach ([$nativeGateway->id, $removed->id, null] as $gatewayId) {
                DB::table('invoice_transactions')->insert(['invoice_id' => $i->id, 'gateway_id' => $gatewayId, 'amount' => 1, 'status' => 'succeeded']);
            }
            DB::flushQueryLog(); DB::enableQueryLog();
            $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceTransactions\Pages\ListInvoiceTransactions::class);
            $reads[] = count(array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], 'from "extensions"')));
            DB::disableQueryLog();
        }
        check($reads === [2, 2], 'Four and ten payments take the same gateway reads on the Transactions list');
        $refused = fn ($gatewayId) => $page->instance()->getTable()->getRecordActions()[0]->livewire($page->instance())
            ->record(InvoiceTransaction::where('id', '>=', $first)->where('gateway_id', $gatewayId)->first())->isDisabled();
        check($refused($nativeGateway->id) && !$refused($removed->id) && !$refused(null), 'Only AE Stripe payments refuse Delete on the Transactions list');
        InvoiceTransaction::where('gateway_id', $removed->id)->orWhereNull('gateway_id')->toBase()->delete();
        DB::table('extensions')->where('id', $removed->id)->delete();
    }
    if (!$guardCase || in_array($guardCase, ['message-owned-bulk', 'message-owned-create'], true)) {
        $payment = InvoiceTransaction::where('transaction_id', 'pi_return')->sole();
        $manager = fn () => Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager::class,
            ['ownerRecord' => $i, 'pageClass' => App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class]);
        if (!$guardCase || $guardCase === 'message-owned-bulk') {
            $manager()->callTableBulkAction('delete', [$payment]);
            check((bool) $payment->fresh(), 'Bulk Delete retains the owned payment');
        }
        if (!$guardCase || $guardCase === 'message-owned-create') {
            $createdPage = $manager()->callTableAction('create', null, ['gateway' => ['name' => $nativeGateway->id], 'transaction_id' => 'manual_staff', 'amount' => 1, 'fee' => 0]);
            // Paymenter saves the manual row before saving its gateway relationship. The guard must still prevent AE ownership.
            check($createdPage->instance() && !InvoiceTransaction::where('transaction_id', 'manual_staff')->where('gateway_id', $nativeGateway->id)->exists(),
                'Native Create refuses AE Stripe ownership');
        }
    }
    auth()->login($owner);
    Filament\Facades\Filament::setCurrentPanel($panel);
    $staffRole->update(['permissions' => $permissions]);
}
