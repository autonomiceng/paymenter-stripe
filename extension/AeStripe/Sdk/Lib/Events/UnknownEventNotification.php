<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Events;

use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Core\EventNotification;

/**
 * A class representing an EventNotification that the SDK doesn't have types for.
 *
 * @property null|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\RelatedObject $related_object Object containing the reference to API resource relevant to the event.
 */
class UnknownEventNotification extends EventNotification
{
    public $related_object;

    /**
     * Retrieve the event's related object from the Stripe API, if one exists. Returns null otherwise.
     *
     * @return null|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject
     */
    public function fetchRelatedObject()
    {
        return parent::fetchRelatedObject();
    }
}
