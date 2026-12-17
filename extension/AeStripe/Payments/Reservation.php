<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

/**
 * The invoice's payment command as reserveCommand left it under the payment lock. $earlier: its live command, returned
 * for inspection rather than reserved now. $renewing: the command is the automatic renewal's own. $due and $currency:
 * the balance due, in minor units, read under the same lock.
 */
final class Reservation
{
    public function __construct(public readonly object $command, public readonly bool $earlier, public readonly bool $renewing,
        public readonly int $due, public readonly string $currency) {}
}
