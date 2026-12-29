<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

/**
 * One Stripe read of a PaymentIntent, reduced to what decides an invoice's payment: the status class, the intent,
 * the amount received, the customer, the card and the last error. Built here once; Payments\Attempt decides on it.
 */
final class IntentFact
{
    private function __construct(
        public readonly IntentRead $read,
        public readonly ?string $id,
        public readonly ?int $received = null,
        public readonly ?string $customer = null,
        public readonly ?string $card = null,
        public readonly ?object $error = null,
        /** The decoded intent, for settlement and the browser. Null when Stripe returned none. */
        public readonly ?object $intent = null,
        /** Stripe answered 404 for $id, or answered with another intent. */
        public readonly bool $lost = false,
        /** The send that produced this read was refused with a 402 of its own. */
        public readonly bool $refused = false,
        /** Only the request that sent a Confirm knows which step this reply answers. */
        public readonly ?int $confirmStep = null,
    ) {}

    /** $asked: the intent id the read asked for, when it was a read by id. A read with no received amount is Unknown. */
    public static function of(mixed $intent, ?string $asked = null, bool $refused = false, ?int $confirmStep = null): self
    {
        $id = is_object($intent) && is_string($intent->id ?? null) ? $intent->id : null;
        if ($id === null || $asked !== null && $id !== $asked) return new self(IntentRead::Unknown, $asked ?? $id, intent: (object) [], lost: true);
        $received = is_int($intent->amount_received ?? null) ? $intent->amount_received : null;
        return new self($received === null ? IntentRead::Unknown : IntentRead::classify($intent), $id, $received,
            is_string($intent->customer ?? null) ? $intent->customer : null,
            is_string($intent->payment_method ?? null) ? $intent->payment_method : null,
            empty($intent->last_payment_error) ? null : $intent->last_payment_error, $intent, refused: $refused, confirmStep: $confirmStep);
    }

    /** Stripe cannot find the intent. */
    public static function missing(string $asked): self
    {
        return new self(IntentRead::Unknown, $asked, lost: true);
    }
}
