<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use App\Exceptions\DisplayException;
use App\Models\{Audit, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;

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
            $audit = Audit::where('auditable_type', $current->getMorphClass())->where('auditable_id', $current->id)
                ->where('event', 'ae_stripe_attempt_review')->where('new_values->attempt_key', $attempt->key)->first();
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
                    'Invoice ' . Staff::invoiceLabel($current) . ': ' . $attempt->reason . ' Use ae-stripe:resolve-charge.'),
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
        // The caller holds the user and invoice locks. Keep one staff record per invoice and PaymentIntent.
        if (in_array($reason, ['customer mismatch', 'currency mismatch', 'invoice not pending'], true)) {
            if (Attempt::find($invoice->user, $invoice)?->intent_id === $intent->id) Attempt::hold($invoice, $reason);
        }
        if (!self::invoiceAuditExists($invoice, 'ae_stripe_payment_review', ['payment_intent_id' => $intent->id])) Audit::create([
            'event' => 'ae_stripe_payment_review',
            'auditable_type' => $invoice->getMorphClass(), 'auditable_id' => $invoice->id,
            'old_values' => [],
            'new_values' => [
                'payment_intent_id' => $intent->id,
                'amount_minor' => $intent->amount_received,
                'currency' => $intent->currency ?? '', 'reason' => $reason,
                'resolution' => 'Check Stripe and choose a refund or account credit; this needs your decision.',
            ],
        ]);
        $key = 'ae_stripe_payment_alert_' . $invoice->id . '_' . $intent->id;
        if (!PaymentLock::lockedUserProperty($invoice->user, $key)) {
            $invoice->user->properties()->updateOrCreate(['key' => $key],
                ['value' => json_encode(['reason' => $reason, 'sent' => false], JSON_THROW_ON_ERROR)]);
        }
        self::schedulePaymentReviewAlert($invoice, $intent->id);
    }

    // Writers hold the owner lock before their first read. A plain read sees their records without locking
    // the shared index gap where neighbouring invoices insert their audits.
    public static function invoiceAuditExists($invoice, string $event, array $values): bool
    {
        $query = Audit::where('auditable_type', $invoice->getMorphClass())->where('auditable_id', $invoice->id)->where('event', $event);
        foreach ($values as $field => $value) $query = $query->where('new_values->' . $field, $value);
        return (bool) $query->first();
    }

    public static function schedulePaymentReviewAlert($invoice, string $intentId): void
    {
        // The caller holds the owner lock. Existing sent markers also cover pre-upgrade delivery.
        $key = 'ae_stripe_payment_alert_' . $invoice->id . '_' . $intentId;
        $property = $invoice->user->properties()->where('key', $key)->first();
        if (!$property) return;
        $alert = json_decode($property->value, true, flags: JSON_THROW_ON_ERROR);
        if ($alert['sent']) return;
        $audit = Audit::where('auditable_type', $invoice->getMorphClass())->where('auditable_id', $invoice->id)
            ->where('event', 'ae_stripe_payment_review')->where('new_values->payment_intent_id', $intentId)->firstOrFail();
        Outbox::queuePaymentNotices($audit, Staff::staffPaymentNotices('invoice', [
            'title' => 'Stripe payment needs review', 'url' => Staff::adminInvoiceUrl($invoice),
            'body' => Staff::invoiceNoticeBody('payment',
                'Payment on invoice ' . Staff::invoiceLabel($invoice) . '.',
                'Invoice ' . Staff::invoiceLabel($invoice) . ', payment ' . $intentId . ': ' . $alert['reason']
                    . '. Check Stripe and choose a refund or account credit; this needs your decision.'),
        ]));
        $alert['sent'] = true; // Delivery is now owned by the outbox, independently of this property.
        $invoice->user->properties()->updateOrCreate(['key' => $key], ['value' => json_encode($alert, JSON_THROW_ON_ERROR)]);
    }

    public static function recordSubscriptionReview($stripeInvoice, string $reason): void
    {
        // No invoice can be inferred safely. Keep a gateway audit entry for the Stripe invoice.
        DB::afterCommit(function () use ($stripeInvoice, $reason) {
            $id = \App\Models\Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
            ExtensionLocks::transaction('gateway', function () use ($stripeInvoice, $reason, $id) {
                // Lock the existing gateway before the first plain read. A fresh transaction after settlement avoids an
                // older invoice snapshot; the gateway serializes dedupe without locking another customer's property audits.
                $gateway = \App\Models\Gateway::where('extension', 'AeStripe')->where('id', $id)->firstOrFail();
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
