<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

enum CashStatus: string
{
    case Confirmed = 'confirmed';
    case Failed = 'failed';
}
