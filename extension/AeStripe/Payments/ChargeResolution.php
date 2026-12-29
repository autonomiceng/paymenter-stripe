<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use App\Exceptions\DisplayException;
use App\Models\{Audit, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Cards\{AfterPayment, Customers};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Claim, Client, IntentFact, IntentRead, RequestException};

/** Staff and the console resolve the same hold. Never return a payment to the queue for confirmation. */
final class ChargeResolution
{
    private const CHANGED = 'The payment changed. Refresh the invoice and check Stripe again.';
    private const MISMATCH = 'The payment does not match this charge. Check the original Stripe account.';

    public function __construct(private Client $client, private Intents $intents, private Refusals $refusals, private Cancellation $cancellation,
        private AfterPayment $afterPayment, private Fees $fees) {}

    /** An exact reference to the hold, without its private request or card details. */
    public static function reference(object $attempt): array
    {
        return [$attempt->key, $attempt->step, $attempt->intent_id];
    }

    private static function held($invoice, ?array $reference): object
    {
        $attempt = Attempt::find($invoice->user, $invoice);
        if (!Attempt::inReview($attempt) || $reference !== null && self::reference($attempt) !== $reference)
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
        if ($matches->has_more ?? false) throw new DisplayException(self::MISMATCH);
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
        if (!$held->intent_id || $fact->received > 0) {
            if (!$held->intent_id && ($intent->amount ?? null) !== (int) $held->amount_minor
                || !Customers::owns($invoice->user, $intent) || ($intent->metadata->ae_stripe_gateway ?? null) !== '1'
                || strtolower($intent->currency ?? '') !== strtolower($invoice->currency_code)
                || strtolower($held->request['create']['currency'] ?? $invoice->currency_code) !== strtolower($invoice->currency_code))
                throw new DisplayException(self::MISMATCH);
        }
        if ($fact->received > 0 && in_array($fact->read, [IntentRead::Succeeded, IntentRead::Canceled], true)) return 'funded';
        if (Rules::verifiedPaymentCancellation($intent, $invoice, $candidate)) return 'unpaid';
        if (Rules::canCancelPayment($intent)) return isset($held->request['cancel_requested_at']) ? 'canceling' : 'cancel';
        return $fact->read->fundsPending() ? 'processing' : 'waiting';
    }

