<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Move;

use App\Models\{BillingAgreement, Gateway};

/** What a move would take now, read without locks for the confirm screen and the command. The counts inform; they bind nothing. */
final class Plan
{
    /** Said before and after the move: whether a saved card can still be charged depends on the account it was saved on. */
    public const RENEWING = 'Cards saved on AE Stripe\'s Stripe account keep renewing. A card saved on another Stripe account cannot be charged '
        . 'there, so at its next renewal its customer is asked to choose another card.';
    /** Said before the move and on the banner while Undo is available. */
    public const UNDO = 'Undo gives each saved card back to the Stripe Gateway it came from and brings back the rows the move removed; it '
        . 'changes no payment. It is not available while AE Stripe has a payment or renewal in progress, and not at all once AE Stripe has '
        . 'recorded a payment or saved a card.';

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

    /** The confirm screen, one sentence each; the command prints the same. */
    public function lines(): array
    {
        return [
            'Moves ' . Result::count($this->cards, 'saved card') . ' of ' . Result::count($this->customers, 'customer')
                . ' to AE Stripe. ' . self::RENEWING,
            $this->installed ? 'Removes Stripe Gateway from checkout and turns off its Stripe webhook.' : 'Turns off Stripe Gateway\'s Stripe webhook if it is still on.',
            'Then checks Stripe for successful payments started in the 3 days before the move that this store has not recorded, and lists '
                . 'each one on its invoice for staff to review. It records none of them itself.',
            'After the move, refund earlier payments in the Stripe Dashboard only; do not also record those refunds by hand.',
            self::UNDO,
        ];
    }
}
