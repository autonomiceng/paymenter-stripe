<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Events;

class V1PaymentAttemptRecordEntryCaptureInitiatedEventNotification extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Core\EventNotification
{
    const LOOKUP_TYPE = 'v1.payment_attempt_record_entry.capture_initiated';

    /**
     * Retrieves the full event object from the API. Make an API request on every call.
     *
     * @return V1PaymentAttemptRecordEntryCaptureInitiatedEvent
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function fetchEvent()
    {
        return parent::fetchEvent();
    }
}
