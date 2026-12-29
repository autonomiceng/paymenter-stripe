<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use App\Exceptions\DisplayException;
use App\Models\{Audit, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Customers;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Client, IntentFact, IntentRead, RequestException};

/** Staff and the console resolve the same hold. Never return a payment to the queue for confirmation. */
final class ChargeResolution
{
    private const CHANGED = 'The payment changed. Refresh the invoice and check Stripe again.';
    private const MISMATCH = 'The payment does not match this charge. Check the original Stripe account.';

    public function __construct(private Client $client, private Intents $intents, private Refusals $refusals, private Cancellation $cancellation) {}

    /** An exact reference to the hold, without its private request or card details. */
    public static function reference(object $attempt): array
    {
        return [$attempt->key, $attempt->step, $attempt->intent_id];
    }

    private static function held($invoice, ?array $reference): object
    {
        $attempt = Attempt::find($invoice->user, $invoice);
        if ($attempt?->state !== AttemptState::Hold || $reference !== null && self::reference($attempt) !== $reference)
            throw new DisplayException(self::CHANGED);
        return $attempt;
    }

    /** Search only after a lost Create reply. A search hit identifies a candidate, never its current status. */
    private function paymentId(object $held): ?string
    {
        if ($held->intent_id) return $held->intent_id;
        $matches = $this->client->request('get', '/payment_intents/search', [
            'query' => "metadata['ae_stripe_attempt']:'{$held->key}'", 'limit' => 2,
        ]);
        if (($matches->data ?? null) === []) return null;
        if (!is_array($matches->data ?? null) || count($matches->data) !== 1 || !isset($matches->data[0]->id))
            throw new DisplayException(self::MISMATCH);
        return $matches->data[0]->id;
    }

    private function read(string $id): object
    {
        if (!preg_match('/^pi_[a-zA-Z0-9_]+$/D', $id)) throw new DisplayException('Enter the payment ID from Stripe. It starts with pi_.');
        try { $intent = $this->client->request('get', '/payment_intents/' . $id); }
        catch (RequestException $e) {
            if ($e->error->status !== 404) throw $e;
            throw new DisplayException(Attempt::MISSING);
        }
        if (($intent->id ?? null) !== $id) throw new DisplayException(self::MISMATCH);
        return $intent;
    }

    /** A known ID belongs to the stored command. A newly discovered ID must name that exact command. */
    private static function result($invoice, object $held, object $intent): string
    {
        $named = $intent->metadata->ae_stripe_attempt ?? null;
        $candidate = clone $held;
        $candidate->intent_id ??= $intent->id;
        if (!Rules::paymentMatchesAttempt($intent, $invoice, $candidate)
            || ($named !== null || !$held->intent_id) && $named !== $held->key) throw new DisplayException(self::MISMATCH);
        $fact = IntentFact::of($intent);
        if ($fact->read === IntentRead::Succeeded) {
            if (!Customers::owns($invoice->user, $intent) || ($intent->metadata->ae_stripe_gateway ?? null) !== '1'
                || strtolower($intent->currency ?? '') !== strtolower($invoice->currency_code)
                || strtolower($held->request['create']['currency'] ?? $invoice->currency_code) !== strtolower($invoice->currency_code)
                || $fact->received !== (int) $held->amount_minor || $fact->received <= 0) throw new DisplayException(self::MISMATCH);
            return 'paid';
        }
        if (Rules::verifiedPaymentCancellation($intent, $invoice, $candidate)) return 'unpaid';
        if ($fact->read === IntentRead::Canceled && $fact->received > 0 && $held->intent_id) return 'accounted';
        if ($held->intent_id && Rules::canCancelPayment($intent)) return 'cancel';
        return $fact->read->fundsPending() ? 'processing' : 'waiting';
    }

    /** Check is read-only. Keep only what the staff member is about to confirm. */
    public function check($invoice, array $reference): array
    {
        $held = self::held($invoice, $reference);
        $id = $this->paymentId($held);
        if (!$id) {
            Reviews::requireNoFundsToRelease($invoice, $held);
            return ['result' => 'manual', 'id' => null];
        }
        $intent = $this->read($id);
        $result = self::result($invoice, $held, $intent);
        if (in_array($result, ['unpaid', 'cancel'], true)) Reviews::requireNoFundsToRelease($invoice, $held);
        return ['result' => $result, 'id' => $id, 'status' => $intent->status ?? null, 'received' => $intent->amount_received ?? null,
            'declined' => Attempt::rule(IntentFact::of($intent)) === Outcome::Declined];
    }

