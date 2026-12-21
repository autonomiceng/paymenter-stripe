<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service;

/**
 * The namespace (root, v1 or v2) a service or factory was accessed through.
 *
 * @internal
 */
trait SdkNamespaceTrait
{
    /** @var null|string */
    protected $sdkNamespace;

    /**
     * @internal
     *
     * @param null|string $sdkNamespace
     */
    public function setSdkNamespace($sdkNamespace)
    {
        $this->sdkNamespace = $sdkNamespace;
    }
}
