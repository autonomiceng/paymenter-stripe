<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;

/** Local receipt presence, independent of the configured gateway. */
final class ReceiptPresence
{
    public const GATEWAY_EXTENSION = 'AeStripe';
    public const INSTALL_MIGRATION = '2026_10_22_000001_create_ae_stripe_payment_fees';

    public static function settlementGuardActive(): bool
    {
        return NativeMoneyGuard::settlementGuardActive();
    }

    /** A missing or unreadable ledger is unavailable, not an empty ledger. */
    public static function hasForInvoice(Invoice $invoice, bool $locked = false): bool
    {
        if ($locked && DB::transactionLevel() === 0) {
            throw new \LogicException('Receipt presence requires the caller transaction.');
        }
        $receipts = DB::table('ae_stripe_receipts')->useWritePdo()->where('invoice_id', $invoice->getKey());
        return $locked ? $receipts->lockForUpdate()->first(['intent_id']) !== null : $receipts->exists();
    }
}
