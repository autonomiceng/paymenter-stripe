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
use Paymenter\Extensions\Gateways\AeStripe\Receipts\{Observations, Returns};
use Paymenter\Extensions\Gateways\AeStripe\Payments\Intents;
use Paymenter\Extensions\Gateways\AeStripe\Subscriptions\Schedules;
use Paymenter\Extensions\Gateways\AeStripe\Subscriptions\Invoices;

use App\Exceptions\DisplayException;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Log};

/** The Stripe webhook: checks the signature, the gateway state and the API version, then sends each event to its owner. */
final class Webhook
{
    private const API_VERSION = StripeRequest::API_VERSION;

    /**
     * The events `Stripe/Endpoint` subscribes to, each with its case in handleWebhookEvent and whether an event about an
     * object the bundled gateway owns is ignored. `docs/stripe-setup.md` lists the same events; `tests/handlers.php` compares them.
     */
    public const EVENTS = [
        'payment_intent.succeeded' => ['intentSucceeded', true],
        'payment_intent.payment_failed' => ['intentFailed', true],
        'payment_intent.processing' => ['intentProcessing', true],
        'setup_intent.succeeded' => ['setupSucceeded', true],
        'subscription_schedule.canceled' => ['scheduleCanceled', true],
        'invoice.created' => ['subscriptionInvoiceCreated', true],
        'invoice.payment_succeeded' => ['subscriptionInvoicePaid', true],
        'charge.updated' => ['chargeFee', false],
        'charge.succeeded' => ['chargeFee', false],
        'refund.failed' => ['refund', false],
        'refund.updated' => ['refund', false],
        'refund.created' => ['refund', false],
        'charge.dispute.created' => ['dispute', false],
        'charge.dispute.updated' => ['dispute', false],
        'charge.dispute.closed' => ['dispute', false],
    ];

    public function __construct(private Settings $settings, private Client $client, private Endpoint $endpoint, private Fees $fees, private Saving $saving, private SavedNotices $savedNotices, private AfterPayment $afterPayment, private Returns $returns, private Observations $observations, private Intents $intents, private Schedules $schedules, private Invoices $invoices) {}

    public function webhook(Request $request)
    {
        if (!$this->endpoint->validWebhookSignature($request->getContent(), $request->header('Stripe-Signature'))) {
            return response()->json(['error' => 'Invalid signature'], 400);
        }
        // Non-2xx so Stripe keeps retrying; a 200 here would discard the event.
        if (!Bundled::gatewayEnabled()) {
            Log::info('AeStripe webhook deferred: gateway disabled or missing');
            return response()->json(['error' => 'Gateway disabled'], 503);
        }

        $event = json_decode($request->getContent());
        if (!is_object($event) || !isset($event->type, $event->data->object)) {
            return response()->json(['error' => 'Invalid event'], 400);
        }
        if (($event->api_version ?? null) !== self::API_VERSION) {
            Log::warning('AeStripe webhook deferred: unsupported API version', [
                'expected_api_version' => self::API_VERSION,
            ]);
            return response()->json(['error' => 'Unsupported API version'], 503);
        }

        $event = $this->client->readStripeObject($event);

        $object = $event->data->object;
        // An endpoint set to all events also sends payment intent events the table leaves out; they get the same check.
        if ((self::EVENTS[$event->type][1] ?? str_starts_with($event->type, 'payment_intent.'))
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

        switch (self::EVENTS[$event->type][0] ?? null) {
            case 'intentProcessing':
                $paymentIntent = $event->data->object; // contains a StripePaymentIntent
                if (!isset($paymentIntent->metadata->invoice_id)) {
                    break;
                }
                $this->intents->recordIntentPayment($paymentIntent, 'processing');
                break;
            case 'intentSucceeded':
                $paymentIntent = $event->data->object; // contains a StripePaymentIntent
                if (!isset($paymentIntent->metadata->invoice_id)) {
                    break;
                }
                $this->intents->recordIntentPayment($paymentIntent, 'succeeded');
                try {
                    $this->afterPayment->savePaidMethod($paymentIntent);
                } catch (DisplayException $e) {
                    $this->savedNotices->noticeWarning('AeStripe saved method refused', ['invoice_id' => $paymentIntent->metadata->invoice_id ?? null, 'reason' => $e->getMessage()]);
                }
                break;
            case 'intentFailed':
                if (!isset($object->metadata->invoice_id, $object->amount_received)) break;
                $this->intents->recordIntentPayment($object, 'failed');
                break;
            case 'refund':
                if (!$this->returns->advanceReturnOnRefund($object)) $this->observations->recordReceiptReversalEvent($object, 'refund');
                break;
            case 'dispute':
                $this->observations->recordReceiptReversalEvent($object, 'dispute');
                break;
            case 'chargeFee':
                if (!$this->fees->recordChargeFee($object)) return response()->json(['ignored' => true]);
                break;
            case 'setupSucceeded':
                $setupIntent = $event->data->object; // contains a StripeSetupIntent
                // If it's a billing agreement, call setupBillingAgreement
                if (($setupIntent->metadata->is_billing_agreement ?? null) === '1') {
                    try {
                        $this->saving->setupBillingAgreement($setupIntent);
                    } catch (DisplayException $e) {
                        Log::warning('AeStripe saved method refused', ['user_id' => $setupIntent->metadata->user_id ?? null, 'reason' => $e->getMessage()]);
                    }
                } elseif (isset($setupIntent->metadata->invoice_id)) {
                    $this->schedules->setupSubscription($setupIntent);
                }
                break;
            case 'scheduleCanceled':
                $subscriptionSchedule = $event->data->object; // contains a StripeSubscriptionSchedule
                $subscriptionId = $subscriptionSchedule->subscription ?? null;
                $service = $subscriptionId ? Service::where('subscription_id', $subscriptionId)->first() : null;
                if ($service) {
                    $service->update(['subscription_id' => null]);
                }
                break;
            case 'subscriptionInvoiceCreated':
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
            case 'subscriptionInvoicePaid':
                $this->invoices->recordSubscriptionPayment($event->data->object);
                break;
        }

        return response()->json(['received' => true]);
    }
}
