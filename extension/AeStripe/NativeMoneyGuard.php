<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Paymenter\Extensions\Gateways\AeStripe\Payments\Settlement;

use App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager;
use App\Admin\Resources\InvoiceResource\Pages\{EditInvoice, ViewInvoice};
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
use Illuminate\Auth\Access\Response;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{DB, Event, Gate};

final class NativeMoneyGuard
{
    private const INVOICE = 'An invoice with a Stripe payment cannot be deleted. Its customer and currency cannot change. To correct it, waive it with a credit note and issue a new invoice.';
    private const USER = 'A customer with Stripe payments cannot be deleted. Their payment history must stay.';
    private const CURRENCY = 'Stripe payments use this currency, so it cannot be deleted. Stop using it for new invoices instead.';
    public const STALE = 'The invoice status changed while you were editing. Refresh the page and try again.';
    private const REFUND = 'Use Refund on the AE Stripe payment if available. Otherwise, ask billing staff to review the payment.';
    private const TRANSACTION = 'AE Stripe payments cannot be changed here. ' . self::REFUND . ' Use a credit note only to change the bill.';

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

    public static function boot(): void
    {
        // The native listener is resolved by Laravel for all four payment/note events.
        app()->bind(InvoiceSettlementListener::class, self::$settlementFactory = fn () => new class extends InvoiceSettlementListener {
            public function handle($event): void
            {
                $record = $event->adjustmentNote ?? $event->invoiceTransaction;
                // AE's signed rows are return or reversal projections, not received payments.
                // Never let settlement from their native events roll back the observation.
                if ($record instanceof InvoiceTransaction && $record->amount < 0 && $record->gateway?->extension === 'AeStripe') {
                    Settlement::release($record->invoice);
                    return;
                }
                DB::transaction(function () use ($event, $record) {
                    $current = NativeMoneyGuard::lockedInvoice($record->invoice_id);
                    if (in_array($current->status, [Invoice::STATUS_PAID, Invoice::STATUS_CANCELLED], true)
                        || !Settlement::funded($current)) return;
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
        Invoice::updating(self::$invoiceUpdating = function (Invoice $invoice) {
            if (!$invoice->isDirty('status') || !DB::transactionLevel()
                || $invoice->status !== Invoice::STATUS_PAID && $invoice->getRawOriginal('status') !== Invoice::STATUS_CANCELLED) return;
            $current = self::lockedInvoice($invoice->id);
            $message = null;
            if ($current->status === Invoice::STATUS_CANCELLED && $invoice->status !== Invoice::STATUS_CANCELLED && $current->total <= 0) {
                $message = 'This cancelled invoice owes nothing, so it cannot reopen. Edit its credit note or issue a new invoice.';
            } elseif ($current->status !== Invoice::STATUS_PAID && $invoice->status === Invoice::STATUS_PAID
                && !Settlement::funded($current)) {
                $message = 'Payments could not be verified to cover this invoice. Check Refunds and disputes and Stripe before you record a payment or a credit note.';
            }
            if ($message) self::refuseStatus($message);
        });
        // A page asks this for every payment it lists, so it reads the gateways once. Each write asks owns() again.
        $gateways = new \WeakMap;
        $listed = function (InvoiceTransaction $transaction) use ($gateways): bool {
            if (!$page = \Livewire\Livewire::current()) return self::owns($transaction);
            $gateways[$page] ??= Gateway::withTrashed()->where('extension', 'AeStripe')->pluck('id');
            return $gateways[$page]->intersect(self::gatewayIds($transaction))->isNotEmpty();
        };
        Gate::before(function ($user, string $ability, array $arguments) use ($listed) {
            $record = $arguments[0] ?? null;
            // Native Refund uses the update policy.
            if (in_array($ability, ['update', 'delete'], true) && $record instanceof InvoiceTransaction && $listed($record)) return $user->hasPermission('admin.invoice_transactions.' . $ability) ? Response::deny(self::TRANSACTION) : false;
            if ($ability === 'delete' && $record instanceof Invoice && self::hasReceipt($record->id)) return $user->hasPermission('admin.invoices.delete') ? Response::deny(self::INVOICE) : false;
            if ($ability === 'delete' && $record instanceof User && self::hasReceipt($record->id, 'user_id')) return $user->hasPermission('admin.users.delete') ? Response::deny(self::USER) : false;
            return null;
        });
        $writeGuard = function (InvoiceTransaction $transaction) {
            // Native credit payment debits the account before recording its payment in the same transaction.
            if (!$transaction->exists && !$transaction->gateway_id && !$transaction->transaction_id
                && $transaction->is_credit_transaction && $transaction->amount <= 0) {
                throw new \App\Exceptions\DisplayException('There is no amount to pay with credit. Refresh the page.');
            }
            if (!self::owns($transaction)) return;
            abort_if($transaction->isDirty('refunded_amount') && ($transaction->exists || (float) $transaction->refunded_amount !== 0.0), 403, self::TRANSACTION);
            abort_unless($transaction->invoice && ExtensionLocks::holdsUser($transaction->invoice->user_id), 403, self::TRANSACTION);
        };
        Event::listen(['eloquent.updating: ' . InvoiceTransaction::class, 'eloquent.creating: ' . InvoiceTransaction::class], $writeGuard);
        Event::listen('eloquent.deleting: ' . InvoiceTransaction::class,
            fn (InvoiceTransaction $transaction) => abort_if(self::owns($transaction), 403, self::TRANSACTION));

        // Filament sets validated action data before dispatching ActionCalling, before the native gateway send.
        Event::listen(ActionCalling::class, function (Action $action) {
            if ($action->getName() === 'refund' && $action->getLivewire() instanceof TransactionsRelationManager
                && !empty($action->getData()['refund_via_gateway'])) {
                $payment = $action->getRecord();
                $message = $payment instanceof InvoiceTransaction && self::owns($payment) ? self::REFUND
                    : 'This action cannot send refunds. Ask billing staff to verify the refund before recording it here.';
                Notification::make()->title('Refund not sent')->body($message)->danger()->send();
                $action->halt(true);
            }
            if ($action instanceof DeleteBulkAction && in_array($model = $action->getModel(), [Currency::class, InvoiceTransaction::class], true)) {
                $records = $action->getLivewire()->getSelectedTableRecords();
                $action->failureNotification(fn (Notification $notification) => $records->contains(
                    fn ($record) => $model === Currency::class ? self::hasReceipt($record->code, 'currency_code') : self::owns($record)
                ) ? $notification->body($notification->getBody() . '<p>' . e($model === Currency::class ? self::CURRENCY : self::TRANSACTION) . '</p>') : $notification);
            }
        });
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
                $message = $page->getMountedAction()?->getName() === 'create' ? 'Manual payments cannot use AE Stripe. Check Transactions first in case Stripe already recorded it. Then save it with another gateway.' : self::TRANSACTION;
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
        if (($page = \Livewire\Livewire::current()) instanceof EditInvoice || $page instanceof ViewInvoice) {
            Notification::make()->title('Change refused')->body($message)->danger()->send();
            throw (new \Filament\Support\Exceptions\Halt)->rollBackDatabaseTransaction();
        }
        abort(409, $message);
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
        return Gateway::withTrashed()->whereIn('id', self::gatewayIds($transaction))->where('extension', 'AeStripe')->exists();
    }

    /** The gateway the payment names now and the one it was saved with. */
    private static function gatewayIds(InvoiceTransaction $transaction): array
    {
        return array_filter([$transaction->gateway_id, $transaction->getRawOriginal('gateway_id')]);
    }

    private static function hasReceipt(int|string $value, string $column = 'invoice_id'): bool
    {
        return DB::table('ae_stripe_receipts')->where($column, $value)->exists();
    }
}
