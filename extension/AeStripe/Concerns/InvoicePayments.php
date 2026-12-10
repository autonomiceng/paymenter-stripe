<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\{DomainsRenewal, ExtensionLocks, PaymentPendingException};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Outcome};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentFact;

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
        if ($this->readPaymentAttempt($user, $invoice)) return true;
        $renewal = $includeScheduledRenewal ? Attempt::schedule($user, $invoice) : null;
        if (isset($renewal->authority[DomainsRenewal::CONTEXT]) && $renewal->renewal === 'waiting'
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
            if ($attempt && (($automated || $scan !== null) && !$this->canCancelAttemptAutomatically($attempt, $scan)
                || $scan !== null && $expectedAttemptKey === null && !$this->shouldRetireScannedAttempt($current, $attempt))) return false;
            // A schedule with no debit ends here once nothing is owed, and so does a command with no recorded intent, a
            // paused Pay too: creation never confirms, so it cannot have charged.
            if (empty($attempt['intent'])) {
                $this->endPaymentAttempt($user, $current, $attempt, retiredWithoutFunds: true);
                return !$this->lockedPaymentOpen($user, $current);
            }
            // A held row stays held, and funds on the way are only read: neither is marked retiring. An observed quote
            // or card change is rechecked before its cancel is sent.
            if (empty($attempt['state']) && empty($attempt['funds_pending'])
                && ($current->status !== 'pending' || empty($scan['retire']) || !$this->shouldRetireObservedAttempt($current, $attempt))) $attempt['retire'] = true;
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
        $refusal = null;
        try { $fact = IntentFact::of($intent = $this->request('get', '/payment_intents/' . $attempt['intent']), $attempt['intent']); }
        catch (\Illuminate\Http\Client\RequestException $e) {
            if ($e->response->status() !== 404) throw $e;
            $fact = IntentFact::missing($attempt['intent']);
        }
        if (!$fact->lost && $this->canCancelPayment($intent)) {
            try { $fact = IntentFact::of($this->sendPaymentCancellation($invoice, $intent, closing: $attempt, scan: $scan, automated: $automated), $attempt['intent']); }
            catch (PaymentPendingException $e) { return false; }
            catch (\Illuminate\Http\Client\RequestException $refusal) {
                if ($refusal->response->status() !== 400) throw $refusal;
                $fact = IntentFact::of($this->request('get', '/payment_intents/' . $intent->id), $attempt['intent']);
            }
        }
        // A success is posted, funds wait, and lost or partly funded payments go to staff: none of them frees the invoice.
        $outcome = $this->observeIntent($invoice, $fact);
        if ($refusal && in_array($outcome, [Outcome::Action, Outcome::Pending, Outcome::Declined], true)) throw $refusal;
        if ($outcome !== Outcome::Released) return false;
        return $this->withPaymentLock($invoice, function ($user, $current) use ($attempt, $fact, $forCredit) {
            if ($forCredit) abort_unless($current->user_id == \Illuminate\Support\Facades\Auth::id(), 403);
            if ($forCredit && $current->status !== 'pending') return false;
            $stored = $this->readPaymentAttempt($user, $current);
            if (($stored['key'] ?? null) !== $attempt['key'] || !$this->verifiedPaymentCancellation($fact->intent, $user, $current, $stored)) return false;
            $this->endCanceledAttempt($user, $current, $stored);
            return !$this->lockedPaymentOpen($user, $current);
        });
    }

    private function invoicePaymentSucceeded($invoice, string $intentId): bool
    {
        return ExtensionLocks::currentRead($invoice->transactions()->where('transaction_id', $intentId)->where('status', 'succeeded'))->exists()
            || ExtensionLocks::currentRead($this->receiptHeaders()->where('intent_id', $intentId)->where('invoice_id', $invoice->id))->exists();
    }
}
