<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use App\Exceptions\DisplayException;
use App\Models\{Audit, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;

/** Payments that wait for staff: the attempt hold, the review records and their staff notices. */
final class Reviews
{
    public const REFUND_OR_CREDIT = 'Check Stripe, then choose a refund or account credit.';
    /** A payment this gateway did not start, which only staff can tie to the invoice; recorded under its id, it is not listed again. */
    public const UNRECORDED = 'Stripe shows a successful payment %s of %s, started %s, that names this invoice but is not recorded here';
    public const CHECK_UNRECORDED = 'Before changing the invoice, check in Stripe that this payment was made to this store for this invoice, amount '
        . 'and currency, and was not refunded or disputed. If it is real and not already on the invoice, record it there with no gateway and '
        . 'that Stripe payment ID as its Transaction ID, so it is not listed again.';

    /** The hold and its staff review notice commit together. */
    public static function storePaymentHold($invoice, object $attempt, string $reason): void
    {
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($attempt, $reason) {
            if (Attempt::find($user, $current)?->key !== $attempt->key) return;
            Attempt::hold($current, $reason);
            self::sendAttemptReview($current);
        });
    }

    public static function sendAttemptReview($invoice): void
    {
        PaymentLock::withPaymentLock($invoice, function ($user, $current) {
            $attempt = Attempt::find($user, $current);
            if ($attempt?->state !== AttemptState::Hold) return;
            $identity = ['kind' => 'ae_stripe_attempt_review', 'source' => $attempt->key];
            if (!Outbox::queued($identity)) Audit::create(['event' => 'ae_stripe_attempt_review', 'auditable_type' => $current->getMorphClass(),
                'auditable_id' => $current->id, 'old_values' => [], 'new_values' => [
                    'attempt_key' => $attempt->key, 'reason' => $attempt->reason,
                    'confirm_key' => Attempt::confirmKey($attempt),
                    'resolution' => 'Check Stripe on the invoice to resolve this payment.',
                ]]);
            Outbox::queuePaymentNotices($identity, Staff::staffPaymentNotices('invoice', [
                'title' => 'Stripe payment needs review',
                'body' => 'Invoice ' . Staff::invoiceLabel($current) . ': ' . $attempt->reason,
                'url' => Staff::adminInvoiceUrl($current),
            ]));
        });
    }

    /** A staff statement cannot release a claimed send or a payment still waiting for its result. */
    public static function requireNoFundsToRelease($invoice, object $attempt): void
    {
        $id = $attempt->intent_id;
        $blocked = $id
            ? self::paymentReview($id, $invoice->id) || InvoiceTransaction::where('transaction_id', $id)->whereIn('status', ['processing', 'succeeded'])->exists()
            : $attempt->step !== null || $invoice->transactions()->where('status', 'processing')->exists();
        if ($blocked) throw new DisplayException('This payment may still hold money. Restore access to its Stripe account and account for the funds first.');
    }

    /** Under the invoice lock, a verified cancellation can retire its own processing row but never another payment. */
    public static function requireCancellationMatch($invoice, object $intent): void
    {
        if (self::paymentReview($intent->id, $invoice->id)) Rules::paymentReconcileMessage();
        $rows = InvoiceTransaction::where('transaction_id', $intent->id)->whereIn('status', ['processing', 'succeeded']);
        foreach (PaymentLock::lockedTransactions($rows) as $row) {
            if (($row->status->value ?? $row->status) !== 'processing' || (int) $row->invoice_id !== (int) $invoice->id
                || $row->gateway?->extension !== 'AeStripe') Rules::paymentReconcileMessage();
        }
    }

    public static function paymentReview(string $intentId, $invoiceId = null): ?object
    {
        $query = DB::table('ae_stripe_payment_reviews')->where('intent_id', $intentId);
        if ($invoiceId !== null) $query->where('invoice_id', $invoiceId);
        return ExtensionLocks::currentRead($query)->first();
    }

    // An open checkout can still succeed. Reserve the unprefixed review and alert for the payment itself.
    private static function checkoutKey(string $intentId): string
    {
        return 'checkout:' . $intentId;
    }

    public static function checkoutReviewed(string $intentId, int $invoiceId): bool
    {
        $query = DB::table('ae_stripe_payment_reviews')->where('invoice_id', $invoiceId)
            ->whereIn('intent_id', [$intentId, self::checkoutKey($intentId)]);
        return ExtensionLocks::currentRead($query)->exists();
    }

    public static function accountFunds($invoice, object $attempt): void
    {
        // A partial payment can go straight from a hold to staff accounting, without a prior settlement review.
        DB::table('ae_stripe_payment_reviews')->upsert(['intent_id' => $attempt->intent_id, 'invoice_id' => $invoice->id,
            'reason' => $attempt->reason, 'created_at' => time(), 'accounted_at' => time()], ['intent_id'], ['accounted_at']);
    }

    public static function recordPaymentReview($invoice, $intent, string $reason, string $resolution = self::REFUND_OR_CREDIT,
        bool $unfinishedCheckout = false): void
    {
        // The caller holds the user and invoice locks. Keep one staff record and alert per invoice and review key.
        if (in_array($reason, ['customer mismatch', 'currency mismatch', 'invoice not pending'], true)) {
            if (Attempt::find($invoice->user, $invoice)?->intent_id === $intent->id) Attempt::hold($invoice, $reason);
        }
        $key = $unfinishedCheckout ? self::checkoutKey($intent->id) : $intent->id;
        $identity = ['kind' => 'ae_stripe_payment_review', 'source' => $key . ':' . $invoice->id];
        // A conflicting invoice gets its own alert but cannot take over this payment's review.
        if (!DB::table('ae_stripe_payment_reviews')->insertOrIgnore(['intent_id' => $key, 'invoice_id' => $invoice->id,
            'reason' => $reason, 'created_at' => time()]) && (self::paymentReview($key, $invoice->id) || Outbox::queued($identity))) return;
        Audit::create([
            'event' => 'ae_stripe_payment_review',
            'auditable_type' => $invoice->getMorphClass(), 'auditable_id' => $invoice->id,
            'old_values' => [],
            'new_values' => [
                'payment_intent_id' => $intent->id,
                'amount_minor' => $intent->amount_received,
                'currency' => $intent->currency ?? '', 'reason' => $reason,
                'resolution' => $resolution,
            ],
        ]);
        Outbox::queuePaymentNotices($identity, Staff::staffPaymentNotices('invoice', [
            'title' => 'Stripe payment needs review', 'url' => Staff::adminInvoiceUrl($invoice),
            'body' => 'Invoice ' . Staff::invoiceLabel($invoice) . ': ' . $reason . '. ' . $resolution,
        ]));
    }
}
