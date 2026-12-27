<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Paymenter\Extensions\Gateways\AeStripe\Stripe\ErrorRead;

// Core cron treats every exception as a failed payment email. These outcomes need no such email.
// $error: the Stripe error that left it pending. The charge recovery scan reads from it whether to go on.
// $processing: the payment is known to be processing (Rules::paymentProcessing); otherwise its outcome is still being checked.
final class PaymentPendingException extends \App\Exceptions\DisplayException
{
    public function __construct(string $message = '', public readonly ?ErrorRead $error = null, public readonly bool $processing = false)
    {
        parent::__construct($message);
    }
}
