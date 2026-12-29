<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\{BundledGateway, DomainsRenewal, ExtensionLocks, PaymentPendingException};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentFact;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\{Disputes, Ledger};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentRead;
use Paymenter\Extensions\Gateways\AeStripe\Cards\{Customers, Index};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;

use App\Models\Invoice;
use Illuminate\Support\Facades\{DB, Event};
use App\Exceptions\DisplayException;
use App\Models\Audit;

/** Retiring an invoice's payment: the verified Stripe cancel, the open payment check before credit, and staff release of a held payment. */
final class Cancellation
{
    private const FORM_LIFETIME = 6 * 3600;

    public function __construct(private Client $client, private Intents $intents, private Refusals $refusals) {}

    /** A closed invoice settles its dispute bill and, after commit, cancels its open payments; a deleted one settles the bill. */
    public function register(): void
    {
        Event::listen(\App\Events\Invoice\Updated::class, function ($event) {
            if ($event->invoice->status === 'pending') return;
            Disputes::billClosed($event->invoice);
            // Daily expiry runs in a batch transaction. Its closed forms belong to the recovery scan.
            if (app()->runningConsoleCommand('app:cron-job')) return;
            \Illuminate\Support\Facades\DB::afterCommit(function () use ($event) {
                try { $this->cancelInvoicePayments($event->invoice); }
                catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('AeStripe invoice cancellation will retry', ['invoice_id' => $event->invoice->id]); }
            });
        });
        Event::listen(\App\Events\Invoice\Deleted::class, fn ($event) => Disputes::billClosed($event->invoice, gone: true));
    }

    public function invoicePaymentOpen(Invoice $invoice): bool
    {
        abort_unless(DB::transactionLevel() === 0 || ExtensionLocks::holdsUser($invoice->user_id), 409);
        return PaymentLock::withPaymentLock($invoice, fn ($user, $current) => $this->lockedPaymentOpen($user, $current));
    }

    public function lockedPaymentOpen($user, $invoice, bool $includeScheduledRenewal = false): bool
    {
        if (Attempt::find($user, $invoice)) return true;
        $renewal = $includeScheduledRenewal ? Attempt::schedule($user, $invoice) : null;
        if (isset($renewal->authority[DomainsRenewal::CONTEXT]) && $renewal->state === RenewalState::Waiting
            && Ledger::owed($invoice)) return true;
        foreach (PaymentLock::lockedTransactions($invoice->transactions(), 'processing') as $transaction) {
            if (($transaction->gateway->extension ?? null) === 'AeStripe') return true;
        }
        return false;
    }

    /** Retire the provider form before a caller applies credit. Unknown funds keep credit waiting. */
    public function cancelInvoicePayments($invoice, ?string $expectedAttemptKey = null, ?array $scan = null): bool
    {
        if (DB::transactionLevel() > 0 && !ExtensionLocks::holdsUser($invoice->user_id)) {
            // The native caller may hold the invoice. Defer all owner work, for the same attempt only.
            $key = $expectedAttemptKey ?? Attempt::find($invoice->user, $invoice)?->key;
            if ($key !== null) DB::afterCommit(fn () => $this->cancelInvoicePayments($invoice, expectedAttemptKey: $key, scan: $scan));
            return false;
        }

        $attempt = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($expectedAttemptKey, $scan) {
            $attempt = Attempt::find($user, $current);
            if ($expectedAttemptKey !== null && $attempt?->key !== $expectedAttemptKey) return false;
            if ($attempt && (!Rules::canRetireAttempt($attempt, $scan)
                || $scan !== null && $expectedAttemptKey === null && !$this->shouldRetireScannedAttempt($current, $attempt))) return false;
            // A schedule with no debit ends here once nothing is owed, and so does a command with no recorded intent, a
            // paused Pay too: creation never confirms, so it cannot have charged.
            if (!$attempt?->intent_id) {
                // A retiring row that never reached Stripe still tells the customer its stored reason.
                if ($attempt?->state === AttemptState::Retiring && $attempt->reason !== null) $this->refusals->endCanceledAttempt($user, $current, $attempt, null);
                else $this->refusals->endAttempt($user, $current, unfunded: true);
                return !$this->lockedPaymentOpen($user, $current);
            }
            // A held row stays held, and funds on the way are only read: neither is marked retiring. An observed quote
            // or card change is rechecked before its cancel is sent.
            if (!in_array($attempt->state, [AttemptState::Hold, AttemptState::Funds], true)
                && ($current->status !== 'pending' || empty($scan['retire']) || !$this->shouldRetireObservedAttempt($current, $attempt))) Attempt::retire($current);
            return $attempt;
        });
        if (is_bool($attempt)) return $attempt;
        // A core transaction cannot be suspended for HTTP. Its committed retirement is completed after commit.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->cancelInvoicePayments($invoice, expectedAttemptKey: $attempt->key, scan: $scan));
            return false;
        }
        $refusal = null;
        try { $fact = IntentFact::of($intent = $this->client->request('get', '/payment_intents/' . $attempt->intent_id), $attempt->intent_id); }
        catch (\Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException $e) {
            if ($e->error->status !== 404) throw $e;
            $fact = IntentFact::missing($attempt->intent_id);
        }
        if (!$fact->lost && Rules::canCancelPayment($intent)) {
            try { $fact = IntentFact::of($this->sendPaymentCancellation($invoice, $intent, closing: $attempt, scan: $scan), $attempt->intent_id); }
            catch (PaymentPendingException $e) { return false; }
            catch (\Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException $refusal) {
                if ($refusal->error->status !== 400) throw $refusal;
                $fact = IntentFact::of($this->client->request('get', '/payment_intents/' . $intent->id), $attempt->intent_id);
            }
        }
        // A success is posted, funds wait, and lost or partly funded payments go to staff: none of them frees the invoice.
        $outcome = $this->intents->observeIntent($invoice, $fact);
        if ($refusal && in_array($outcome, [Outcome::Action, Outcome::Pending, Outcome::Declined], true)) throw $refusal;
        if ($outcome !== Outcome::Released) return false;
        return $this->endCanceled($invoice, $attempt->key, $fact->intent);
    }

    /** Ends the stored payment with this key once Stripe's own answer shows it canceled with no funds. Returns whether the invoice is free. */
    public function endCanceled($invoice, string $key, $intent): bool
    {
        return PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($key, $intent) {
            $stored = Attempt::find($user, $current);
            if ($stored?->key !== $key || !Rules::verifiedPaymentCancellation($intent, $current, $stored)) return false;
            $this->refusals->endCanceledAttempt($user, $current, $stored, $intent);
            return !$this->lockedPaymentOpen($user, $current);
        });
    }

    /**
     * Marks the row retiring under the lock, which keeps Confirm and Domains off it, then sends the cancel. A held row
     * stays held. Stripe refuses a repeated cancel, so no key is stored: each caller checks the answer, or reads the
     * intent again, under its own final lock. $revoked: the send that lost its authority, with the $reason to tell.
     */
    public function sendPaymentCancellation($invoice, $intent, ?object $revoked = null, ?object $closing = null, bool $staffRelease = false, ?array $scan = null, ?string $reason = null)
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        if (!isset($intent->amount_received) && !IntentRead::classify($intent)->paidOrPending())
            Rules::paymentPending();
        if (!Rules::canCancelPayment($intent)) return $intent;
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($intent, $revoked, $closing, $staffRelease, $scan, $reason) {
            $attempt = Attempt::find($user, $current);
            if ($closing !== null && (!Attempt::same($attempt, $closing)
                || !Rules::paymentMatchesAttempt($intent, $current, $attempt)
                || $staffRelease && $attempt->state !== AttemptState::Hold)) {
                Rules::paymentPending('The held payment could not be verified. Check it again.');
            }
            if ($revoked !== null && (!Attempt::same($attempt, $revoked)
                || !Rules::paymentMatchesAttempt($intent, $current, $attempt))) Rules::paymentPending();
            if ($attempt?->intent_id !== $intent->id) Rules::paymentPending(Rules::CHANGED);
            if (!Rules::canRetireAttempt($attempt, $scan)) Rules::paymentPending();
            if ($attempt->state === AttemptState::Funds && $closing?->state !== AttemptState::Funds) Rules::paymentProcessing();
            if ($closing !== null && !empty($scan['retire']) && !$this->shouldRetireScannedAttempt($current, $attempt)) Rules::paymentPending();
            // Stripe has just said no funds are on the way, so retiring is now the row's one state.
            if ($attempt->state !== AttemptState::Hold) Attempt::retire($current, $reason);
        });
        return $this->client->request('post', '/payment_intents/' . $intent->id . '/cancel', [], 'action_' . bin2hex(random_bytes(16)));
    }

    public function shouldRetireScannedAttempt($invoice, ?object $attempt): bool
    {
        // Worker visits do not extend a form. Age only authorizes a verified cancellation, never a release.
        if ($attempt && ($attempt->sent_at ?? $attempt->created_at) <= time() - self::FORM_LIFETIME
            && in_array($attempt->state, [AttemptState::Action, AttemptState::Declined, AttemptState::Prepared], true)
            && ($attempt->state !== AttemptState::Prepared || !$attempt->agreement_id || !BundledGateway::takesPayments())) return true;
        return $invoice->status !== 'pending' || $attempt?->state === AttemptState::Retiring || $this->shouldRetireObservedAttempt($invoice, $attempt)
            || $attempt && $attempt->agreement_id === null && Ledger::paymentBalance($invoice) < $attempt->amount_minor;
    }

    private function shouldRetireObservedAttempt($invoice, ?object $attempt): bool
    {
        if ($attempt?->state !== AttemptState::Action || $attempt->agreement_id === null
            || Attempt::automatic($attempt, Attempt::schedule($invoice->user, $invoice))) return false;
        if ((int) $attempt->amount_minor !== Ledger::paymentBalance($invoice)
            || strtolower($attempt->request['create']['currency']) !== strtolower($invoice->currency_code)) return true;
        return !Index::chargeable($invoice->user, $attempt->agreement_id, $attempt->card, $attempt->customer);
    }

    public function resolveChargeAttempt($invoice, ?string $intentId, string $evidence = '', string $accountedEvidence = '', string $checkedConfirmKey = ''): void
    {
        $release = !$intentId && $accountedEvidence === '';
        $held = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($release, $evidence) {
            $attempt = Attempt::find($user, $current);
            if ($attempt?->state !== AttemptState::Hold) throw new DisplayException('This payment does not need staff review.');
            if ($release) {
                if (strlen(trim($evidence)) < 12) throw new DisplayException('Provide proof from the original Stripe account.');
                Reviews::requireNoFundsToRelease($current, $attempt);
            }
            return $attempt;
        });
        $heldIntent = $held->intent_id;
        if ($accountedEvidence !== '' && !$heldIntent) throw new DisplayException('Link the verified payment before accounting for its funds.');
        $readId = $release || $accountedEvidence !== '' ? $heldIntent : $intentId;
        try { $intent = $readId ? $this->client->request('get', '/payment_intents/' . $readId) : null; }
        catch (\Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException $e) {
            if (!$release || $e->error->status !== 404) throw $e;
            throw new DisplayException(Attempt::MISSING);
        }
        if ($release && $heldIntent && Rules::canCancelPayment($intent)) {
            $intent = $this->sendPaymentCancellation($invoice, $intent, closing: $held, staffRelease: true);
        }
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($intent, $evidence, $accountedEvidence, $checkedConfirmKey, $held, $heldIntent, $release) {
            $attempt = Attempt::find($user, $current);
            if (!Attempt::same($attempt, $held) || $attempt->intent_id !== $heldIntent
                || $attempt->state !== AttemptState::Hold) throw new DisplayException('The held payment changed. Check it again.');
            if ($accountedEvidence !== '') {
                if ($attempt->intent_id !== $intent->id || !in_array(IntentRead::classify($intent), [IntentRead::Succeeded, IntentRead::Canceled], true)
                    || strlen(trim($accountedEvidence)) < 12) throw new \App\Exceptions\DisplayException('Finish or cancel the Stripe payment and provide proof that its funds were refunded or credited.');
                Reviews::accountFunds($current, $attempt);
                $this->refusals->endAttempt($user, $current, closed: $intent);
            } elseif (!$release) {
                if ($attempt->intent_id && $attempt->intent_id !== $intent->id) throw new \App\Exceptions\DisplayException('Account for the held payment before linking a different payment.');
                abort_unless(($intent->metadata->invoice_id ?? null) == $current->id
                    && Customers::owns($user, $intent), 409);
                Attempt::bind($user, $current, $attempt, $intent->id);
            } else {
                if ($heldIntent && !Rules::verifiedPaymentCancellation($intent, $current, $attempt))
                    throw new DisplayException('Stripe must confirm cancellation with no funds before releasing this payment.');
                Reviews::requireNoFundsToRelease($current, $attempt);
                $this->refusals->endAttempt($user, $current);
            }
            Audit::create(['event' => 'ae_stripe_attempt_resolved', 'auditable_type' => $current->getMorphClass(),
                'auditable_id' => $current->id, 'old_values' => [], 'new_values' => [
                    'attempt_key' => $attempt->key, 'payment_intent_id' => $intent?->id, 'evidence' => $accountedEvidence ?: $evidence,
                    'funds_accounted' => $accountedEvidence !== '', 'checked_confirm_key' => $checkedConfirmKey ?: null,
                ]]);
            if ($release || $accountedEvidence !== '') DB::afterCommit(fn () => $this->refusals->notifyUnpaidInvoice($current,
                'Payment not completed. Open the invoice to pay the amount still due.', 'resolution_' . $attempt->key));
        });
    }
}
