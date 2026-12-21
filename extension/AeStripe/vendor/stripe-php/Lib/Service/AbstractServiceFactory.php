<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service;

/**
 * Abstract base class for all service factories used to expose service
 * instances through {@link \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeClient}.
 *
 * Service factories serve two purposes:
 *
 * 1. Expose properties for all services through the `__get()` magic method.
 * 2. Lazily initialize each service instance the first time the property for
 *    a given service is used.
 */
abstract class AbstractServiceFactory
{
    use SdkNamespaceTrait;
    use ServiceNavigatorTrait;

    /**
     * @param \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeClientInterface $client
     */
    public function __construct($client)
    {
        $this->client = $client;
    }
}
