<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Events;

/**
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\EventData\V2CoreAccountLinkReturnedEventData $data data associated with the event
 */
class V2CoreAccountLinkReturnedEvent extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Core\Event
{
    const LOOKUP_TYPE = 'v2.core.account_link.returned';

    public static function constructFrom(
        $values,
        #[\SensitiveParameter]
        $opts = null,
        $apiMode = 'v2'
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);
        $evt = parent::constructFrom($values, $opts, $apiMode);
        if (null !== $evt->data) {
            $evt->data = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\EventData\V2CoreAccountLinkReturnedEventData::constructFrom($evt->data, $opts, $apiMode);
        }

        return $evt;
    }
}
