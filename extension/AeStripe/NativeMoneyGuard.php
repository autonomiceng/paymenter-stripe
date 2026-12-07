<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager;
use App\Models\{Gateway, Invoice, InvoiceTransaction, User};
use Filament\Actions\Action;
use Filament\Actions\Events\ActionCalling;
use Illuminate\Support\Facades\{DB, Event, Gate};

final class NativeMoneyGuard
{
    public static function boot(): void
    {
        Gate::before(function ($user, string $ability, array $arguments) {
            $record = $arguments[0] ?? null;
            // Native Refund uses the update policy.
            if (in_array($ability, ['update', 'delete'], true) && $record instanceof InvoiceTransaction && self::owns($record)) return false;
            if ($ability === 'delete' && $record instanceof Invoice && self::hasReceipt($record->id)) return false;
            if ($ability === 'delete' && $record instanceof User && DB::table('ae_stripe_receipts')->where('user_id', $record->id)->exists()) return false;
            return null;
        });
        $writeGuard = function (InvoiceTransaction $transaction) {
            if (!self::owns($transaction)) return;
            // AE's receipt projector is the sole writer of confirmed refunds (via absolute SQL updates).
            abort_if($transaction->isDirty('refunded_amount') && ($transaction->exists || (float) $transaction->refunded_amount !== 0.0), 403);
            abort_unless($transaction->invoice && ExtensionLocks::holds('user:' . $transaction->invoice->user_id), 403);
        };
        Event::listen('eloquent.updating: ' . InvoiceTransaction::class, $writeGuard);
        Event::listen('eloquent.creating: ' . InvoiceTransaction::class, $writeGuard);
        Event::listen('eloquent.deleting: ' . InvoiceTransaction::class,
            fn (InvoiceTransaction $transaction) => abort_if(self::owns($transaction), 403));
        Event::listen('eloquent.updating: ' . Invoice::class, fn (Invoice $invoice) =>
            abort_if($invoice->isDirty(['user_id', 'currency_code']) && self::hasReceipt($invoice->id), 403));

        // Filament sets validated action data before dispatching ActionCalling, before the native gateway send.
        Event::listen(ActionCalling::class, function (Action $action) {
            abort_if($action->getName() === 'refund' && $action->getLivewire() instanceof TransactionsRelationManager
                && !empty($action->getData()['refund_via_gateway']), 403);
        });
    }

    private static function owns(InvoiceTransaction $transaction): bool
    {
        return Gateway::withTrashed()->whereIn('id', array_filter([$transaction->gateway_id, $transaction->getRawOriginal('gateway_id')]))
            ->where('extension', 'AeStripe')->exists();
    }

    private static function hasReceipt(int $invoiceId): bool
    {
        return DB::table('ae_stripe_receipts')->where('invoice_id', $invoiceId)->exists();
    }
}
