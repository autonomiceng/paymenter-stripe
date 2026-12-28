<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

final class RequestException extends \RuntimeException
{
    /** $request and $key say what was asked, and with which key: RefusedAccess::resource() and fingerprint(). */
    public function __construct(public readonly ErrorRead $error, public readonly string $request, public readonly string $key)
    {
        parent::__construct('Stripe request failed');
    }

    public function report(): void
    {
        \Illuminate\Support\Facades\Log::warning('AeStripe Stripe request failed', $this->error->context());
    }
}
