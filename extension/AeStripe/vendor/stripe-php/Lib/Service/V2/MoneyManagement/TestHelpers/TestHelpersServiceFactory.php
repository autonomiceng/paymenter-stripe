<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\V2\MoneyManagement\TestHelpers;

/**
 * Service factory class for API resources in the TestHelpers namespace.
 *
 * @property FinancialAddressService $financialAddresses
 */
class TestHelpersServiceFactory extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AbstractServiceFactory
{
    /**
     * @var array<string, string>
     */
    private static $classMap = [
        'financialAddresses' => FinancialAddressService::class,
    ];

    protected function getServiceClass($name)
    {
        return \array_key_exists($name, self::$classMap) ? self::$classMap[$name] : null;
    }
}
