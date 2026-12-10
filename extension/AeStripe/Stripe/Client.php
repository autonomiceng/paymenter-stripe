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

    public function request($method, $url, $data = [], ?string $idempotencyKey = null)
    {
        $response = StripeRequest::send($this->settings->config('stripe_secret_key'), $method, $url, $data, $idempotencyKey);
        return $this->readStripeObject($response->object());
    }

    public function readStripeObject($value)
    {
        if (!is_object($value) && !is_array($value)) return $value;
        foreach ($value as $key => $child) {
            if (is_object($value)) $value->$key = $this->readStripeObject($child);
            else $value[$key] = $this->readStripeObject($child);
        }
        if (is_object($value) && is_object($value->metadata ?? null)) {
            // Existing sandbox objects keep their metadata. New keys take precedence.
            foreach ($value->metadata as $key => $child) {
                if (!str_starts_with($key, 'stripe_saved_')) continue;
                $target = 'ae_stripe_' . substr($key, 13);
                if (!property_exists($value->metadata, $target)) $value->metadata->$target = $child;
            }
        }
        return $value;
    }
}
