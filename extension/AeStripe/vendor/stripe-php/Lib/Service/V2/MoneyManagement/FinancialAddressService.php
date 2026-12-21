<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\V2\MoneyManagement;

/**
 * @phpstan-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 *
 * @psalm-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 */
class FinancialAddressService extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AbstractService
{
    /**
     * List all FinancialAddresses for a FinancialAccount (V2 shape).
     *
     * @param null|array{financial_account?: string, limit?: int} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Collection<\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\MoneyManagement\FinancialAddress>
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function all(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->requestCollection('get', '/v2/money_management/financial_addresses', $params, $opts);
    }

    /**
     * Create a new FinancialAddress for a FinancialAccount (V2 shape).
     *
     * @param null|array{bank_account?: array{country?: string, currency: string}, financial_account: string, type: string} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\MoneyManagement\FinancialAddress
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\FinancialAccountNotOpenException
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\FeatureNotEnabledException
     */
    public function create(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('post', '/v2/money_management/financial_addresses', $params, $opts);
    }

    /**
     * Retrieve a FinancialAddress (V2 shape).
     *
     * @param string $id
     * @param null|array $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\MoneyManagement\FinancialAddress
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

        return $this->request('get', $this->buildPath('/v2/money_management/financial_addresses/%s', $id), $params, $opts);
    }
}
