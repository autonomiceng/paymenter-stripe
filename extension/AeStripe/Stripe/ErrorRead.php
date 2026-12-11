<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use Illuminate\Http\Client\{ConnectionException, RequestException};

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
    ) {}

    /** A failed request. Only a 4xx other than a conflict or a rate limit is Stripe's definite refusal. */
    public static function ofRequest(RequestException|ConnectionException $e): self
    {
        if (!$e instanceof RequestException) return new self(unknown: true);
        $status = $e->response->status();
        $field = fn (string $name) => self::text($e->response->json('error.' . $name));
        return new self($status, $field('code'), $field('decline_code'), $field('advice_code'),
            unknown: $status < 400 || $status >= 500 || in_array($status, [409, 429], true),
            currency: str_contains($field('message') ?? '', 'The currency provided'));
    }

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
        for ($cause = $e; $cause && !$cause instanceof RequestException && !$cause instanceof ConnectionException; $cause = $cause->getPrevious());
        if (!$cause) report($e);
        else \Illuminate\Support\Facades\Log::warning('AeStripe ' . $step . ': Stripe request failed', $context + self::ofRequest($cause)->context());
    }

    /** Stripe has no object with the requested id. */
    public function missing(): bool
    {
        return $this->status === 404 && $this->code === 'resource_missing';
    }

    /** Stripe refused this account's key or its permissions. */
    public function accessRefused(): bool
    {
        return $this->status === 401 || $this->status === 403;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
