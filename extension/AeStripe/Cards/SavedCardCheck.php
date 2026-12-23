<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

/** Whether a saved card can still be charged. Only Gone, which is Stripe's own proof, lets a caller try another card. */
enum SavedCardCheck
{
    case Usable;
    /** Stripe has no such card, or it belongs to another customer or to none. */
    case Gone;
    /** No proof either way: Stripe did not answer in full, or the agreement is not this user's live card. */
    case Unknown;

    /** Stripe's reply for the card $reference, which should belong to $customer. */
    public static function ofReply(object $method, string $reference, ?string $customer): self
    {
        if ($customer === null || ($method->id ?? null) !== $reference || !property_exists($method, 'customer')
            || $method->customer !== null && !is_string($method->customer)) return self::Unknown;
        return $method->customer === $customer ? self::Usable : self::Gone;
    }
}
