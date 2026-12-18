<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

final class RequestException extends \RuntimeException
{
    public function __construct(public readonly ErrorRead $error)
    {
        parent::__construct('Stripe request failed');
    }

    public function report(): void
    {
        \Illuminate\Support\Facades\Log::warning('AeStripe Stripe request failed', $this->error->context());
    }
}
