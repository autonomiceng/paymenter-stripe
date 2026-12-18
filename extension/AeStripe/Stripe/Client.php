<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

/** Stripe API calls with the gateway's verified secret key, and how their objects are read. */
final class Client
{
    public function __construct(private Settings $settings) {}

    public function matchesRequestedMethodTypes(array $returned, array $requested): bool
    {
        return $returned !== [] && array_diff($returned, $requested) === [];
    }

    public function request($method, #[\SensitiveParameter] $url, #[\SensitiveParameter] $data = [], #[\SensitiveParameter] ?string $idempotencyKey = null)
    {
        return StripeRequest::send($this->settings->config('stripe_secret_key'), $method, $url, $data, $idempotencyKey);
    }
}
