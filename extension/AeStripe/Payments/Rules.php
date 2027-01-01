<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException;
use Paymenter\Extensions\Gateways\AeStripe\Contracts\AccountPolicy;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{ErrorRead, IntentFact, IntentRead};

/** Payment checks, and the words for refused, pending and held payments: the customer's and the payment row's. */
final class Rules
{
    public const SEND_ANSWER_SECONDS = 600;

    private const DECLINED = 'This payment was declined.';
    public const PAUSED = 'Payments are paused. Try again later or open a ticket.';
    public const REVIEW = 'Open a ticket so we can review this payment.';
    /** On the invoice itself while a sent payment is on hold. Staff already have its notice. */
    public const UNDER_REVIEW = 'We are reviewing your last payment. Do not pay again.';
    public const PENDING = 'Checking payment. Refresh the invoice to check its status.';
    public const PROCESSING = 'Payment processing. Refresh the invoice to check its status.';
    public const AUTO_PAY_STOPPED = 'Auto Pay stopped for this renewal.';
    public const PAY_RENEWAL = self::AUTO_PAY_STOPPED . ' Open the invoice to pay the amount due.';
    public const AUTO_PAY_CHARGING = 'Auto Pay is charging this invoice. Refresh the invoice to check its status.';
    public const CHANGED = 'Payment changed. Refresh the invoice to check its status.';
    public const CHECKING = 'Checking this payment. Refresh the invoice for its status.';
    /** Stripe's answer never came: the payment may have gone through, so these words must stop a second one. */
    public const UNCONFIRMED = "We couldn't confirm this payment. Refresh the invoice before paying again.";
    public const NO_PAYMENT_DUE = 'This invoice has no payment due. Refresh the invoice.';
    public const CHECKING_EARLIER = 'We are checking the earlier payment. Refresh the invoice for its status.';
    public const BANK_DECLINED = 'Your bank declined this card. Try a different card, or contact your bank.';
    public const NOT_COMPLETED = 'This payment was not completed. Refresh the invoice to try another payment.';
    /** Only for a payment Stripe reports with no funds taken. */
    public const NOT_CHARGED = 'Your last payment was not completed. You were not charged.';
    /** Stays true when another tab finishes the check. A new Pay reads that payment first, then cancels it. */
    public const BANK_CHECK_OPEN = 'Your bank asked you to confirm your last payment. If you did not finish, pay again.';
    /** Refusals on a one-time-only account: paying an invoice, then adding a card or turning on Auto Pay. */
    public const ONE_TIME_PAYMENT = 'This account takes one-time payments only. Pay with a card without saving it.';
    public const ONE_TIME_ONLY = 'Saving cards and Auto Pay are off for this account. Pay each invoice once from its invoice page.';

    /**
     * The host's AccountPolicy. A one-time-only account gets no Save or Auto Pay in the pay dialog and is refused a
     * card setup, Auto Pay on and a saved-card charge; a payment or setup it started earlier settles but keeps no card.
     */
    public static function oneTimeOnly($user): bool
    {
        return app()->bound(AccountPolicy::class) && app(AccountPolicy::class)->oneTimeOnly($user);
    }

    /** The customer's words for a refusal, with their next step. */
    public static function paymentFailureReason(ErrorRead $error, $invoice): string
    {
        if ($error->currency) return "This card can't be charged in " . $invoice->currency_code . '. Use another payment method.';
        if ($error->accessRefused()) return self::PAUSED;
        return self::refusal($error)[1];
    }

    /** The short reason on a failed payment row. */
    public static function paymentRowLabel(ErrorRead $error): string
    {
        return self::refusal($error)[0];
    }

    /** [row label, customer reason] from one fact. The decline code, when it names a reason, wins over the error code. */
    private static function refusal(ErrorRead $error): array
    {
        foreach ([$error->decline, $error->code] as $fact) {
            $words = match ($fact) {
                'insufficient_funds' => ['Insufficient funds.', 'Insufficient funds. Try a different card, or contact your bank.'],
                'authentication_required', 'payment_intent_authentication_failure' => ["The bank's check wasn't completed.",
                    'Your bank did not confirm this payment. You were not charged. Try again or use a different card.'],
                'expired_card' => ['This card has expired.', 'This card has expired. Choose another payment method.'],
                'incorrect_cvc', 'invalid_cvc' => ['The card security code is incorrect.', 'The card security code is incorrect. Check it, or use a different card.'],
                'incorrect_zip' => ['The billing postal code is incorrect.', 'The billing postal code is incorrect. Check it, or use a different card.'],
                'processing_error', 'issuer_not_available', 'try_again_later' => ['The card issuer could not process this payment.',
                    'The card issuer could not process this payment. Try again later, or use a different card.'],
                'card_declined' => [self::DECLINED, self::BANK_DECLINED],
                'amount_too_small' => [self::DECLINED, "This balance is below Stripe's minimum. Use account credit or open a ticket to pay it."],
                'resource_missing' => [self::DECLINED, 'The saved payment details are no longer available. Choose another payment method.'],
                default => null,
            };
            if ($words) return $words;
        }
        return [self::DECLINED, 'Stripe refused this payment. Choose another payment method or open a ticket.'];
    }

