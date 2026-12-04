<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\{ExtensionLocks, PaymentPendingException};

trait InvoicePayments
{
    public function invoicePaymentOpen(Invoice $invoice): bool
    {
        abort_unless(DB::transactionLevel() === 0 || ExtensionLocks::holds('user:' . $invoice->user_id), 409);
        return $this->withPaymentLock($invoice, fn ($user, $current) => $this->lockedPaymentOpen($user, $current));
    }

    private function lockedPaymentOpen($user, $invoice, bool $includeScheduledRenewal = false): bool
    {
        $attempt = $this->readPaymentAttempt($user, $invoice);
        if ($attempt && empty($attempt['renewal_only']) && empty($attempt['notice_only'])) return true;
        if ($includeScheduledRenewal && isset($attempt['renewal']['domains']) && ($attempt['renewal']['state'] ?? null) === 'waiting'
            && $invoice->status === 'pending' && $this->paymentBalance($invoice) > 0) return true;
        foreach ($this->lockedTransactions($invoice->transactions(), 'processing') as $transaction) {
            if (($transaction->gateway->extension ?? null) === 'AeStripe') return true;
        }
        return false;
    }

    /** Retire the provider form before a caller applies credit. Unknown funds keep credit waiting. */
    public function cancelInvoicePayments($invoice, bool $forCredit = false, ?string $expectedAttemptKey = null, ?array $scan = null, bool $automated = false): bool
    {
        if (DB::transactionLevel() > 0 && !ExtensionLocks::holds('user:' . $invoice->user_id)) {
            if ($forCredit) abort_unless($invoice->user_id == \Illuminate\Support\Facades\Auth::id(), 403);
            // The native caller may hold the invoice. Defer all owner work, for the same attempt only.
            $key = $expectedAttemptKey ?? $this->readPaymentAttempt($invoice->user, $invoice)['key'] ?? null;
            if ($key !== null) DB::afterCommit(fn () => $this->cancelInvoicePayments($invoice, expectedAttemptKey: $key, scan: $scan, automated: $automated));
            return false;
        }

        $attempt = $this->withPaymentLock($invoice, function ($user, $current) use ($forCredit, $expectedAttemptKey, $scan, $automated) {
            if ($forCredit) {
                abort_unless($current->user_id == \Illuminate\Support\Facades\Auth::id(), 403);
                if ($current->status !== 'pending') return false;
            }
            $attempt = $this->readPaymentAttempt($user, $current);
            if ($expectedAttemptKey !== null && ($attempt['key'] ?? null) !== $expectedAttemptKey) return false;
            if (($automated || $scan !== null) && !$this->canCancelAttemptAutomatically($attempt, $scan)
                || $scan !== null && $expectedAttemptKey === null && !$this->shouldRetireScannedAttempt($current, $attempt)) return false;
            if (!empty($attempt['renewal_only'])) $this->endPaymentAttempt($user, $current, $attempt);
            if (!$attempt || !empty($attempt['renewal_only']) || !empty($attempt['notice_only'])) {
                return !$this->lockedPaymentOpen($user, $current);
            }
            abort_unless(!empty($attempt['intent']) || ($attempt['version'] ?? null) === 2 && isset($attempt['params']), 409);
            $attempt['retire'] = true;
            $attempt['retry'] = true;
            $this->writePaymentAttempt($user, $current, $attempt);
            if (empty($attempt['intent']) && time() - $attempt['created'] >= 23 * 3600) {
                $this->endPaymentAttempt($user, $current, $attempt, retiredWithoutFunds: true);
                return !$this->lockedPaymentOpen($user, $current);
            }
            return $attempt;
        });
        if (is_bool($attempt)) return $attempt;
        // A core transaction cannot be suspended for HTTP. Its committed retirement is completed after commit.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->cancelInvoicePayments($invoice, expectedAttemptKey: $attempt['key'], scan: $scan, automated: $automated));
            return false;
        }
        if (empty($attempt['intent'])) {
            $created = $this->request('post', '/payment_intents', $attempt['params'], $attempt['key']);
            if (!$this->rememberPaymentIntent($invoice, $attempt, $created)) return false;
            $attempt['intent'] = $created->id;
        }
        try { $intent = $this->request('get', '/payment_intents/' . $attempt['intent']); }
        catch (\Illuminate\Http\Client\RequestException $e) {
            if ($e->response->status() !== 404) throw $e;
            return $this->deferInvoiceRetirement($invoice, $attempt, $this->missingPaymentReason());
        }
        if (($intent->id ?? null) !== $attempt['intent']) return false;
        $cancelReply = $this->canCancelPayment($intent);
        if ($cancelReply) {
            try { $intent = $this->sendPaymentAction($invoice, $intent, 'cancel', closing: $attempt, scan: $scan, automated: $automated); }
            catch (PaymentPendingException $e) { return false; }
            catch (\Illuminate\Http\Client\RequestException $e) {
                if ($e->response->status() !== 400) throw $e;
                $cancelReply = false;
                $intent = $this->request('get', '/payment_intents/' . $intent->id);
                if (!in_array($intent->status, ['processing', 'requires_capture', 'succeeded', 'canceled'], true)) throw $e;
            }
        }
        if (!$cancelReply && $intent->status === 'succeeded') {
            if (($intent->metadata->invoice_id ?? null) != $invoice->id || $intent->id !== $attempt['intent']) return false;
            $this->recordIntentPayment($intent, 'succeeded');
        }
        return $this->withPaymentLock($invoice, function ($user, $current) use ($attempt, $intent, $forCredit, $cancelReply) {
            if ($forCredit) {
                abort_unless($current->user_id == \Illuminate\Support\Facades\Auth::id(), 403);
                if ($current->status !== 'pending') return false;
            }
            $stored = $this->readPaymentAttempt($user, $current);
            if (($stored['key'] ?? null) !== $attempt['key']) return false;
            $canceled = $this->verifiedPaymentCancellation($intent, $user, $current, $stored);
            if ($canceled || !$cancelReply && $intent->status === 'succeeded'
                && $this->invoicePaymentSucceeded($current, $intent->id)) {
                $this->endPaymentAttempt($user, $current, $stored, retiredWithoutFunds: $canceled);
                return $canceled && !$this->lockedPaymentOpen($user, $current);
            }
            if (!$cancelReply && ($intent->amount_received ?? 0) > 0 && !in_array($intent->status, ['processing', 'requires_capture', 'succeeded'], true)) {
                return $this->deferInvoiceRetirement($current, $attempt, 'Stripe received part of this payment. Check the funds before applying credit.');
            }
            return false;
        });
    }

    private function invoicePaymentSucceeded($invoice, string $intentId): bool
    {
        return $invoice->transactions()->where('transaction_id', $intentId)->where('status', 'succeeded')->exists()
            || $this->receiptRows()->where('payment_intent_id', $intentId)->where('invoice_id', $invoice->id)->first() !== null;
    }

    private function deferInvoiceRetirement($invoice, array $attempt, string $reason): bool
    {
        $this->storePaymentAttempt($invoice, $attempt, ['state' => 'reconcile', 'reason' => $reason, 'retry' => true]);
        $this->sendAttemptReview($invoice);
        return false;
    }
}
