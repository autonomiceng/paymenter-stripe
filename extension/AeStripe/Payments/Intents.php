<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\Stripe\{ErrorRead, IntentFact};
use Paymenter\Extensions\Gateways\AeStripe\{ExtensionLocks, PaymentPendingException, TransactionMethods};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\{Observations, Returns};
use Paymenter\Extensions\Gateways\AeStripe\Cards\Customers;

use App\Exceptions\DisplayException;
use App\Models\InvoiceTransaction;
use Illuminate\Database\QueryException;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException;
use Illuminate\Support\Facades\Log;

/** One Stripe payment read applied to its invoice: observed, then recorded as paid, processing or failed. */
final class Intents
{
    public function __construct(private Client $client, private Returns $returns, private Refusals $refusals, private Observations $observations) {}

    /**
     * One Stripe read, observed for this invoice: the owner applies the outcome rule and moves the row, a hold tells
     * staff, and settlement posts a paid or declined read. Paid means posted on this invoice; callers choose the words.
     */
    public function observeIntent($invoice, IntentFact $fact, bool $expanded = false): Outcome
    {
        $outcome = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($fact) {
            $outcome = Attempt::observe($user, $current, $fact);
            if ($outcome === Outcome::Hold) Reviews::sendAttemptReview($current);
            $attempt = Attempt::find($user, $current);
            // A refusal or release closes only a row this intent is bound to.
            return in_array($outcome, [Outcome::Declined, Outcome::Released], true) && $attempt && $attempt->intent_id === $fact->id
                && !Rules::paymentMatchesAttempt($fact->intent, $current, $attempt) ? Outcome::Pending : $outcome;
        });
        if ($outcome === Outcome::Declined) $this->recordIntentPayment($fact->intent, 'failed', directDecline: true);
        if ($outcome !== Outcome::Paid) return $outcome;
        try { $this->recordIntentPayment($fact->intent, 'succeeded', expanded: $expanded); }
        catch (\PDOException | QueryException | DisplayException $e) { throw $e; }
        catch (\Throwable $e) {
            ErrorRead::report($e, 'payment recording', ['invoice_id' => $invoice->id]);
            if (!Settlement::posted($invoice, $fact->id)) throw new PaymentPendingException(
                'Stripe received this payment. We will finish recording it automatically.', stripeUnavailable: $e instanceof RequestException && $e->error->stopsRun());
        }
        if (Settlement::posted($invoice, $fact->id)) return $outcome;
        $attempt = PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::find($user, $current));
        if ($attempt?->intent_id === $fact->id && InvoiceTransaction::where('transaction_id', $fact->id)->where('status', 'succeeded')->exists()) {
            Reviews::storePaymentHold($invoice, $attempt, 'This Stripe payment was recorded on another invoice. Check its invoice before continuing.');
        }
        return Outcome::Hold;
    }

    public function recordIntentPayment($intent, $status, bool $prepareMethod = true, bool $directDecline = false, bool $expanded = false)
    {
        $invoice = Invoice::findOrFail($intent->metadata->invoice_id);
        $owned = ExtensionLocks::holdsUser($invoice->user_id);
        if (DB::transactionLevel() > 0 && !$owned) {
            DB::afterCommit(fn () => $this->recordIntentPayment($intent, $status, $prepareMethod, $directDecline));
            return;
        }
        $funds = null;
        if ($status === 'succeeded' && isset($intent->metadata->ae_stripe_gateway)
            && self::needsCharge($invoice, $intent) && Reviews::paymentReview($intent->id, $invoice->id)?->accounted_at === null) {
            $asked = Observations::askedNow();
            $funds = $this->client->settlementFunds($intent, $expanded);
            if ($funds) $funds['asked'] = $asked;
        }
        if (isset($funds['charge'])) $intent = self::withCharge($intent, $funds['charge']);
        elseif ($prepareMethod && $status !== 'succeeded') $intent = $this->prepareTransactionMethod($invoice, $intent, $status);
        $reversed = !empty($funds['refunds']) || !empty($funds['cases']);
        PaymentLock::withPaymentLock($invoice, function ($user, $current, $credit) use ($intent, $status, $directDecline, $funds, $reversed) {
            // Only recordHeldPayment posts a hold. A hold may have started since an event was dispatched.
            if (Attempt::inReview(Attempt::find($user, $current), $intent)) return;
            $returns = $this->returnsAfterCommit($current, $intent);
            if ($status === 'succeeded') {
                $observe = $reversed ? fn ($invoice, array $receipt) => $this->observations->atSettlement($user, $invoice, $credit, $receipt, $funds) : null;
                Settlement::capture($user, $current, $intent, $returns, $funds, $observe);
                return;
            }
            $failure = $status === 'failed' ? Rules::assessFailure($intent) : null;
            if (!Settlement::mark($user, $current, $intent, $failure, $returns)) return;
            $attempt = Attempt::find($user, $current);
            if ($attempt?->intent_id !== $intent->id) {
                if ($failure['stop'] ?? false) $this->refusals->stopRetry($user, $current, $intent->id, $failure['staff']);
                return;
            }
            $fact = IntentFact::of($intent, refused: $status === 'failed');
            $outcome = Attempt::observe($user, $current, $fact, $directDecline);
            if ($outcome === Outcome::Hold) Reviews::sendAttemptReview($current);
            // A failure is the intent's own outcome: it ends the command, and that intent is never confirmed again. A refused
            // form keeps its slot until verified cancellation: an earlier Stripe.js tab may still have this intent's secret.
            if ($outcome === Outcome::Declined && $attempt->agreement_id !== null) {
                $this->refusals->renewalRefused($user, $current, $intent->id, $failure['retry'] ?? false);
                $this->refusals->endAttempt($user, $current);
            } elseif ($outcome === Outcome::Released && Rules::paymentMatchesAttempt($intent, $current, $attempt)) {
                $this->refusals->endAttempt($user, $current, unfunded: true);
            }
        }, withCredit: $reversed);
    }

    /**
     * Posts the payment of a held attempt. Only ChargeResolution calls this, under the payment lock, once HeldFunds decided that
     * $funds, its own read of the charge, may be posted. Every other payment goes through recordIntentPayment, which leaves a hold alone.
     */
    public function recordHeldPayment(object $intent, array $funds): void
    {
        $invoice = Invoice::findOrFail($intent->metadata->invoice_id);
        if (!ExtensionLocks::holdsUser($invoice->user_id)) throw new \LogicException('A held payment is recorded only under its payment lock.');
        $intent = self::withCharge($intent, $funds['charge']);
        PaymentLock::withPaymentLock($invoice, fn ($user, $current) =>
            Settlement::capture($user, $current, $intent, $this->returnsAfterCommit($current, $intent), $funds, null));
    }

    private static function withCharge(object $intent, object $charge): object
    {
        return (object) (['latest_charge' => $charge] + (array) $intent);
    }

    /** Settlement names each return step where it becomes due. Registered there, it runs after commit. */
    private function returnsAfterCommit($invoice, object $intent): \Closure
    {
        return fn (?string $key = null) => DB::afterCommit(fn () => $this->returns->processReceiptReturns($invoice, $intent->id, $key));
    }

    /** Skip unnecessary Stripe reads. Settlement repeats the ownership and duplicate checks under lock. */
    private static function needsCharge($invoice, $intent): bool
    {
        return (empty($intent->customer) || Customers::owns($invoice->user, $intent))
            && strtolower($invoice->currency_code) === strtolower($intent->currency ?? '')
            && !InvoiceTransaction::where('transaction_id', $intent->id)->where('status', 'succeeded')->exists();
    }

    private function prepareTransactionMethod($invoice, $intent, string $status)
    {
        // Confirmation already holds the locks. The embedded method is enough for a failure there.
        if ($status === 'failed' && DB::transactionLevel() > 0) return $intent;
        $charge = $intent->latest_charge ?? null;
        if (!is_string($charge) || !in_array($status, ['processing', 'failed'], true) || !self::needsCharge($invoice, $intent)) return $intent;
        $existing = InvoiceTransaction::where('transaction_id', $intent->id)->first(['id']);
        if ($existing) {
            $method = DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $existing->id);
            if ($status === 'processing') {
                if ($method->exists()) return $intent;
            } elseif (TransactionMethods::checkedCharge($method->first(), $charge)) return $intent;
        }
        if (preg_match('/^(?:ch|py)_[a-zA-Z0-9]+$/D', $charge)) {
            try {
                $charge = $this->client->request('get', '/charges/' . $charge);
            } catch (RequestException $e) {
                Log::warning('AeStripe transaction method lookup failed', ['invoice_id' => $invoice->id]);
                return $intent;
            }
        }
        $prepared = clone $intent;
        $prepared->latest_charge = $charge;
        return $prepared;
    }
}
