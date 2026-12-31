<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, ChargeResolution, PaymentLock};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Endpoint;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Fees;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Saving;
use Paymenter\Extensions\Gateways\AeStripe\Cards\SavedNotices;
use Paymenter\Extensions\Gateways\AeStripe\Cards\AfterPayment;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\{EntryKind, Ledger, Observations, Returns};
use Paymenter\Extensions\Gateways\AeStripe\Payments\Intents;

use App\Exceptions\DisplayException;
use App\Models\{Invoice, InvoiceTransaction};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB, Log};

/** The Stripe webhook: checks the signature, the API version and the gateway state, then sends each event to its owner. */
final class Webhook
{

    /**
     * The events `Stripe/Endpoint` subscribes to, each with its case in handleWebhookEvent and whether an event about an
     * object the bundled gateway owns is ignored. `docs/stripe-setup.md` lists the same events; `tests/handlers.php` compares them.
     */
    public const EVENTS = [
        'payment_intent.succeeded' => ['intentSucceeded', true],
        'payment_intent.payment_failed' => ['intentFailed', true],
        'payment_intent.processing' => ['intentProcessing', true],
        'setup_intent.succeeded' => ['setupSucceeded', true],
        'setup_intent.setup_failed' => ['setupFailed', true],
        'charge.updated' => ['chargeFee', false],
        'charge.succeeded' => ['chargeFee', false],
        'refund.failed' => [EntryKind::Refund->value, false],
        'refund.updated' => [EntryKind::Refund->value, false],
        'refund.created' => [EntryKind::Refund->value, false],
        'charge.dispute.created' => [EntryKind::Dispute->value, false],
        'charge.dispute.updated' => [EntryKind::Dispute->value, false],
        'charge.dispute.closed' => [EntryKind::Dispute->value, false],
        'charge.dispute.funds_reinstated' => [EntryKind::Dispute->value, false],
        'radar.early_fraud_warning.created' => ['fraudWarning', false],
        'payment_method.automatically_updated' => ['cardUpdated', false],
    ];

    public function __construct(private Endpoint $endpoint, private Fees $fees, private Saving $saving, private SavedNotices $savedNotices, private AfterPayment $afterPayment, private Returns $returns, private Observations $observations, private Intents $intents, private ChargeResolution $resolution) {}

    /** While paused the payment must already belong to this gateway, whoever issued a refund. */
    private function existingPayment(object $event): bool
    {
        $object = $event->data->object;
        if (!is_object($object) || !Stripe\Settings::gatewayQuery()->exists()) return false;
        // A charge-only event needs a provider read. Defer it rather than reading inside a caller's transaction.
        if (DB::transactionLevel() > 0 && !isset($object->payment_intent) && is_string($object->charge ?? null)) return false;
        $id = match (self::EVENTS[$event->type][0] ?? null) {
            'intentSucceeded', 'intentProcessing', 'intentFailed' => $object->id ?? null,
            'chargeFee', EntryKind::Refund->value, EntryKind::Dispute->value, 'fraudWarning' => $this->observations->paymentIntentOf($object),
            default => null,
        };
        if (!is_string($id) || $id === '') return false;
        $record = Ledger::receiptHeaders()->where('intent_id', $id)->first() ?? Attempt::forIntent($id);
        if (!$record) {
            $record = InvoiceTransaction::where('transaction_id', $id)->first();
            if (($record->gateway->extension ?? null) !== 'AeStripe') return false;
        }
        if (($record->intent_id ?? $record->transaction_id) !== $id) return false;
        // Intent events write to the invoice named in their metadata. It must be the recorded invoice.
        return !str_starts_with($event->type, 'payment_intent.')
            || (string) ($object->metadata->invoice_id ?? '') === (string) $record->invoice_id
            && (!isset($record->customer) || ($object->customer ?? null) === $record->customer);
    }

