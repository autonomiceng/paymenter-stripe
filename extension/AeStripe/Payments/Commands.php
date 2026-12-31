<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\{BundledGateway, DomainsRenewal, PaymentDeclinedException, PaymentPendingException, PaymentRefusalNotifiedException, SavedCardDetachedException};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{ErrorRead, IntentFact};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Renewals;
use Paymenter\Extensions\Gateways\AeStripe\Cards\{Customers, Index, SavedCardCheck};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Claim, Client, Money, Settings};

use App\Exceptions\DisplayException;
use App\Models\BillingAgreement;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException;
use Illuminate\Support\Facades\{Auth, DB};

/** The debit command of one invoice: reserved under the payment lock, created once on Stripe, confirmed once, and canceled when it ends unpaid. */
final class Commands
{
    private const AMOUNT_CHANGED = 'The amount due changed. Refresh the invoice before paying.';
    private const AUTO_PAY_CARD_CHANGED = 'The Auto Pay card changed. Refresh Payment methods before paying.';
    private const METHOD_REMOVED = 'This payment method was removed. Choose another payment method.';
    private const METHOD_DETACHED = 'This payment method is no longer saved. Choose another payment method.';

    public function __construct(private Client $client, private Intents $intents, private Refusals $refusals, private Cancellation $cancellation, private Settings $settings) {}

    /**
     * Every debit entry reserves one command: a fresh key, inputs frozen at reservation and one PaymentIntent, created
     * once under that key and confirmed only by the request holding the key. An earlier command's intent is read once
     * first. Funds or success settle it. An unanswered send, or a customer's bank check to anyone else, keeps a competing
     * Pay pending. The invoice's customer gets their own bank check back, open or passed with its Confirm still owed, only
     * from the same payment (samePay); a quoted Pay for a balance no longer due is refused and changes nothing. A visible
     * decline ends it. An unsent command, or any pending check the customer started (saved card or card form) that their
     * newer Pay replaces, ends only after Stripe confirms it canceled with no funds.
     * $resume continues that command only (recovery or a Domains renewal) and needs no $request. $reserved: whether this
     * round's reservation committed, still set when a later step throws, which a returned result cannot be.
     */
    public function checkoutIntent($invoice, ?PaymentRequest $request, ?string $expectedRenewalKey = null, ?object $resume = null, ?bool &$reserved = null): CommandIntent
    {
        $automated = $resume !== null || $request->payer === Payer::Renewal;
        for ($round = 0; $round < 4; ++$round) {
            $reserved = false;
            $reservation = $this->reserveCommand($invoice, $request, $expectedRenewalKey, $resume);
            $reserved = true; // Recovery scans every stored debit.
            $attempt = $reservation->command;
            $creating = $attempt->intent_id === null;
            try {
                if ($creating && !Claim::live($attempt->created_at)) {
                    // Its key may have expired. Creation never confirms, so an orphan cannot have charged. Recovery moves
                    // its command to a fresh key, keeping the renewal budget; anyone else ends it.
                    if ($resume === null) $this->refusals->endCommand($invoice, $attempt, unfunded: true);
                    else {
                        $resume = PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::same($stored = Attempt::find($user, $current), $attempt)
                            && !Attempt::inReview($stored) && $stored->intent_id === null ? Attempt::rekey($user, $current, Claim::key('checkout')) : null) ?? Rules::paymentPending();
                        if ($expectedRenewalKey !== null) $expectedRenewalKey = $resume->key;
                    }
                    continue;
                }
                $intent = $creating ? $this->client->request('post', '/payment_intents', $attempt->request['create'], $attempt->key)
                    : $this->client->request('get', '/payment_intents/' . $attempt->intent_id, ['expand' => ['latest_charge.refunds']]);
            } catch (RequestException $e) {
                $error = $e->error;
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
                    throw new PaymentPendingException($error->unknown ? Rules::UNAVAILABLE : Rules::paymentFailureReason($error, $invoice), stripeUnavailable: $error->stopsRun());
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
            if (!$reservation->earlier) return new CommandIntent($attempt, $intent, null);
            if ($creating) continue; // A replayed Create repeats its first answer: read the earlier intent fresh.
            // This GET is fresh. A replayed Create or Confirm and a webhook can all carry older charges.
            $outcome = $this->intents->observeIntent($invoice, $fact, expanded: true);
            if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
            if ($outcome === Outcome::Paid || $outcome === Outcome::Funds) return new CommandIntent($attempt, $intent, $outcome);
            if ($outcome === Outcome::Declined || $outcome === Outcome::Released) {
                // A refused form keeps its slot until Stripe confirms the cancel: an open tab may still hold its secret.
                if ($outcome === Outcome::Released || $attempt->agreement_id === null) $this->cancelPaymentCommand($invoice, $attempt, $intent, recovered: $resume !== null);
            }
            if ($resume !== null) return new CommandIntent($attempt, $intent, $outcome);
            if ($outcome === Outcome::Declined || $outcome === Outcome::Released) continue;
            // A bank check the customer started, from a saved card or the card form, open or passed with the Confirm Stripe asks
            // for again never sent, is theirs alone: the same saved-card Pay gets it back (Charges sends that Confirm), and any
            // newer Pay of theirs replaces it, canceling it first.
            $checking = self::ownerPays($invoice, $request) && $attempt->by_customer
                && ($outcome === Outcome::Action || $outcome === Outcome::Pending && Attempt::authenticated($attempt, $fact));
            if ($checking && self::quoteChanged($request, $reservation->due, $reservation->currency)) throw new DisplayException(self::AMOUNT_CHANGED);
            if ($checking && self::samePay($request, $attempt, $reservation)) return new CommandIntent($attempt, $intent, $outcome);
            // A send still waits for its answer. A retiring command was ruled on under the lock, so this Pay finishes its cancel.
            if (!$checking && $attempt->step !== null && $attempt->state !== AttemptState::Retiring) Rules::paymentPending(Rules::CHECKING_EARLIER);
            if ($automated) Rules::paymentPending(); // Console and Domains never cancel another request's command.
            $this->cancelPaymentCommand($invoice, $attempt, $intent);
        }
        Rules::paymentPending('Payment changed while loading. Refresh the invoice.');
    }

