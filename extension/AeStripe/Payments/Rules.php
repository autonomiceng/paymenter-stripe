<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Money;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{IntentFact, IntentRead};

use Illuminate\Http\Client\RequestException;

/** Payment checks and the customer words for refused, pending and held payments. */
final class Rules
{
    private const SEND_ANSWER_SECONDS = 600;

    public static function definitePaymentRefusal(RequestException $e): bool
    {
        return $e->response->status() >= 400 && $e->response->status() < 500 && !in_array($e->response->status(), [409, 429], true);
    }

    public static function paymentRefusalReason(RequestException $e, $invoice, ?string $fallbackCode = null, ?string $fallbackDecline = null): string
    {
        if (str_contains($e->response->json('error.message') ?? '', 'The currency provided')) return "This card can't be charged in " . $invoice->currency_code . '. Use another payment method.';
        if (in_array($e->response->status(), [401, 403], true)) return 'Payments are paused. Please check back later or contact support.';
        return self::paymentFailureReason($e->response->json('error.code') ?? $fallbackCode, $e->response->json('error.decline_code') ?? $fallbackDecline);
    }

    /** The customer's words for a refusal. The decline code, when Stripe sends one, names the real reason. */
    public static function paymentFailureReason(?string $code, ?string $declineCode = null): string
    {
        if ($declineCode === 'insufficient_funds') return 'Insufficient funds. Try a different card, or contact your bank.';
        if ($code === 'payment_intent_authentication_failure' || $declineCode === 'authentication_required') {
            return 'Your bank did not confirm this payment. You were not charged. Try again or use a different card.';
        }
        return match ($code) {
            'amount_too_small' => "This balance is below Stripe's minimum. Use account credit or contact support to pay it.",
            'card_declined' => 'Your bank declined this card. Try a different card, or contact your bank.',
            'expired_card' => 'This card has expired. Choose another payment method.',
            'resource_missing' => 'The saved payment details are no longer available. Choose another payment method.',
            default => 'Stripe refused this payment. Choose another payment method or contact support.',
        };
    }

    public static function paymentPending(string $message = 'Payment pending. Refresh the invoice to check its status.'): never
    {
        throw new PaymentPendingException($message);
    }

    public static function paymentReconcileMessage(): never
    {
        self::paymentPending('Payment needs review. Contact support to check this payment.');
    }

    public static function processingPayment($invoice, string $intentId): bool
    {
        return $invoice->transactions()->where('transaction_id', $intentId)->where('status', 'processing')->exists();
    }

    public static function checkoutPaymentData($invoice, int $amount, string $customer): array
    {
        return [
            'description' => __('invoices.payment_for_invoice', ['number' => $invoice->number ?? $invoice->id]),
            'amount' => $amount, 'currency' => $invoice->currency_code,
            'metadata' => ['invoice_id' => $invoice->id, 'ae_stripe_gateway' => '1'],
            'customer' => $customer,
        ];
    }

    /**
     * The amount being authorised, in the store's own price style ("$120.00") when the charge is in the invoice
     * currency and that currency has a symbol, otherwise with its code ("120.00 USD").
     */
    public static function paymentAmountLabel($intent, $invoice): string
    {
        $value = Money::fromMinorUnits($intent->amount, $intent->currency);
        $decimals = Money::currencyDecimals($intent->currency);
        $currency = strtolower((string) ($invoice->currency_code ?? '')) === strtolower((string) $intent->currency)
            ? ($invoice->currency ?? null) : null;
        if (!$currency || ((string) ($currency->prefix ?? '') === '' && (string) ($currency->suffix ?? '') === '')) {
            return number_format($value, $decimals, '.', '') . ' ' . strtoupper($intent->currency);
        }
        [$point, $thousands] = match ($currency->format ?? null) {
            '1.000,00' => [',', '.'], '1 000,00' => [',', ' '], '1 000.00' => ['.', ' '], default => ['.', ','],
        };
        return $currency->prefix . number_format($value, $decimals, $point, $thousands) . $currency->suffix;
    }

    public static function canCancelPayment($intent): bool
    {
        $fact = IntentFact::of($intent);
        return $fact->received === 0 && in_array(Attempt::rule($fact), [Outcome::Action, Outcome::Pending, Outcome::Declined], true);
    }

    public static function paymentMatchesAttempt($intent, $user, $invoice, ?object $attempt): bool
    {
        return $attempt?->intent_id !== null && ($intent->id ?? null) === $attempt->intent_id
            && in_array($intent->metadata->invoice_id ?? null, [$invoice->id, (string) $invoice->id], true)
            && ($intent->customer ?? null) === $attempt->customer;
    }

    public static function verifiedPaymentCancellation($intent, $user, $invoice, ?object $attempt): bool
    {
        return IntentRead::classify($intent) === IntentRead::Canceled && ($intent->amount_received ?? null) === 0
            && self::paymentMatchesAttempt($intent, $user, $invoice, $attempt);
    }

    /**
     * Automatic callers leave a send alone until its answer is overdue: Stripe answers or times out within seconds, so
     * after ten minutes the send was interrupted. A row already retiring was ruled on, and no Confirm can claim it.
     */
    public static function canCancelAttemptAutomatically(object $stored, ?array $scan): bool
    {
        if ($scan !== null && !Attempt::same($stored, $scan['attempt'])) return false;
        if ($stored->state === 'retiring') return true;
        return ($scan === null || $stored->state === $scan['attempt']->state)
            && ($stored->state !== 'sent' || $stored->sent_at < time() - self::SEND_ANSWER_SECONDS);
    }
}
