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
            $reply = StripeRequest::send($key, $method, $url, $data, $idempotencyKey);
            RefusedAccess::worked(RefusedAccess::resource($method, $url), $key);
            return $reply;
        } catch (RequestException $e) {
            if ($e->error->accessRefused()) $this->refusals->notifyPaymentAccessRefusal($e);
            throw $e;
        }
    }

    /** Every refund or dispute for a payment. A partial history cannot prove that money is available. */
    public function paymentHistory(string $path, string $id): \Generator
    {
        $cursor = null;
        for ($page = 0; $page < 10; $page++) {
            $list = $this->request('get', $path, array_filter(['payment_intent' => $id, 'limit' => 100, 'starting_after' => $cursor]));
            abort_unless(is_array($list->data ?? null) && is_bool($list->has_more ?? null), 409);
            yield from $list->data;
            if (!$list->has_more) return;
            $next = end($list->data)->id ?? null;
            abort_unless($next && $next !== $cursor, 409); $cursor = $next;
        }
        abort(409);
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
