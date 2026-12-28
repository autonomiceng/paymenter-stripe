<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Models\InvoiceTransaction;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Rules;
use Illuminate\Support\Facades\{DB, Schema};

/** The payment method recorded for a payment, for pages, mail and staff tables, independent of the configured gateway. */
final class TransactionMethods
{
    /**
     * The label shows how the payment was made ("Visa **** 4242"); the failure reason is a plain decline reason kept for
     * failed payments, returned as stored. Null when nothing was recorded or the extension's storage is not installed.
     * Display only: a missing record never proves how a payment was made.
     *
     * @return array{label: ?string, failure_reason: ?string}|null
     */
    public static function recorded(InvoiceTransaction $transaction): ?array
    {
        return array_values(self::recordedFor([$transaction]))[0] ?? null;
    }

    /**
     * recorded() for a list of payments, by payment id, from one read. A payment with nothing recorded is left out.
     *
     * @param  iterable<InvoiceTransaction>  $transactions
     * @return array<int, array{label: ?string, failure_reason: ?string}>
     */
    public static function recordedFor(iterable $transactions): array
    {
        $ids = collect([...$transactions])->filter(fn ($transaction) => $transaction->exists)->map(fn ($transaction) => $transaction->getKey());
        if ($ids->isEmpty() || !Schema::hasTable('ae_stripe_transaction_methods')) return [];
        return DB::table('ae_stripe_transaction_methods')->whereIntegerInRaw('invoice_transaction_id', $ids)
            ->get(['invoice_transaction_id', 'label', 'failure_reason'])->mapWithKeys(fn ($row) => [(int) $row->invoice_transaction_id => [
                'label' => trim((string) $row->label) ?: null, 'failure_reason' => $row->failure_reason ?: null]])->all();
    }

    /** The same intent can fail on another card. Skip a lookup only for a Charge we already read. */
    public static function checkedCharge(?object $stored, string $charge): bool
    {
        return ($stored->checked_charge_sha256 ?? null) === hash('sha256', $charge);
    }

    /**
     * For staff invoice screens only. Keep these reasons out of recordedFor(), which also feeds customer mail.
     * @param iterable<InvoiceTransaction> $transactions
     * @return array<int, array{short: string, detail: string}>
     */
    public static function staffFailuresFor(iterable $transactions): array
    {
        $ids = collect([...$transactions])->filter(fn ($row) => $row->exists)->map(fn ($row) => $row->getKey());
        if ($ids->isEmpty() || !Schema::hasColumn('ae_stripe_transaction_methods', 'staff_failure')) return [];
        return DB::table('ae_stripe_transaction_methods')->whereIntegerInRaw('invoice_transaction_id', $ids)
            ->whereNotNull('staff_failure')->pluck('staff_failure', 'invoice_transaction_id')
            ->map(Rules::staffFailureWords(...))->all();
    }
}
