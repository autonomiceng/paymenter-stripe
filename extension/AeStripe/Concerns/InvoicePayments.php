<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\{DomainsRenewal, ExtensionLocks, PaymentPendingException};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentRead;

trait InvoicePayments
{
    public function invoicePaymentOpen(Invoice $invoice): bool
    {
        abort_unless(DB::transactionLevel() === 0 || ExtensionLocks::holds('user:' . $invoice->user_id), 409);
        return $this->withPaymentLock($invoice, fn ($user, $current) => $this->lockedPaymentOpen($user, $current));
    }

    /** The PaymentIntent of the invoice's current payment attempt, for callers outside the gateway. */
    public function invoicePaymentIntent(Invoice $invoice): ?string
    {
        return $this->readPaymentAttempt($invoice->user, $invoice)['intent'] ?? null;
    }

    private function lockedPaymentOpen($user, $invoice, bool $includeScheduledRenewal = false): bool
    {
        $attempt = $this->readPaymentAttempt($user, $invoice);
        if ($attempt && empty($attempt['renewal_only'])) return true;
        if ($includeScheduledRenewal && isset($attempt['renewal'][DomainsRenewal::CONTEXT]) && ($attempt['renewal']['state'] ?? null) === 'waiting'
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
            // A schedule row ends here, and so does a command with no recorded intent, a paused Pay too: creation never
            // confirms, so it cannot have charged.
            if ($attempt && (!empty($attempt['renewal_only']) || empty($attempt['intent']))) $this->endPaymentAttempt($user, $current, $attempt, retiredWithoutFunds: true);
            if (!$attempt || !empty($attempt['renewal_only']) || empty($attempt['intent'])) return !$this->lockedPaymentOpen($user, $current);
            // An observed quote or card change is rechecked before claiming the cancellation.
            if ($current->status !== 'pending' || empty($scan['retire']) || !$this->shouldRetireObservedAttempt($current, $attempt)) $attempt['retire'] = true;
            $attempt['retry'] = true;
            $this->writePaymentAttempt($user, $current, $attempt);
            return $attempt;
        });
        if (is_bool($attempt)) return $attempt;
        // A core transaction cannot be suspended for HTTP. Its committed retirement is completed after commit.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->cancelInvoicePayments($invoice, expectedAttemptKey: $attempt['key'], scan: $scan, automated: $automated));
            return false;
        }
        try { $intent = $this->request('get', '/payment_intents/' . $attempt['intent']); }
        catch (\Illuminate\Http\Client\RequestException $e) {
            if ($e->response->status() !== 404) throw $e;
            return $this->deferInvoiceRetirement($invoice, $attempt, $this->missingPaymentReason());
        }
        if (($intent->id ?? null) !== $attempt['intent']) return false;
        $cancelReply = $this->canCancelPayment($intent);
        if ($cancelReply) {
            try { $intent = $this->sendPaymentCancellation($invoice, $intent, closing: $attempt, scan: $scan, automated: $automated); }
            catch (PaymentPendingException $e) { return false; }
            catch (\Illuminate\Http\Client\RequestException $e) {
                if ($e->response->status() !== 400) throw $e;
                $cancelReply = false;
                $intent = $this->request('get', '/payment_intents/' . $intent->id);
                $read = IntentRead::classify($intent);
                if (!$read->paidOrPending() && $read !== IntentRead::Canceled) throw $e;
            }
        }
        if (!$cancelReply && IntentRead::classify($intent) === IntentRead::Succeeded) {
            if (($intent->metadata->invoice_id ?? null) != $invoice->id || $intent->id !== $attempt['intent']) return false;
            $this->recordIntentPayment($intent, 'succeeded');
            return false;
        }
        return $this->withPaymentLock($invoice, function ($user, $current) use ($attempt, $intent, $forCredit, $cancelReply) {
            if ($forCredit) abort_unless($current->user_id == \Illuminate\Support\Facades\Auth::id(), 403);
            if ($forCredit && $current->status !== 'pending') return false;
            $stored = $this->readPaymentAttempt($user, $current);
            if (($stored['key'] ?? null) !== $attempt['key']) return false;
            if ($this->verifiedPaymentCancellation($intent, $user, $current, $stored)) {
                $this->endPaymentAttempt($user, $current, $stored, retiredWithoutFunds: true);
                return !$this->lockedPaymentOpen($user, $current);
            }
            return !$cancelReply && ($intent->amount_received ?? 0) > 0 && !IntentRead::classify($intent)->paidOrPending()
                ? $this->deferInvoiceRetirement($current, $attempt, 'Stripe received part of this payment. Check the funds before applying credit.') : false;
        });
    }

    private function invoicePaymentSucceeded($invoice, string $intentId): bool
    {
        return ExtensionLocks::currentRead($invoice->transactions()->where('transaction_id', $intentId)->where('status', 'succeeded'))->exists()
            || ExtensionLocks::currentRead($this->receiptHeaders()->where('intent_id', $intentId)->where('invoice_id', $invoice->id))->exists();
    }

    private function deferInvoiceRetirement($invoice, array $attempt, string $reason): bool
    {
        $this->storePaymentHold($invoice, $attempt, $reason);
        return false;
    }
}
