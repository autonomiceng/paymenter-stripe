<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;

trait PaymentActions
{
    /** Claim an unconfirmed amount change or cancellation, send once per key, then record locally. */
    private function sendPaymentAction($invoice, $intent, string $kind, ?array $revoked = null, ?array $closing = null, bool $staffRelease = false, ?array $scan = null, bool $automated = false)
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        if (!isset($intent->amount_received) && !in_array($intent->status, ['succeeded', 'processing', 'requires_capture'], true))
            $this->paymentPending();
        if ($kind === 'amount' && $intent->status === 'requires_action') $kind = 'cancel';
        $claim = $this->withPaymentLock($invoice, function ($user, $current) use ($intent, $kind, $revoked, $closing, $staffRelease, $scan, $automated) {
            $attempt = $this->readPaymentAttempt($user, $current);
            if (!$this->canCancelPayment($intent)) {
                if (($attempt['action']['intent'] ?? null) === $intent->id) $this->finishPaymentAction($user, $current, $attempt, $intent);
                return null;
            }
            if ($closing !== null && (!$this->samePaymentCommand($attempt, $closing)
                || !$this->paymentMatchesAttempt($intent, $user, $current, $attempt)
                || $staffRelease && (($attempt['state'] ?? null) !== 'reconcile' || !empty($attempt['funds_pending'])))) {
                $this->paymentPending('The held payment could not be verified. Check it again.');
            }
            if ($revoked !== null && (!$this->samePaymentCommand($attempt, $revoked)
                || !$this->paymentMatchesAttempt($intent, $user, $current, $attempt))) $this->paymentPending();
            if ($kind === 'cancel' && ($automated || $scan !== null)
                && !$this->canCancelAttemptAutomatically($attempt, $scan)) $this->paymentPending();
            if ($attempt && ($attempt['intent'] ?? null) !== $intent->id) $this->paymentPending('Payment changed. Refresh the invoice to check its status.');
            if ($kind !== 'cancel' && in_array($attempt['confirmation']['phase'] ?? null, ['reserved', 'sending'], true)
                && !$this->declinedCommand($attempt, $intent)) $this->paymentPending('We are checking this payment automatically. Refresh the invoice for its status.');
            if (($attempt['action']['kind'] ?? null) === 'amount' && $kind === 'cancel') {
                // Amount changes cannot debit or reopen a canceled intent.
                unset($attempt['action']);
            }
            if (!empty($attempt['action'])) {
                if ($attempt['action']['kind'] !== $kind) $this->paymentPending('Payment changed. Refresh the invoice to check its status.');
                // A fresh canonical read still proves this cancel/amount operation is safe. A Stripe 500 may be cached
                // under its old key, so reserve a new key for the same non-debit operation after that observation.
                if (!empty($attempt['action']['retry_key'])) {
                    $attempt['action']['key'] = 'action_' . bin2hex(random_bytes(16));
                    unset($attempt['action']['retry_key']);
                    $this->writePaymentAttempt($user, $current, $attempt);
                }
                return $attempt['action'];
            }
            $attempt ??= ['version' => 2, 'key' => 'retire_' . $intent->id, 'created' => time(), 'intent' => $intent->id];
            $action = ['kind' => $kind, 'key' => 'action_' . bin2hex(random_bytes(16)), 'intent' => $intent->id,
                'params' => $kind === 'amount' ? ['amount' => $this->paymentBalance($current)] : []];
            if ($revoked !== null) $action['revoked'] = $revoked['confirmation']['key'];
            $this->writePaymentAttempt($user, $current, array_replace($attempt, ['action' => $action, 'retry' => true]));
            return $action;
        });
        if ($claim === null) return $intent;
        $finish = function ($answer = null) use ($invoice, $claim) {
            $this->withPaymentLock($invoice, function ($user, $current) use ($claim, $answer) {
                $stored = $this->readPaymentAttempt($user, $current);
                if (($stored['action']['key'] ?? null) !== $claim['key']) return;
                $this->finishPaymentAction($user, $current, $stored, $answer);
            });
        };
        try {
            $answer = $this->request('post', '/payment_intents/' . $claim['intent'] . ($claim['kind'] === 'cancel' ? '/cancel' : ''), $claim['params'], $claim['key']);
        } catch (RequestException $e) {
            if ($this->definitePaymentRefusal($e)) $finish();
            elseif ($e->response->status() >= 500) $this->withPaymentLock($invoice, function ($user, $current) use ($claim) {
                $stored = $this->readPaymentAttempt($user, $current);
                if (($stored['action']['key'] ?? null) !== $claim['key']) return;
                $stored['action']['retry_key'] = true;
                $this->writePaymentAttempt($user, $current, $stored);
            });
            throw $e;
        }
        // Staff release and invoice retirement record the result only after validating it under their final lock.
        if ($closing === null) $finish($answer);
        return $answer;
    }

    private function canCancelPayment($intent): bool
    {
        return ($intent->amount_received ?? null) === 0
            && in_array($intent->status ?? null, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true);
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
        return ($intent->status ?? null) === 'canceled' && ($intent->amount_received ?? null) === 0
            && $this->paymentMatchesAttempt($intent, $user, $invoice, $attempt);
    }

    private function finishPaymentAction($user, $invoice, array $attempt, $intent): void
    {
        if (($intent->status ?? null) === 'canceled' && !(($intent->amount_received ?? null) > 0)) {
            if (!$this->verifiedPaymentCancellation($intent, $user, $invoice, $attempt)) $this->paymentPending();
            $key = $attempt['action']['revoked'] ?? null;
            if ($key !== null && $key === ($attempt['confirmation']['key'] ?? null)) {
                $this->notifyRecoveryRefusal($invoice, 'Auto Pay stopped for this renewal. Open the invoice to pay the amount due.', $attempt, canceled: true, source: $key);
                return;
            }
        }
        unset($attempt['action']);
        $this->writePaymentAttempt($user, $invoice, $attempt);
    }
}
