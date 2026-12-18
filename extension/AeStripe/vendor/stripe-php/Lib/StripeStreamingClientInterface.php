<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib;

/**
 * Interface for a Stripe client.
 */
interface StripeStreamingClientInterface extends BaseStripeClientInterface
{
    public function requestStream($method, $path, $readBodyChunkCallable, $params, $opts);
}
