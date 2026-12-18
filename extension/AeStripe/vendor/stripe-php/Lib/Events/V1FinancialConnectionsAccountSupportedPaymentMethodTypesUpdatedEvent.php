<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Events;

/**
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\RelatedObject $related_object Object containing the reference to API resource relevant to the event
 */
class V1FinancialConnectionsAccountSupportedPaymentMethodTypesUpdatedEvent extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Core\Event
{
    const LOOKUP_TYPE = 'v1.financial_connections.account.supported_payment_method_types_updated';

    /**
     * Retrieves the related object from the API. Make an API request on every call.
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\FinancialConnections\Account
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function fetchRelatedObject()
    {
        $apiMode = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Util::getApiMode($this->related_object->url);
        list($object, $options) = $this->_request('get', $this->related_object->url, [], [
            'stripe_context' => $this->context,
            'headers' => ['Stripe-Request-Trigger' => 'event=' . $this->id],
        ], [], $apiMode);

        return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Util::convertToStripeObject($object, $options, $apiMode);
    }
}
