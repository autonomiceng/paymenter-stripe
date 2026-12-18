<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib;

class UnhandledNotificationDetails
{
    /** @var bool whether the SDK has types for this event */
    public $isKnownEventType;

    public function __construct($isKnownEventType)
    {
        $this->isKnownEventType = $isKnownEventType;
    }
}
