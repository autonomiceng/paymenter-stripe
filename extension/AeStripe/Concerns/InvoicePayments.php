<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\{DomainsRenewal, ExtensionLocks, PaymentPendingException};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Outcome, PaymentLock};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentFact;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;

trait InvoicePayments
{
    public function invoicePaymentOpen(Invoice $invoice): bool
    {
        abort_unless(DB::transactionLevel() === 0 || ExtensionLocks::holds('user:' . $invoice->user_id), 409);
        return PaymentLock::withPaymentLock($invoice, fn ($user, $current) => $this->lockedPaymentOpen($user, $current));
    }

    /** The PaymentIntent of the invoice's current payment attempt, for callers outside the gateway. */
    public function invoicePaymentIntent(Invoice $invoice): ?string
    {
        return Attempt::find($invoice->user, $invoice)?->intent_id;
    }

    private function lockedPaymentOpen($user, $invoice, bool $includeScheduledRenewal = false): bool
    {
        if (Attempt::find($user, $invoice)) return true;
        $renewal = $includeScheduledRenewal ? Attempt::schedule($user, $invoice) : null;
        if (isset($renewal->authority[DomainsRenewal::CONTEXT]) && $renewal->renewal === 'waiting'
            && $invoice->status === 'pending' && Ledger::paymentBalance($invoice) > 0) return true;
        foreach (PaymentLock::lockedTransactions($invoice->transactions(), 'processing') as $transaction) {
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
            $key = $expectedAttemptKey ?? Attempt::find($invoice->user, $invoice)?->key;
            if ($key !== null) DB::afterCommit(fn () => $this->cancelInvoicePayments($invoice, expectedAttemptKey: $key, scan: $scan, automated: $automated));
            return false;
        }

        $attempt = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($forCredit, $expectedAttemptKey, $scan, $automated) {
            if ($forCredit) {
                abort_unless($current->user_id == \Illuminate\Support\Facades\Auth::id(), 403);
                if ($current->status !== 'pending') return false;
            }
            $attempt = Attempt::find($user, $current);
            if ($expectedAttemptKey !== null && $attempt?->key !== $expectedAttemptKey) return false;
            if ($attempt && (($automated || $scan !== null) && !$this->canCancelAttemptAutomatically($attempt, $scan)
                || $scan !== null && $expectedAttemptKey === null && !$this->shouldRetireScannedAttempt($current, $attempt))) return false;
            // A schedule with no debit ends here once nothing is owed, and so does a command with no recorded intent, a
            // paused Pay too: creation never confirms, so it cannot have charged.
            if (!$attempt?->intent_id) {
                $this->endAttempt($user, $current, unfunded: true);
                return !$this->lockedPaymentOpen($user, $current);
            }
            // A held row stays held, and funds on the way are only read: neither is marked retiring. An observed quote
            // or card change is rechecked before its cancel is sent.
            if (!in_array($attempt->state, ['hold', 'funds'], true)
                && ($current->status !== 'pending' || empty($scan['retire']) || !$this->shouldRetireObservedAttempt($current, $attempt))) Attempt::retire($current);
            return $attempt;
        });
        if (is_bool($attempt)) return $attempt;
        // A core transaction cannot be suspended for HTTP. Its committed retirement is completed after commit.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->cancelInvoicePayments($invoice, expectedAttemptKey: $attempt->key, scan: $scan, automated: $automated));
            return false;
        }
        $refusal = null;
        try { $fact = IntentFact::of($intent = $this->client->request('get', '/payment_intents/' . $attempt->intent_id), $attempt->intent_id); }
        catch (\Illuminate\Http\Client\RequestException $e) {
            if ($e->response->status() !== 404) throw $e;
            $fact = IntentFact::missing($attempt->intent_id);
        }
        if (!$fact->lost && $this->canCancelPayment($intent)) {
            try { $fact = IntentFact::of($this->sendPaymentCancellation($invoice, $intent, closing: $attempt, scan: $scan, automated: $automated), $attempt->intent_id); }
            catch (PaymentPendingException $e) { return false; }
            catch (\Illuminate\Http\Client\RequestException $refusal) {
                if ($refusal->response->status() !== 400) throw $refusal;
                $fact = IntentFact::of($this->client->request('get', '/payment_intents/' . $intent->id), $attempt->intent_id);
            }
        }
        // A success is posted, funds wait, and lost or partly funded payments go to staff: none of them frees the invoice.
        $outcome = $this->observeIntent($invoice, $fact);
        if ($refusal && in_array($outcome, [Outcome::Action, Outcome::Pending, Outcome::Declined], true)) throw $refusal;
        if ($outcome !== Outcome::Released) return false;
        return PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($attempt, $fact, $forCredit) {
            if ($forCredit) abort_unless($current->user_id == \Illuminate\Support\Facades\Auth::id(), 403);
            if ($forCredit && $current->status !== 'pending') return false;
            $stored = Attempt::find($user, $current);
            if ($stored?->key !== $attempt->key || !$this->verifiedPaymentCancellation($fact->intent, $user, $current, $stored)) return false;
            $this->endCanceledAttempt($user, $current, $stored);
            return !$this->lockedPaymentOpen($user, $current);
        });
    }

    private function invoicePaymentSucceeded($invoice, string $intentId): bool
    {
        return ExtensionLocks::currentRead($invoice->transactions()->where('transaction_id', $intentId)->where('status', 'succeeded'))->exists()
            || ExtensionLocks::currentRead(Ledger::receiptHeaders()->where('intent_id', $intentId)->where('invoice_id', $invoice->id))->exists();
    }
}
