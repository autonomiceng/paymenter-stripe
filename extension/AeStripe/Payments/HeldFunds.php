<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentRead;

/** Decide whether the verified funds may be posted or have already been returned. */
final class HeldFunds
{
    /** Under the invoice lock. A credit counts only through a balanced receipt for this payment. */
    public static function decision($invoice, object $held, object $intent, array $funds): array
    {
        $wait = ['result' => 'waiting'];
        if (!$funds) return $wait;
        $facts = Ledger::receiptPostingFacts($invoice, true);
        $posting = $facts['receipts'][$intent->id] ?? null;
        $credit = $posting && !$posting['invalid'] && $posting['gross'] === $intent->amount_received ? $posting['credit'] : 0;
        $base = ['credit' => $credit, 'refunded' => $funds['refunded'], 'disputed' => $funds['disputed'], 'lost' => $funds['lost']];
        if ($funds['pending'] || $funds['disputed'] || $facts['hold']) return $base + $wait;
        $returned = $funds['refunded'] + $credit;
        if ($returned === $intent->amount_received) return $base + ['result' => 'accounted'];
        if ($returned || $posting || IntentRead::classify($intent) !== IntentRead::Succeeded
            || $intent->amount_received !== (int) $held->amount_minor) return $base + $wait;
        $funding = $invoice->status === 'pending' ? Ledger::invoiceFunding($invoice) : null;
        $excess = Settlement::excess($invoice, $intent, $funding);
        if ($excess && $funds['charge']->disputed) return $base + $wait;
        return $base + ['result' => 'paid', 'excess' => $excess];
    }
}
