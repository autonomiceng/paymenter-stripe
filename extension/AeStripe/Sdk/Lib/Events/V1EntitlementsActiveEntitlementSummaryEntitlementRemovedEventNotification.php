<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Events;

class V1EntitlementsActiveEntitlementSummaryEntitlementRemovedEventNotification extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Core\EventNotification
{
    const LOOKUP_TYPE = 'v1.entitlements.active_entitlement_summary.entitlement_removed';

    /**
     * Retrieves the full event object from the API. Make an API request on every call.
     *
     * @return V1EntitlementsActiveEntitlementSummaryEntitlementRemovedEvent
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function fetchEvent()
    {
        return parent::fetchEvent();
    }
}
