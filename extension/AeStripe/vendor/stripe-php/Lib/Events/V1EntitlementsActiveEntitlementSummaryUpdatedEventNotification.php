<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Events;

class V1EntitlementsActiveEntitlementSummaryUpdatedEventNotification extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Core\EventNotification
{
    const LOOKUP_TYPE = 'v1.entitlements.active_entitlement_summary.updated';

    /**
     * Retrieves the full event object from the API. Make an API request on every call.
     *
     * @return V1EntitlementsActiveEntitlementSummaryUpdatedEvent
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function fetchEvent()
    {
        return parent::fetchEvent();
    }
}
