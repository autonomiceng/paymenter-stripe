<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;

use App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager;
use App\Admin\Resources\InvoiceResource\Pages\EditInvoice;
use App\Admin\Resources\CurrencyResource\Pages\EditCurrency;
use App\Admin\Resources\UserResource\Pages\EditUser;
use App\Models\{Currency, Gateway, Invoice, InvoiceTransaction, User};
use App\Http\Controllers\Api\Admin\InvoiceController;
use App\Http\Requests\Api\Admin\Invoices\UpdateInvoiceRequest;
use App\Events\AdjustmentNote\{Created as AdjustmentNoteCreated, Updated as AdjustmentNoteUpdated};
use App\Events\InvoiceTransaction\{Created as TransactionCreated, Updated as TransactionUpdated};
use App\Listeners\InvoiceSettlementListener;
use Filament\Facades\Filament;
use Filament\Actions\{Action, DeleteBulkAction};
use Filament\Actions\Events\ActionCalling;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{DB, Event, Gate};

final class NativeMoneyGuard
{
    private const INVOICE = 'This invoice has AE Stripe payments. Its customer and currency cannot change and it cannot be deleted. To correct the bill, use a credit note to waive it and issue a new invoice.';
    private const USER = 'This customer has AE Stripe payments and cannot be deleted. Keep the account for payment history.';
    private const CURRENCY = 'This currency cannot be deleted because AE Stripe payments use it. Keep it for payment history and refunds; use another currency for new invoices.';
    public const STALE = 'The invoice status changed while you were editing. Refresh the invoice and review its payments before saving again.';
    private const TRANSACTION = 'AE Stripe payments cannot be edited, deleted or refunded here; the panel has no refund action for them yet. Correct invoices with credit notes.';

    private static ?\Closure $settlementFactory = null;
    private static ?\Closure $invoiceUpdating = null;

    /** Check the native listener's event registrations, its resolved class and the exact registered model hook. */
    public static function settlementGuardActive(): bool
    {
        if (!self::$settlementFactory || !self::$invoiceUpdating || !app()->bound(InvoiceSettlementListener::class)) return false;
        // A stale event cache can leave the binding in place while native settlement no longer listens.
        $listeners = Event::getRawListeners();
        foreach ([AdjustmentNoteCreated::class, AdjustmentNoteUpdated::class, TransactionCreated::class, TransactionUpdated::class] as $event) {
            $named = array_filter($listeners[$event] ?? [], fn ($listener) => is_string($listener)
                && strtok($listener, '@') === InvoiceSettlementListener::class);
            if (!$named) return false;
        }
        $hooks = Invoice::getEventDispatcher()?->getRawListeners()['eloquent.updating: ' . Invoice::class] ?? [];
        if (!in_array(self::$invoiceUpdating, $hooks, true)) return false;
        try {
            return get_class(app(InvoiceSettlementListener::class)) === get_class((self::$settlementFactory)());
        } catch (\Throwable) {
            return false;
        }
    }

