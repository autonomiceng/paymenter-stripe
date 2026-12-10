<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentFact;
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Consent;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Returns;

use App\Exceptions\DisplayException;
use App\Models\InvoiceTransaction;
use Illuminate\Database\QueryException;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\Log;

/** One Stripe payment read applied to its invoice: observed, then recorded as paid, processing or failed. */
final class Intents
{
    public function __construct(private Client $client, private Returns $returns, private Refusals $refusals) {}

    /**
     * One Stripe read, observed for this invoice: the owner applies the outcome rule and moves the row, a hold tells
     * staff, and settlement posts a paid or declined read. Paid means posted on this invoice; callers choose the words.
     */
    public function observeIntent($invoice, IntentFact $fact): Outcome
    {
        $outcome = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($fact) {
            $outcome = Attempt::observe($user, $current, $fact);
            if ($outcome === Outcome::Hold) Reviews::sendAttemptReview($current);
            $attempt = Attempt::find($user, $current);
            // A refusal or release closes only a row this intent is bound to.
            return in_array($outcome, [Outcome::Declined, Outcome::Released], true) && $attempt && $attempt->intent_id === $fact->id
                && !Rules::paymentMatchesAttempt($fact->intent, $user, $current, $attempt) ? Outcome::Pending : $outcome;
        });
        if ($outcome === Outcome::Declined) $this->recordIntentPayment($fact->intent, 'failed');
        if ($outcome !== Outcome::Paid) return $outcome;
        try { $this->recordIntentPayment($fact->intent, 'succeeded'); }
        catch (\PDOException | QueryException | DisplayException $e) { throw $e; }
        catch (\Throwable $e) {
            report($e);
            if (!Settlement::posted($invoice, $fact->id)) Rules::paymentPending('Stripe received this payment. We will finish recording it automatically.');
        }
        if (Settlement::posted($invoice, $fact->id)) return $outcome;
        $attempt = PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::find($user, $current));
        if ($attempt?->intent_id === $fact->id && InvoiceTransaction::where('transaction_id', $fact->id)->where('status', 'succeeded')->exists()) {
            Reviews::storePaymentHold($invoice, $attempt, 'This Stripe payment was recorded on another invoice. Check its invoice before continuing.');
        }
        return Outcome::Hold;
    }

    public function recordIntentPayment($intent, $status, bool $prepareMethod = true, ?string $subscriptionInvoiceId = null)
    {
        $invoice = Invoice::findOrFail($intent->metadata->invoice_id);
        $owned = ExtensionLocks::holds('user:' . $invoice->user_id);
        if (DB::transactionLevel() > 0 && !$owned) {
            DB::afterCommit(fn () => $this->recordIntentPayment($intent, $status, $prepareMethod, $subscriptionInvoiceId));
            return;
        }
        if ($prepareMethod) $intent = $this->prepareTransactionMethod($invoice, $intent, $status);
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($intent, $status, $subscriptionInvoiceId) {
            // Settlement names each return step where it becomes due. Registered there, it runs after commit and before the enroll step.
            $returns = fn (?string $key = null) => DB::afterCommit(fn () => $this->returns->processReceiptReturns($current, $intent->id, $key));
            if ($status === 'succeeded') {
                Settlement::capture($user, $current, $intent, $subscriptionInvoiceId, $returns);
                DB::afterCommit(fn () => Consent::enrollAfterPayment($intent));
                return;
            }
            if (!Settlement::mark($user, $current, $intent, $status, $returns)) return;
            $attempt = Attempt::find($user, $current);
            if ($attempt?->intent_id !== $intent->id) return;
            $outcome = Attempt::observe($user, $current, IntentFact::of($intent, refused: $status === 'failed'));
            if ($outcome === Outcome::Hold) Reviews::sendAttemptReview($current);
            // A failure is the intent's own outcome: it ends the command, and that intent is never confirmed again. A refused
            // form keeps its slot until verified cancellation: an earlier Stripe.js tab may still have this intent's secret.
            if ($outcome === Outcome::Declined && $attempt->agreement_id !== null) {
                $this->refusals->renewalRefused($user, $current, $attempt, $intent);
                $this->refusals->endAttempt($user, $current);
            } elseif ($outcome === Outcome::Released && Rules::paymentMatchesAttempt($intent, $user, $current, $attempt)) {
                $this->refusals->endAttempt($user, $current, unfunded: true);
            }
        });
    }

    private function prepareTransactionMethod($invoice, $intent, string $status)
    {
        $charge = $intent->latest_charge ?? null;
        // This read only avoids optional I/O. Settlement repeats its checks under locks.
        if (!is_string($charge) || !in_array($status, ['succeeded', 'processing', 'failed'], true)
            || (!empty($intent->customer) && $intent->customer !== $invoice->user->properties()->where('key', 'stripe_id')->first()?->value)
            || strtolower($invoice->currency_code) !== strtolower($intent->currency ?? '')
            || ($status === 'succeeded' && !in_array($invoice->status, ['pending', 'paid'], true))
            || InvoiceTransaction::where('transaction_id', $intent->id)->where('status', 'succeeded')->exists()) return $intent;
        $existing = InvoiceTransaction::where('transaction_id', $intent->id)->first();
        // Failure can be recorded from confirmation while its locks are already held.
        // The error's embedded method is enough there; optional reads must not extend the lock.
        if ($status === 'failed') {
            $stored = $existing ? DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $existing->id)->first() : null;
            if (DB::transactionLevel() > 0 || !empty($stored->failure_reason) && !empty($stored->label)) return $intent;
        }
        // A failed attempt may replace this label before success acquires its locks.
        if ($status === 'processing' && $existing && DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $existing->id)->exists()) return $intent;
        if (is_string($charge) && preg_match('/^(?:ch|py)_[a-zA-Z0-9]+$/D', $charge)) {
            try {
                $charge = $this->client->request('get', '/charges/' . $charge);
            } catch (ConnectionException | RequestException $e) {
                Log::warning('AeStripe transaction method lookup failed', ['invoice_id' => $invoice->id]);
                return $intent;
            }
        }
        $prepared = clone $intent;
        $prepared->latest_charge = $charge;
        return $prepared;
    }
}
