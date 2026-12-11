<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use App\Exceptions\DisplayException;
use App\Models\{Audit, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;

/** Payments that wait for staff: the attempt hold, the review records and their staff notices. */
final class Reviews
{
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
            if ($attempt?->state !== 'hold') return;
            $audit = self::audit($current, 'ae_stripe_attempt_review', ['attempt_key' => $attempt->key]);
            $audit ??= Audit::create(['event' => 'ae_stripe_attempt_review', 'auditable_type' => $current->getMorphClass(),
                'auditable_id' => $current->id, 'old_values' => [], 'new_values' => [
                    'attempt_key' => $attempt->key, 'reason' => $attempt->reason,
                    'confirm_key' => Attempt::confirmKey($attempt),
                    'resolution' => 'Use ae-stripe:resolve-charge to link the verified payment or record proof that it did not charge.',
                ]]);
            Outbox::queuePaymentNotices($audit, Staff::staffPaymentNotices('invoice', [
                'title' => 'Stripe payment needs review',
                'body' => Staff::invoiceNoticeBody('payment',
                    'Payment on invoice ' . Staff::invoiceLabel($current) . '.',
                    'Invoice ' . Staff::invoiceLabel($current) . ': ' . $attempt->reason),
                'url' => Staff::adminInvoiceUrl($current),
            ]));
        });
    }

    public static function requireNoFundsToRelease($invoice, object $attempt): void
    {
        $id = $attempt->intent_id ?? '';
        if (!$id && $attempt->step !== null
            || self::invoiceAuditExists($invoice, 'ae_stripe_payment_review', ['payment_intent_id' => $id])
            || InvoiceTransaction::where('transaction_id', $id)->where('status', 'processing')->exists()
            || InvoiceTransaction::where('transaction_id', $id)->where('status', 'succeeded')->exists()) {
            throw new DisplayException('This payment may still hold money. Restore access to its Stripe account and account for the funds first.');
        }
    }

    public static function paymentManuallyAccounted($invoice, string $intentId): bool
    {
        return self::invoiceAuditExists($invoice, 'ae_stripe_attempt_resolved', ['payment_intent_id' => $intentId, 'funds_accounted' => true]);
    }

    public static function recordPaymentReview($invoice, $intent, string $reason): void
    {
        // The caller holds the user and invoice locks. Keep one staff record and alert per invoice and PaymentIntent.
        if (in_array($reason, ['customer mismatch', 'currency mismatch', 'invoice not pending'], true)) {
            if (Attempt::find($invoice->user, $invoice)?->intent_id === $intent->id) Attempt::hold($invoice, $reason);
        }
        if (self::invoiceAuditExists($invoice, 'ae_stripe_payment_review', ['payment_intent_id' => $intent->id])) return;
        $audit = Audit::create([
            'event' => 'ae_stripe_payment_review',
            'auditable_type' => $invoice->getMorphClass(), 'auditable_id' => $invoice->id,
            'old_values' => [],
            'new_values' => [
                'payment_intent_id' => $intent->id,
                'amount_minor' => $intent->amount_received,
                'currency' => $intent->currency ?? '', 'reason' => $reason,
                'resolution' => 'Check Stripe, then choose a refund or account credit.',
            ],
        ]);
        Outbox::queuePaymentNotices($audit, self::paymentReviewNotices($invoice, $audit));
    }

    // Writers hold the owner lock before their first read. A plain read sees their records without locking
    // the shared index gap where neighbouring invoices insert their audits.
    public static function invoiceAuditExists($invoice, string $event, array $values): bool { return (bool) self::audit($invoice, $event, $values); }

    /** The first audit row of $owner (an invoice or the gateway) for $event whose new values hold every field of $values. */
    private static function audit($owner, string $event, array $values)
    {
        $query = Audit::where('auditable_type', $owner->getMorphClass())->where('auditable_id', $owner->id)->where('event', $event);
        foreach ($values as $field => $value) $query = $query->where('new_values->' . $field, $value);
        return $query->first();
    }

    // Audit rows the code reads back to decide (AGENTS.md lists them). These three keep one notice per refusal or return.
    public static function paymentRefusal($invoice, string $noticeKey) { return self::audit($invoice, 'ae_stripe_payment_refused', ['notice_key' => $noticeKey]); }
    public static function accessRefusal($gateway, string $fingerprint) { return self::audit($gateway, 'ae_stripe_access_refused', ['key_fingerprint' => $fingerprint]); }
    public static function receiptReturnRecorded($invoice, array $outcome): bool { return self::invoiceAuditExists($invoice, 'ae_stripe_receipt_return', $outcome); }
    // A reversal review stays open until staff resolve this exact evidence. Locked callers hold the owner lock every resolution writer holds.
    public static function reversalResolved($invoice, string $reviewKey): bool { return self::invoiceAuditExists($invoice, 'ae_stripe_reversal_resolved', ['review_key' => $reviewKey]); }
    // Fee recovery expects no fee for a payment under a payment or subscription review: staff settle its funds.
    public static function subscriptionReviewed($stripeInvoiceId): bool { return (bool) Audit::where('event', 'ae_stripe_subscription_review')->where('new_values->stripe_invoice_id', $stripeInvoiceId)->first(); }
    public static function paymentReviewed(string $paymentId, $invoiceId = null): bool
    {
        $reviews = Audit::where('event', 'ae_stripe_payment_review')->where('new_values->payment_intent_id', $paymentId);
        if ($invoiceId !== null) $reviews->where('auditable_type', (new Invoice)->getMorphClass())->where('auditable_id', $invoiceId);
        return (bool) $reviews->first();
    }

    /** The staff notices for a payment review, also queued by the upgrade for alerts stored before the outbox. */
    public static function paymentReviewNotices($invoice, $audit): array
    {
        return Staff::staffPaymentNotices('invoice', [
            'title' => 'Stripe payment needs review', 'url' => Staff::adminInvoiceUrl($invoice),
            'body' => Staff::invoiceNoticeBody('payment', 'Payment on invoice ' . Staff::invoiceLabel($invoice) . '.', 'Invoice '
                . Staff::invoiceLabel($invoice) . ': ' . $audit->new_values['reason'] . '. Check Stripe, then choose a refund or account credit.'),
        ]);
    }

    public static function recordSubscriptionReview($stripeInvoice, string $reason): void
    {
        // No invoice can be inferred safely. Keep a gateway audit entry for the Stripe invoice.
        DB::afterCommit(function () use ($stripeInvoice, $reason) {
            $id = Settings::gatewayQuery()->firstOrFail()->id;
            ExtensionLocks::transaction('gateway', function () use ($stripeInvoice, $reason, $id) {
                // Lock the existing gateway before the first plain read. A fresh transaction after settlement avoids an
                // older invoice snapshot; the gateway serializes dedupe without locking another customer's property audits.
                $gateway = Settings::gatewayQuery()->where('id', $id)->firstOrFail();
                if (\App\Models\Audit::where('auditable_type', \App\Models\Gateway::class)->where('auditable_id', $gateway->id)
                    ->where('event', 'ae_stripe_subscription_review')
                    ->where('new_values->stripe_invoice_id', $stripeInvoice->id)->first()) return;
                \App\Models\Audit::create([
                    'event' => 'ae_stripe_subscription_review', 'auditable_type' => \App\Models\Gateway::class,
                    'auditable_id' => $gateway->id, 'old_values' => [], 'new_values' => [
                        'stripe_invoice_id' => $stripeInvoice->id, 'amount_minor' => $stripeInvoice->amount_paid,
                        'currency' => $stripeInvoice->currency, 'reason' => $reason,
                        'subscription_id' => $stripeInvoice->parent->subscription_details->subscription ?? null,
                    ],
                ]);
            });
        });
    }
}
