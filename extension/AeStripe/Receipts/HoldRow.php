<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

use Illuminate\Support\Carbon;

/** A held service's ae_stripe_service_holds row as Disputes reads it: when the hold began and the paid-through date then. */
final class HoldRow
{
    public function __construct(public readonly Carbon $heldAt, public readonly ?Carbon $paidThrough) {}
}
