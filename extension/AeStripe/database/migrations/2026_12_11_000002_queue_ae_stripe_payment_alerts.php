<?php

use App\Models\{Audit, Invoice};
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Reviews;

/**
 * Before the outbox, a payment review's staff alert waited in the user property ae_stripe_payment_alert_<invoice id>_<PaymentIntent id>.
 * Each is deleted. An unsent one on an invoice not yet paid or cancelled is first queued under its review's notice identity
 * (the review event and PaymentIntent), so the outbox sends it once and a repeated insert is ignored.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('properties')) return;
        foreach (DB::table('properties')->where('model_type', 'App\\Models\\User')->where('key', 'like', 'ae_stripe_payment_alert_%')->orderBy('id')->get() as $property) DB::transaction(function () use ($property) {
            if (!preg_match('/^ae_stripe_payment_alert_([0-9]+)_(.+)$/', $property->key, $match)) return; // The like above also matches other keys.
            $invoice = Invoice::find($match[1]);
            $audit = $invoice ? Audit::where('auditable_type', $invoice->getMorphClass())->where('auditable_id', $invoice->id)
                ->where('event', 'ae_stripe_payment_review')->where('new_values->payment_intent_id', $match[2])->first() : null;
            if ($audit && empty(json_decode((string) $property->value, true)['sent']) && !in_array($invoice->status, ['paid', 'cancelled'], true))
                Outbox::storePaymentNotices(['kind' => $audit->event, 'source' => $match[2]], Reviews::paymentReviewNotices($invoice, $audit));
            DB::table('properties')->where('id', $property->id)->delete();
        });
    }

    public function down(): void {} // One way: a queued alert is not written back to a property.
};
