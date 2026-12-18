<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\IntegerOverflowException;
use Brick\Math\RoundingMode;

/** Stripe's integer minor units for an amount and currency, and the one way people see such an amount. Pure. */
final class Money
{
    // UGX and ISK forbid fractions but retain a two-decimal API representation.
    private const ZERO_DECIMAL = ['bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga',
        'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf'];
    // Stripe counts these in thousandths and requires a last digit of zero; the store prices them to two decimals.
    private const THREE_DECIMAL = ['bhd', 'jod', 'kwd', 'omr', 'tnd'];

    public static function toMinorUnits(string|int|float $amount, string $currency): int
    {
        // Normalize binary float noise; decimal strings are rounded directly, without a float cast.
        $decimal = is_float($amount) ? sprintf('%.12F', $amount) : (string) $amount;
        if (!preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $decimal)) {
            throw new \InvalidArgumentException('Invalid payment amount');
        }
        $currency = strtolower($currency);
        $places = self::currencyDecimals($currency);
        $multiplier = match (true) {
            $currency === 'isk', $currency === 'ugx' => 100,
            in_array($currency, self::THREE_DECIMAL, true) => 10,
            default => 1,
        };
        try {
            return BigDecimal::of($decimal)
                ->toScale($places, RoundingMode::HalfUp)
                ->getUnscaledValue()
                ->multipliedBy($multiplier)
                ->toInt();
        } catch (IntegerOverflowException) {
            throw new \InvalidArgumentException('Payment amount too large');
        }
    }

    public static function currencyDecimals(string $currency): int
    {
        return in_array(strtolower($currency), ['isk', ...self::ZERO_DECIMAL], true) ? 0 : 2;
    }

    public static function fromMinorUnits(int $amount, string $currency): float
    {
        if (in_array(strtolower($currency), self::THREE_DECIMAL, true)) return $amount / 1000;
        return $amount / (!in_array(strtolower($currency), ['isk', 'ugx'], true)
            && in_array(strtolower($currency), self::ZERO_DECIMAL, true) ? 1 : 100);
    }

    /**
     * An amount for people, at its currency's own decimals: the store's price style ("$120.00") when it is in the
     * invoice currency and that currency has a symbol, otherwise with its code ("120.00 USD").
     */
    public static function display(int $minor, string $currency, $invoice = null): string
    {
        $value = self::fromMinorUnits($minor, $currency);
        $decimals = self::currencyDecimals($currency);
        $store = strtolower((string) ($invoice->currency_code ?? '')) === strtolower($currency) ? ($invoice->currency ?? null) : null;
        if (!$store || ((string) ($store->prefix ?? '') === '' && (string) ($store->suffix ?? '') === '')) {
            return number_format($value, $decimals, '.', '') . ' ' . strtoupper($currency);
        }
        [$point, $thousands] = match ($store->format ?? null) {
            '1.000,00' => [',', '.'], '1 000,00' => [',', ' '], '1 000.00' => ['.', ' '], default => ['.', ','],
        };
        return $store->prefix . number_format($value, $decimals, $point, $thousands) . $store->suffix;
    }
}