    /** Staff only. A generic decline can come from the issuer or Stripe. Only the Charge identifies a block. */
    private const STAFF_FAILURES = [
        'generic_decline' => ['No reason given', 'No reason given. Ask the customer to call their bank.'],
        'transaction_not_allowed' => ['Payment not allowed', 'Payment not allowed. Ask the customer to call their bank.'],
        'card_not_supported' => ['Purchase not supported', 'This card cannot make this purchase. Ask for another payment method.'],
        'currency_not_supported' => ['Currency not supported', 'This card cannot pay in this currency. Ask for another payment method.'],
        'card_velocity_exceeded' => ['Card limit reached', 'Card limit reached. Ask the customer to check with their bank.'],
        'withdrawal_count_limit_exceeded' => ['Card limit reached', 'Card limit reached. Ask for another payment method.'],
        'lost_card' => ['Card reported lost', 'Card reported lost. Ask for another payment method.'],
        'stolen_card' => ['Card reported stolen', 'Card reported stolen. Ask for another payment method.'],
        'restricted_card' => ['Card restricted', 'Card restricted. Ask the customer to call their bank.'],
        'fraudulent' => ['Suspected fraud', 'Suspected fraud. Review the payment before accepting another.'],
        'do_not_try_again' => ['Do not retry', 'Do not retry this card. Ask for another payment method.'],
        'high_risk' => ['High risk', 'Stripe blocked a high-risk payment. Review it before retrying.'],
        'blocked' => ['Blocked by Stripe', 'Stripe blocked this payment. Ask for another payment method.'],
        'insufficient_funds' => ['Insufficient funds', 'Insufficient funds. Ask for another payment method.'],
        'expired_card' => ['Card expired', 'Card expired. Ask for another payment method.'],
        'confirm_card_data' => [self::DECLINED, self::DECLINED],
        'incorrect_number' => [self::DECLINED, self::DECLINED],
        'incorrect_cvc' => ['Incorrect security code', 'Ask the customer to check the card security code.'],
        'incorrect_zip' => ['Incorrect postal code', 'Ask the customer to check the billing postal code.'],
        'authentication_required' => ['Bank check incomplete', 'Ask the customer to complete the bank check on the invoice.'],
        'processing_error' => ['Processing error', 'Payment could not be processed. Try again later.'],
    ];

    /**
     * Only a temporary decline can start a retry. A confirmed block or no-retry instruction also stops a waiting one.
     * @return array{staff: string, reason: string, retry: bool, stop: bool}
     */
    public static function assessFailure(object $intent): array
    {
        $error = ErrorRead::ofPayment($intent->last_payment_error ?? null);
        $outcome = $intent->latest_charge->outcome ?? null;
        $advice = [$error->advice, $outcome->advice_code ?? null];
        $neverRetry = in_array('do_not_try_again', $advice, true);
        $checkDetails = in_array('confirm_card_data', $advice, true);
        $blocked = ($outcome->type ?? null) === 'blocked';
        $stop = $blocked || $neverRetry || $checkDetails;
        $retry = !$stop && in_array($error->code, ['card_declined', 'processing_error'], true)
            && in_array($error->decline, [null, 'generic_decline', 'insufficient_funds', 'issuer_not_available', 'processing_error', 'try_again_later'], true);
        if ($blocked) {
            $highRisk = ($outcome->reason ?? null) === 'highest_risk_level' || ($outcome->risk_level ?? null) === 'highest';
            $staff = $highRisk ? 'high_risk' : 'blocked';
        } else $staff = self::staffFailureCode($error, $outcome, $neverRetry, $checkDetails);
        return ['staff' => $staff, 'reason' => self::paymentRowLabel($error), 'retry' => $retry, 'stop' => $stop];
    }

