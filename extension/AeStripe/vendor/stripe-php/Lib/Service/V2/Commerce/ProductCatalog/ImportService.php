<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\V2\Commerce\ProductCatalog;

/**
 * @phpstan-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 *
 * @psalm-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 */
class ImportService extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AbstractService
{
    /**
     * Returns a list of ProductCatalogImport objects.
     *
     * @param null|array{created?: string, created_gt?: string, created_gte?: string, created_lt?: string, created_lte?: string, feed_type?: string, limit?: int, status?: string} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Collection<\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Commerce\ProductCatalogImport>
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function all(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->requestCollection('get', '/v2/commerce/product_catalog/imports', $params, $opts, [
            'response_schema' => [
                'kind' => 'object',
                'fields' => [
                    'data' => [
                        'kind' => 'array',
                        'element' => [
                            'kind' => 'object',
                            'fields' => [
                                'status_details' => [
                                    'kind' => 'object',
                                    'fields' => [
                                        'processing' => [
                                            'kind' => 'object',
                                            'fields' => [
                                                'error_count' => [
                                                    'kind' => 'int64_string',
                                                ],
                                                'success_count' => [
                                                    'kind' => 'int64_string',
                                                ],
                                            ],
                                        ],
                                        'succeeded' => [
                                            'kind' => 'object',
                                            'fields' => [
                                                'success_count' => [
                                                    'kind' => 'int64_string',
                                                ],
                                            ],
                                        ],
                                        'succeeded_with_errors' => [
                                            'kind' => 'object',
                                            'fields' => [
                                                'error_count' => [
                                                    'kind' => 'int64_string',
                                                ],
                                                'error_file' => [
                                                    'kind' => 'object',
                                                    'fields' => [
                                                        'size' => [
                                                            'kind' => 'int64_string',
                                                        ],
                                                    ],
                                                ],
                                                'samples' => [
                                                    'kind' => 'array',
                                                    'element' => [
                                                        'kind' => 'object',
                                                        'fields' => [
                                                            'row' => [
                                                                'kind' => 'int64_string',
                                                            ],
                                                        ],
                                                    ],
                                                ],
                                                'success_count' => [
                                                    'kind' => 'int64_string',
                                                ],
                                            ],
                                        ],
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
     * Creates a ProductCatalogImport.
     *
     * @param null|array{feed_type: string, metadata: array<string, string>, mode: string} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Commerce\ProductCatalogImport
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function create(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('post', '/v2/commerce/product_catalog/imports', $params, $opts, [
            'response_schema' => [
                'kind' => 'object',
                'fields' => [
                    'status_details' => [
                        'kind' => 'object',
                        'fields' => [
                            'processing' => [
                                'kind' => 'object',
                                'fields' => [
                                    'error_count' => ['kind' => 'int64_string'],
                                    'success_count' => [
                                        'kind' => 'int64_string',
                                    ],
                                ],
                            ],
                            'succeeded' => [
                                'kind' => 'object',
                                'fields' => [
                                    'success_count' => [
                                        'kind' => 'int64_string',
                                    ],
                                ],
                            ],
                            'succeeded_with_errors' => [
                                'kind' => 'object',
                                'fields' => [
                                    'error_count' => ['kind' => 'int64_string'],
                                    'error_file' => [
                                        'kind' => 'object',
                                        'fields' => [
                                            'size' => [
                                                'kind' => 'int64_string',
                                            ],
                                        ],
                                    ],
                                    'samples' => [
                                        'kind' => 'array',
                                        'element' => [
                                            'kind' => 'object',
                                            'fields' => [
                                                'row' => [
                                                    'kind' => 'int64_string',
                                                ],
                                            ],
                                        ],
                                    ],
                                    'success_count' => [
                                        'kind' => 'int64_string',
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
     * Retrieves a ProductCatalogImport by ID.
     *
     * @param string $id
     * @param null|array $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Commerce\ProductCatalogImport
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

        return $this->request('get', $this->buildPath('/v2/commerce/product_catalog/imports/%s', $id), $params, $opts, [
            'response_schema' => [
                'kind' => 'object',
                'fields' => [
                    'status_details' => [
                        'kind' => 'object',
                        'fields' => [
                            'processing' => [
                                'kind' => 'object',
                                'fields' => [
                                    'error_count' => ['kind' => 'int64_string'],
                                    'success_count' => [
                                        'kind' => 'int64_string',
                                    ],
                                ],
                            ],
                            'succeeded' => [
                                'kind' => 'object',
                                'fields' => [
                                    'success_count' => [
                                        'kind' => 'int64_string',
                                    ],
                                ],
                            ],
                            'succeeded_with_errors' => [
                                'kind' => 'object',
                                'fields' => [
                                    'error_count' => ['kind' => 'int64_string'],
                                    'error_file' => [
                                        'kind' => 'object',
                                        'fields' => [
                                            'size' => [
                                                'kind' => 'int64_string',
                                            ],
                                        ],
                                    ],
                                    'samples' => [
                                        'kind' => 'array',
                                        'element' => [
                                            'kind' => 'object',
                                            'fields' => [
                                                'row' => [
                                                    'kind' => 'int64_string',
                                                ],
                                            ],
                                        ],
                                    ],
                                    'success_count' => [
                                        'kind' => 'int64_string',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }
}
