<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Notices;

enum OutboxState: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Skipped = 'skipped';
    case Failed = 'failed';
}
