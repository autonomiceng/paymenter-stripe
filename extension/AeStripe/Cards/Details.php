<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\Payments\Rules;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\ErrorRead;

use Carbon\Carbon;

/** What a payment method is called: a saved method's name, type and expiry, a payment row's label and its decline reason. */
final class Details
{
    public static function getPaymentDetails($paymentMethod)
    {
        $linkEmail = $paymentMethod->link->email ?? $paymentMethod->billing_details->email ?? null;
        if (is_string($linkEmail) && filter_var($linkEmail, FILTER_VALIDATE_EMAIL)) {
            [$local, $domain] = explode('@', $linkEmail, 2);
            $linkEmail = substr($local, 0, 1) . '***@' . $domain;
        } else {
            $linkEmail = null;
        }
        $name = match ($paymentMethod->type) {
            'link' => $linkEmail ? 'Link (' . $linkEmail . ')' : 'Link',
            'card' => match ($paymentMethod->card->brand) {
                'amex' => 'American Express',
                'diners' => 'Diners Club',
                'discover' => 'Discover',
                'jcb' => 'JCB',
                'mastercard' => 'Mastercard',
                'unionpay' => 'UnionPay',
                'visa' => 'Visa',
                default => ucfirst($paymentMethod->card->brand),
            } . ' **** ' . $paymentMethod->card->last4,

            'sepa_debit' => 'SEPA Direct Debit **** ' . $paymentMethod->sepa_debit->last4,
            'ideal' => 'iDEAL **** ' . $paymentMethod->ideal->bank_code,
            'bancontact' => 'Bancontact **** ' . $paymentMethod->bancontact->bank_code,
            'sofort' => 'SOFORT **** ' . strtoupper($paymentMethod->sofort->country),
            'us_bank_account' => 'US Bank Account **** ' . $paymentMethod->us_bank_account->last4,
            'bacs_debit' => 'Bacs Direct Debit **** ' . $paymentMethod->bacs_debit->last4,
            'au_becs_debit' => 'BECS Direct Debit **** ' . $paymentMethod->au_becs_debit->last4,

            default => ucfirst(str_replace('_', ' ', $paymentMethod->type)),
        };
        $type = match ($paymentMethod->type) {
            'card' => $paymentMethod->card->brand,
            // For the others, just return the type as is
            default => $paymentMethod->type,
        };
        $expiry = null;
        if ($paymentMethod->type === 'card' && isset($paymentMethod->card->exp_year, $paymentMethod->card->exp_month)) {
            $expiry = Carbon::createFromDate(
                $paymentMethod->card->exp_year,
                $paymentMethod->card->exp_month,
                1
            )->endOfMonth()->format('Y-m-d');
        }

        return [
            'name' => $name,
            'type' => $type,
            'expiry' => $expiry,
        ];

    }

    /** A stored name as text and mail write it, "Visa ending in 4242"; null when it has no last four digits. */
    public static function endingIn(?string $name): ?string
    {
        return preg_match('/^(.+?) \*{4} ?([0-9]{4})$/D', (string) $name, $card) ? $card[1] . ' ending in ' . $card[2] : null;
    }

    public static function transactionMethodLabel($details): ?string
    {
        if (!is_object($details) || !is_string($details->type ?? null) || $details->type === '') return null;
        $type = $details->type;
        // Charge details can omit expiry and billing details present on a saved PaymentMethod.
        if ($type === 'card' && (!is_string($details->card->brand ?? null)
            || !preg_match('/^[0-9]{4}$/D', $details->card->last4 ?? ''))) return null;
        if (in_array($type, ['sepa_debit', 'us_bank_account', 'bacs_debit', 'au_becs_debit'], true)
            && !preg_match('/^[0-9]{4}$/D', $details->{$type}->last4 ?? '')) return null;
        if ($type === 'ideal' && !isset($details->ideal->bank_code)) return null;
        if ($type === 'bancontact' && !isset($details->bancontact->bank_code)) return null;
        if ($type === 'sofort' && !isset($details->sofort->country)) return null;
        $label = self::getPaymentDetails($details)['name'];
        return strlen($label) <= 255 ? $label : null;
    }

    public static function transactionFailureReason($intent): string
    {
        return Rules::paymentRowLabel(ErrorRead::ofPayment($intent->last_payment_error ?? null));
    }

    public static function savedMethodIdentity($method): ?string
    {
        $linkEmail = strtolower(trim((string) ($method->link->email ?? '')));
        $identity = match ($method->type ?? null) {
            'card' => empty($method->card->fingerprint) ? null : $method->card->fingerprint,
            // Only Stripe's Link account email identifies the account. Billing contact email does not.
            'link' => filter_var($linkEmail, FILTER_VALIDATE_EMAIL) ? $linkEmail : null,
            default => null,
        };
        return $identity === null ? null : hash('sha256', $method->type . ':' . $identity);
    }

    public static function methodCustomerMatches($user, $method): bool
    {
        if (!Customers::owns($user, $method)) {
            \Illuminate\Support\Facades\Log::warning('AeStripe saved method customer mismatch', ['user_id' => $user->id]);
            return false;
        }
        return true;
    }
}