    public static function boot(AeStripe $gateway, \Closure $deferSettlement): void
    {
        // The native listener is resolved by Laravel for all four payment/note events.
        app()->bind(InvoiceSettlementListener::class, self::$settlementFactory = fn () => new class($gateway, $deferSettlement) extends InvoiceSettlementListener {
            public function __construct(private AeStripe $gateway, private \Closure $deferSettlement) {}
            public function handle($event): void
            {
                $record = $event->adjustmentNote ?? $event->invoiceTransaction;
                // AE's signed rows are return or reversal projections, not received payments.
                // Never let settlement from their native events roll back the observation.
                if ($record instanceof InvoiceTransaction && $record->amount < 0 && $record->gateway?->extension === 'AeStripe') {
                    ($this->deferSettlement)($record->invoice);
                    return;
                }
                DB::transaction(function () use ($event, $record) {
                    $current = NativeMoneyGuard::lockedInvoice($record->invoice_id);
                    if (in_array($current->status, [Invoice::STATUS_PAID, Invoice::STATUS_CANCELLED], true)
                        || !NativeMoneyGuard::funded($this->gateway, $current)) return;
                    $record->setRelation('invoice', $current);
                    parent::handle($event);
                });
            }
        });
        // Native EditRecord and the invoice API otherwise save in autocommit.
        Filament::getPanel('admin')?->databaseTransactions(fn () => \Livewire\Livewire::current() instanceof EditInvoice);
        app()->bind(InvoiceController::class, fn () => new class extends InvoiceController {
            public function update(UpdateInvoiceRequest $request, Invoice $invoice)
            {
                return DB::transaction(function () use ($request, $invoice) {
                    $current = NativeMoneyGuard::lockedInvoice($invoice->id);
                    abort_if($current->status !== $invoice->status
                        && ($request->validated()['status'] ?? $current->status) !== $current->status, 409, NativeMoneyGuard::STALE);
                    return parent::update($request, $current);
                });
            }
        });
        Invoice::updating(self::$invoiceUpdating = function (Invoice $invoice) use ($gateway) {
            if (!$invoice->isDirty('status') || !DB::transactionLevel()
                || $invoice->status !== Invoice::STATUS_PAID && $invoice->getRawOriginal('status') !== Invoice::STATUS_CANCELLED) return;
            $current = self::lockedInvoice($invoice->id);
            $message = null;
            if ($current->status === Invoice::STATUS_CANCELLED && $invoice->status !== Invoice::STATUS_CANCELLED && $current->total <= 0) {
                $message = 'This cancelled invoice has no debt. Correct its cancellation note while it is cancelled, or issue a new invoice.';
            } elseif ($current->status !== Invoice::STATUS_PAID && $invoice->status === Invoice::STATUS_PAID
                && !self::funded($gateway, $current)) {
                $message = 'Available payments could not be verified to cover this invoice. Review its refunds and disputes, then record any remaining payment or credit note.';
            }
            if ($message) self::refuseStatus($message);
        });
        Gate::before(function ($user, string $ability, array $arguments) {
            $record = $arguments[0] ?? null;
            // Native Refund uses the update policy.
            if (in_array($ability, ['update', 'delete'], true) && $record instanceof InvoiceTransaction && self::owns($record)) return $user->hasPermission('admin.invoice_transactions.' . $ability) ? Response::deny(self::TRANSACTION) : false;
            if ($ability === 'delete' && $record instanceof Invoice && self::hasReceipt($record->id)) return $user->hasPermission('admin.invoices.delete') ? Response::deny(self::INVOICE) : false;
            if ($ability === 'delete' && $record instanceof User && self::hasReceipt($record->id, 'user_id')) return $user->hasPermission('admin.users.delete') ? Response::deny(self::USER) : false;
            return null;
        });
        $writeGuard = function (InvoiceTransaction $transaction) {
            // Native credit payment debits the account before recording its payment in the same transaction.
            if (!$transaction->exists && !$transaction->gateway_id && !$transaction->transaction_id
                && $transaction->is_credit_transaction && $transaction->amount <= 0) {
                throw new \App\Exceptions\DisplayException('There is no positive amount to pay with credit. Refresh the invoice or contact support to check its payment history.');
            }
            if (!self::owns($transaction)) return;
            abort_if($transaction->isDirty('refunded_amount') && ($transaction->exists || (float) $transaction->refunded_amount !== 0.0), 403, self::TRANSACTION);
            abort_unless($transaction->invoice && ExtensionLocks::holds('user:' . $transaction->invoice->user_id), 403, self::TRANSACTION);
        };
        Event::listen(['eloquent.updating: ' . InvoiceTransaction::class, 'eloquent.creating: ' . InvoiceTransaction::class], $writeGuard);
        Event::listen('eloquent.deleting: ' . InvoiceTransaction::class,
            fn (InvoiceTransaction $transaction) => abort_if(self::owns($transaction), 403, self::TRANSACTION));

        // Filament sets validated action data before dispatching ActionCalling, before the native gateway send.
        Event::listen(ActionCalling::class, function (Action $action) {
            if ($action->getName() === 'refund' && $action->getLivewire() instanceof TransactionsRelationManager
                && !empty($action->getData()['refund_via_gateway'])) {
                Notification::make()->title('Refund not sent')->body('Send the refund in the provider dashboard, then record it locally.')->danger()->send();
                $action->halt(true);
            }
            if ($action instanceof DeleteBulkAction && in_array($model = $action->getModel(), [Currency::class, InvoiceTransaction::class], true)) {
                $records = $action->getLivewire()->getSelectedTableRecords();
                $action->failureNotification(fn (Notification $notification) => $records->contains(
                    fn ($record) => $model === Currency::class ? self::hasReceipt($record->code, 'currency_code') : self::owns($record)
                ) ? $notification->body($notification->getBody() . '<p>' . e($model === Currency::class ? self::CURRENCY : self::TRANSACTION) . '</p>') : $notification);
            }
        });
        \Filament\Support\Facades\FilamentView::registerRenderHook(\Filament\View\PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE, function () {
            $page = \Livewire\Livewire::current();
            $reason = ($page instanceof EditInvoice || $page instanceof EditUser) ? Gate::inspect('delete', $page->getRecord())->message() : null;
            return in_array($reason, [self::INVOICE, self::USER], true) ? '<p class="text-sm">' . e($reason) . '</p>' : '';
        });
        TextColumn::configureUsing(fn ($column) => $column->getName() === 'transaction_id' ? $column->description(fn ($record) => $record instanceof InvoiceTransaction && self::owns($record) ? self::TRANSACTION : null) : null);
        // Livewire rehydrates models from the database; retain the status the staff form was actually opened with.
        $openedStatus = new \WeakMap;
        app(\Livewire\EventBus::class)->on('hydrate', function ($page, $memo) use ($openedStatus) {
            if ($page instanceof EditInvoice) $openedStatus[$page] = $memo['aeStripeEditStatus'] ?? '';
        });
        app(\Livewire\EventBus::class)->on('dehydrate', function ($page, $context) use ($openedStatus) {
            if ($page instanceof EditInvoice) $context->addMemo('aeStripeEditStatus', $openedStatus[$page] ?? $page->getRecord()->status);
        });
        // RecordSaved is emitted before Filament commits the edit transaction.
        Event::listen(\Filament\Resources\Events\RecordSaved::class, function ($record, $data = [], $page = null) use ($openedStatus) {
            if ($page instanceof EditInvoice && $record->wasChanged('status') && ($data['status'] ?? null) === $record->status) {
                $status = $record->status;
                DB::afterCommit(function () use ($openedStatus, $page, $status) { $openedStatus[$page] = $status; });
            }
        });
        // Take the invoice lock before relationship writes, while EditRecord owns the transaction.
        Select::configureUsing(function (Select $field) use ($openedStatus) {
            if ($field->getName() !== 'status') return;
            $field->beforeStateDehydrated(function ($livewire) use ($field, $openedStatus) {
                if (!$livewire instanceof EditInvoice) return;
                $record = $livewire->getRecord();
                $current = Invoice::whereKey($record->id)->lockForUpdate()->firstOrFail();
                if (($openedStatus[$livewire] ?? '') !== $current->status && $field->getState() !== $current->status) {
                    self::refuseStatus(self::STALE);
                }
                if (((int) ($livewire->data['user_id'] ?? $current->user_id) !== (int) $current->user_id
                    || ($livewire->data['currency_code'] ?? $current->currency_code) !== $current->currency_code)
                    && DB::table('ae_stripe_receipts')->where('invoice_id', $current->id)->lockForUpdate()->first()) {
                    self::refuseStatus(self::INVOICE);
                }
                // The form's intended status is applied later, against the real current status.
                $record->status = $current->status;
                $record->syncOriginalAttribute('status');
            });
        });
        // Present database restrictions as staff refusals.
        app(\Livewire\EventBus::class)->on('exception', function ($page, $error, $stop) {
            if ($page instanceof TransactionsRelationManager && $error instanceof \Symfony\Component\HttpKernel\Exception\HttpException
                && $error->getStatusCode() === 403 && $error->getMessage() === self::TRANSACTION) {
                $message = $page->getMountedAction()?->getName() === 'create' ? 'AE Stripe cannot be assigned to manual payments. Check Transactions for a payment already saved before trying again without AE Stripe.' : self::TRANSACTION;
            } elseif ($error instanceof QueryException && ($error->errorInfo[0] ?? null) === '23000'
                && ($page instanceof EditInvoice || $page instanceof EditUser || $page instanceof EditCurrency)) {
                $record = $page->getRecord(); $detail = $error->errorInfo[2] ?? '';
                $retained = $detail === 'FOREIGN KEY constraint failed' && ($record instanceof Invoice ? self::hasReceipt($record->id) && (str_starts_with($error->getSql(), 'delete from "invoices"') || str_starts_with($error->getSql(), 'update "invoices"') && $record->isDirty(['user_id', 'currency_code']))
                    : str_starts_with($error->getSql(), 'delete from "' . $record->getTable() . '"') && self::hasReceipt($record->getKey(), $record instanceof User ? 'user_id' : 'currency_code'));
                if (!((int) ($error->errorInfo[1] ?? 0) === 1451 && str_contains($detail, 'CONSTRAINT `ae_stripe_receipts_')) && !$retained) return;
                $record->refresh();
                $message = $record instanceof Invoice ? self::INVOICE : ($record instanceof User ? self::USER : self::CURRENCY);
            } else return;
            Notification::make()->title('Change refused')->body($message)->danger()->send();
            $stop();
        });
    }

