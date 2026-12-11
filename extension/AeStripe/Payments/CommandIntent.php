<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

/**
 * A payment command and its PaymentIntent as this caller last read or confirmed it. $outcome: what that read means for
 * the invoice; null when this caller reserved the command and sends its first Confirm next.
 */
final class CommandIntent
{
    public function __construct(public readonly object $command, public readonly object $intent, public readonly ?Outcome $outcome) {}
}
