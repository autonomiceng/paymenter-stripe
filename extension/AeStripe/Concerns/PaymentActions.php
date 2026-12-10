<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, PaymentLock, Rules};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentRead;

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
            Rules::paymentPending();
        if (!Rules::canCancelPayment($intent)) return $intent;
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($intent, $revoked, $closing, $staffRelease, $scan, $automated, $reason) {
            $attempt = Attempt::find($user, $current);
            if ($closing !== null && (!Attempt::same($attempt, $closing)
                || !Rules::paymentMatchesAttempt($intent, $user, $current, $attempt)
                || $staffRelease && $attempt->state !== 'hold')) {
                Rules::paymentPending('The held payment could not be verified. Check it again.');
            }
            if ($revoked !== null && (!Attempt::same($attempt, $revoked)
                || !Rules::paymentMatchesAttempt($intent, $user, $current, $attempt))) Rules::paymentPending();
            if (($automated || $scan !== null) && !Rules::canCancelAttemptAutomatically($attempt, $scan)) Rules::paymentPending();
            if ($closing !== null && !empty($scan['retire']) && !$this->shouldRetireScannedAttempt($current, $attempt)) Rules::paymentPending();
            if ($attempt?->intent_id !== $intent->id) Rules::paymentPending('Payment changed. Refresh the invoice to check its status.');
            // Stripe has just said no funds are on the way, so retiring is now the row's one state.
            if ($attempt->state !== 'hold') Attempt::retire($current, $reason);
        });
        return $this->client->request('post', '/payment_intents/' . $intent->id . '/cancel', [], 'action_' . bin2hex(random_bytes(16)));
    }
}
