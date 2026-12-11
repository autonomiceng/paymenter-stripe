<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

enum RenewalState: string
{
    case Active = 'active';
    case Waiting = 'waiting';
    case Stopped = 'stopped';
}