    public function webhook(Request $request)
    {
        if (!$this->endpoint->validWebhookSignature($request->getContent(), $request->header('Stripe-Signature'))) {
            return response()->json(['error' => 'Invalid signature'], 400);
        }
        // Non-2xx so Stripe keeps retrying; a 200 here would discard the event.
        $event = json_decode($request->getContent());
        if (!is_object($event) || !is_string($event->type ?? null) || !isset($event->data->object)) {
            return response()->json(['error' => 'Invalid event'], 400);
        }
        if (!StripeRequest::sameRelease($event->api_version ?? null)) {
            Log::warning('AeStripe webhook deferred: unsupported API version', [
                'expected_api_version' => StripeRequest::API_VERSION,
            ]);
            return response()->json(['error' => 'Unsupported API version'], 503);
        }

        try {
            if (!BundledGateway::recordsPayments() && !$this->existingPayment($event)) {
                Log::info('AeStripe webhook deferred: gateway disabled or missing');
                return response()->json(['error' => 'Gateway disabled'], 503);
            }
        } catch (Stripe\RequestException $e) {
            Log::warning('AeStripe webhook deferred: charge lookup failed', $e->error->context());
            return response()->json(['error' => 'Charge unavailable'], 503);
        }

        $object = $event->data->object;
        // An endpoint set to all events also sends payment intent events the table leaves out; they get the same check.
        if ((self::EVENTS[$event->type][1] ?? str_starts_with($event->type, 'payment_intent.'))
            && !BundledGateway::ownsWebhookObject($object, $event->type)) {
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
        if (str_starts_with($event->type, 'payment_intent.') && isset($object->metadata->invoice_id)
            && (isset(self::EVENTS[$event->type]) || isset($event->request->idempotency_key))) {
            $invoice = Invoice::findOrFail($object->metadata->invoice_id);
            $attempt = Attempt::find($invoice->user, $invoice);
            if (Attempt::inReview($attempt, $object, $event->request->idempotency_key ?? null)) {
                try { $this->resolution->refresh($invoice, $attempt, $object->id ?? null); }
                catch (Stripe\RequestException | DisplayException) { return response()->json(['error' => 'Payment unavailable'], 503); }
                if ($event->type === 'payment_intent.payment_failed') $this->countBankCheck($event, $invoice);
                return response()->json(['received' => true]);
            }
            if (isset($event->request->idempotency_key)) PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::bindNamedIntent($user, $current, $object, $event->request->idempotency_key));
        }

        switch (self::EVENTS[$event->type][0] ?? null) {
            case 'intentProcessing':
                if (!isset($object->metadata->invoice_id)) break;
                $this->intents->recordIntentPayment($object, 'processing');
                break;
            case 'intentSucceeded':
                if (!isset($object->metadata->invoice_id)) break;
                try {
                    $this->intents->recordIntentPayment($object, 'succeeded');
                } catch (Stripe\RequestException $e) {
                    Log::warning('AeStripe webhook deferred: payment lookup failed', $e->error->context());
                    return response()->json(['error' => 'Payment unavailable'], 503);
                }
                try {
                    $this->afterPayment->savePaidMethod($object);
                } catch (DisplayException $e) {
                    $this->savedNotices->noticeWarning('AeStripe saved method refused', ['invoice_id' => $object->metadata->invoice_id, 'reason' => $e->getMessage()]);
                }
                break;
            case 'intentFailed':
                if (!isset($object->metadata->invoice_id, $object->amount_received)) break;
                $this->intents->recordIntentPayment($object, 'failed');
                $this->countBankCheck($event, $invoice);
                break;
            case EntryKind::Refund->value:
                if (!$this->returns->advanceReturnOnRefund($object)) $this->observations->recordReceiptReversalEvent($object, EntryKind::Refund);
                break;
            case EntryKind::Dispute->value:
                $this->observations->recordReceiptReversalEvent($object, EntryKind::Dispute);
                break;
            case 'fraudWarning':
                $this->observations->noticeFraudWarning($object);
                break;
            case 'cardUpdated':
                if (is_string($object->id ?? null)) $this->saving->refreshSavedCard($object->id);
                break;
            case 'chargeFee':
                if (!$this->fees->recordChargeFee($object)) return response()->json(['ignored' => true]);
                break;
            case 'setupSucceeded':
                if (($object->metadata->is_billing_agreement ?? null) === '1') {
                    try {
                        $this->saving->setupBillingAgreement($object->id, fromRedirect: false);
                    } catch (DisplayException $e) {
                        Log::warning('AeStripe saved method refused', ['user_id' => $object->metadata->user_id ?? null, 'reason' => $e->getMessage()]);
                    }
                }
                break;
            case 'setupFailed':
                // Only a failed bank check: it happens in Stripe.js, so setup-confirm never sees it. setup-confirm counts
                // the declines. Only AE Stripe's own Add card setups count, not a bundled Stripe one reported after a Move.
                if (($object->metadata->ae_stripe_gateway ?? null) === '1' && ($object->metadata->is_billing_agreement ?? null) === '1'
                    && CardLimits::bankCheck($object->last_setup_error->code ?? null) && isset($object->metadata->user_id)
                    && $this->firstReport($event)) {
                    CardLimits::bankCheckFailed((string) $object->metadata->user_id);
                }
                break;
        }

        return response()->json(['received' => true]);
    }

    /** The browser handles bank checks, so only their signed events count toward the card limit. */
    private function countBankCheck(object $event, Invoice $invoice): void
    {
        $intent = $event->data->object;
        if (isset($intent->amount_received) && ($intent->metadata->ae_stripe_gateway ?? null) === '1'
            && CardLimits::bankCheck($intent->last_payment_error->code ?? null) && $this->firstReport($event))
            CardLimits::bankCheckFailed((string) $invoice->user_id);
    }

    /** Whether this is the first delivery of the event: Stripe redelivers an event for up to three days. */
    private function firstReport(object $event): bool
    {
        return isset($event->id) && Cache::add('ae_stripe_bank_check_failed:' . $event->id, true, now()->addDays(4));
    }
}
