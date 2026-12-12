<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{ErrorRead, Settings};
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Renewals;

use App\Models\Audit;
use Illuminate\Support\Facades\DB;

/** Ending a refused or canceled debit and telling the customer, or staff when Stripe refuses access. */
final class Refusals
{
    public function __construct(private Settings $settings) {}

    /** Retire this command, returning whether its linked refusal notice was queued under the same lock. */
    public function endCommand($invoice, object $command, bool $unfunded = false, ?string $notice = null): bool
    {
        return PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($command, $unfunded, $notice) {
            if (!Attempt::same(Attempt::find($user, $current), $command)) return false;
            $notified = $notice !== null && $current->status === 'pending' && Ledger::paymentBalance($current) > 0;
            if ($notified) $this->queueRefusalNotice($current, $notice, $command->key);
            $this->endAttempt($user, $current, $unfunded);
            return $notified;
        });
    }

    /** Ends the stored debit, if any; the invoice's renewal schedule stays while a balance is still owed. */
    public function endAttempt($user, $invoice, bool $unfunded = false): void
    {
        Attempt::end($user, $invoice, $invoice->status === 'pending' && Ledger::paymentBalance($invoice) > 0, $unfunded);
    }

    /** Ends a row whose cancel Stripe confirmed with no funds. A send retired for lost authority tells the customer why. */
    public function endCanceledAttempt($user, $invoice, object $attempt, ?string $notice = null): void
    {
        $notice ??= $attempt->state === AttemptState::Retiring ? $attempt->reason : null;
        if ($notice !== null && $invoice->status === 'pending' && Ledger::paymentBalance($invoice) > 0) $this->queueRefusalNotice($invoice, $notice, $attempt->key);
        $this->endAttempt($user, $invoice, unfunded: $notice === null);
    }

    public function notifyUnpaidInvoice($invoice, string $reason, string $eventKey): void
    {
        try {
            PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($reason, $eventKey) {
                $stored = Attempt::find($user, $current);
                if ($stored && $stored->key !== $eventKey) return; // A successor owns the balance.
                if ($current->status === 'pending' && Ledger::paymentBalance($current) > 0) $this->queueRefusalNotice($current, $reason, $eventKey);
            });
        } catch (\Throwable $e) { report($e); }
    }

    private function queueRefusalNotice($invoice, string $reason, string $eventKey): void
    {
        $identity = ['kind' => 'ae_stripe_payment_refused', 'source' => $eventKey];
        if (!Outbox::queued($identity)) Audit::create(['event' => 'ae_stripe_payment_refused', 'auditable_type' => $invoice->getMorphClass(),
            'auditable_id' => $invoice->id, 'old_values' => [], 'new_values' => ['notice_key' => hash('sha256', $eventKey . ':' . $reason), 'notice_source' => $eventKey]]);
        Outbox::queuePaymentNotices($identity, [['user_id' => $invoice->user_id, 'invoice_id' => $invoice->id, 'title' => 'Payment not completed',
            'body' => $reason, 'url' => route('invoices.show', $invoice)]]);
    }

    public function notifyPaymentAccessRefusal(): void
    {
        DB::afterCommit(function () {
            try {
                $id = Settings::gatewayQuery()->firstOrFail()->id;
                ExtensionLocks::transaction('gateway', function () use ($id) {
                    $gateway = $this->settings->gatewayRowForUpdate($id)->firstOrFail();
                    $fingerprint = hash('sha256', $this->settings->config('stripe_secret_key'));
                    $identity = ['kind' => 'ae_stripe_access_refused', 'source' => $fingerprint];
                    if (!Outbox::queued($identity)) Audit::create(['event' => 'ae_stripe_access_refused', 'auditable_type' => $gateway->getMorphClass(),
                        'auditable_id' => $gateway->id, 'old_values' => [], 'new_values' => ['key_fingerprint' => $fingerprint]]);
                    Outbox::queuePaymentNotices($identity, Staff::staffPaymentNotices('gateway', [
                        'title' => 'Stripe access needs attention',
                        'body' => 'Stripe refused payment checks. Check the API key and its permissions.',
                        'url' => url('/admin/gateways/' . $gateway->id . '/edit'),
                    ]));
                });
            } catch (\Throwable $e) { report($e); }
        });
    }

    /** Called for a declined read only: a fresh, definite zero-money failure alone arms a new debit; repeated webhooks cannot move its date. */
    public function renewalRefused($user, $invoice, object $attempt, $intent): void
    {
        $renewal = Attempt::schedule($user, $invoice);
        if ($renewal?->state !== RenewalState::Active) return;
        $error = ErrorRead::ofPayment($intent->last_payment_error ?? null);
        [$retry, $due] = Renewals::nextRetry($renewal, $error, time());
        // Promise a retry only while Auto Pay still covers it; an unknown Domains answer keeps the schedule.
        $willRetry = $retry && Renewals::renewalAuthority($user, $invoice, $renewal) !== false;
        Attempt::moveSchedule($invoice, $willRetry ? RenewalState::Waiting : RenewalState::Stopped, due: $due);
        if ($invoice->status === 'pending' && Ledger::paymentBalance($invoice) > 0) $this->queueRefusalNotice($invoice,
            Rules::paymentFailureReason($error, $invoice)
            . ($willRetry ? ' We will try this card again in ' . Renewals::retryDelayWords() . '. To pay now with another card, open the invoice.'
                . ' A new Auto Pay card stops these retries.'
                : ' We will not try this card again. Open the invoice to pay it. A new Auto Pay card applies from the next renewal.'),
            $attempt->key);
    }
}
