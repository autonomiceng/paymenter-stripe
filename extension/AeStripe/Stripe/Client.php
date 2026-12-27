<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use Paymenter\Extensions\Gateways\AeStripe\Cards\SavedCardCheck;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Refusals;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

/** Stripe API calls with the gateway's verified secret key, and how their objects are read. */
final class Client
{
    public function __construct(private Settings $settings, private Refusals $refusals) {}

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

    /** Read a complete Stripe list. An incomplete page cannot finish a one-time check. */
    public function listed(string $path, array $filters = []): \Generator
    {
        $after = null;
        do {
            $page = $this->request('get', $path, $filters + ['limit' => 100] + ($after ? ['starting_after' => $after] : []));
            abort_unless(is_array($page->data ?? null) && is_bool($page->has_more ?? null), 409);
            yield from $page->data;
            $last = end($page->data)->id ?? null;
            abort_unless(!$page->has_more || ($last && $last !== $after), 409);
            $after = $last;
        } while ($page->has_more);
    }

    /** Check the card against its expected customer. An inconclusive request throws. */
    public function readSavedCard(string $reference, ?string $customer): SavedCardCheck
    {
        $method = $this->readSavedMethod($reference);
        return $method ? SavedCardCheck::ofReply($method, $reference, $customer) : SavedCardCheck::Gone;
    }

    /** The method as Stripe returns it, or null when Stripe says it has none. */
    public function readSavedMethod(string $reference): ?object
    {
        try {
            return $this->request('get', '/payment_methods/' . $reference);
        } catch (RequestException $e) {
            if (!$e->error->missing()) throw $e;
            return null;
        }
    }
}
