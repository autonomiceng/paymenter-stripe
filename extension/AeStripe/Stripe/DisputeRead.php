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

    /** Prevention resolved it by refunding the cardholder. A block refunds nothing and the sale stands. */
    public static function refunded(object $dispute): bool
    {
        return ($dispute->status ?? null) === 'prevented' && ($dispute->payment_method_details->card->case_type ?? null) === 'resolution';
    }
}
