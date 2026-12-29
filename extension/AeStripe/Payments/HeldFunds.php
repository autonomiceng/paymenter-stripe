<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\Receipts\{Disputes, Ledger};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Client, DisputeRead, IntentRead, RefundRead};

/** A delayed success can describe money already returned. Read it before either staff or a webhook posts it. */
final class HeldFunds
{
    public function __construct(private Client $client) {}

    public static function applies(?object $attempt, object $intent): bool
    {
        return $attempt?->state === AttemptState::Hold && ($attempt->intent_id === $intent->id
            || !$attempt->intent_id && ($intent->metadata->ae_stripe_attempt ?? null) === $attempt->key);
    }

    /** Outside locks. Keep the fresh charge for the normal transaction label. */
    public function read(object $intent): array
    {
        $id = $intent->latest_charge->id ?? $intent->latest_charge ?? null;
        if (!is_string($id) || !preg_match('/^(ch|py)_[a-zA-Z0-9]+$/D', $id)) return [];
        $charge = $this->client->request('get', '/charges/' . $id);
        if (($charge->id ?? null) !== $id || ($charge->payment_intent ?? null) !== $intent->id
            || ($charge->currency ?? null) !== $intent->currency || ($charge->amount_captured ?? null) !== $intent->amount_received
            || ($charge->paid ?? null) !== true || !is_bool($charge->disputed ?? null)) return [];
        $refunded = $lost = 0;
        $pending = $disputed = false;
        $refunds = $cases = [];
        foreach ($this->client->paymentHistory('/refunds', $intent->id) as $refund) {
            $status = RefundRead::classify($refund);
            if ($status->failed()) continue;
            if (($refund->charge ?? null) !== $id || ($refund->payment_intent ?? null) !== $intent->id
                || ($refund->currency ?? null) !== $intent->currency || !is_int($refund->amount ?? null)
                || $refund->amount <= 0 || empty($refund->id) || isset($refunds[$refund->id])) return [];
            $refunds[$refund->id] = $refund->amount;
            if ($status === RefundRead::Succeeded) $refunded += $refund->amount;
            else $pending = true;
        }
        foreach ($this->client->paymentHistory('/disputes', $intent->id) as $case) {
            if (($case->charge ?? null) !== $id || ($case->payment_intent ?? null) !== $intent->id || empty($case->id)) return [];
            $status = DisputeRead::classify($case);
            $cases[$case->id] = $status->value;
            if (DisputeRead::refunded($case) && !$refunded) $pending = true;
            if (!in_array($status->value, Disputes::CLOSED_WITHOUT_LOSS, true)) $disputed = true;
            if ($status === DisputeRead::Lost) $lost += DisputeRead::kept($case, $intent->currency) ?? 0;
        }
        $disputed = $disputed || $charge->disputed && !$cases;
        $pending = $pending || ($charge->amount_refunded ?? null) !== $refunded || ($charge->refunded ?? false) && !$refunded;
        return compact('charge', 'refunded', 'lost', 'pending', 'disputed', 'refunds', 'cases');
    }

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
