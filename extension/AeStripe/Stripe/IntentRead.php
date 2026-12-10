<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

/**
 * What a Stripe PaymentIntent status means. This is the one place that names the status words; IntentFact carries
 * it, and Payments\Attempt decides on it. https://docs.stripe.com/payments/paymentintents/lifecycle
 */
enum IntentRead: string
{
    case Succeeded = 'succeeded';
    case Processing = 'processing';
    case NeedsAction = 'requires_action';
    case NeedsConfirmation = 'requires_confirmation';
    case NeedsPaymentMethod = 'requires_payment_method';
    case NeedsCapture = 'requires_capture';
    case Canceled = 'canceled';
    /** No intent, or a status Stripe does not document: no question below matches it. */
    case Unknown = '';

    /** Takes a decoded intent; anything else, a missing reply included, is Unknown. */
    public static function classify(mixed $intent): self
    {
        $status = is_object($intent) ? ($intent->status ?? null) : null;
        return is_string($status) ? self::tryFrom($status) ?? self::Unknown : self::Unknown;
    }

    /** Funds are on the way: Stripe is processing them, or they wait for capture. */
    public function fundsPending(): bool
    {
        return $this === self::Processing || $this === self::NeedsCapture;
    }

    /** Paid, or funds on the way. */
    public function paidOrPending(): bool
    {
        return $this === self::Succeeded || $this->fundsPending();
    }
}
