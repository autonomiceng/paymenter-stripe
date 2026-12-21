<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\FinancialConnections;

/**
 * An Authorization represents the set of credentials used to connect a group of Financial Connections Accounts.
 *
 * @property string $id Unique identifier for the object.
 * @property string $object String representing the object's type. Objects of the same type share the same value.
 * @property string $institution_name The name of the institution that this authorization belongs to.
 * @property bool $livemode If the object exists in live mode, the value is <code>true</code>. Otherwise, the value is <code>false</code>, including for objects in a sandbox.
 * @property string $status The status of the connection to the Authorization.
 * @property (object{active?: (object{action: string, expected_deactivation_date: int}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), inactive?: (object{action: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject)}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $status_details
 */
class Authorization extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiResource
{
    const OBJECT_NAME = 'financial_connections.authorization';

    const STATUS_ACTIVE = 'active';
    const STATUS_INACTIVE = 'inactive';
}
