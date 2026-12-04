<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use App\Exceptions\DisplayException;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

trait Webhooks
{
    private function ownsWebhookObject($object, string $type): bool
    {
        $metadata = $object->metadata ?? null;
        $subscriptionMetadata = $object->parent->subscription_details->metadata ?? null;
        if (($metadata->ae_stripe_gateway ?? null) === '1'
            || ($subscriptionMetadata->ae_stripe_gateway ?? null) === '1'
            || $this->bundledInactive(requireAbsent: true)) return true;
        \Illuminate\Support\Facades\Log::info('AeStripe webhook ignored: bundled gateway owns unmarked event', [
            'event_type' => $type, 'invoice_id' => $metadata->invoice_id ?? $metadata->ae_stripe_invoice_id ?? null,
        ]);
        return false;
    }

    public function webhook(Request $request)
    {
        if (!$this->validWebhookSignature($request->getContent(), $request->header('Stripe-Signature'))) {
            return response()->json(['error' => 'Invalid signature'], 400);
        }
        // Non-2xx so Stripe keeps retrying; a 200 here would discard the event.
        if (!$this->gatewayEnabled()) {
            \Illuminate\Support\Facades\Log::info('AeStripe webhook deferred: gateway disabled or missing');
            return response()->json(['error' => 'Gateway disabled'], 503);
        }

        $event = json_decode($request->getContent());
        if (!is_object($event) || !isset($event->type, $event->data->object)) {
            return response()->json(['error' => 'Invalid event'], 400);
        }
        if (($event->api_version ?? null) !== self::API_VERSION) {
            \Illuminate\Support\Facades\Log::warning('AeStripe webhook deferred: unsupported API version', [
                'expected_api_version' => self::API_VERSION,
            ]);
            return response()->json(['error' => 'Unsupported API version'], 503);
        }

        $event = $this->readStripeObject($event);

        $object = $event->data->object;
        if ((str_starts_with($event->type, 'payment_intent.') || $event->type === 'setup_intent.succeeded'
            || in_array($event->type, ['invoice.created', 'invoice.payment_succeeded', 'subscription_schedule.canceled']))
            && !$this->ownsWebhookObject($object, $event->type)) {
            return response()->json(['ignored' => true]);
        }

        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->handleWebhookEvent($event));
            return response()->json(['received' => true]);
        }

        return $this->handleWebhookEvent($event);
    }

    private function handleWebhookEvent(object $event)
    {
        $object = $event->data->object;
        if (str_starts_with($event->type, 'payment_intent.') && isset($object->metadata->invoice_id, $event->request->idempotency_key)) {
            $invoice = \App\Models\Invoice::findOrFail($object->metadata->invoice_id);
            $this->withPaymentLock($invoice, fn ($user, $current) => $this->bindWebhookAttempt($user, $current, $object, $event->request->idempotency_key));
        }

        // Handle the event
        switch ($event->type) {
            case 'payment_intent.processing':
                $paymentIntent = $event->data->object; // contains a StripePaymentIntent
                if (!isset($paymentIntent->metadata->invoice_id)) {
                    break;
                }
                $this->recordIntentPayment($paymentIntent, 'processing');
                break;
                // Normal payment
            case 'payment_intent.succeeded':
                $paymentIntent = $event->data->object; // contains a StripePaymentIntent
                if (!isset($paymentIntent->metadata->invoice_id)) {
                    break;
                }
                $this->recordIntentPayment($paymentIntent, 'succeeded');
                try {
                    $this->savePaidMethod($paymentIntent);
                } catch (DisplayException $e) {
                    $this->noticeWarning('AeStripe saved method refused', ['payment_intent_id' => $paymentIntent->id ?? null, 'reason' => $e->getMessage()]);
                }
                break;
            case 'payment_intent.payment_failed':
                $paymentIntent = $event->data->object; // contains a StripePaymentIntent
                if (!isset($paymentIntent->metadata->invoice_id)) {
                    break;
                }
                $this->recordIntentPayment($paymentIntent, 'failed');
                $invoice = \App\Models\Invoice::findOrFail($paymentIntent->metadata->invoice_id);
                $this->retireFailedElementsPayment($invoice, $paymentIntent);
                break;
            case 'refund.created':
            case 'refund.failed':
            case 'refund.updated':
                if (!$this->recordReceiptRefundEvent($object)) $this->recordReceiptReversalEvent($object, 'refund');
                break;
            case 'charge.dispute.created':
            case 'charge.dispute.updated':
            case 'charge.dispute.closed':
                $this->recordReceiptReversalEvent($object, 'dispute');
                break;
            case 'charge.succeeded':
            case 'charge.updated':
                if (!$this->recordChargeFee($object)) return response()->json(['ignored' => true]);
                break;
            case 'setup_intent.succeeded':
                $setupIntent = $event->data->object; // contains a StripeSetupIntent
                // If it's a billing agreement, call setupBillingAgreement
                if (($setupIntent->metadata->is_billing_agreement ?? null) === '1') {
                    try {
                        $this->setupBillingAgreement($setupIntent);
                    } catch (DisplayException $e) {
                        \Illuminate\Support\Facades\Log::warning('AeStripe saved method refused', ['setup_intent_id' => $setupIntent->id ?? null, 'reason' => $e->getMessage()]);
                    }
                } elseif (isset($setupIntent->metadata->invoice_id)) {
                    $this->setupSubscription($setupIntent);
                }
                break;
            case 'subscription_schedule.canceled':
                $subscriptionSchedule = $event->data->object; // contains a StripeSubscriptionSchedule
                $subscriptionId = $subscriptionSchedule->subscription ?? null;
                $service = $subscriptionId ? Service::where('subscription_id', $subscriptionId)->first() : null;
                if ($service) {
                    $service->update(['subscription_id' => null]);
                }
                break;
            case 'invoice.created':
                $invoice = $event->data->object; // contains a StripeInvoice

                if ($this->config('stripe_use_subscriptions') !== true) {
                    break;
                }

                // Check if its draft and does exist in our database
                if ($invoice->status === 'draft' && ($invoice->parent->type ?? null) === 'subscription_details') {
                    $service = Service::where('subscription_id', $invoice->parent->subscription_details->subscription)->first();

                    if ($service) $this->finalizeSubscriptionInvoice($invoice, $service);
                }
                break;
            case 'invoice.payment_succeeded':
                $this->recordSubscriptionPayment($event->data->object);
                break;
            default:
                // Not a event type we care about, just return 200
        }

        return response()->json(['received' => true]);
    }

}
