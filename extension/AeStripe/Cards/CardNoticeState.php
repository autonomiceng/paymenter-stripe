<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

enum CardNoticeState: string
{
    case Pending = 'pending';
    case Ready = 'ready';
    case Shown = 'shown';
    case Failed = 'failed';
}
