<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

/**
 * What a Stripe dispute status means for its receipt. This is the one place that names the status words; each
 * case's value is the state its ledger row records. https://docs.stripe.com/disputes/how-disputes-work
 */
enum DisputeRead: string
{
    case Won = 'won';
    case Lost = 'lost';
    /**
     * An inquiry that closed without becoming a dispute, or a dispute that dispute prevention resolved by refunding it
     * (https://docs.stripe.com/disputes/prevention). That refund is recorded as its own refund, so no dispute money counts.
     */
    case Cleared = 'cleared';
    /** The bank asks about the payment; no money has moved. */
    case Inquiry = 'inquiry';
    /** The disputed money is held. Every other status, documented or not, counts as open. */
    case Open = 'open';

    public static function classify(mixed $dispute): self
    {
        return match (is_object($dispute) ? ($dispute->status ?? null) : null) {
            'won' => self::Won, 'lost' => self::Lost, 'warning_closed', 'prevented' => self::Cleared,
            'warning_needs_response', 'warning_under_review' => self::Inquiry, default => self::Open,
        };
    }

    /** On setup, only cases awaiting a response or a decision belong to this store's check. */
    public static function pending(object $dispute): bool
    {
        return self::replied($dispute) || in_array($dispute->status ?? null, ['needs_response', 'warning_needs_response', 'appeal_needs_response'], true);
    }

    /** Prevention resolved it by refunding the cardholder. A block refunds nothing and the sale stands. */
    public static function refunded(object $dispute): bool
    {
        return ($dispute->status ?? null) === 'prevented' && ($dispute->payment_method_details->card->case_type ?? null) === 'resolution';
    }

    /** The reply to an inquiry or the evidence for a dispute went in, and the bank has not decided. */
    public static function replied(object $dispute): bool
    {
        return in_array($dispute->status ?? null, ['under_review', 'warning_under_review', 'appeal_under_review'], true);
    }

    /**
     * When Stripe needs the reply to an inquiry or the evidence for a dispute, in epoch seconds. Null once it was sent or when
     * Stripe names none: it sends 0 when the issuer takes no response.
     */
    public static function due(object $dispute): ?int
    {
        $due = $dispute->evidence_details->due_by ?? null;
        return is_int($due) && $due > 0 && !self::replied($dispute) ? $due : null;
    }

    /** The disputed money Stripe took and did not give back, its fees aside. Null when it shows no usable balance entry. */
    public static function kept(object $dispute, string $currency): ?int { return self::total($dispute, 'amount', -1, $currency); }

    /** What Stripe charged for the dispute itself, which a win does not return. */
    public static function fee(object $dispute, string $currency): ?int { return self::total($dispute, 'fee', 1, $currency); }

    /** A field summed over the dispute's balance entries, in the invoice currency's minor units. Money taken is a negative amount. */
    private static function total(object $dispute, string $field, int $sign, string $currency): ?int
    {
        $balances = $dispute->balance_transactions ?? null;
        if (!is_array($balances) || !$balances) return null;
        try {
            return max(0, $sign * array_sum(array_map(fn ($balance) => Money::toMinorUnits(Money::fromBalance($balance, $field, $currency), $currency), $balances)));
        } catch (\InvalidArgumentException $e) {
            report($e);
            return null;
        }
    }
}
