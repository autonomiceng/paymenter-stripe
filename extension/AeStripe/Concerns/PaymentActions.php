<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Outcome};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{IntentFact, IntentRead};

trait PaymentActions
{
    /**
     * Marks the row retiring under the lock, which keeps Confirm and Domains off it, then sends the cancel. A held row
     * stays held. Stripe refuses a repeated cancel, so no key is stored: each caller checks the answer, or reads the
     * intent again, under its own final lock. $revoked: the send that lost its authority, with the reason to tell.
     */
    private function sendPaymentCancellation($invoice, $intent, ?array $revoked = null, ?array $closing = null, bool $staffRelease = false, ?array $scan = null, bool $automated = false)
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        if (!isset($intent->amount_received) && !IntentRead::classify($intent)->paidOrPending())
            $this->paymentPending();
        if (!$this->canCancelPayment($intent)) return $intent;
        $this->withPaymentLock($invoice, function ($user, $current) use ($intent, $revoked, $closing, $staffRelease, $scan, $automated) {
            $attempt = $this->readPaymentAttempt($user, $current);
            if ($closing !== null && (!$this->samePaymentCommand($attempt, $closing)
                || !$this->paymentMatchesAttempt($intent, $user, $current, $attempt)
                || $staffRelease && ($attempt['state'] ?? null) !== 'reconcile')) {
                $this->paymentPending('The held payment could not be verified. Check it again.');
            }
            if ($revoked !== null && (!$this->samePaymentCommand($attempt, $revoked)
                || !$this->paymentMatchesAttempt($intent, $user, $current, $attempt))) $this->paymentPending();
            if (($automated || $scan !== null) && !$this->canCancelAttemptAutomatically($attempt, $scan)) $this->paymentPending();
            if ($closing !== null && !empty($scan['retire']) && !$this->shouldRetireScannedAttempt($current, $attempt)) $this->paymentPending();
            if (($attempt['intent'] ?? null) !== $intent->id) $this->paymentPending('Payment changed. Refresh the invoice to check its status.');
            if (!empty($attempt['state'])) return;
            // Stripe has just said no funds are on the way, so retiring is now the row's one state.
            unset($attempt['funds_pending']);
            $this->writePaymentAttempt($user, $current, ['retire' => true, 'retry' => true]
                + ($revoked === null ? [] : ['reason' => $revoked['reason']]) + $attempt);
        });
        return $this->request('post', '/payment_intents/' . $intent->id . '/cancel', [], 'action_' . bin2hex(random_bytes(16)));
    }

    private function canCancelPayment($intent): bool
    {
        $fact = IntentFact::of($intent);
        return $fact->received === 0 && in_array(Attempt::rule($fact), [Outcome::Action, Outcome::Pending, Outcome::Declined], true);
    }

    private function paymentMatchesAttempt($intent, $user, $invoice, array $attempt): bool
    {
        $customer = $attempt['params']['customer'] ?? $this->lockedUserProperty($user, 'stripe_id')?->value;
        return isset($attempt['intent']) && ($intent->id ?? null) === $attempt['intent']
            && in_array($intent->metadata->invoice_id ?? null, [$invoice->id, (string) $invoice->id], true)
            && $customer && ($intent->customer ?? null) === $customer
            && ($intent->currency ?? null) === strtolower($attempt['params']['currency'] ?? $invoice->currency_code);
    }

    private function verifiedPaymentCancellation($intent, $user, $invoice, array $attempt): bool
    {
        return IntentRead::classify($intent) === IntentRead::Canceled && ($intent->amount_received ?? null) === 0
            && $this->paymentMatchesAttempt($intent, $user, $invoice, $attempt);
    }

    /** Ends a row whose cancel Stripe confirmed with no funds. A send retired for lost authority tells the customer why. */
    private function endCanceledAttempt($user, $invoice, array $attempt, ?string $notice = null): void
    {
        $notice ??= empty($attempt['retire']) ? null : $attempt['reason'] ?? null;
        if ($notice !== null && $invoice->status === 'pending' && $this->paymentBalance($invoice) > 0) $this->queueRefusalNotice($invoice, $notice, $attempt['key']);
        $this->endPaymentAttempt($user, $invoice, $attempt, retiredWithoutFunds: $notice === null);
    }
}
