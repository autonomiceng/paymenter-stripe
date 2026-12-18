<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

// A saved-card Pay whose bank asks the customer to confirm it (Payments\Checkout::bankCheck).
final class BankCheckException extends \App\Exceptions\DisplayException
{
    /** $check: the bank check for a JSON caller to open, only when the invoice's customer sent the Pay. */
    public function __construct(string $message, public readonly ?array $check = null)
    {
        parent::__construct($message);
    }
}