    /** https://docs.stripe.com/declines/codes and https://docs.stripe.com/declines/how-declines-work */
    private static function staffFailureCode(ErrorRead $error, $outcome, bool $neverRetry, bool $checkDetails): string
    {
        foreach ([$error->decline, $outcome->reason ?? null, $error->code] as $code) {
            if (!is_string($code)) continue;
            $key = match ($code) {
                'revocation_of_authorization', 'revocation_of_all_authorizations', 'stop_payment_order' => 'do_not_try_again',
                'pickup_card' => 'restricted_card',
                'not_permitted', 'service_not_allowed' => 'transaction_not_allowed',
                'invalid_cvc' => 'incorrect_cvc',
                'invalid_number' => 'incorrect_number',
                'payment_intent_authentication_failure' => 'authentication_required',
                'issuer_not_available', 'try_again_later' => 'processing_error',
                'high_risk', 'blocked' => null,
                default => $code,
            };
            if (!isset(self::STAFF_FAILURES[$key])) continue;
            if ($checkDetails && $key === 'generic_decline') continue;
            if ($neverRetry && !in_array($key, ['lost_card', 'stolen_card', 'fraudulent', 'expired_card'], true)) return 'do_not_try_again';
            return $key;
        }
        if ($neverRetry) return 'do_not_try_again';
        return $checkDetails ? 'confirm_card_data' : 'generic_decline';
    }

    /** @return array{short: string, detail: string} */
    public static function staffFailureWords(string $code): array
    {
        [$short, $detail] = self::STAFF_FAILURES[$code] ?? self::STAFF_FAILURES['generic_decline'];
        return compact('short', 'detail');
    }

    public static function paymentPending(string $message = self::PENDING): never
    {
        throw new PaymentPendingException($message);
    }

    /** A payment known to be processing (Outcome::Funds), as against one whose outcome is still being checked. */
    public static function paymentProcessing(): never
    {
        throw new PaymentPendingException(self::PROCESSING, processing: true);
    }

    /** A scheduled renewal owns the invoice: its next charge date (epoch seconds) when one is set. */
    public static function autoPayScheduled(?int $due): never
    {
        self::paymentPending($due !== null && $due > time() ? 'Auto Pay will charge this invoice on ' . date('M j, Y', $due) . '.' : self::AUTO_PAY_CHARGING);
    }

    public static function paymentReconcileMessage(): never
    {
        self::paymentPending(self::REVIEW);
    }

    /** Whether staff must check a payment before the invoice takes a card. An open return or dispute ($held) stops a new payment, not the one $attempt has at Stripe. */
    public static function needsReview(?object $attempt, bool $held): bool
    {
        return Attempt::inReview($attempt) || $held && !$attempt?->intent_id;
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

    public static function canCancelPayment($intent): bool
    {
        $fact = IntentFact::of($intent);
        return $fact->received === 0 && $fact->read !== IntentRead::Unknown && in_array(Attempt::rule($fact), [Outcome::Action, Outcome::Pending, Outcome::Declined], true);
    }

    public static function paymentMatchesAttempt($intent, $invoice, ?object $attempt): bool
    {
        return $attempt?->intent_id !== null && ($intent->id ?? null) === $attempt->intent_id
            && in_array($intent->metadata->invoice_id ?? null, [$invoice->id, (string) $invoice->id], true)
            && ($intent->customer ?? null) === $attempt->customer;
    }

    public static function verifiedPaymentCancellation($intent, $invoice, ?object $attempt): bool
    {
        return IntentRead::classify($intent) === IntentRead::Canceled && ($intent->amount_received ?? null) === 0
            && self::paymentMatchesAttempt($intent, $invoice, $attempt);
    }

    public static function awaitingConfirm(object $stored): bool
    {
        return $stored->state === AttemptState::Sent && $stored->sent_at >= time() - self::SEND_ANSWER_SECONDS;
    }

    /**
     * Every caller waits for the claimed Confirm, including the one after a bank check. After ten minutes an
     * interrupted send may be checked and canceled at Stripe. Time alone never proves the invoice is free.
     * A retiring row already passed this check and can no longer claim a Confirm.
     */
    public static function canRetireAttempt(object $stored, ?array $scan): bool
    {
        if ($scan !== null && !Attempt::same($stored, $scan['attempt'])) return false;
        if ($stored->state === AttemptState::Retiring) return true;
        return ($scan === null || $stored->state === $scan['attempt']->state) && !self::awaitingConfirm($stored);
    }
}
