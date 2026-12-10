<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use App\Exceptions\DisplayException;
use App\Models\{BillingAgreement, InvoiceTransaction};
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\{PaymentDeclinedException, PaymentPendingException, PaymentRefusalNotifiedException};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Outcome, PaymentLock};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentFact;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Money;

trait CheckoutIntent
{
    private const RETURN_HOLD = 'A payment return is unresolved. Check the invoice payment history or contact support before paying again.';
    private const AUTO_PAY_STOPPED = 'Auto Pay stopped for this renewal. Open the invoice to pay the amount due.';

    private bool $paymentStripeUnavailable = false;
    private bool $paymentRetryReserved = false;
    /**
     * Every debit entry reserves one command: a fresh key, inputs frozen at reservation and one PaymentIntent, created
     * once under that key and confirmed only by the request holding the key. An earlier command's intent is read once
     * first. Funds or success settle it. An unanswered send or authentication keeps a competing Pay pending. A visible
     * decline ends it, and an unsent one ends only after Stripe confirms it canceled with no funds (PR 1b's check).
     * $resume continues that command only (recovery or a Domains renewal). Returns [command, intent].
     */
    private function checkoutIntent($invoice, array $data, bool $elements = false, ?string $expectedRenewalKey = null, ?object $resume = null): array
    {
        $automated = $resume !== null || !empty($data['renewal_start']) && !isset($data['accepted_amount']);
        for ($round = 0; $round < 4; ++$round) {
            [$attempt, $earlier, $renewing] = $this->reserveCommand($invoice, $data, $elements, $expectedRenewalKey, $resume);
            $creating = $attempt->intent_id === null;
            try {
                if ($creating && time() - $attempt->created_at >= 23 * 3600) {
                    // Its key may have expired. Creation never confirms, so an orphan cannot have charged. Recovery moves
                    // its command to a fresh key, keeping the renewal budget; anyone else ends it.
                    if ($resume === null) $this->endCommand($invoice, $attempt, unfunded: true);
                    else {
                        $resume = PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::same($stored = Attempt::find($user, $current), $attempt)
                            && $stored->intent_id === null ? Attempt::rekey($user, $current, 'checkout_' . bin2hex(random_bytes(16))) : null) ?? $this->paymentPending();
                        if ($expectedRenewalKey !== null) $expectedRenewalKey = $resume->key;
                    }
                    continue;
                }
                $intent = $creating ? $this->client->request('post', '/payment_intents', $attempt->request['create'], $attempt->key)
                    : $this->client->request('get', '/payment_intents/' . $attempt->intent_id);
            } catch (RequestException | ConnectionException $e) {
                $refused = $e instanceof RequestException && $this->definitePaymentRefusal($e);
                if ($refused && $creating && !in_array($e->response->status(), [401, 403], true)) {
                    $reason = $this->paymentRefusalReason($e, $invoice);
                    $notified = $this->endCommand($invoice, $attempt, notice: $automated ? $reason : null);
                    throw $notified ? new PaymentRefusalNotifiedException($reason) : new DisplayException($reason);
                }
                if (!$creating && $refused && $e->response->status() === 404) {
                    // Entry gates refuse without changing the earlier command. Recovery observes the loss: hold and alert.
                    if ($resume === null) $this->paymentReconcileMessage();
                    $intent = null;
                } else {
                    $this->paymentStripeUnavailable = true;
                    if ($refused) $this->notifyPaymentAccessRefusal();
                    $this->paymentPending($refused ? $this->paymentRefusalReason($e, $invoice) : 'Stripe is unavailable. We will check this payment automatically.');
                }
            }
            $fact = $intent ? IntentFact::of($intent, $attempt->intent_id) : IntentFact::missing($attempt->intent_id);
            if ($creating && $fact->lost) {
                $this->storePaymentHold($invoice, $attempt, 'Stripe returned a different payment ID. Link the verified payment before continuing.');
                $this->paymentReconcileMessage();
            }
            // The request that reserved this command owns it; a replaced reservation leaves only an unconfirmed orphan.
            if ($creating && !PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::bind($user, $current, $attempt, $intent->id))) $this->paymentPending();
            if ($creating) $attempt->intent_id = $intent->id;
            if (!$earlier) return [$attempt, $intent, null];
            if ($creating) continue; // A replayed Create repeats its first answer: read the earlier intent fresh.
            $outcome = $this->observeIntent($invoice, $fact);
            if ($outcome === Outcome::Hold) $this->paymentReconcileMessage();
            if ($outcome === Outcome::Paid || $outcome === Outcome::Funds) return [$attempt, $intent, $outcome];
            if ($outcome === Outcome::Declined || $outcome === Outcome::Released) {
                // A refused form keeps its slot until Stripe confirms the cancel: an open tab may still hold its secret.
                if ($outcome === Outcome::Released || $attempt->agreement_id === null) $this->cancelPaymentCommand($invoice, $attempt, $intent, recovered: $resume !== null);
                if ($outcome === Outcome::Released && $this->processingPayment($invoice, $intent->id)) $this->recordIntentPayment($intent, 'failed');
                if ($outcome === Outcome::Declined && $resume !== null && !$renewing) {
                    $this->notifyUnpaidInvoice($invoice, $this->paymentFailureReason($fact->error->code ?? null, $fact->error->decline_code ?? null), $attempt->key);
                }
            }
            if ($resume !== null) return [$attempt, $intent, $outcome];
            if ($outcome === Outcome::Declined || $outcome === Outcome::Released) continue;
            // A send still waits for its answer. A retiring command was ruled on under the lock, so this Pay finishes its cancel.
            if ($attempt->step !== null && $attempt->state !== 'retiring') $this->paymentPending('We are checking the earlier payment. Refresh the invoice for its status.');
            if ($automated) $this->paymentPending(); // Console and Domains never cancel another request's command.
            $this->cancelPaymentCommand($invoice, $attempt, $intent);
        }
        $this->paymentPending('Payment changed while loading. Refresh the invoice.');
    }

    /**
     * One Stripe read, observed for this invoice: the owner applies the outcome rule and moves the row, a hold tells
     * staff, and settlement posts a paid or declined read. Paid means posted on this invoice; callers choose the words.
     */
    private function observeIntent($invoice, IntentFact $fact): Outcome
    {
        $outcome = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($fact) {
            $outcome = Attempt::observe($user, $current, $fact);
            if ($outcome === Outcome::Hold) $this->sendAttemptReview($current);
            $attempt = Attempt::find($user, $current);
            // A refusal or release closes only a row this intent is bound to.
            return in_array($outcome, [Outcome::Declined, Outcome::Released], true) && $attempt && $attempt->intent_id === $fact->id
                && !$this->paymentMatchesAttempt($fact->intent, $user, $current, $attempt) ? Outcome::Pending : $outcome;
        });
        if ($outcome === Outcome::Declined) $this->recordIntentPayment($fact->intent, 'failed');
        if ($outcome !== Outcome::Paid) return $outcome;
        try { $this->recordIntentPayment($fact->intent, 'succeeded'); }
        catch (\PDOException | QueryException | DisplayException $e) { throw $e; }
        catch (\Throwable $e) {
            report($e);
            if (!$this->invoicePaymentSucceeded($invoice, $fact->id)) $this->paymentPending('Stripe received this payment. We will finish recording it automatically.');
        }
        if ($this->invoicePaymentSucceeded($invoice, $fact->id)) return $outcome;
        $attempt = PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::find($user, $current));
        if ($attempt?->intent_id === $fact->id && InvoiceTransaction::where('transaction_id', $fact->id)->where('status', 'succeeded')->exists()) {
            $this->storePaymentHold($invoice, $attempt, 'This Stripe payment was recorded on another invoice. Check its invoice before continuing.');
        }
        return Outcome::Hold;
    }

    /**
     * Under the payment lock, return the invoice's live command for inspection ([command, true]), or reserve a new
     * command for this caller ([command, false]); the third value tells whether it is the automatic renewal's own. A
     * hold and an unrecorded processing debit keep Pay and renewal pending until settlement or staff release.
     */
    private function reserveCommand($invoice, array $data, bool $elements = false, ?string $expectedRenewalKey = null, ?object $resume = null, bool $paused = false): array
    {
        $this->paymentRetryReserved = false;
        [$command, $earlier, $renewing] = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($data, $elements, $expectedRenewalKey, $resume, $paused) {
            // Lock the native renewal's orders and services before reading any payment rows.
            $renewalServices = null;
            if (!empty($data['renewal_start']) && $current->status === 'pending' && ($ids = $this->nativeRenewalServices($current))) {
                $renewalServices = PaymentLock::lockPaymentServices($ids);
            }
            $amount = $this->paymentBalance($current, $held);
            $attempt = Attempt::find($user, $current);
            $renewal = Attempt::schedule($user, $current);
            if ($held && !$attempt?->intent_id) $this->paymentPending(self::RETURN_HOLD);
            if ($current->status !== 'pending' || $amount <= 0) throw new DisplayException('This invoice has no payment due. Refresh the invoice.');
            $this->requireDomainsRenewalAttempt($attempt, $renewal, $expectedRenewalKey);
            if ($resume !== null) {
                if (!Attempt::same($attempt, $resume)) $this->paymentPending();
                return [$attempt, true, Attempt::automatic($attempt, $renewal)];
            }
            if (!empty($data['renewal_start']) && !isset($data['accepted_amount']) && $renewal) $this->paymentPending();
            if ($attempt?->state === 'hold') $this->paymentReconcileMessage();
            // A paused dispatch, which sends nothing, takes over an idle form: only a claim under this lock confirms one.
            $idle = $paused && $attempt && $attempt->agreement_id === null && $attempt->step === null;
            if ($attempt && !$idle) return [$attempt, true, Attempt::automatic($attempt, $renewal)];
            if ($held) $this->paymentPending(self::RETURN_HOLD);
            // A legacy row without an intent never confirmed: confirmation needed its recorded intent.
            foreach (PaymentLock::lockedTransactions($current->transactions(), 'processing') as $transaction) {
                if (($transaction->gateway->extension ?? null) === 'AeStripe') $this->paymentPending();
            }
            if (isset($data['accepted_amount']) && ($data['accepted_amount'] !== $amount
                || strtolower($data['accepted_currency']) !== strtolower($current->currency_code))) {
                throw new DisplayException('The amount due changed. Refresh the invoice before paying.');
            }
            if (isset($data['auto_pay_agreement']) && (int) ($this->autoPayDefault($user, true)['agreement_id'] ?? 0) !== $data['auto_pay_agreement']) {
                throw new DisplayException('The Auto Pay card changed. Refresh Payment methods before paying.');
            }
            $customerPay = $elements || array_key_exists('renewal_start', $data) && !$data['renewal_start'];
            // A schedule with no debit takes only its own due retry, which sends no renewal_start, or the customer's payment.
            if (!empty($data['renewal_start']) && !$attempt && $renewal) throw new DisplayException('This renewal is waiting for its next automatic retry. Open the invoice to pay now.');
            // Only an explicit customer takeover removes automatic authority.
            $command = ['by_customer' => $customerPay || $attempt?->by_customer]
                + $this->newCommand($current, $data + ['customer' => PaymentLock::lockedUserProperty($user, 'stripe_id')?->value], $amount, $elements);
            if ($customerPay) {
                if ($renewal) Attempt::move($current, ['renewal' => 'stopped']);
            } elseif (!empty($data['renewal_start']) && !$command['by_customer']
                && $renewalServices !== null && !$renewal) {
                // A renewal without authority is refused here, before a row is written or Stripe is called.
                Attempt::start($user, $current, $this->nativeRenewal($user, $current, (int) $data['agreement_id'], $renewalServices)
                    ?? throw new DisplayException(self::AUTO_PAY_STOPPED));
                $renewal = Attempt::schedule($user, $current);
            }
            $command = Attempt::admit($user, $current, $command);
            return [$command, false, Attempt::automatic($command, $renewal)];
        });
        $this->paymentRetryReserved = true; // Recovery scans every stored debit.
        return [$command, $earlier, $renewing];
    }

    /**
     * Ends an unsent or canceled command once Stripe confirms its intent canceled with no funds (PR 1b's check).
     * $notice: an automatic caller's refusal, sent once with a link while the invoice still has a balance. A refusal
     * stops a renewal; a plain retirement keeps its due retry. When recovery ends a customer's unsent quoted saved-card
     * Pay, it tells them why; every other external cancel retires silently.
     */
    private function cancelPaymentCommand($invoice, object $command, $intent, ?string $notice = null, bool $recovered = false): void
    {
        try { $answer = $this->sendPaymentCancellation($invoice, $intent, closing: $command); }
        catch (RequestException | ConnectionException $e) {
            $this->paymentStripeUnavailable = true;
            $this->paymentPending('We are checking the earlier payment before replacing it.');
        }
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($command, $answer, $notice, $recovered) {
            $stored = Attempt::find($user, $current);
            if (!Attempt::same($stored, $command)) return; // Already ended.
            if (!$this->verifiedPaymentCancellation($answer, $user, $current, $stored)) $this->paymentPending();
            if ($recovered && $stored->by_customer && $stored->agreement_id !== null && $stored->step === null) {
                $notice = (int) $stored->amount_minor !== $this->paymentBalance($current) || strtolower($answer->currency) !== strtolower($current->currency_code) ? 'The amount due changed. Refresh the invoice before paying.'
                    : ($stored->needs_auto_pay && (int) ($this->autoPayDefault($user, true)['agreement_id'] ?? 0) !== (int) $stored->agreement_id
                        ? 'The Auto Pay card changed. Refresh Payment methods before paying.' : 'This payment was not completed. Refresh the invoice to try another payment.');
            }
            $this->endCanceledAttempt($user, $current, $stored, $notice);
        });
    }

    private function processingPayment($invoice, string $intentId): bool
    {
        return $invoice->transactions()->where('transaction_id', $intentId)->where('status', 'processing')->exists();
    }

    /** A command freezes its Create inputs: the locked balance, customer, card, quote and Auto Pay consent. */
    private function newCommand($invoice, array $data, int $amount, bool $elements = false): array
    {
        $key = 'checkout_' . bin2hex(random_bytes(16));
        $params = $this->checkoutPaymentData($invoice, $amount, $data['customer']);
        $params['metadata']['ae_stripe_attempt'] = $key;
        $command = ['key' => $key, 'customer' => $data['customer'], 'amount_minor' => $amount, 'agreement_id' => null];
        if ($elements) {
            $params['allowed_payment_method_types'] = ['card', 'link'];
            $params['metadata'] += $data['metadata'] ?? [];
        } else {
            $card = BillingAgreement::where('id', $data['agreement_id'])->first()?->external_reference;
            if (!$card) throw new DisplayException('This payment method was removed. Choose another payment method.');
            $params += ['confirmation_method' => 'manual', 'payment_method' => $card];
            if (isset($data['auto_pay_consent'])) $params['metadata']['ae_stripe_auto_pay_consent'] = $data['auto_pay_consent'];
            $command = ['agreement_id' => $data['agreement_id'], 'card' => $card, 'needs_auto_pay' => isset($data['auto_pay_agreement'])] + $command;
        }
        return $command + ['request' => $params];
    }

    private function paymentBalance($invoice, ?bool &$held = null): int
    {
        $funding = $this->invoiceFunding($invoice);
        $held = $funding['hold'];
        return Money::toMinorUnits($funding['remaining'], $invoice->currency_code);
    }

    /** Retire this command, returning whether its linked refusal notice was queued under the same lock. */
    private function endCommand($invoice, object $command, bool $unfunded = false, ?string $notice = null): bool
    {
        return PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($command, $unfunded, $notice) {
            if (!Attempt::same(Attempt::find($user, $current), $command)) return false;
            $notified = $notice !== null && $current->status === 'pending' && $this->paymentBalance($current) > 0;
            if ($notified) $this->queueRefusalNotice($current, $notice, $command->key);
            $this->endAttempt($user, $current, $unfunded);
            return $notified;
        });
    }

    /** Ends the stored debit, if any; the invoice's renewal schedule stays while a balance is still owed. */
    private function endAttempt($user, $invoice, bool $unfunded = false): void
    {
        Attempt::end($user, $invoice, $invoice->status === 'pending' && $this->paymentBalance($invoice) > 0, $unfunded);
    }

    /**
     * Sends a command's one Confirm on its own intent, as `<key>_c`, or `<key>_c2` after authentication. Attempt::step
     * says which Confirm this caller may claim, and the claim under the lock is what sends it.
     */
    private function confirmAttempt($invoice, string $intentId, array $params, ?string $ownerKey = null, ?int $expectedAmount = null, ?string $expectedCurrency = null, ?string $expectedRenewalKey = null, bool $recovering = false, ?array $scan = null, ?Outcome &$outcome = null)
    {
        $refusal = $result = $command = $renewing = null;
        try {
            $intent = $this->client->request('get', '/payment_intents/' . $intentId);
            $read = Attempt::rule($fact = IntentFact::of($intent, $intentId));
            $method = ($intent->confirmation_method ?? null) === 'manual' && $fact->card && $read === Outcome::Pending
                ? $this->client->request('get', '/payment_methods/' . $fact->card) : null;
            $send = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($intent, $read, $fact, $params, $ownerKey, $method, $expectedAmount, $expectedCurrency, $expectedRenewalKey, $recovering, &$command, &$renewing) {
                $command = $stored = Attempt::find($user, $current);
                $renewal = Attempt::schedule($user, $current);
                $renewing = Attempt::automatic($stored, $renewal);
                $this->requireDomainsRenewalAttempt($stored, $renewal, $expectedRenewalKey);
                $step = Attempt::step($stored, $fact, $ownerKey, isset($params['confirmation_token']), $recovering);
                if ($step === null || $read === Outcome::Released && !$this->verifiedPaymentCancellation($intent, $user, $current, $stored)
                    || $read === Outcome::Declined || $fact->received === null) $this->paymentPending('Payment changed. Refresh the invoice to check its status.');
                if ($read !== Outcome::Pending) return $intent; // Nothing to send: the read below already decides.
                // Revoked authority (the renewal's, Auto Pay's, the saved card's) or a changed balance: a claimed send is then
                // canceled, not replayed. If it reached Stripe, the cancel fails and its own outcome settles.
                [$revoked, $elements, $replay] = [null, $stored->agreement_id === null, $stored->state === 'sent'];
                if ($renewing) {
                    $authority = $renewal->renewal === 'active' ? $this->renewalAuthority($user, $current, $renewal) : false;
                    if ($authority === null) $this->paymentPending();
                    if (!$authority) $revoked = self::AUTO_PAY_STOPPED;
                    if (!$authority && !$replay) Attempt::move($current, ['renewal' => 'stopped']);
                }
                if ($stored->needs_auto_pay
                    && (int) ($this->autoPayDefault($user, true)['agreement_id'] ?? 0) !== (int) $stored->agreement_id) $revoked ??= 'The Auto Pay card changed. Refresh Payment methods before paying.';
                if (!$elements && $revoked === null) {
                    $card = $stored->card;
                    $active = BillingAgreement::where('id', $stored->agreement_id)->lockForUpdate()->first();
                    $index = $active ? $this->savedMethodIndex($user, $card, $intent->customer, $active->gateway) : [];
                    if (!$active || $active->user_id != $user->id || ($active->gateway->extension ?? null) !== 'AeStripe' || $active->external_reference !== $card
                        || ($intent->payment_method ?? null) !== $card || !empty($index['removing']) || !empty($index['removed'])) $revoked = 'This payment method was removed. Choose another payment method.';
                    elseif (($method->customer ?? null) !== $intent->customer) $revoked = 'This payment method is no longer saved. Choose another payment method.';
                    $params = ['payment_method' => $card] + $params;
                }
                if ($revoked !== null) return new DisplayException($revoked);
                $amount = $this->paymentBalance($current, $held);
                if ($held) $this->paymentPending(self::RETURN_HOLD);
                // Currency before any replay: equal minor units in another currency are another debit.
                $changed = strtolower($intent->currency) !== strtolower($current->currency_code) || (int) $stored->amount_minor !== $amount;
                if ($replay) return $changed ? new DisplayException('The amount due changed. Refresh the invoice before paying.') : $stored;
                if ($current->status !== 'pending' || $amount <= 0) return new DisplayException('This invoice has no payment due. Refresh the invoice.');
                if ($changed || $intent->amount !== $amount
                    || $expectedAmount !== null && $amount !== $expectedAmount
                    || $expectedCurrency !== null && strtolower($expectedCurrency) !== strtolower($current->currency_code)) {
                    return new DisplayException('The amount due changed. Refresh the invoice before paying.');
                }
                if ($intent->customer !== $user->properties()->where('key', 'stripe_id')->first()?->value) return new DisplayException('The payment account changed. Refresh the invoice before paying.');
                if (($intent->confirmation_method ?? null) !== ($elements ? 'automatic' : 'manual') || $elements
                    && !$this->client->matchesRequestedMethodTypes($intent->payment_method_types ?? [], ['card', 'link'])) return new DisplayException('The payment form changed. Refresh the invoice before paying.');
                return Attempt::claim($user, $current, $step, $elements ? [] : $params);
            });
            if (!$send instanceof DisplayException && $send !== $intent) {
                $command = $send;
                try { $result = $this->client->request('post', '/payment_intents/' . $intentId . '/confirm',
                    $send->agreement_id === null ? $params : $send->request['confirm'], Attempt::confirmKey($send)); }
                catch (RequestException $e) {
                    if (!$this->definitePaymentRefusal($e)) throw $e;
                    $result = $this->client->request('get', '/payment_intents/' . $intentId);
                    $refusal = $e;
                }
            } elseif ($send instanceof DisplayException && $command->state === 'sent') {
                // A revoked claimed send: its verified cancel ends the command and sends this reason.
                $result = $this->sendPaymentCancellation($invoice, $intent, $command, scan: $scan, automated: true, reason: $send->getMessage());
            } elseif ($send instanceof DisplayException) {
                // Nothing was sent. Retire this unsent command before the customer retries.
                if ($command->step === null) {
                    $this->cancelPaymentCommand($invoice, $command, $intent, $recovering ? $send->getMessage() : null);
                }
                throw $send;
            } else $result = $send;
        } catch (RequestException | ConnectionException $e) {
            $this->paymentStripeUnavailable = true;
            $this->paymentPending('We are checking this payment automatically. Refresh the invoice for its status.');
        }
        $fact = IntentFact::of($result, $intentId, refused: $refusal?->response->status() === 402);
        try { $outcome = $this->observeIntent($invoice, $fact); }
        catch (\Throwable $e) {
            // The sent Confirm never reruns: a lock conflict leaves its claim, and this outcome, to recovery.
            if (DB::transactionLevel() > 0 || !PaymentLock::lockConflict($e)) throw $e;
            $this->paymentPending('We are checking this payment automatically. Refresh the invoice for its status.');
        }
        if ($outcome === Outcome::Hold) $this->paymentReconcileMessage();
        if ($fact->received === null) $this->paymentPending(); // Stripe did not say what it received: nothing is decided.
        if ($outcome === Outcome::Released) {
            $this->cancelPaymentCommand($invoice, $command, $result, recovered: $recovering);
            throw new DisplayException('This payment was not completed. Refresh the invoice to try another payment.');
        }
        // A refusal is this intent's own outcome: it ends the command, and the intent is never confirmed again.
        $reason = $refusal ? $this->paymentRefusalReason($refusal, $invoice, $fact->error->code ?? null, $fact->error->decline_code ?? null)
            : $this->paymentFailureReason($fact->error->code ?? null, $fact->error->decline_code ?? null);
        if ($outcome === Outcome::Declined) {
            if ($recovering && !$renewing) $this->notifyUnpaidInvoice($invoice, $reason, $command->key);
            throw new PaymentDeclinedException($reason);
        }
        if ($refusal === null || $outcome !== Outcome::Pending) return $result;
        // Stripe refused the send itself and took nothing: retire the command with that reason.
        if ($command->agreement_id === null) {
            // Report the refusal even if Stripe needs to finish cancellation on the next check.
            try { $this->cancelPaymentCommand($invoice, $command, $result); }
            catch (PaymentPendingException) {}
        } else $this->endCommand($invoice, $command, notice: $recovering ? $reason : null);
        throw new DisplayException($reason);
    }

    private function definitePaymentRefusal(RequestException $e): bool
    {
        return $e->response->status() >= 400 && $e->response->status() < 500 && !in_array($e->response->status(), [409, 429], true);
    }

    private function paymentRefusalReason(RequestException $e, $invoice, ?string $fallbackCode = null, ?string $fallbackDecline = null): string
    {
        if (str_contains($e->response->json('error.message') ?? '', 'The currency provided')) return "This card can't be charged in " . $invoice->currency_code . '. Use another payment method.';
        if (in_array($e->response->status(), [401, 403], true)) return 'Payments are paused. Please check back later or contact support.';
        return $this->paymentFailureReason($e->response->json('error.code') ?? $fallbackCode, $e->response->json('error.decline_code') ?? $fallbackDecline);
    }

    /** The customer's words for a refusal. The decline code, when Stripe sends one, names the real reason. */
    private function paymentFailureReason(?string $code, ?string $declineCode = null): string
    {
        if ($declineCode === 'insufficient_funds') return 'Insufficient funds. Try a different card, or contact your bank.';
        if ($code === 'payment_intent_authentication_failure' || $declineCode === 'authentication_required') {
            return 'Your bank did not confirm this payment. You were not charged. Try again or use a different card.';
        }
        return match ($code) {
            'amount_too_small' => "This balance is below Stripe's minimum. Use account credit or contact support to pay it.",
            'card_declined' => 'Your bank declined this card. Try a different card, or contact your bank.',
            'expired_card' => 'This card has expired. Choose another payment method.',
            'resource_missing' => 'The saved payment details are no longer available. Choose another payment method.',
            default => 'Stripe refused this payment. Choose another payment method or contact support.',
        };
    }

    private function paymentPending(string $message = 'Payment pending. Refresh the invoice to check its status.'): never
    {
        throw new PaymentPendingException($message);
    }

    private function paymentReconcileMessage(): never
    {
        $this->paymentPending('Payment needs review. Contact support to check this payment.');
    }
}
