<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service;

/**
 * @phpstan-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 *
 * @psalm-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 */
class MandateService extends AbstractService
{
    /**
     * Retrieves a Mandate object.
     *
     * @param string $id
     * @param null|array{expand?: string[]} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Mandate
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function retrieve(
        $id,
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('get', $this->buildPath('/v1/mandates/%s', $id), $params, $opts);
    }
}
