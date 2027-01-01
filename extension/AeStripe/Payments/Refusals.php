<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{RefusedAccess, RequestException, Settings};
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Renewals;

use App\Models\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Core tells the customer about a Failed payment. We notify them when no row was recorded or a later
 * check stops a retry. Staff also hear about a stopped retry or refused Stripe access.
 */
final class Refusals
{
    /** The notices about a renewal Auto Pay gave up on. NeedsStaff reads them. */
    public const MISSED = 'ae_stripe_missed_renewal';
    public const REFUSED = 'ae_stripe_payment_refused';

    public const ACCESS_REFUSED = 'Stripe refused a request. Check the API key and its permissions.';

    public function __construct(private Settings $settings) {}

    /** Retire this command, returning whether its linked refusal notice was queued under the same lock. */
    public function endCommand($invoice, object $command, bool $unfunded = false, ?string $notice = null): bool
    {
        return PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($command, $unfunded, $notice) {
            if (!Attempt::same(Attempt::find($user, $current), $command)) return false;
            $owed = Ledger::owed($current);
            $notified = $notice !== null && $owed;
            if ($notified) $this->queueRefusalNotice($current, $notice, $command->key);
            Attempt::end($user, $current, $owed, $unfunded);
            return $notified;
        });
    }

    /**
     * Ends the stored debit, if any; the invoice's renewal schedule stays while a balance is still owed. $closed is its
     * payment at Stripe once that can bring the invoice no money. Its processing row, which a webhook can write until this
     * lock is taken, fails in the same transaction: left behind, it would keep every later payment away.
     */
    public function endAttempt($user, $invoice, bool $unfunded = false, $closed = null, ?Outcome $verified = null): void
    {
        if ($closed) Settlement::failProcessing($user, $invoice, $closed);
        $owed = Ledger::owed($invoice);
        $attempt = Attempt::find($user, $invoice);
        $renewal = Attempt::schedule($user, $invoice);
        // A first due-date debit reserved before an outage is canceled when its time to collect has passed.
        if ($owed && $attempt?->state === AttemptState::Retiring && Attempt::automatic($attempt, $renewal)
            && Renewals::missedFirstTry($renewal)) self::queueMissedRenewalNotice($invoice);
        Attempt::end($user, $invoice, $owed, $unfunded, $verified);
    }

    /** One staff notice per invoice, whether or not the missed first debit was reserved. */
    public static function queueMissedRenewalNotice($invoice): void
    {
        Outbox::queuePaymentNotices(['kind' => self::MISSED, 'source' => (string) $invoice->id],
            Staff::staffPaymentNotices('invoice', [
                'title' => 'Auto Pay missed the first payment',
                'body' => 'The invoice is still unpaid and Auto Pay won’t try again. Check the invoice and contact the customer.',
                'url' => Staff::adminInvoiceUrl($invoice),
            ]));
    }

    /** Ends a row whose cancel Stripe confirmed with no funds. $intent is null for one that never reached Stripe. A send retired for lost authority tells the customer why. */
    public function endCanceledAttempt($user, $invoice, object $attempt, $intent, ?string $notice = null): void
    {
        if (Attempt::inReview($attempt)) {
            if (!Rules::verifiedPaymentCancellation($intent, $invoice, $attempt)) Rules::paymentReconcileMessage();
            Reviews::requireCancellationMatch($invoice, $intent);
        }
        $notice ??= $attempt->state === AttemptState::Retiring ? $attempt->reason : null;
        if ($notice !== null && Ledger::owed($invoice)) $this->queueRefusalNotice($invoice, $notice, $attempt->key);
        $this->endAttempt($user, $invoice, unfunded: $notice === null, closed: $intent, verified: Outcome::Released);
    }

    public function notifyUnpaidInvoice($invoice, string $reason, string $eventKey): void
    {
        try {
            PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($reason, $eventKey) {
                $stored = Attempt::find($user, $current);
                if ($stored && $stored->key !== $eventKey) return; // A successor owns the balance.
                if (Ledger::owed($current)) $this->queueRefusalNotice($current, $reason, $eventKey);
            });
        } catch (\Throwable $e) { report($e); }
    }

    private function queueRefusalNotice($invoice, string $reason, string $eventKey, ?string $staffReason = null): void
    {
        $identity = ['kind' => self::REFUSED, 'source' => $eventKey];
        if (!Outbox::queued($identity)) Audit::create(['event' => self::REFUSED, 'auditable_type' => $invoice->getMorphClass(),
            'auditable_id' => $invoice->id, 'old_values' => [], 'new_values' => ['notice_key' => hash('sha256', $eventKey . ':' . $reason), 'notice_source' => $eventKey]]);
        $notices = [['user_id' => $invoice->user_id, 'invoice_id' => $invoice->id, 'title' => 'Payment not completed',
            'body' => $reason, 'url' => route('invoices.show', $invoice)]];
        if ($staffReason !== null) array_push($notices, ...Staff::staffPaymentNotices('invoice', [
            'title' => Rules::AUTO_PAY_STOPPED, 'body' => Rules::staffFailureWords($staffReason)['detail'], 'url' => Staff::adminInvoiceUrl($invoice),
        ]));
        Outbox::queuePaymentNotices($identity, $notices);
    }

    /** The staff list has it whatever becomes of the notice, which is told once for each key: staff may have replaced the refused one since. */
    public function notifyPaymentAccessRefusal(RequestException $refused): void
    {
        RefusedAccess::mark($refused);
        DB::afterCommit(function () use ($refused) {
            try {
                ExtensionLocks::transaction('gateway', function () use ($refused) {
                    $gateway = Settings::gatewayQuery()->firstOrFail();
                    $identity = ['kind' => 'ae_stripe_access_refused', 'source' => $refused->key];
                    if (!Outbox::queued($identity)) Audit::create(['event' => 'ae_stripe_access_refused', 'auditable_type' => $gateway->getMorphClass(),
                        'auditable_id' => $gateway->id, 'old_values' => [], 'new_values' => ['key_fingerprint' => $refused->key]]);
                    Outbox::queuePaymentNotices($identity, Staff::staffPaymentNotices('gateway', [
                        'title' => 'Stripe access needs attention',
                        'body' => self::ACCESS_REFUSED,
                        'url' => url('/admin/gateways/' . $gateway->id . '/edit'),
                    ]));
                });
            } catch (\Throwable $e) { report($e); }
        });
    }

    /** Called for a declined read only: a fresh, definite zero-money failure alone arms a new debit; repeated webhooks cannot move its date. */
    public function renewalRefused($user, $invoice, string $intentId, bool $temporary): void
    {
        $renewal = Attempt::schedule($user, $invoice);
        if ($renewal?->state !== RenewalState::Active || Attempt::inReview(Attempt::find($user, $invoice))) return;
        [$retry, $due] = Renewals::nextRetry($renewal, $temporary, time());
        // Schedule a retry only while Auto Pay still covers it; an unknown Domains answer keeps the schedule.
        $willRetry = $retry && Renewals::renewalAuthority($user, $invoice, $renewal) !== false;
        if ($willRetry) $renewal->authority['failed_intent_sha256'] = hash('sha256', $intentId);
        Attempt::moveSchedule($invoice, $willRetry ? RenewalState::Waiting : RenewalState::Stopped, due: $due,
            authority: $willRetry ? $renewal->authority : null);
    }

    /** A later Charge check can veto only the retry scheduled by this payment, under the same invoice lock. */
    public function stopRetry($user, $invoice, string $intentId, string $staffReason): void
    {
        $renewal = Attempt::schedule($user, $invoice);
        $digest = hash('sha256', $intentId);
        if ($renewal?->state !== RenewalState::Waiting || ($renewal->authority['failed_intent_sha256'] ?? null) !== $digest) return;
        Attempt::moveSchedule($invoice, RenewalState::Stopped);
        if (Ledger::owed($invoice)) $this->queueRefusalNotice($invoice, Rules::PAY_RENEWAL, $digest, $staffReason);
    }
}
