<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Move;

use App\Models\{BillingAgreement, Gateway};

/** What a move would take now, read without locks for the confirm screen and the command. The counts inform; they bind nothing. */
final class Plan
{
    public const RENEWING = 'Saved cards keep renewing. A card from another Stripe account must be replaced at its next renewal.';
    public const UNDO = 'Undo expires when AE Stripe records a payment or saves a card.';

    public function __construct(
        /** Saved cards on the sources, and the customers who own them. */
        public readonly int $cards,
        public readonly int $customers,
        /** Whether a source is installed; otherwise only a removed Stripe Gateway still holds saved cards. */
        public readonly bool $installed,
    ) {}

    /** Null when no source is left. */
    public static function read(): ?self
    {
        $gateways = self::bundled()->get(['id', 'deleted_at']);
        if ($gateways->isEmpty()) return null;
        $installed = $gateways->contains(fn ($row) => !$row->trashed());
        $counts = BillingAgreement::whereIn('gateway_id', $gateways->modelKeys())
            ->selectRaw('count(*) as cards, count(distinct user_id) as customers')->first();
        return $installed || $counts->cards ? new self($counts->cards, $counts->customers, $installed) : null;
    }

    /** Read the few gateway IDs first. MariaDB can otherwise materialize all saved cards even for a correlated EXISTS. */
    private static function bundled()
    {
        return Gateway::withTrashed()->where('extension', 'Stripe')->orderBy('id');
    }

    /** The move takes each installed gateway and each removed one that still holds a saved card. */
    public static function sources()
    {
        $gateways = self::bundled()->get();
        $removed = $gateways->filter->trashed()->modelKeys();
        if (!$removed) return $gateways;
        $withCards = BillingAgreement::whereIn('gateway_id', $removed)->distinct()->pluck('gateway_id');
        return $gateways->filter(fn ($row) => !$row->trashed() || $withCards->contains($row->id));
    }

    /** The confirm screen and the same lines in the command. */
    public function lines(): array
    {
        $cards = Result::count($this->cards, 'saved card') . ' for ' . Result::count($this->customers, 'customer');
        return [
            'summary' => $this->installed ? 'AE Stripe replaces Stripe Gateway' . ($this->cards ? ', moving ' . $cards : '') . '.'
                : 'Moves ' . $cards . ' from the removed Stripe Gateway to AE Stripe.',
            'period' => 'Payments started in the last 3 days',
            'checkouts' => 'Open checkouts matched to invoices are cancelled. Customers can retry from their invoice.',
            'review' => 'Review missing payments, and any checkout left open, in Invoices.',
            'refundInstructions' => 'Refund pre-move payments only in the Stripe Dashboard.',
            'undo' => 'Undo ends when AE Stripe takes a payment or saves a card.',
        ];
    }
}
