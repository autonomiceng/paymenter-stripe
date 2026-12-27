<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

/**
 * A customer's ae_stripe_auto_pay row as Account reads it. Consent is all or none: its card, version, acceptance time
 * and count are present while Auto Pay is on for the account, and $cardId is then the card it charges; otherwise
 * $cardId is only the customer's choice. Account::storeAutoPayConsent() writes all four and every other writer clears
 * them; from(), the only way to build a row, reads a partial set or a zero time as no consent. Laravel's schema builder
 * gives SQLite and MariaDB no shared check constraint, so the table has none.
 */
final class AccountRow
{
    private function __construct(
        public readonly int $generation,
        public readonly ?int $cardId,
        public readonly ?string $consentVersion = null,
        public readonly ?int $consentedAt = null,
        public readonly ?int $consentGeneration = null,
        public readonly ?int $consentStaffId = null,
        public readonly ?int $cardSetBy = null,
        public readonly ?int $cardSetAt = null,
    ) {}

    public static function from(object $row): self
    {
        $int = fn ($value) => $value === null ? null : (int) $value;
        $card = $int($row->card_id);
        if (!$card || $row->consent_version === null || !$row->consented_at || $row->consent_generation === null) {
            return new self((int) $row->generation, $card);
        }
        return new self((int) $row->generation, $card, $row->consent_version, (int) $row->consented_at, (int) $row->consent_generation,
            $int($row->consent_staff_id), $int($row->card_set_by), $int($row->card_set_at));
    }

    /** The consent under its column names, as the audit log keeps it. */
    public function consent(): array
    {
        return ['card_id' => $this->cardId, 'consent_version' => $this->consentVersion, 'consented_at' => $this->consentedAt,
            'consent_generation' => $this->consentGeneration, 'consent_staff_id' => $this->consentStaffId,
            'card_set_by' => $this->cardSetBy, 'card_set_at' => $this->cardSetAt];
    }
}
