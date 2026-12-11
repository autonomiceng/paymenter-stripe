<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\{DomainsRenewal, PaymentDeclinedException, PaymentPendingException, PaymentRefusalNotifiedException};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{ErrorRead, IntentFact};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Renewals;
use Paymenter\Extensions\Gateways\AeStripe\Cards\{Customers, Index};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Claim, Client, Money, Settings};

use App\Exceptions\DisplayException;
use App\Models\BillingAgreement;
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\{Auth, DB};

/** The debit command of one invoice: reserved under the payment lock, created once on Stripe, confirmed once, and canceled when it ends unpaid. */
final class Commands
{
    public const RETURN_HOLD = 'A payment return on this invoice is still open. Open a ticket before you pay again.';
    private const AUTO_PAY_STOPPED = 'Auto Pay stopped for this renewal. Open the invoice to pay the amount due.';

    public bool $paymentStripeUnavailable = false;
    public bool $paymentRetryReserved = false;

    public function __construct(private Client $client, private Intents $intents, private Refusals $refusals, private Cancellation $cancellation, private Settings $settings) {}

    /**
     * Every debit entry reserves one command: a fresh key, inputs frozen at reservation and one PaymentIntent, created
     * once under that key and confirmed only by the request holding the key. An earlier command's intent is read once
     * first. Funds or success settle it. An unanswered send or authentication keeps a competing Pay pending. A visible
     * decline ends it, and an unsent one ends only after Stripe confirms it canceled with no funds.
     * $resume continues that command only (recovery or a Domains renewal). Returns [command, intent].
     */
    public function checkoutIntent($invoice, array $data, bool $elements = false, ?string $expectedRenewalKey = null, ?object $resume = null): array
    {
        $automated = $resume !== null || !empty($data['renewal_start']) && !isset($data['accepted_amount']);
        for ($round = 0; $round < 4; ++$round) {
            [$attempt, $earlier, $renewing] = $this->reserveCommand($invoice, $data, $elements, $expectedRenewalKey, $resume);
            $creating = $attempt->intent_id === null;
            try {
                if ($creating && !Claim::live($attempt->created_at)) {
                    // Its key may have expired. Creation never confirms, so an orphan cannot have charged. Recovery moves
                    // its command to a fresh key, keeping the renewal budget; anyone else ends it.
                    if ($resume === null) $this->refusals->endCommand($invoice, $attempt, unfunded: true);
                    else {
                        $resume = PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::same($stored = Attempt::find($user, $current), $attempt)
                            && $stored->intent_id === null ? Attempt::rekey($user, $current, Claim::key('checkout')) : null) ?? Rules::paymentPending();
                        if ($expectedRenewalKey !== null) $expectedRenewalKey = $resume->key;
                    }
                    continue;
                }
                $intent = $creating ? $this->client->request('post', '/payment_intents', $attempt->request['create'], $attempt->key)
                    : $this->client->request('get', '/payment_intents/' . $attempt->intent_id);
            } catch (RequestException | ConnectionException $e) {
                $error = ErrorRead::ofRequest($e);
                if (!$error->unknown && $creating && !$error->accessRefused()) {
                    $reason = Rules::paymentFailureReason($error, $invoice);
                    $notified = $this->refusals->endCommand($invoice, $attempt, notice: $automated ? $reason : null);
                    throw $notified ? new PaymentRefusalNotifiedException($reason) : new DisplayException($reason);
                }
                if (!$creating && $error->status === 404) {
                    // Entry gates refuse without changing the earlier command. Recovery observes the loss: hold and alert.
                    if ($resume === null) Rules::paymentReconcileMessage();
                    $intent = null;
                } else {
                    $this->paymentStripeUnavailable = true;
                    if (!$error->unknown) $this->refusals->notifyPaymentAccessRefusal();
                    Rules::paymentPending($error->unknown ? Rules::UNAVAILABLE : Rules::paymentFailureReason($error, $invoice));
                }
            }
            $fact = $intent ? IntentFact::of($intent, $attempt->intent_id) : IntentFact::missing($attempt->intent_id);
            if ($creating && $fact->lost) {
                Reviews::storePaymentHold($invoice, $attempt, Attempt::LOST);
                Rules::paymentReconcileMessage();
            }
            // The request that reserved this command owns it; a replaced reservation leaves only an unconfirmed orphan.
            if ($creating && !PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::bind($user, $current, $attempt, $intent->id))) Rules::paymentPending();
            if ($creating) $attempt->intent_id = $intent->id;
            if (!$earlier) return [$attempt, $intent, null];
            if ($creating) continue; // A replayed Create repeats its first answer: read the earlier intent fresh.
            $outcome = $this->intents->observeIntent($invoice, $fact);
            if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
            if ($outcome === Outcome::Paid || $outcome === Outcome::Funds) return [$attempt, $intent, $outcome];
            if ($outcome === Outcome::Declined || $outcome === Outcome::Released) {
                // A refused form keeps its slot until Stripe confirms the cancel: an open tab may still hold its secret.
                if ($outcome === Outcome::Released || $attempt->agreement_id === null) $this->cancelPaymentCommand($invoice, $attempt, $intent, recovered: $resume !== null);
                if ($outcome === Outcome::Released && Rules::processingPayment($invoice, $intent->id)) $this->intents->recordIntentPayment($intent, 'failed');
                if ($outcome === Outcome::Declined && $resume !== null && !$renewing) {
                    $this->refusals->notifyUnpaidInvoice($invoice, Rules::paymentFailureReason(ErrorRead::ofPayment($fact->error), $invoice), $attempt->key);
                }
            }
            if ($resume !== null) return [$attempt, $intent, $outcome];
            if ($outcome === Outcome::Declined || $outcome === Outcome::Released) continue;
            // A send still waits for its answer. A retiring command was ruled on under the lock, so this Pay finishes its cancel.
            if ($attempt->step !== null && $attempt->state !== 'retiring') Rules::paymentPending(Rules::CHECKING_EARLIER);
            if ($automated) Rules::paymentPending(); // Console and Domains never cancel another request's command.
            $this->cancelPaymentCommand($invoice, $attempt, $intent);
        }
        Rules::paymentPending('Payment changed while loading. Refresh the invoice.');
    }

    /**
     * Under the payment lock, return the invoice's live command for inspection ([command, true]), or reserve a new
     * command for this caller ([command, false]); the third value tells whether it is the automatic renewal's own. A
     * hold and an unrecorded processing debit keep Pay and renewal pending until settlement or staff release.
     */
    public function reserveCommand($invoice, array $data, bool $elements = false, ?string $expectedRenewalKey = null, ?object $resume = null, bool $paused = false): array
    {
        $this->paymentRetryReserved = false;
        [$command, $earlier, $renewing] = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($data, $elements, $expectedRenewalKey, $resume, $paused) {
            // Lock the native renewal's orders and services before reading any payment rows.
            $renewalServices = null;
            if (!empty($data['renewal_start']) && $current->status === 'pending' && ($ids = Renewals::nativeRenewalServices($current))) {
                $renewalServices = PaymentLock::lockPaymentServices($ids);
            }
            $amount = Ledger::paymentBalance($current, $held);
            $attempt = Attempt::find($user, $current);
            $renewal = Attempt::schedule($user, $current);
            if ($held && !$attempt?->intent_id) Rules::paymentPending(self::RETURN_HOLD);
            if ($current->status !== 'pending' || $amount <= 0) throw new DisplayException(Rules::NO_PAYMENT_DUE);
            Renewals::requireDomainsRenewalAttempt($attempt, $renewal, $expectedRenewalKey);
            if ($resume !== null) {
                if (!Attempt::same($attempt, $resume)) Rules::paymentPending();
                return [$attempt, true, Attempt::automatic($attempt, $renewal)];
            }
            if (!empty($data['renewal_start']) && !isset($data['accepted_amount']) && $renewal) Rules::paymentPending();
            if ($attempt?->state === 'hold') Rules::paymentReconcileMessage();
            // A paused dispatch, which sends nothing, takes over an idle form: only a claim under this lock confirms one.
            $idle = $paused && $attempt && $attempt->agreement_id === null && $attempt->step === null;
            if ($attempt && !$idle) return [$attempt, true, Attempt::automatic($attempt, $renewal)];
            if ($held) Rules::paymentPending(self::RETURN_HOLD);
            // A legacy row without an intent never confirmed: confirmation needed its recorded intent.
            foreach (PaymentLock::lockedTransactions($current->transactions(), 'processing') as $transaction) {
                if (($transaction->gateway->extension ?? null) === 'AeStripe') Rules::paymentPending();
            }
            if (isset($data['accepted_amount']) && ($data['accepted_amount'] !== $amount
                || strtolower($data['accepted_currency']) !== strtolower($current->currency_code))) {
                throw new DisplayException('The amount due changed. Refresh the invoice before paying.');
            }
            if (isset($data['auto_pay_agreement']) && (int) (Account::autoPayDefault($user)['agreement_id'] ?? 0) !== $data['auto_pay_agreement']) {
                throw new DisplayException('The Auto Pay card changed. Refresh Payment methods before paying.');
            }
            $customerPay = $elements || array_key_exists('renewal_start', $data) && !$data['renewal_start'];
            // A schedule with no debit takes only its own due retry, which sends no renewal_start, or the customer's payment.
            if (!empty($data['renewal_start']) && !$attempt && $renewal) throw new DisplayException('This renewal is waiting for its next automatic retry. Open the invoice to pay now.');
            // Only an explicit customer takeover removes automatic authority.
            $command = ['by_customer' => $customerPay || $attempt?->by_customer]
                + $this->newCommand($current, $data + ['customer' => Customers::id($user)], $amount, $elements, $customerPay);
            if ($customerPay) {
                if ($renewal) Attempt::move($current, ['renewal' => 'stopped']);
            } elseif (!empty($data['renewal_start']) && !$command['by_customer']
                && $renewalServices !== null && !$renewal) {
                // A renewal without authority is refused here, before a row is written or Stripe is called.
                Attempt::start($user, $current, Renewals::nativeRenewal($user, $current, (int) $data['agreement_id'], $renewalServices)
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
     * Ends an unsent or canceled command once Stripe confirms its intent canceled with no funds.
     * $notice: an automatic caller's refusal, sent once with a link while the invoice still has a balance. A refusal
     * stops a renewal; a plain retirement keeps its due retry. When recovery ends a customer's unsent quoted saved-card
     * Pay, it tells them why; every other external cancel retires silently.
     */
    private function cancelPaymentCommand($invoice, object $command, $intent, ?string $notice = null, bool $recovered = false): void
    {
        try { $answer = $this->cancellation->sendPaymentCancellation($invoice, $intent, closing: $command); }
        catch (RequestException | ConnectionException $e) {
            $this->paymentStripeUnavailable = true;
            Rules::paymentPending('We are checking the earlier payment before replacing it.');
        }
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($command, $answer, $notice, $recovered) {
            $stored = Attempt::find($user, $current);
            if (!Attempt::same($stored, $command)) return; // Already ended.
            if (!Rules::verifiedPaymentCancellation($answer, $user, $current, $stored)) Rules::paymentPending();
            if ($recovered && $stored->by_customer && $stored->agreement_id !== null && $stored->step === null) {
                $notice = (int) $stored->amount_minor !== Ledger::paymentBalance($current) || strtolower($answer->currency) !== strtolower($current->currency_code) ? 'The amount due changed. Refresh the invoice before paying.'
                    : ($stored->needs_auto_pay && (int) (Account::autoPayDefault($user)['agreement_id'] ?? 0) !== (int) $stored->agreement_id
                        ? 'The Auto Pay card changed. Refresh Payment methods before paying.' : Rules::NOT_COMPLETED);
            }
            $this->refusals->endCanceledAttempt($user, $current, $stored, $notice);
        });
    }

    /**
     * The one answer to whether a payment asks for 3D Secure: only one the invoice's customer makes now, signed in, for a
     * domain purchase or more than the set amount in the invoice's own currency. An automatic or staff charge has no one to
     * ask. Create carries the answer, and Confirm reads it from the frozen Create.
     */
    private function asksThreeDSecure($invoice, int $amount, bool $customerPay): bool
    {
        if (!$customerPay || Auth::id() != $invoice->user_id) return false;
        $over = $this->settings->threeDSecureOver();
        return $this->settings->domainThreeDSecure() && DomainsRenewal::buysDomain($invoice)
            || $over !== null && $amount > Money::toMinorUnits($over, $invoice->currency_code);
    }

    /**
     * A command freezes its Create inputs: the locked balance, customer, card, quote and Auto Pay consent. $customerPay: a
     * person is paying now rather than an automatic charge.
     */
    public function newCommand($invoice, array $data, int $amount, bool $elements = false, bool $customerPay = false): array
    {
        $key = Claim::key('checkout');
        $params = Rules::checkoutPaymentData($invoice, $amount, $data['customer']);
        // Stripe adds it to the card statement descriptor, so a Stripe rule can leave out domains, whose registrar is already paid.
        if (DomainsRenewal::paysForDomain($invoice)) $params['statement_descriptor_suffix'] = 'DOMAIN';
        if ($this->asksThreeDSecure($invoice, $amount, $customerPay)) {
            $params['payment_method_options']['card']['request_three_d_secure'] = 'any';
        }
        $params['metadata']['ae_stripe_attempt'] = $key;
        $command = ['key' => $key, 'customer' => $data['customer'], 'amount_minor' => $amount, 'agreement_id' => null];
        if ($elements) {
            $params['allowed_payment_method_types'] = ['card', 'link'];
            $params['metadata'] += $data['metadata'] ?? [];
        } else {
            $card = BillingAgreement::where('id', $data['agreement_id'])->first()?->external_reference;
            if (!$card) throw new DisplayException('This payment method was removed. Choose another payment method.');
            $params += ['confirmation_method' => 'manual', 'payment_method' => $card];
            if (isset($data['auto_pay_consent'])) $params['metadata'] += $data['auto_pay_consent'];
            $command = ['agreement_id' => $data['agreement_id'], 'card' => $card, 'needs_auto_pay' => isset($data['auto_pay_agreement'])] + $command;
        }
        return $command + ['request' => $params];
    }

    /**
     * Sends a command's one Confirm on its own intent, as `<key>_c`, or `<key>_c2` after authentication. Attempt::step
     * says which Confirm this caller may claim, and the claim under the lock is what sends it.
     */
    public function confirmAttempt($invoice, string $intentId, array $params, ?string $ownerKey = null, ?int $expectedAmount = null, ?string $expectedCurrency = null, ?string $expectedRenewalKey = null, bool $recovering = false, ?array $scan = null, ?Outcome &$outcome = null)
    {
        $refusal = $result = $command = $renewing = null;
        try {
            $intent = $this->client->request('get', '/payment_intents/' . $intentId);
            $read = Attempt::rule($fact = IntentFact::of($intent, $intentId));
            $method = ($intent->confirmation_method ?? null) === 'manual' && $fact->card && $read === Outcome::Pending
                ? $this->client->request('get', '/payment_methods/' . $fact->card) : null;
            // Under the lock: what to send (the intent when nothing is owed, a refusal, the claimed send to replay or a
            // new claim), the stored command, and whether it is the automatic renewal's own.
            [$send, $command, $renewing] = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($intent, $read, $fact, $params, $ownerKey, $method, $expectedAmount, $expectedCurrency, $expectedRenewalKey, $recovering) {
                $stored = Attempt::find($user, $current);
                $renewal = Attempt::schedule($user, $current);
                $renewing = Attempt::automatic($stored, $renewal);
                Renewals::requireDomainsRenewalAttempt($stored, $renewal, $expectedRenewalKey);
                $step = Attempt::step($stored, $fact, $ownerKey, isset($params['confirmation_token']), $recovering);
                if ($step === null || $read === Outcome::Released && !Rules::verifiedPaymentCancellation($intent, $user, $current, $stored)
                    || $read === Outcome::Declined || $fact->received === null) Rules::paymentPending(Rules::CHANGED);
                if ($read !== Outcome::Pending) return [$intent, $stored, $renewing]; // Nothing to send: the read below already decides.
                $revoked = $this->revokedConfirm($user, $current, $stored, $renewal, $renewing, $intent, $method);
                return [$revoked !== null ? new DisplayException($revoked)
                    : $this->claimConfirm($user, $current, $stored, $step, $intent, $params, $expectedAmount, $expectedCurrency), $stored, $renewing];
            });
            if (!$send instanceof DisplayException && $send !== $intent) {
                $command = $send;
                try { $result = $this->client->request('post', '/payment_intents/' . $intentId . '/confirm',
                    $send->agreement_id === null ? $params : $send->request['confirm'], Attempt::confirmKey($send)); }
                catch (RequestException $e) {
                    $refusal = ErrorRead::ofRequest($e);
                    if ($refusal->unknown) throw $e;
                    $result = $this->client->request('get', '/payment_intents/' . $intentId);
                }
            } elseif ($send instanceof DisplayException && $command->state === 'sent') {
                // A revoked claimed send: its verified cancel ends the command and sends this reason.
                $result = $this->cancellation->sendPaymentCancellation($invoice, $intent, $command, scan: $scan, automated: true, reason: $send->getMessage());
            } elseif ($send instanceof DisplayException) {
                // Nothing was sent. Retire this unsent command before the customer retries.
                if ($command->step === null) {
                    $this->cancelPaymentCommand($invoice, $command, $intent, $recovering ? $send->getMessage() : null);
                }
                throw $send;
            } else $result = $send;
        } catch (RequestException | ConnectionException $e) {
            $this->paymentStripeUnavailable = true;
            Rules::paymentPending(Rules::CHECKING);
        }
        return $this->confirmOutcome($invoice, $intentId, $result, $refusal, $command, $renewing, $recovering, $outcome);
    }

    /**
     * Revoked authority (the renewal's, Auto Pay's, the saved card's): a claimed send is then canceled, not replayed.
     * If it reached Stripe, the cancel fails and its own outcome settles.
     */
    private function revokedConfirm($user, $current, object $stored, ?object $renewal, bool $renewing, $intent, $method): ?string
    {
        [$revoked, $elements, $replay] = [null, $stored->agreement_id === null, $stored->state === 'sent'];
        if ($renewing) {
            $authority = $renewal->renewal === 'active' ? Renewals::renewalAuthority($user, $current, $renewal) : false;
            if ($authority === null) Rules::paymentPending();
            if (!$authority) $revoked = self::AUTO_PAY_STOPPED;
            if (!$authority && !$replay) Attempt::move($current, ['renewal' => 'stopped']);
        }
        if ($stored->needs_auto_pay
            && (int) (Account::autoPayDefault($user)['agreement_id'] ?? 0) !== (int) $stored->agreement_id) $revoked ??= 'The Auto Pay card changed. Refresh Payment methods before paying.';
        if (!$elements && $revoked === null) {
            $card = $stored->card;
            $active = BillingAgreement::where('id', $stored->agreement_id)->lockForUpdate()->first();
            $index = $active ? Index::savedMethodIndex($user, $card, $intent->customer, $active->gateway) : [];
            if (!$active || $active->user_id != $user->id || ($active->gateway->extension ?? null) !== 'AeStripe' || $active->external_reference !== $card
                || ($intent->payment_method ?? null) !== $card || !empty($index['removing']) || !empty($index['removed'])) $revoked = 'This payment method was removed. Choose another payment method.';
            elseif (($method->customer ?? null) !== $intent->customer) $revoked = 'This payment method is no longer saved. Choose another payment method.';
        }
        return $revoked;
    }

    /** A changed balance, account or form refuses the send; a claimed send replays; otherwise this caller claims the Confirm. */
    private function claimConfirm($user, $current, object $stored, int $step, $intent, array $params, ?int $expectedAmount, ?string $expectedCurrency): object
    {
        [$elements, $replay] = [$stored->agreement_id === null, $stored->state === 'sent'];
        $amount = Ledger::paymentBalance($current, $held);
        if ($held) Rules::paymentPending(self::RETURN_HOLD);
        // Currency before any replay: equal minor units in another currency are another debit.
        $changed = strtolower($intent->currency) !== strtolower($current->currency_code) || (int) $stored->amount_minor !== $amount;
        if ($replay) return $changed ? new DisplayException('The amount due changed. Refresh the invoice before paying.') : $stored;
        if ($current->status !== 'pending' || $amount <= 0) return new DisplayException(Rules::NO_PAYMENT_DUE);
        if ($changed || $intent->amount !== $amount
            || $expectedAmount !== null && $amount !== $expectedAmount
            || $expectedCurrency !== null && strtolower($expectedCurrency) !== strtolower($current->currency_code)) {
            return new DisplayException('The amount due changed. Refresh the invoice before paying.');
        }
        if (!Customers::owns($user, $intent)) return new DisplayException('The payment account changed. Refresh the invoice before paying.');
        if (($intent->confirmation_method ?? null) !== ($elements ? 'automatic' : 'manual') || $elements
            && !$this->client->matchesRequestedMethodTypes($intent->payment_method_types ?? [], ['card', 'link'])) return new DisplayException('The payment form changed. Refresh the invoice before paying.');
        return Attempt::claim($user, $current, $step, $elements ? [] : ['payment_method' => $stored->card] + $params);
    }

    /** Observes the confirmed or read intent: a hold, release, decline or refused send ends here; otherwise it is returned. */
    private function confirmOutcome($invoice, string $intentId, $result, ?ErrorRead $refusal, ?object $command, ?bool $renewing, bool $recovering, ?Outcome &$outcome)
    {
        $fact = IntentFact::of($result, $intentId, refused: $refusal?->status === 402);
        try { $outcome = $this->intents->observeIntent($invoice, $fact); }
        catch (\Throwable $e) {
            // The sent Confirm never reruns: a lock conflict leaves its claim, and this outcome, to recovery.
            if (DB::transactionLevel() > 0 || !PaymentLock::lockConflict($e)) throw $e;
            Rules::paymentPending(Rules::CHECKING);
        }
        if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
        if ($fact->received === null) Rules::paymentPending(); // Stripe did not say what it received: nothing is decided.
        if ($outcome === Outcome::Released) {
            $this->cancelPaymentCommand($invoice, $command, $result, recovered: $recovering);
            throw new DisplayException(Rules::NOT_COMPLETED);
        }
        // A refusal is this intent's own outcome: it ends the command, and the intent is never confirmed again.
        $reason = Rules::paymentFailureReason($refusal?->withPayment($fact->error) ?? ErrorRead::ofPayment($fact->error), $invoice);
        if ($outcome === Outcome::Declined) {
            if ($recovering && !$renewing) $this->refusals->notifyUnpaidInvoice($invoice, $reason, $command->key);
            throw new PaymentDeclinedException($reason);
        }
        if ($refusal === null || $outcome !== Outcome::Pending) return $result;
        // Stripe refused the send itself and took nothing: retire the command with that reason.
        if ($command->agreement_id === null) {
            // Report the refusal even if Stripe needs to finish cancellation on the next check.
            try { $this->cancelPaymentCommand($invoice, $command, $result); }
            catch (PaymentPendingException) {}
        } else $this->refusals->endCommand($invoice, $command, notice: $recovering ? $reason : null);
        throw new DisplayException($reason);
    }
}
