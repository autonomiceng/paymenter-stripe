<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\V2\Signals;

/**
 * @phpstan-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 *
 * @psalm-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 */
class AccountSignalService extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AbstractService
{
    /**
     * Lists AccountSignals for a given account or customer, newest first. Signals more
     * than 180 days old are omitted. By default, returns only the latest matching
     * AccountSignal for each requested signal type. Set latest_per_type to false to
     * include matching historical signals. Filtering and latest-per-type selection
     * occur before pagination.
     *
     * @param null|array{account_details: array{account?: string, customer?: string}, created?: array{gt?: string, gte?: string, lt?: string, lte?: string}, latest_per_type?: bool, limit?: int, type: string[]} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Collection<\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Signals\AccountSignal>
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function all(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->requestCollection('get', '/v2/signals/account_signals', $params, $opts, [
            'response_schema' => [
                'kind' => 'object',
                'fields' => [
                    'data' => [
                        'kind' => 'array',
                        'element' => [
                            'kind' => 'object',
                            'fields' => [
                                'fraudulent_merchant' => [
                                    'kind' => 'object',
                                    'fields' => [
                                        'probability' => [
                                            'kind' => 'decimal_string',
                                        ],
                                    ],
                                ],
                                'user_account_sharing' => [
                                    'kind' => 'object',
                                    'fields' => [
                                        'score' => ['kind' => 'decimal_string'],
                                    ],
                                ],
                                'user_multi_accounting' => [
                                    'kind' => 'object',
                                    'fields' => [
                                        'score' => ['kind' => 'decimal_string'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

    /**
     * Retrieves an AccountSignal by its ID for up to 180 days after creation. Signals
     * more than 180 days old are inaccessible.
     *
     * @param string $id
     * @param null|array $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Signals\AccountSignal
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

        return $this->request('get', $this->buildPath('/v2/signals/account_signals/%s', $id), $params, $opts, [
            'response_schema' => [
                'kind' => 'object',
                'fields' => [
                    'fraudulent_merchant' => [
                        'kind' => 'object',
                        'fields' => [
                            'probability' => ['kind' => 'decimal_string'],
                        ],
                    ],
                    'user_account_sharing' => [
                        'kind' => 'object',
                        'fields' => ['score' => ['kind' => 'decimal_string']],
                    ],
                    'user_multi_accounting' => [
                        'kind' => 'object',
                        'fields' => ['score' => ['kind' => 'decimal_string']],
                    ],
                ],
            ],
        ]);
    }
}
