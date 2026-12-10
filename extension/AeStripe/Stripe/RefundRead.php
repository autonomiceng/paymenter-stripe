<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

/**
 * What a Stripe refund status means. This is the one place that names the status words; the receipt return step
 * and the recorded outside refunds decide on it. https://docs.stripe.com/refunds#refund-statuses
 */
enum RefundRead: string
{
    case Succeeded = 'succeeded';
    case Pending = 'pending';
    case NeedsAction = 'requires_action';
    case Failed = 'failed';
    case Canceled = 'canceled';
    /** No refund, or a status Stripe does not document: still open, like Pending. */
    case Unknown = '';

    /** Takes a decoded refund; anything else, a missing reply included, is Unknown. */
    public static function classify(mixed $refund): self
    {
        $status = is_object($refund) ? ($refund->status ?? null) : null;
        return is_string($status) ? self::tryFrom($status) ?? self::Unknown : self::Unknown;
    }

    /** Stripe will not pay this refund out: the money has not left, or it came back. */
    public function failed(): bool
    {
        return $this === self::Failed || $this === self::Canceled;
    }
}
