<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use Paymenter\Extensions\Gateways\AeStripe\Payments\Refusals;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

/** Stripe API calls with the gateway's verified secret key, and how their objects are read. */
final class Client
{
    public function __construct(private Settings $settings, private Refusals $refusals) {}

    public function matchesRequestedMethodTypes(array $returned, array $requested): bool
    {
        return $returned !== [] && array_diff($returned, $requested) === [];
    }

    public function request($method, #[\SensitiveParameter] $url, #[\SensitiveParameter] $data = [], #[\SensitiveParameter] ?string $idempotencyKey = null)
    {
        $key = $this->settings->config('stripe_secret_key');
        try {
            return StripeRequest::send($key, $method, $url, $data, $idempotencyKey);
        } catch (RequestException $e) {
            if ($e->error->accessRefused()) $this->refusals->notifyPaymentAccessRefusal($key);
            throw $e;
        }
    }
}
