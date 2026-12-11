<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

// Core cron treats every exception as a failed payment email. These outcomes need no such email.
// $stripeUnavailable: Stripe did not answer or refused access, so the charge recovery scan stops for this run.
final class PaymentPendingException extends \App\Exceptions\DisplayException
{
    public function __construct(string $message = '', public readonly bool $stripeUnavailable = false)
    {
        parent::__construct($message);
    }
}
