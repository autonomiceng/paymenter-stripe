<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\V2\MoneyManagement;

/**
 * @phpstan-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 *
 * @psalm-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 */
class PayoutMethodService extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AbstractService
{
    /**
     * List objects that adhere to the PayoutMethod interface.
     *
     * @param null|array{limit?: int, usage_status?: array{payments?: string[], transfers?: string[]}} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Collection<\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\MoneyManagement\PayoutMethod>
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function all(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->requestCollection('get', '/v2/money_management/payout_methods', $params, $opts);
    }

    /**
     * Archive a `PayoutMethod`. Archiving prevents the Payout Method from being used
     * for outbound payments or transfers and omits it from normal list results. To
     * restore list visibility, use the [unarchive
     * endpoint](https://docs.stripe.com/api/v2/money-management/payout-methods/unarchive).
     *
     * @param string $id
     * @param null|array $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\MoneyManagement\PayoutMethod
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\CannotProceedException
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\InvalidPayoutMethodException
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ControlledByAlternateResourceException
     */
    public function archive(
        $id,
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('post', $this->buildPath('/v2/money_management/payout_methods/%s/archive', $id), $params, $opts);
    }

    /**
     * Retrieve a PayoutMethod object.
     *
     * @param string $id
     * @param null|array $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\MoneyManagement\PayoutMethod
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\InvalidPayoutMethodException
     */
    public function retrieve(
        $id,
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('get', $this->buildPath('/v2/money_management/payout_methods/%s', $id), $params, $opts);
    }

    /**
     * Unarchive a `PayoutMethod`. Unarchiving restores the Payout Method to normal
     * list results and clears only its archived state. It doesn't guarantee that the
     * Payout Method can be used.
     *
     * @param string $id
     * @param null|array $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\MoneyManagement\PayoutMethod
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\InvalidPayoutMethodException
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ControlledByAlternateResourceException
     */
    public function unarchive(
        $id,
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('post', $this->buildPath('/v2/money_management/payout_methods/%s/unarchive', $id), $params, $opts);
    }
}
