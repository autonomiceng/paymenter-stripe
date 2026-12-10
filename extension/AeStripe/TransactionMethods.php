<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Models\InvoiceTransaction;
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
        if (!$transaction->exists || !Schema::hasTable('ae_stripe_transaction_methods')) return null;
        $row = DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $transaction->getKey())->first(['label', 'failure_reason']);
        if (!$row) return null;
        $label = is_string($row->label) && trim($row->label) !== '' ? trim($row->label) : null;
        return ['label' => $label, 'failure_reason' => ($row->failure_reason ?? null) ?: null];
    }
}
