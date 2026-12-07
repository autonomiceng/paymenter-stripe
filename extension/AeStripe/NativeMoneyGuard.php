<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Events\Invoice\{Updated, Updating};
use App\Models\{AdjustmentNote, Gateway, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\{Event, Gate};

final class NativeMoneyGuard
{
    public static function boot(): void
    {
        Gate::before(function ($user, string $ability, array $arguments) {
            $record = $arguments[0] ?? null;
            // Native refund uses the update policy before calling the gateway.
            if (in_array($ability, ['update', 'delete'], true) && $record instanceof InvoiceTransaction && self::managed($record)) return false;
            if (in_array($ability, ['update', 'delete'], true) && $record instanceof AdjustmentNote && self::hasManagedMoney($record->invoice_id)) return false;
            return null;
        });
        $refundGuard = function (InvoiceTransaction $transaction) {
            abort_if($transaction->isDirty('refunded_amount') && self::managed($transaction), 403);
        };
        Event::listen('eloquent.updating: ' . InvoiceTransaction::class, $refundGuard);
        Event::listen('eloquent.creating: ' . InvoiceTransaction::class,
            fn (InvoiceTransaction $transaction) => abort_if((float) $transaction->refunded_amount !== 0.0 && self::managed($transaction), 403));
        Event::listen('eloquent.deleting: ' . InvoiceTransaction::class, function (InvoiceTransaction $transaction) {
            if (self::owns($transaction) && $transaction->invoice
                && ExtensionLocks::holds('user:' . $transaction->invoice->user_id)) return;
            abort_if(self::managed($transaction), 403);
        });

        // Native whole cancellation writes its credit note inside InvoiceObserver::updated.
        // The exact model transition, not the note description or cancelled status alone, authorizes it.
        $cancelling = [];
        Event::listen(Updating::class, function (Updating $event) use (&$cancelling) {
            $invoice = $event->invoice;
            if ($invoice->isDirty('status') && $invoice->status === Invoice::STATUS_CANCELLED)
                $cancelling[$invoice->id] = \WeakReference::create($invoice);
        });
        Event::listen(Updated::class, function (Updated $event) use (&$cancelling) {
            unset($cancelling[$event->invoice->id]);
        });
        Event::listen('eloquent.creating: ' . AdjustmentNote::class, function (AdjustmentNote $note) use (&$cancelling) {
            if (!self::hasManagedMoney($note->invoice_id)) return;
            $invoice = $note->invoice;
            // An invoice owner may write its proved waiver inside the shared receipt scope.
            if ($invoice && ExtensionLocks::holds('user:' . $invoice->user_id)) return;
            $transition = ($cancelling[$note->invoice_id] ?? null)?->get();
            abort_unless($transition && $transition->wasChanged('status') && $transition->isDirty('status')
                && $transition->status === Invoice::STATUS_CANCELLED && $invoice?->status === Invoice::STATUS_CANCELLED && $note->type === 'credit'
                && (float) $note->amount === -abs($transition->total), 403);
        });
        foreach (['updating', 'deleting'] as $event) Event::listen('eloquent.' . $event . ': ' . AdjustmentNote::class,
            fn (AdjustmentNote $note) => abort_if(self::hasManagedMoney($note->invoice_id)
                || self::hasManagedMoney($note->getRawOriginal('invoice_id')), 403));
    }

    private static function owns(InvoiceTransaction $transaction): bool
    {
        return Gateway::withTrashed()->whereIn('id', array_filter([$transaction->gateway_id, $transaction->getRawOriginal('gateway_id')]))
            ->where('extension', 'AeStripe')->exists();
    }

    private static function managed(InvoiceTransaction $transaction): bool
    {
        return self::owns($transaction) || self::hasManagedMoney($transaction->invoice_id)
            || self::hasManagedMoney($transaction->getRawOriginal('invoice_id'));
    }

    private static function hasManagedMoney(?int $invoiceId): bool
    {
        return $invoiceId !== null && InvoiceTransaction::where('invoice_id', $invoiceId)->where('status', 'succeeded')
            ->whereHas('gateway', fn ($query) => $query->withTrashed()->where('extension', 'AeStripe'))->exists();
    }
}
