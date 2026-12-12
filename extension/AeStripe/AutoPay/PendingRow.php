<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

/** A waiting service, its owner and the consent it can inherit. */
final class PendingRow
{
    public function __construct(
        public readonly int $serviceId,
        public readonly int $userId,
        public readonly int $consentGeneration,
    ) {}
}
