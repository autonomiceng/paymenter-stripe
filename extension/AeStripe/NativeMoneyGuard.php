<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager;
use App\Admin\Resources\InvoiceResource\Pages\EditInvoice;
use App\Admin\Resources\CurrencyResource\Pages\EditCurrency;
use App\Admin\Resources\UserResource\Pages\EditUser;
use App\Models\{Currency, Gateway, Invoice, InvoiceTransaction, User};
use Filament\Actions\{Action, DeleteAction, DeleteBulkAction};
use Filament\Actions\Events\ActionCalling;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{DB, Event, Gate};

final class NativeMoneyGuard
{
    private const INVOICE = 'This invoice has AE Stripe receipts. Its customer and currency cannot change and it cannot be deleted. Return payment if needed, waive the bill with a credit note and issue a corrected invoice.';
    private const USER = 'This customer has AE Stripe receipts and cannot be deleted. Keep the account for payment history.';
    private const CURRENCY = 'AE Stripe receipts use this currency. Keep it for payment history and returns; use another currency for new invoices.';
    private const TRANSACTION = 'AE Stripe payments cannot be entered, edited, deleted or refunded here. Record manual payments without AE Stripe. Use the receipt return engine or Stripe dashboard for refunds and adjustment notes to correct the bill.';

    public static function boot(): void
    {
        Gate::before(function ($user, string $ability, array $arguments) {
            $record = $arguments[0] ?? null;
            // Native Refund uses the update policy.
            if (in_array($ability, ['update', 'delete'], true) && $record instanceof InvoiceTransaction && self::owns($record)) return $user->hasPermission('admin.invoice_transactions.' . $ability) ? Response::deny(self::TRANSACTION, 'ae-stripe') : false;
            if ($ability === 'delete' && $record instanceof Invoice && self::hasReceipt($record->id)) return $user->hasPermission('admin.invoices.delete') ? Response::deny(self::INVOICE, 'ae-stripe') : false;
            if ($ability === 'delete' && $record instanceof User && self::hasReceipt($record->id, 'user_id')) return $user->hasPermission('admin.users.delete') ? Response::deny(self::USER, 'ae-stripe') : false;
            return null;
        });
        $writeGuard = function (InvoiceTransaction $transaction) {
            if (!self::owns($transaction)) return;
            abort_if($transaction->isDirty('refunded_amount') && ($transaction->exists || (float) $transaction->refunded_amount !== 0.0), 403, self::TRANSACTION);
            abort_unless($transaction->invoice && ExtensionLocks::holds('user:' . $transaction->invoice->user_id), 403, self::TRANSACTION);
        };
        Event::listen('eloquent.updating: ' . InvoiceTransaction::class, $writeGuard);
        Event::listen('eloquent.creating: ' . InvoiceTransaction::class, $writeGuard);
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
                $action->failureNotificationBody(fn () => $records->contains(
                    fn ($record) => $model === Currency::class ? self::hasReceipt($record->code, 'currency_code') : self::owns($record)
                ) ? ($model === Currency::class ? self::CURRENCY : self::TRANSACTION) . ' For other failed deletions, contact an administrator.' : null);
            }
        });
        DeleteAction::configureUsing(fn ($action) => $action->authorizationTooltip(fn () => ($action->getRecord() instanceof Invoice || $action->getRecord() instanceof User || $action->getRecord() instanceof InvoiceTransaction) && $action->getAuthorizationResponse()->code() === 'ae-stripe'));
        TextColumn::configureUsing(function ($column) {
            if ($column->getName() === 'transaction_id') $column->description(fn ($record) => $record instanceof InvoiceTransaction && self::owns($record) ? self::TRANSACTION : null);
        });
        // Filament has rolled back the failed native save/delete before Livewire sees its exception.
        \Livewire\on('exception', function ($page, $error, $stop) {
            if ($page instanceof TransactionsRelationManager && $error instanceof \Symfony\Component\HttpKernel\Exception\HttpException
                && $error->getStatusCode() === 403 && $error->getMessage() === self::TRANSACTION) {
                $message = self::TRANSACTION;
            } elseif ($error instanceof QueryException && ($error->errorInfo[0] ?? null) === '23000'
                && ($page instanceof EditInvoice || $page instanceof EditUser || $page instanceof EditCurrency)) {
                $record = $page->getRecord();
                $detail = $error->errorInfo[2] ?? '';
                $retained = $record instanceof Invoice ? self::hasReceipt($record->id) && (str_starts_with($error->getSql(), 'delete from "invoices"') || str_starts_with($error->getSql(), 'update "invoices"') && $record->isDirty(['user_id', 'currency_code']))
                    : str_starts_with($error->getSql(), 'delete from "' . $record->getTable() . '"') && self::hasReceipt($record->getKey(), $record instanceof User ? 'user_id' : 'currency_code');
                if (!((int) ($error->errorInfo[1] ?? 0) === 1451 && str_contains($detail, 'CONSTRAINT `ae_stripe_receipts_')) && !($detail === 'FOREIGN KEY constraint failed' && $retained)) return;
                $record->refresh();
                $message = $record instanceof Invoice ? self::INVOICE : ($record instanceof User ? self::USER : self::CURRENCY);
            } else return;
            Notification::make()->title('Change refused')->body($message)->danger()->send();
            $stop();
        });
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