    public function resolve($invoice, ?string $intentId, string $evidence = '', string $accountedEvidence = '', string $checkedConfirmKey = '',
        ?array $reference = null, ?array $checked = null, ?User $actor = null): void
    {
        $accounted = $accountedEvidence !== '';
        $release = !$intentId && !$accounted;
        $held = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($reference, $release, $evidence, $checked) {
            $attempt = self::held($current, $reference);
            if ($release) {
                if ((!$checked || $checked['result'] === 'manual') && strlen(trim($evidence)) < 12) throw new DisplayException('Provide proof from the original Stripe account.');
                Reviews::requireNoFundsToRelease($current, $attempt);
            }
            return $attempt;
        });
        if ($accounted && !$held->intent_id) throw new DisplayException('Link the verified payment before accounting for its funds.');
        if ($intentId && $held->intent_id && $held->intent_id !== $intentId)
            throw new DisplayException('Account for the held payment before linking a different payment.');
        $id = $intentId ?: $this->paymentId($held);
        $intent = $id ? $this->read($id) : null;
        if ($checked && $checked['result'] !== 'manual' && ($checked['id'] !== $id || $checked['status'] !== ($intent->status ?? null)
            || $checked['received'] !== ($intent->amount_received ?? null))) throw new DisplayException(self::CHANGED);
        if ($release && $intent && self::result($invoice, $held, $intent) === 'cancel') {
            $intent = $this->cancellation->sendPaymentCancellation($invoice, $intent, closing: $held, staffRelease: true);
        }

        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($intent, $evidence, $accountedEvidence, $checkedConfirmKey, $held, $release, $accounted, $actor) {
            $attempt = self::held($current, self::reference($held));
            if ($accounted) {
                if (!in_array(IntentRead::classify($intent), [IntentRead::Succeeded, IntentRead::Canceled], true)
                    || strlen(trim($accountedEvidence)) < 12) throw new DisplayException('Finish or cancel the Stripe payment and provide proof that its funds were refunded or credited.');
                Reviews::accountFunds($current, $attempt);
                $this->refusals->endAttempt($user, $current, closed: $intent);
            } elseif (!$release) {
                if (self::result($current, $attempt, $intent) !== 'paid') throw new DisplayException('Stripe has not confirmed payment. Check again later.');
                $this->intents->recordIntentPayment($intent, 'succeeded', prepareMethod: false);
                if (!Settlement::posted($current, $intent->id) || Attempt::find($user, $current)) throw new DisplayException(self::MISMATCH);
            } else {
                if ($intent && self::result($current, $attempt, $intent) !== 'unpaid')
                    throw new DisplayException('Stripe must confirm cancellation with no funds before releasing this payment.');
                Reviews::requireNoFundsToRelease($current, $attempt);
                $this->refusals->endAttempt($user, $current);
            }
            Audit::create(['event' => 'ae_stripe_attempt_resolved', 'auditable_type' => $current->getMorphClass(),
                'user_type' => $actor?->getMorphClass(), 'user_id' => $actor?->id,
                'auditable_id' => $current->id, 'old_values' => [], 'new_values' => [
                    'attempt_key' => $attempt->key, 'payment_intent_id' => $intent?->id, 'evidence' => $accountedEvidence ?: $evidence,
                    'result' => $accounted ? 'accounted' : ($release ? 'unpaid' : 'paid'),
                    'stripe_status' => $intent->status ?? null, 'received_minor' => $intent->amount_received ?? null,
                    'currency' => $intent->currency ?? null, 'confirm_key' => Attempt::confirmKey($attempt),
                    'funds_accounted' => $accounted, 'checked_confirm_key' => $checkedConfirmKey ?: null,
                ]]);
            if ($release || $accounted) DB::afterCommit(fn () => $this->refusals->notifyUnpaidInvoice($current,
                'Payment not completed. Open the invoice to pay the amount still due.', 'resolution_' . $attempt->key));
        });
    }
}