    /**
     * Under the payment lock, return the invoice's live command for inspection, or reserve a new command for this caller.
     * A hold and an unrecorded processing debit keep Pay and renewal pending until settlement or staff release.
     */
    public function reserveCommand($invoice, ?PaymentRequest $request, ?string $expectedRenewalKey = null, ?object $resume = null, bool $paused = false): Reservation
    {
        return PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($request, $expectedRenewalKey, $resume, $paused) {
            // Lock the native renewal's orders and services before reading any payment rows.
            $renewalServices = null;
            if ($request?->payer === Payer::Renewal && $current->status === 'pending' && ($ids = Renewals::nativeRenewalServices($current))) {
                $renewalServices = PaymentLock::lockPaymentServices($ids);
            }
            $amount = Ledger::paymentBalance($current, $held);
            $attempt = Attempt::find($user, $current);
            $renewal = Attempt::schedule($user, $current);
            if (Rules::needsReview($attempt, $held)) Rules::paymentReconcileMessage();
            if ($current->status !== 'pending' || $amount <= 0) throw new DisplayException(Rules::NO_PAYMENT_DUE);
            Renewals::requireDomainsRenewalAttempt($attempt, $renewal, $expectedRenewalKey);
            if ($resume !== null) {
                if (!Attempt::same($attempt, $resume)) Rules::paymentPending();
                return new Reservation($attempt, true, $amount, $current->currency_code);
            }
            if ($request->payer === Payer::Renewal && $renewal) Rules::autoPayScheduled($renewal->due_at ?? null);
            // A paused dispatch, which sends nothing, takes over an idle form: only a claim under this lock confirms one.
            $idle = $paused && $attempt && $attempt->agreement_id === null && $attempt->step === null;
            if ($attempt && !$idle) return new Reservation($attempt, true, $amount, $current->currency_code);
            if ($held) Rules::paymentReconcileMessage();
            // A processing payment with no attempt holds Pay until it settles.
            foreach (PaymentLock::lockedTransactions($current->transactions(), 'processing') as $transaction) {
                if (($transaction->gateway->extension ?? null) === 'AeStripe') Rules::paymentProcessing();
            }
            if (self::quoteChanged($request, $amount, $current->currency_code)) throw new DisplayException(self::AMOUNT_CHANGED);
            if ($request->needsAutoPay && !Account::autoPayCharges($user, $request->agreementId)) {
                throw new DisplayException(self::AUTO_PAY_CARD_CHANGED);
            }
            $customerPay = in_array($request->payer, [Payer::Form, Payer::SavedCard], true);
            // Only an explicit customer takeover removes automatic authority.
            $command = ['by_customer' => $customerPay || $attempt?->by_customer]
                + $this->newCommand($current, $request, $request->customer ?? Customers::id($user), $amount);
            if ($customerPay) {
                if ($renewal) Attempt::moveSchedule($current, RenewalState::Stopped);
            } elseif ($request->payer === Payer::Renewal && !$command['by_customer']
                && $renewalServices !== null && !$renewal) {
                // A renewal without authority is refused here, before a row is written or Stripe is called.
                $renewal = Renewals::nativeRenewal($user, $current, (int) $request->agreementId, $renewalServices,
                    $this->settings->autoPayRetryDays(), $this->settings->suspendDays())
                    ?? throw new DisplayException(Rules::PAY_RENEWAL);
                Attempt::start($user, $current, $renewal);
            }
            // A bank can require a check even when Create did not request one. Freeze how the owner can answer it.
            $confirm = $command['agreement_id'] !== null && self::ownerPays($current, $request)
                ? ['return_url' => route('extensions.gateways.ae-stripe.payment-return', ['invoice' => $current->id]), 'use_stripe_sdk' => 'true']
                : [];
            $command = Attempt::admit($user, $current, $command, $confirm);
            return new Reservation($command, false, $amount, $current->currency_code);
        });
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
        catch (RequestException $e) {
            throw new PaymentPendingException('We are checking the earlier payment before replacing it.', stripeUnavailable: $e->error->stopsRun());
        }
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($command, $answer, $notice, $recovered) {
            $stored = Attempt::find($user, $current);
            if (!Attempt::same($stored, $command)) return; // Already ended.
            if (!Rules::verifiedPaymentCancellation($answer, $current, $stored)) Rules::paymentPending();
            if ($recovered && $stored->by_customer && $stored->agreement_id !== null && $stored->step === null) {
                $notice = (int) $stored->amount_minor !== Ledger::paymentBalance($current) || strtolower($answer->currency) !== strtolower($current->currency_code) ? self::AMOUNT_CHANGED
                    : ($stored->needs_auto_pay && !Account::autoPayCharges($user, $stored->agreement_id) ? self::AUTO_PAY_CARD_CHANGED : Rules::NOT_COMPLETED);
            }
            $this->refusals->endCanceledAttempt($user, $current, $stored, $answer, $notice);
        });
    }

    /**
     * Whether the invoice's customer, signed in, is paying now: the only payer a bank check asks, and the only one who may
     * get it back, replace it or see its secret. An automatic or staff charge has no one to ask.
     */
    public static function ownerPays($invoice, ?PaymentRequest $request): bool
    {
        return in_array($request?->payer, [Payer::Form, Payer::SavedCard], true) && Auth::id() == $invoice->user_id;
    }

    /** Whether a quoted Pay accepted another amount or currency than the balance due now. */
    private static function quoteChanged(PaymentRequest $request, int $due, string $currency): bool
    {
        return $request->acceptedAmount !== null && ($request->acceptedAmount !== $due || strtolower($request->acceptedCurrency) !== strtolower($currency));
    }

    /**
     * A Pay continues the customer's bank check only as the same payment: the same card, the balance due now in its
     * currency, the same Auto Pay choice under the same consent count, and a command not retiring. Any other Pay of
     * theirs replaces it, so a resumed payment commits to no more than this Pay.
     */
    private static function samePay(PaymentRequest $request, object $attempt, Reservation $now): bool
    {
        return $request->payer === Payer::SavedCard && $attempt->state !== AttemptState::Retiring
            && $request->agreementId === (int) $attempt->agreement_id
            && (int) $attempt->amount_minor === $now->due && strtolower($attempt->request['create']['currency'] ?? '') === strtolower($now->currency)
            && $request->needsAutoPay === (bool) $attempt->needs_auto_pay
            && Account::sameAutoPayConsent($request->metadata, $attempt->request['create']['metadata'] ?? []);
    }

    /**
     * The one answer to whether a payment asks for 3D Secure: only one the invoice's customer makes now (ownerPays), for
     * the payments the setting names. Create carries the answer, and Confirm reads it from the frozen Create.
     */
    private function asksThreeDSecure($invoice, int $amount, PaymentRequest $request, bool $buysDomain): bool
    {
        if (!self::ownerPays($invoice, $request)) return false;
        return match ($this->settings->config('stripe_3ds_when')) {
            'every_payment' => true,
            'bank_decides' => false,
            default => $buysDomain // domain_and_large_payments, also when never saved.
                || $amount > Money::toMinorUnits($this->settings->threeDSecureOver(), $invoice->currency_code),
        };
    }

    /**
     * A command freezes its Create inputs: the locked balance, customer, card, quote and Auto Pay consent.
     */
    public function newCommand($invoice, PaymentRequest $request, string $customer, int $amount): array
    {
        // Every new debit is built here, so this is the one gate: a one-time-only account starts no saved-card debit,
        // whether a customer, a renewal or its retry asks. A command started earlier still finishes through recovery.
        if ($request->payer !== Payer::Form && Rules::oneTimeOnly($invoice->user)) throw new DisplayException(Rules::ONE_TIME_PAYMENT);
        $key = Claim::key('checkout');
        $params = Rules::checkoutPaymentData($invoice, $amount, $customer);
        $domain = DomainsRenewal::paymentFacts($invoice);
        // Stripe adds it to the card statement descriptor, so a Stripe rule can leave out domains, whose registrar is already paid.
        if ($domain['paysForDomain']) $params['statement_descriptor_suffix'] = 'DOMAIN';
        if ($this->asksThreeDSecure($invoice, $amount, $request, $domain['buysDomain'])) {
            $params['payment_method_options']['card']['request_three_d_secure'] = 'any';
        }
        $params['metadata']['ae_stripe_attempt'] = $key;
        $params['metadata'] += $request->metadata;
        $command = ['key' => $key, 'customer' => $customer, 'amount_minor' => $amount, 'agreement_id' => null];
        if ($request->payer === Payer::Form) {
            $params['allowed_payment_method_types'] = ['card', 'link'];
        } else {
            $card = BillingAgreement::where('id', $request->agreementId)->first()?->external_reference;
            if (!$card) throw new DisplayException(self::METHOD_REMOVED);
            $params += ['confirmation_method' => 'manual', 'payment_method' => $card];
            $command = ['agreement_id' => $request->agreementId, 'card' => $card, 'needs_auto_pay' => $request->needsAutoPay] + $command;
        }
        return $command + ['request' => $params];
    }

    /**
     * Sends a command's one Confirm on its own intent, as `<key>_c`, or `<key>_c2` after authentication. Attempt::step
     * says which Confirm this caller may claim, and the claim under the lock is what sends it.
     */
    public function confirmAttempt($invoice, string $intentId, array $params, ?string $ownerKey = null, ?int $expectedAmount = null, ?string $expectedCurrency = null, ?string $expectedRenewalKey = null, bool $recovering = false, ?array $scan = null): CommandIntent
    {
        $refusal = $result = $command = $sentStep = null;
        try {
            $intent = $this->client->request('get', '/payment_intents/' . $intentId);
            $read = Attempt::rule($fact = IntentFact::of($intent, $intentId));
            $check = ($intent->confirmation_method ?? null) === 'manual' && $fact->card && $read === Outcome::Pending
                ? $this->client->readSavedCard($fact->card, $intent->customer) : null;
            // Under the lock: what to send (the intent when nothing is owed, a refusal, the claimed send to replay or a
            // new claim) and the stored command.
            [$send, $command] = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($intent, $read, $fact, $params, $ownerKey, $check, $expectedAmount, $expectedCurrency, $expectedRenewalKey, $recovering) {
                $stored = Attempt::find($user, $current);
                $renewal = Attempt::schedule($user, $current);
                Renewals::requireDomainsRenewalAttempt($stored, $renewal, $expectedRenewalKey);
                $step = Attempt::step($stored, $fact, $ownerKey, isset($params['confirmation_token']), $recovering);
                if ($step === null || $read === Outcome::Released && !Rules::verifiedPaymentCancellation($intent, $current, $stored)
                    || $read === Outcome::Declined || $fact->received === null) Rules::paymentPending(Rules::CHANGED);
                if ($read !== Outcome::Pending) return [$intent, $stored]; // Nothing to send: the read below already decides.
                if (!BundledGateway::takesPayments()) Rules::paymentPending(Rules::PAUSED);
                $revoked = $this->revokedConfirm($user, $current, $stored, $renewal, $intent, $check);
                return [$revoked ?? $this->claimConfirm($user, $current, $stored, $step, $intent, $params, $expectedAmount, $expectedCurrency), $stored];
            });
            if (!$send instanceof DisplayException && $send !== $intent) {
                $command = $send;
                $sentStep = $send->step;
                try { $result = $this->client->request('post', '/payment_intents/' . $intentId . '/confirm',
                    $send->agreement_id === null ? $params : $send->request['confirm'], Attempt::confirmKey($send)); }
                catch (RequestException $e) {
                    $refusal = $e->error;
                    if ($refusal->unknown || $refusal->stopsRun()) throw $e; // Nothing about this payment was decided: its claimed send waits.
                    $result = $this->client->request('get', '/payment_intents/' . $intentId);
                }
            } elseif ($send instanceof DisplayException && $command->state === AttemptState::Sent) {
                // A revoked claimed send: its verified cancel ends the command and sends this reason.
                $result = $this->cancellation->sendPaymentCancellation($invoice, $intent, $command, scan: $scan, reason: $send->getMessage());
            } elseif ($send instanceof DisplayException) {
                // Nothing was sent. Retire this unsent command before the customer retries.
                if ($command->step === null) {
                    $this->cancelPaymentCommand($invoice, $command, $intent, $recovering ? $send->getMessage() : null);
                }
                throw $send;
            } else $result = $send;
        } catch (RequestException $e) {
            throw new PaymentPendingException(Rules::CHECKING, stripeUnavailable: $e->error->stopsRun());
        }
        $fact = IntentFact::of($result, $intentId, refused: $refusal?->status === 402, confirmStep: $sentStep);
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
        $error = $refusal?->withPayment($fact->error) ?? ErrorRead::ofPayment($fact->error);
        $reason = Rules::paymentFailureReason($error, $invoice);
        if ($outcome === Outcome::Declined) throw new PaymentDeclinedException($reason, $error->code);
        if ($refusal === null || $outcome !== Outcome::Pending) return new CommandIntent($command, $result, $outcome);
        // Stripe refused the send itself and took nothing: retire the command with that reason.
        if ($command->agreement_id === null) {
            // This Confirm got a definite refusal (for example an expired token). No competing read can
            // answer a send this way. Keep the form until its cancellation is verified, even across an outage.
            PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($command, $result) {
                $stored = Attempt::find($user, $current);
                if (Attempt::same($stored, $command) && $stored->state === AttemptState::Sent
                    && Rules::paymentMatchesAttempt($result, $current, $stored) && Rules::canCancelPayment($result)) Attempt::retire($current);
            });
            try { $this->cancelPaymentCommand($invoice, $command, $result); }
            catch (PaymentPendingException) {}
        } else $this->refusals->endCommand($invoice, $command, notice: $recovering ? $reason : null);
        throw new DisplayException($reason);
    }

    /**
     * Revoked authority (the renewal's, Auto Pay's, the saved card's): a claimed send is then canceled, not replayed.
     * If it reached Stripe, the cancel fails and its own outcome settles. Only a card Stripe proves gone ($check) has its own type.
     */
    private function revokedConfirm($user, $current, object $stored, ?object $renewal, $intent, ?SavedCardCheck $check): ?DisplayException
    {
        [$revoked, $elements, $replay] = [null, $stored->agreement_id === null, $stored->state === AttemptState::Sent];
        if (Attempt::automatic($stored, $renewal)) {
            $authority = $renewal->state === RenewalState::Active ? Renewals::renewalAuthority($user, $current, $renewal) : false;
            if ($authority === null) Rules::paymentPending();
            if (!$authority) $revoked = Rules::PAY_RENEWAL;
            if (!$authority && !$replay) Attempt::moveSchedule($current, RenewalState::Stopped);
        }
        if ($stored->needs_auto_pay && !Account::autoPayCharges($user, $stored->agreement_id)) $revoked ??= self::AUTO_PAY_CARD_CHANGED;
        if (!$elements && $revoked === null) {
            $card = $stored->card;
            if (!Index::chargeable($user, $stored->agreement_id, $card, $intent->customer) || ($intent->payment_method ?? null) !== $card) $revoked = self::METHOD_REMOVED;
            elseif ($check !== SavedCardCheck::Usable) {
                return $check === SavedCardCheck::Gone ? new SavedCardDetachedException(self::METHOD_DETACHED) : new DisplayException(self::METHOD_DETACHED);
            }
        }
        return $revoked === null ? null : new DisplayException($revoked);
    }

    /** A changed balance, account or form refuses the send; a claimed send replays; otherwise this caller claims the Confirm. */
    private function claimConfirm($user, $current, object $stored, int $step, $intent, array $params, ?int $expectedAmount, ?string $expectedCurrency): object
    {
        [$elements, $replay] = [$stored->agreement_id === null, $stored->state === AttemptState::Sent];
        $amount = Ledger::paymentBalance($current, $held);
        if ($held) Rules::paymentReconcileMessage();
        // Currency before any replay: equal minor units in another currency are another debit.
        $changed = strtolower($intent->currency) !== strtolower($current->currency_code) || (int) $stored->amount_minor !== $amount;
        if ($replay) {
            if ($changed) return new DisplayException(self::AMOUNT_CHANGED);
            // Recovery has checked the original intent. Protect the same key while the reply is on its way.
            return Attempt::claim($user, $current, $step, $stored->request['confirm']);
        }
        if ($current->status !== 'pending' || $amount <= 0) return new DisplayException(Rules::NO_PAYMENT_DUE);
        if ($changed || $intent->amount !== $amount
            || $expectedAmount !== null && $amount !== $expectedAmount
            || $expectedCurrency !== null && strtolower($expectedCurrency) !== strtolower($current->currency_code)) {
            return new DisplayException(self::AMOUNT_CHANGED);
        }
        if (!Customers::owns($user, $intent)) return new DisplayException('The payment account changed. Refresh the invoice before paying.');
        if (($intent->confirmation_method ?? null) !== ($elements ? 'automatic' : 'manual') || $elements
            && (empty($intent->payment_method_types) || array_diff($intent->payment_method_types, ['card', 'link']))) return new DisplayException('The payment form changed. Refresh the invoice before paying.');
        return Attempt::claim($user, $current, $step, $elements ? [] : ['payment_method' => $stored->card] + $params);
    }
}
