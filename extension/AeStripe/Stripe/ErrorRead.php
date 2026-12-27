<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use Paymenter\Extensions\Gateways\AeStripe\CardLimits;
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException;

/**
 * One Stripe error, read once into facts: the HTTP status, Stripe's codes, and whether Stripe answered at all. Callers
 * decide what a fact means for them; Payments\Rules turns the codes into words. https://docs.stripe.com/error-codes
 */
final class ErrorRead
{
    private function __construct(
        /** Null for a payment's own error, and when no answer came back. */
        public readonly ?int $status = null,
        public readonly ?string $code = null,
        public readonly ?string $decline = null,
        public readonly ?string $advice = null,
        /** No definite answer: no reply, a server error, a conflict or a rate limit. The request may still have landed. */
        public readonly bool $unknown = false,
        /** Stripe refused the currency for this card or account. */
        public readonly bool $currency = false,
        public readonly ?string $type = null,
        /** No answer to this request: no usable reply, a rate limit or a server error. It can work later. */
        private readonly bool $unavailable = false,
        /** Stripe repeated the reply it had stored for this request's key, for as long as the key lives. */
        private readonly bool $replayed = false,
        private readonly ?string $cardMessage = null,
    ) {}

    public static function ofReply(?ApiErrorException $e, bool $replayed = false): self
    {
        $error = $e?->getError();
        $code = self::text($error->code ?? null);
        $type = self::text($error->type ?? null);
        $message = self::text($error->message ?? null);
        if ($code === null && $type === null && $message === null) return new self(unknown: true, unavailable: true, replayed: $replayed);

        $status = $e->getHttpStatus();
        $unavailable = $status === 429 || $status >= 500;
        return new self($status, $code, self::text($error->decline_code ?? null), self::text($error->advice_code ?? null),
            unknown: $unavailable || $status < 400 || $status === 409, unavailable: $unavailable,
            currency: str_contains($message ?? '', 'The currency provided'),
            type: $type, replayed: $replayed, cardMessage: $type === 'card_error' || CardLimits::bankCheck($code) ? $message : null);
    }

    /** Customer-facing text for the card setup response. */
    public function cardMessage(): ?string { return $this->cardMessage; }

    /** A payment's own error (its last_payment_error), from a definite read. */
    public static function ofPayment(mixed $error): self
    {
        return new self(code: self::text($error->code ?? null), decline: self::text($error->decline_code ?? null),
            advice: self::text($error->advice_code ?? null));
    }

    /** This refusal, with the payment's own error naming any code the reply left out. */
    public function withPayment(mixed $error): self
    {
        $payment = self::ofPayment($error);
        return new self($this->status, $this->code ?? $payment->code, $this->decline ?? $payment->decline,
            $this->advice ?? $payment->advice, $this->unknown, $this->currency);
    }

    /** Log context for a failed request: never the reply or the URL, which can carry provider ids. */
    public function context(): array { return ['http_status' => $this->status, 'code' => $this->code]; }

    /** Reports an unexpected failure of $step; one caused by a Stripe request logs a warning with this context instead. */
    public static function report(\Throwable $e, string $step, array $context = []): void
    {
        for ($cause = $e; $cause && !$cause instanceof RequestException; $cause = $cause->getPrevious());
        if (!$cause) report($e);
        else \Illuminate\Support\Facades\Log::warning('AeStripe ' . $step . ': Stripe request failed', $context + $cause->error->context());
    }

    /** Stripe says it has no such object. */
    public function missing(): bool { return $this->status === 404 && $this->code === 'resource_missing'; }

    /** Stripe refused this account's key or its permissions. */
    public function accessRefused(): bool
    {
        return $this->status === 401 || $this->status === 403;
    }

    /** Stripe didn't answer this request or refused the key, so nothing about its payment or card was decided. */
    public function undecided(): bool { return $this->unavailable || $this->accessRefused(); }

    /** Stripe as a whole is down: no reply, or a server error of now. A scheduled run asks Stripe nothing more. */
    public function outage(): bool { return $this->unavailable && !$this->replayed && $this->status !== 429; }

    /**
     * The next request of the same kind would fail the same way now, so its step stops here: an outage, a rate limit, or a
     * key refused, perhaps only for this kind. A stored reply, a busy object and any other error are about their own payment or card.
     */
    public function stopsRun(): bool
    {
        return $this->undecided() && !$this->replayed && $this->code !== 'lock_timeout';
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
