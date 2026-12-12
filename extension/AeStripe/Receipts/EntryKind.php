<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

enum EntryKind: string
{
    case Allocation = 'allocation';
    case Refund = 'refund';
    case Dispute = 'dispute';
}
