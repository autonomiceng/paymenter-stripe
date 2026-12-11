<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

/**
 * A customer's ae_stripe_auto_pay row as Account reads it. The consent fields are all set while Auto Pay is on for the
 * account and all null while it is off; $cardId is then the card it charges, otherwise only the customer's choice.
 */
final class AccountRow
{
    public function __construct(
        public readonly int $generation,
        public readonly ?int $cardId,
        public readonly ?string $consentVersion,
        public readonly ?int $consentedAt,
        public readonly ?int $consentGeneration,
        public readonly ?int $consentStaffId,
        public readonly ?int $cardSetBy,
        public readonly ?int $cardSetAt,
    ) {}

    public static function from(object $row): self
    {
        $int = fn ($value) => $value === null ? null : (int) $value;
        return new self((int) $row->generation, $int($row->card_id), $row->consent_version, $int($row->consented_at),
            $int($row->consent_generation), $int($row->consent_staff_id), $int($row->card_set_by), $int($row->card_set_at));
    }
}
