<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Outcome, PaymentLock};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{IntentFact, IntentRead};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;

trait PaymentActions
{
    /**
     * Marks the row retiring under the lock, which keeps Confirm and Domains off it, then sends the cancel. A held row
     * stays held. Stripe refuses a repeated cancel, so no key is stored: each caller checks the answer, or reads the
     * intent again, under its own final lock. $revoked: the send that lost its authority, with the $reason to tell.
     */
    private function sendPaymentCancellation($invoice, $intent, ?object $revoked = null, ?object $closing = null, bool $staffRelease = false, ?array $scan = null, bool $automated = false, ?string $reason = null)
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        if (!isset($intent->amount_received) && !IntentRead::classify($intent)->paidOrPending())
            $this->paymentPending();
        if (!$this->canCancelPayment($intent)) return $intent;
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($intent, $revoked, $closing, $staffRelease, $scan, $automated, $reason) {
            $attempt = Attempt::find($user, $current);
            if ($closing !== null && (!Attempt::same($attempt, $closing)
                || !$this->paymentMatchesAttempt($intent, $user, $current, $attempt)
                || $staffRelease && $attempt->state !== 'hold')) {
                $this->paymentPending('The held payment could not be verified. Check it again.');
            }
            if ($revoked !== null && (!Attempt::same($attempt, $revoked)
                || !$this->paymentMatchesAttempt($intent, $user, $current, $attempt))) $this->paymentPending();
            if (($automated || $scan !== null) && !$this->canCancelAttemptAutomatically($attempt, $scan)) $this->paymentPending();
            if ($closing !== null && !empty($scan['retire']) && !$this->shouldRetireScannedAttempt($current, $attempt)) $this->paymentPending();
            if ($attempt?->intent_id !== $intent->id) $this->paymentPending('Payment changed. Refresh the invoice to check its status.');
            // Stripe has just said no funds are on the way, so retiring is now the row's one state.
            if ($attempt->state !== 'hold') Attempt::retire($current, $reason);
        });
        return $this->client->request('post', '/payment_intents/' . $intent->id . '/cancel', [], 'action_' . bin2hex(random_bytes(16)));
    }

    private function canCancelPayment($intent): bool
    {
        $fact = IntentFact::of($intent);
        return $fact->received === 0 && in_array(Attempt::rule($fact), [Outcome::Action, Outcome::Pending, Outcome::Declined], true);
    }

    private function paymentMatchesAttempt($intent, $user, $invoice, ?object $attempt): bool
    {
        return $attempt?->intent_id !== null && ($intent->id ?? null) === $attempt->intent_id
            && in_array($intent->metadata->invoice_id ?? null, [$invoice->id, (string) $invoice->id], true)
            && ($intent->customer ?? null) === $attempt->customer;
    }

    private function verifiedPaymentCancellation($intent, $user, $invoice, ?object $attempt): bool
    {
        return IntentRead::classify($intent) === IntentRead::Canceled && ($intent->amount_received ?? null) === 0
            && $this->paymentMatchesAttempt($intent, $user, $invoice, $attempt);
    }

    /** Ends a row whose cancel Stripe confirmed with no funds. A send retired for lost authority tells the customer why. */
    private function endCanceledAttempt($user, $invoice, object $attempt, ?string $notice = null): void
    {
        $notice ??= $attempt->state === 'retiring' ? $attempt->reason : null;
        if ($notice !== null && $invoice->status === 'pending' && Ledger::paymentBalance($invoice) > 0) $this->queueRefusalNotice($invoice, $notice, $attempt->key);
        $this->endAttempt($user, $invoice, unfunded: $notice === null);
    }
}
