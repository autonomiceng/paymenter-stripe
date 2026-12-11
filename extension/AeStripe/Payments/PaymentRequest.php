<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

/** Who is paying an invoice and with what. A new payment command freezes it at reservation. */
final class PaymentRequest
{
    public function __construct(
        public readonly Payer $payer,
        /** The Stripe customer; null reads the invoice owner's under the payment lock. */
        public readonly ?string $customer = null,
        /** The saved card's billing agreement; null on the card form. */
        public readonly ?int $agreementId = null,
        /** The balance the payer accepted, in minor units, and its lowercase currency; reservation refuses another. */
        public readonly ?int $acceptedAmount = null,
        public readonly ?string $acceptedCurrency = null,
        /** Pay only while the saved card is still the account's Auto Pay card. */
        public readonly bool $needsAutoPay = false,
        /** Consent frozen into the Create metadata: the form's save and Auto Pay consent, or a turn-on's Auto Pay consent. */
        public readonly array $metadata = [],
    ) {}
}