    /** The worker and payment events can only refresh a hold. Never post an event snapshot or start a refund. */
    public function refresh($invoice, object $held, ?string $candidate = null): void
    {
        $id = $held->intent_id ?? $candidate;
        if (!$id) return;
        $intent = $this->read($id);
        $funds = self::result($invoice, $held, $intent) === 'funded' ? $this->client->readHeldFunds($intent) : [];
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($held, $intent, $funds) {
            $attempt = self::held($current, self::reference($held));
            $result = self::result($current, $attempt, $intent);
            if (!$attempt->intent_id) {
                Attempt::bind($user, $current, $attempt, $intent->id);
                $attempt = self::held($current, null);
            }
            if ($result === 'unpaid') $this->refusals->endCanceledAttempt($user, $current, $attempt, $intent);
            if ($result !== 'funded') return;
            $decision = HeldFunds::decision($current, $attempt, $intent, $funds);
            if ($decision['result'] === 'paid' && !$decision['excess']) $this->post($current, $attempt, $intent, $funds);
        });
    }

    private function post($invoice, object $attempt, object $intent, array $funds): void
    {
        if (!$attempt->intent_id) Attempt::bind($invoice->user, $invoice, $attempt, $intent->id);
        $this->intents->recordIntentPayment($intent, 'succeeded', funds: $funds);
        if (!Settlement::posted($invoice, $intent->id) || Attempt::find($invoice->user, $invoice)) throw new DisplayException(self::MISMATCH);
        $this->fees->schedule($intent->id);
        DB::afterCommit(fn () => $this->afterPayment->saveReviewedMethod($invoice, $intent, $attempt->request['create']['metadata'] ?? []));
    }

    /** Check is read-only. Keep only what the staff member is about to confirm. */
    public function check($invoice, array $reference, ?string $paymentId = null): array
    {
        $held = self::held($invoice, $reference);
        $id = $paymentId ?? $this->paymentId($held);
        if (!$id) {
            Reviews::requireNoFundsToRelease($invoice, $held);
            return ['result' => 'manual', 'id' => null, 'recent' => Claim::live($held->created_at)];
        }
        $intent = $this->read($id);
        $result = self::result($invoice, $held, $intent);
        $decision = ['result' => $result];
        if ($result === 'funded') {
            $funds = $this->client->readHeldFunds($intent);
            $decision = PaymentLock::withPaymentLock($invoice, fn ($user, $current) =>
                HeldFunds::decision($current, self::held($current, $reference), $intent, $funds));
        }
        if (in_array($result, ['unpaid', 'cancel'], true)) PaymentLock::withPaymentLock($invoice, fn ($user, $current) =>
            Reviews::requireCancellationMatch($current, $intent));
        return $decision + ['id' => $id, 'status' => $intent->status ?? null, 'received' => $intent->amount_received ?? null,
            'declined' => Attempt::rule(IntentFact::of($intent)) === Outcome::Declined];
    }

    public function resolve($invoice, ?string $intentId, string $evidence = '', string $accountedEvidence = '', string $checkedConfirmKey = '',
        ?array $reference = null, ?array $checked = null, ?User $actor = null, int $refundMinor = 0): string
    {
        $accounted = $accountedEvidence !== '' || ($checked['result'] ?? '') === 'accounted';
        $release = !$intentId && !$accounted;
        $held = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($reference, $release, $evidence, $checked) {
            $attempt = self::held($current, $reference);
            if ($release && (!$checked || $checked['result'] === 'manual') && strlen(trim($evidence)) < 12)
                throw new DisplayException('Provide proof from the original Stripe account.');
            return $attempt;
        });
        if ($intentId && $held->intent_id && $held->intent_id !== $intentId)
            throw new DisplayException('Account for the held payment before linking a different payment.');
        $id = $intentId ?: ($checked['id'] ?? $this->paymentId($held));
        try { $intent = $id ? $this->read($id) : null; }
        catch (DisplayException $e) {
            if ($release) Reviews::requireNoFundsToRelease($invoice, $held);
            throw $e;
        }
        if ($release && !$id && Claim::live($held->created_at))
            throw new DisplayException('Keep card payments paused for the first 23 hours. Check Stripe again after that.');
        if ($checked && $checked['result'] === 'manual' && $release && $id) throw new DisplayException(self::CHANGED);
        if ($checked && $checked['result'] !== 'manual' && ($checked['id'] !== $id || $checked['status'] !== ($intent->status ?? null)
            || $checked['received'] !== ($intent->amount_received ?? null))) throw new DisplayException(self::CHANGED);
        $result = $intent ? self::result($invoice, $held, $intent) : 'manual';
        $funds = $result === 'funded' ? $this->client->readHeldFunds($intent) : [];
        if ($result === 'cancel' && !$held->intent_id && !$accounted) {
            $held = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($held, $intent, $actor) {
                self::held($current, self::reference($held));
                if (self::result($current, $held, $intent) !== 'cancel' || !Attempt::bind($user, $current, $held, $intent->id))
                    throw new DisplayException(self::CHANGED);
                self::audit('linked', $current, $held, $intent, $actor);
                return self::held($current, null);
            });
            if (!$release) return 'linked';
        }
        if ($release && $result === 'canceling') throw new DisplayException('Cancellation requested. Check Stripe again for the result.');
        if ($release && $result === 'cancel') {
            $intent = $this->cancellation->sendPaymentCancellation($invoice, $intent, closing: $held,
                staffRelease: fn ($current, $attempt) => self::audit('cancel_requested', $current, $attempt, $intent, $actor));
        }

        return PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($intent, $evidence, $accountedEvidence, $checkedConfirmKey,
            $held, $release, $accounted, $actor, $funds, $checked, $refundMinor) {
            $attempt = self::held($current, self::reference($held));
            $result = $intent ? self::result($current, $attempt, $intent) : 'manual';
            $decision = $result === 'funded' ? HeldFunds::decision($current, $attempt, $intent, $funds) : [];
            if (!$attempt->intent_id && $intent && ($accounted || $release)) {
                Attempt::bind($user, $current, $attempt, $intent->id);
                $attempt = self::held($current, null);
            }
            if ($accounted) {
                if (($decision['result'] ?? null) !== 'accounted')
                    throw new DisplayException('A final payment and a verified refund or account credit for the full amount are required.');
                Reviews::accountFunds($current, $attempt);
                $this->refusals->endAttempt($user, $current, closed: $intent, verified: Outcome::Released);
            } elseif (!$release) {
                if (($decision['result'] ?? null) !== 'paid') throw new DisplayException('Stripe has not confirmed available funds. Check again later.');
                if (($checked['excess'] ?? $refundMinor) !== $decision['excess'])
                    throw new DisplayException('The refund amount needs confirmation. Check Stripe again before recording payment.');
                $this->post($current, $attempt, $intent, $funds);
            } elseif ($intent) {
                if ($result !== 'unpaid')
                    throw new DisplayException('Stripe must confirm cancellation with no funds before releasing this payment.');
                $this->refusals->endCanceledAttempt($user, $current, $attempt, $intent);
            } else {
                Reviews::requireNoFundsToRelease($current, $attempt);
                $this->refusals->endAttempt($user, $current, verified: Outcome::Released);
            }
            $outcome = $accounted ? 'accounted' : ($release ? 'unpaid' : 'paid');
            self::audit('resolved', $current, $attempt, $intent, $actor, [
                'evidence' => $accountedEvidence ?: $evidence, 'result' => $outcome, 'refunds' => $funds['refunds'] ?? [],
                'credit_minor' => $decision['credit'] ?? 0, 'excess_minor' => $decision['excess'] ?? 0,
                'funds_accounted' => $accounted, 'checked_confirm_key' => $checkedConfirmKey ?: null,
            ]);
            if ($release || $accounted) DB::afterCommit(fn () => $this->refusals->notifyUnpaidInvoice($current,
                'Payment not completed. Open the invoice to pay the amount still due.', 'resolution_' . $attempt->key));
            return $outcome;
        });
    }

    private static function audit(string $event, $invoice, object $attempt, ?object $intent, ?User $actor, array $details = []): void
    {
        Audit::create(['event' => 'ae_stripe_attempt_' . $event, 'auditable_type' => $invoice->getMorphClass(),
            'user_type' => $actor?->getMorphClass(), 'user_id' => $actor?->id,
            'auditable_id' => $invoice->id, 'old_values' => [], 'new_values' => $details + [
                'attempt_key' => $attempt->key, 'payment_intent_id' => $intent?->id, 'confirm_key' => Attempt::confirmKey($attempt),
                'console_user' => !$actor && function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? null) : null,
                'stripe_status' => $intent->status ?? null, 'received_minor' => $intent->amount_received ?? null, 'currency' => $intent->currency ?? null,
            ]]);
    }
}