    private static function refuseStatus(string $message): never
    {
        if (\Livewire\Livewire::current() instanceof EditInvoice) {
            Notification::make()->title('Change refused')->body($message)->danger()->send();
            throw (new \Filament\Support\Exceptions\Halt)->rollBackDatabaseTransaction();
        }
        abort(409, $message);
    }

    /** Recheck under the invoice lock after a ledger update frees previously reserved money. */
    public static function settleReleasedFunding(AeStripe $gateway, Invoice $invoice): void
    {
        // The caller already holds the invoice; a closed bill has no settlement work.
        if ($invoice->status !== Invoice::STATUS_PENDING) return;
        $current = self::lockedInvoice($invoice->id);
        if ($current->status === Invoice::STATUS_PENDING && self::funded($gateway, $current)) {
            // Use the native Paid transition, including its observer and after-commit processing.
            $current->update(['status' => Invoice::STATUS_PAID]);
        }
    }

    public static function funded(AeStripe $gateway, Invoice $current): bool
    {
        if ($current->remaining > 0) return false;
        $funding = Ledger::invoiceFunding($current);
        return !$funding['invalid'] && $funding['remaining'] <= 0;
    }

    public static function lockedInvoice(int $id): Invoice
    {
        $current = Invoice::whereKey($id)->lockForUpdate()->firstOrFail();
        foreach (['items', 'adjustmentNotes', 'transactions'] as $relation) {
            $current->setRelation($relation, $current->{$relation}()->orderBy('id')->lockForUpdate()->get());
        }
        return $current;
    }

    private static function owns(InvoiceTransaction $transaction): bool
    {
        return Gateway::withTrashed()->whereIn('id', array_filter([$transaction->gateway_id, $transaction->getRawOriginal('gateway_id')]))
            ->where('extension', 'AeStripe')->exists();
    }

    private static function hasReceipt(int|string $value, string $column = 'invoice_id'): bool
    {
        return DB::table('ae_stripe_receipts')->where($column, $value)->exists();
    }
}
