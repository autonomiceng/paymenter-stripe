<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

// Stripe declined the entered payment details, so the checkout form clears them for another card.
final class PaymentDeclinedException extends \App\Exceptions\DisplayException
{
    /** $stripeCode: Stripe's error code, which tells a failed bank check from a card decline (CardLimits::bankCheck). */
    public function __construct(string $message, public readonly ?string $stripeCode = null)
    {
        parent::__construct($message);
    }
}
