<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Events;

/**
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\RelatedObject $related_object Object containing the reference to API resource relevant to the event
 */
class V2CommerceProductCatalogImportsSucceededWithErrorsEventNotification extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Core\EventNotification
{
    const LOOKUP_TYPE = 'v2.commerce.product_catalog.imports.succeeded_with_errors';
    public $related_object;

    /**
     * Retrieves the full event object from the API. Make an API request on every call.
     *
     * @return V2CommerceProductCatalogImportsSucceededWithErrorsEvent
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function fetchEvent()
    {
        return parent::fetchEvent();
    }

    /**
     * Retrieves the related object from the API. Make an API request on every call.
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Commerce\ProductCatalogImport
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function fetchRelatedObject()
    {
        return parent::fetchRelatedObject();
    }
}
