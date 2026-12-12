<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

/**
 * A new service's ae_stripe_auto_pay_pending row as Account reads it: the owner and the choice count of the consent it
 * inherits, and its failed binding tries. Rows compare equal only while nothing in them changed.
 */
final class PendingRow
{
    public function __construct(
        public readonly int $serviceId,
        public readonly int $userId,
        public readonly int $consentGeneration,
        public readonly int $attempts = 0,
    ) {}

    public function stopped(): bool
    {
        return $this->attempts >= Inheritance::MAX_TRIES;
    }
}
