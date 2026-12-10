<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, PaymentLock};
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Endpoint;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Fees;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Saving;
use Paymenter\Extensions\Gateways\AeStripe\Cards\SavedNotices;
use Paymenter\Extensions\Gateways\AeStripe\Cards\AfterPayment;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Returns;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Intents;
use Paymenter\Extensions\Gateways\AeStripe\Subscriptions\Schedules;
use Paymenter\Extensions\Gateways\AeStripe\Subscriptions\Invoices;

use App\Exceptions\DisplayException;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The Stripe webhook: checks the signature, the gateway state and the API version, then sends each event to its owner. */
final class Webhook
{
    private const API_VERSION = StripeRequest::API_VERSION;

    public function __construct(private Settings $settings, private Client $client, private Endpoint $endpoint, private Fees $fees, private Saving $saving, private SavedNotices $savedNotices, private AfterPayment $afterPayment, private Returns $returns, private Intents $intents, private Schedules $schedules, private Invoices $invoices) {}

    public function webhook(Request $request)
    {
        if (!$this->endpoint->validWebhookSignature($request->getContent(), $request->header('Stripe-Signature'))) {
            return response()->json(['error' => 'Invalid signature'], 400);
        }
        // Non-2xx so Stripe keeps retrying; a 200 here would discard the event.
        if (!Bundled::gatewayEnabled()) {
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

        $event = $this->client->readStripeObject($event);

        $object = $event->data->object;
        if ((str_starts_with($event->type, 'payment_intent.') || $event->type === 'setup_intent.succeeded'
            || in_array($event->type, ['invoice.created', 'invoice.payment_succeeded', 'subscription_schedule.canceled']))
            && !Bundled::ownsWebhookObject($object, $event->type)) {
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
            PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::bindNamedIntent($user, $current, $object, $event->request->idempotency_key));
        }

        // Handle the event
        switch ($event->type) {
            case 'payment_intent.processing':
                $paymentIntent = $event->data->object; // contains a StripePaymentIntent
                if (!isset($paymentIntent->metadata->invoice_id)) {
                    break;
                }
                $this->intents->recordIntentPayment($paymentIntent, 'processing');
                break;
                // Normal payment
            case 'payment_intent.succeeded':
                $paymentIntent = $event->data->object; // contains a StripePaymentIntent
                if (!isset($paymentIntent->metadata->invoice_id)) {
                    break;
                }
                $this->intents->recordIntentPayment($paymentIntent, 'succeeded');
                try {
                    $this->afterPayment->savePaidMethod($paymentIntent);
                } catch (DisplayException $e) {
                    $this->savedNotices->noticeWarning('AeStripe saved method refused', ['payment_intent_id' => $paymentIntent->id ?? null, 'reason' => $e->getMessage()]);
                }
                break;
            case 'payment_intent.payment_failed':
                if (!isset($object->metadata->invoice_id, $object->amount_received)) break;
                $this->intents->recordIntentPayment($object, 'failed');
                break;
            case 'refund.created':
            case 'refund.failed':
            case 'refund.updated':
                if (!$this->returns->advanceReturnOnRefund($object)) $this->returns->recordReceiptReversalEvent($object, 'refund');
                break;
            case 'charge.dispute.created':
            case 'charge.dispute.updated':
            case 'charge.dispute.closed':
                $this->returns->recordReceiptReversalEvent($object, 'dispute');
                break;
            case 'charge.succeeded':
            case 'charge.updated':
                if (!$this->fees->recordChargeFee($object)) return response()->json(['ignored' => true]);
                break;
            case 'setup_intent.succeeded':
                $setupIntent = $event->data->object; // contains a StripeSetupIntent
                // If it's a billing agreement, call setupBillingAgreement
                if (($setupIntent->metadata->is_billing_agreement ?? null) === '1') {
                    try {
                        $this->saving->setupBillingAgreement($setupIntent);
                    } catch (DisplayException $e) {
                        \Illuminate\Support\Facades\Log::warning('AeStripe saved method refused', ['setup_intent_id' => $setupIntent->id ?? null, 'reason' => $e->getMessage()]);
                    }
                } elseif (isset($setupIntent->metadata->invoice_id)) {
                    $this->schedules->setupSubscription($setupIntent);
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

                if ($this->settings->config('stripe_use_subscriptions') !== true) {
                    break;
                }

                // Check if its draft and does exist in our database
                if ($invoice->status === 'draft' && ($invoice->parent->type ?? null) === 'subscription_details') {
                    $service = Service::where('subscription_id', $invoice->parent->subscription_details->subscription)->first();

                    if ($service) $this->invoices->finalizeSubscriptionInvoice($invoice, $service);
                }
                break;
            case 'invoice.payment_succeeded':
                $this->invoices->recordSubscriptionPayment($event->data->object);
                break;
            default:
                // Not a event type we care about, just return 200
        }

        return response()->json(['received' => true]);
    }
}
