<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;
use Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Renewals;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Customers;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Claim, ErrorRead, Money, Settings, Turn};
use Paymenter\Extensions\Gateways\AeStripe\{BankCheckException, PaymentDeclinedException, PaymentRefusalNotifiedException};

use App\Models\Invoice;
use App\Exceptions\DisplayException;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException;
use App\Models\BillingAgreement;

/** Saved-card charges: customer and Auto Pay payments, Domains renewals, renewal retries and the recovery scan. */
class Charges
{
    public function __construct(private Commands $commands, private Cancellation $cancellation, private Checkout $checkout, private Settings $settings, private ChargeResolution $resolution) {}

    public function retryChargeAttempts(): void
    {
        $collect = BundledGateway::takesPayments();
        Outbox::retryPaymentNotices();
        foreach (Turn::rows(Attempt::due(100)) as $invoiceId) {
            $attempt = null;
            try {
                Attempt::tried($invoiceId);
                $invoice = Invoice::findOrFail($invoiceId);
                $scan = PaymentLock::withPaymentLock($invoice, function ($user, $current) {
                    // A schedule with no stored debit is scanned with no command.
                    $attempt = Attempt::find($user, $current);
                    $schedule = Attempt::schedule($user, $current);
                    if (!$attempt && !$schedule) return null;
                    // A pause can outlast the entire window. Report the missed debit even while collection is off.
                    if (!$attempt && $schedule->state === RenewalState::Waiting && Renewals::missedFirstTry($schedule) && Ledger::owed($current)) {
                        Attempt::moveSchedule($current, RenewalState::Stopped);
                        Refusals::queueMissedRenewalNotice($current);
                        return null;
                    }
                    return ['attempt' => $attempt, 'schedule' => $schedule, 'retire' => $this->cancellation->shouldRetireScannedAttempt($current, $attempt)];
                });
                if (!$scan) continue;
                $attempt = $scan['attempt'];
                if (Attempt::inReview($attempt)) {
                    $this->resolution->refresh($invoice, $attempt);
                    continue;
                }
                if ($scan['retire']) {
                    $this->cancellation->cancelInvoicePayments($invoice, scan: $scan);
                    continue;
                }
                // Pausing collection prevents new sends. A known intent may still have settled.
                if (!$collect) {
                    if ($attempt?->intent_id) $this->recoverChargeAttempt($invoice, $attempt, $scan);
                    continue;
                }
                $renewing = Attempt::automatic($attempt, $scan['schedule']);
                if (!$attempt || $renewing && in_array($scan['schedule']->state, [RenewalState::Waiting, RenewalState::Stopped], true)) {
                    $attempt = $this->advanceRenewalRetry($invoice, $scan);
                    if (!$attempt) continue;
                    $renewing = true;
                }
                $this->recoverChargeAttempt($invoice, $attempt, $scan, $renewing ? $scan['schedule']->authority[DomainsRenewal::CONTEXT] ?? null : null);
            } catch (PaymentPendingException $e) {
                if ($e->stripeUnavailable) break; // One outage does not make the worker wait on every customer.
                // The durable retry marker survives an outage. Other invoices still get their turn.
            } catch (\App\Exceptions\DisplayException $e) {
                // Each refusal ends its own command and tells the customer itself.
            } catch (\Throwable $e) {
                ErrorRead::report($e, 'charge retry', ['invoice_id' => $invoiceId]);
                if ($e instanceof RequestException && $e->error->stopsRun()) break;
            }
        }
    }

    /**
     * Recovery sends an unsent native command's first Confirm, or replays a claimed send. Authentication is the customer's.
     * $domains: the frozen Domains authority when the command is that renewal's own.
     */
    private function recoverChargeAttempt($invoice, object $attempt, ?array $scan = null, ?array $domains = null): void
    {
        $resumed = $this->commands->checkoutIntent($invoice, null, expectedRenewalKey: $domains ? $attempt->key : null, resume: $attempt);
        if ($resumed->outcome !== Outcome::Action && $resumed->outcome !== Outcome::Pending) return; // Decided, or waiting on funds.
        $stored = PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::find($user, $current));
        if (!Attempt::same($stored, $resumed->command) || $stored->intent_id !== $resumed->intent->id) return;
        // Only the customer can authenticate or return from it; each scan's read recovers a missed webhook.
        if ($stored->state === AttemptState::Action || $resumed->outcome === Outcome::Action) return;
        $collect = BundledGateway::takesPayments();
        if (!$collect && $stored->state !== AttemptState::Sent) return;
        if (!$collect || $stored->agreement_id === null || $stored->state === AttemptState::Sent && !Claim::live($stored->created_at)) {
            // Never replay a token or keep extending an unanswered saved-card send past its key window.
            // Either needs a verified cancel, after the grace period for the last send.
            $this->cancellation->cancelInvoicePayments($invoice, expectedAttemptKey: $stored->key, scan: $scan);
            return;
        }
        // Only a first send uses these parameters. A replay uses the body frozen when the send was claimed.
        $this->commands->confirmAttempt($invoice, $resumed->intent->id, ['off_session' => 'true'], $stored->key,
            expectedRenewalKey: $domains ? $stored->key : null, recovering: true, scan: $scan);
    }

    /** First retained renewal payment, called after the issuing transaction commits. */
    public function chargeDomainsRenewal(Invoice $invoice): bool
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        if (Renewals::retainedRenewalInvoice($invoice) && ($domains = DomainsRenewal::context($invoice))
            && (isset($domains['timing']) || BundledGateway::takesPayments())) {
            $attempt = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($domains) {
                $agreementId = $domains['agreement_id'] ?? null;
                if (!is_int($agreementId)) return null;
                $renewal = Renewals::renewalEnrollment($agreementId, $domains, $this->settings->autoPayRetryDays());
                if (!$renewal || !Renewals::retainedRenewalInvoice($current)) return null;
                $services = PaymentLock::lockPaymentServices([$domains['service_id']]);
                // A started renewal keeps its row while the invoice is still owed, and its charge stays on the invoice below.
                if (Attempt::find($user, $current) || Attempt::schedule($user, $current)) return null;
                foreach (PaymentLock::lockedTransactions($current->transactions()) as $payment) {
                    if (($payment->gateway->extension ?? null) === 'AeStripe') return null;
                }
                if (!Renewals::renewalAuthority($user, $current, $renewal, $services)) return null;
                $customer = Customers::id($user);
                if (!$customer) return null;
                $amount = Ledger::paymentBalance($current, $held);
                if ($held) return null;
                if (isset($domains['timing'])) {
                    Renewals::wait($renewal, $current, $domains['timing'], $amount, $domains['cutoff']);
                    Attempt::start($user, $current, $renewal);
                    return null;
                }
                $attempt = Attempt::admit($user, $current, $this->commands->newCommand($current, new PaymentRequest(Payer::Renewal, agreementId: $agreementId), $customer, $amount));
                Attempt::start($user, $current, $renewal);
                return $attempt;
            });
            if ($attempt) {
                // The durable attempt owns recovery, and each refusal tells the customer itself.
                try { $this->recoverChargeAttempt($invoice, $attempt, null, $domains); }
                catch (PaymentPendingException | DisplayException) {}
            }
        }
        return PaymentLock::withPaymentLock($invoice, fn ($user, $current) => $this->cancellation->lockedPaymentOpen($user, $current, includeScheduledRenewal: true));
    }

    /** Reserve the next shared attempt atomically. HTTP confirmation belongs to ordinary recovery. */
    private function advanceRenewalRetry($invoice, array $scan): ?object
    {
        $domains = Renewals::retainedRenewalInvoice($invoice) ? DomainsRenewal::context($invoice) : null;
        $before = $scan['attempt'];
        if (Renewals::retryDue($scan['schedule'])
            && $before?->state !== AttemptState::Funds && $before?->step === null && $before?->agreement_id === null
            && !$this->cancellation->cancelInvoicePayments($invoice, expectedAttemptKey: $before?->key, scan: $scan)) return null;
        return PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($domains, $before) {
            $attempt = Attempt::find($user, $current);
            if ($attempt?->key !== $before?->key) return null;
            $renewal = Attempt::schedule($user, $current);
            if (!$renewal || $renewal->state === RenewalState::Active) return null;
            if (Attempt::inReview($attempt) || $attempt?->state === AttemptState::Funds) return $attempt;
            if ($renewal->state === RenewalState::Stopped) return null;
            $frozen = $renewal->authority[DomainsRenewal::CONTEXT] ?? null;
            if ($renewal->retries >= Renewals::RENEWAL_RETRIES
                || ($frozen ? $frozen['cutoff'] <= time() : !Renewals::renewalAuthority($user, $current, $renewal))) {
                Attempt::moveSchedule($current, RenewalState::Stopped);
                return null;
            }
            if (!Renewals::retryDue($renewal)) return null;
            // Missing or revoked Domains authority defers this scan without consuming the schedule.
            if ($frozen && ($domains !== $frozen || !Renewals::renewalAuthority($user, $current, $renewal))) return null;
            // Never replace uncertainty, money in flight, or a newer customer's payment form.
            if ($attempt?->step !== null || $attempt?->agreement_id !== null) return $attempt;
            if ($attempt || $this->cancellation->lockedPaymentOpen($user, $current)) return null;
            $retry = new PaymentRequest(Payer::Retry, Customers::id($user)
                ?? throw new \UnexpectedValueException('No Stripe customer for this renewal retry.'), $renewal->agreement_id);
            $next = $this->commands->reserveCommand($current, $retry)->command;
            Attempt::moveSchedule($current, RenewalState::Active, retries: $renewal->retries + (int) !Renewals::firstTry($renewal));
            return $next;
        });
    }

    /**
     * A customer's saved-method payment of the amount they accepted. Unlike charge(), which always confirms today's
     * balance, confirmation refuses a different balance under the payment lock, so a raised invoice is never charged.
     */
    public function chargeAccepted(Invoice $invoice, $amount, BillingAgreement $billingAgreement, bool $requireAutoPay = false, ?array $autoPayConsent = null)
    {
        return $this->charge($invoice, $amount, $billingAgreement, Money::toMinorUnits($amount, $invoice->currency_code), $requireAutoPay, strtolower($invoice->currency_code), $autoPayConsent);
    }

    /**
     * A recovered receipt can settle an invoice but only a fresh charge reports its amount. A receipt on a
     * cancelled invoice can be due back. The invoice decides whether it is paid (docs/auto-pay.md).
     * @return array{id: int, status: string, charged?: float, message?: string, bank_check?: array}
     */
    public function result(Invoice $invoice, callable $charge): array
    {
        $id = ['id' => (int) $invoice->id];
        try {
            $payment = $charge();
            $status = $invoice->fresh()->status;
            if ($payment instanceof CommandIntent && $status === 'paid') {
                $id['charged'] = Money::fromMinorUnits($payment->intent->amount_received, $payment->intent->currency);
            }
            return $id + ['status' => $status];
        } catch (PaymentPendingException $e) {
            return $id + ['status' => $e->processing ? 'processing' : 'checking'];
        } catch (BankCheckException $e) {
            return $id + ['status' => 'bank_check', 'message' => $e->getMessage()] + array_filter(['bank_check' => $e->check]);
        } catch (DisplayException $e) {
            // Another payment may have paid the invoice first.
            $status = $invoice->fresh()->status;
            if ($status !== 'pending') return $id + ['status' => $status];
            return $id + ['status' => 'failed', 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) throw $e;
            // It may have followed a sent Confirm.
            ErrorRead::report($e, 'saved-card payment', ['invoice_id' => $invoice->id]);
            return $id + ['status' => 'checking'];
        }
    }

    /** Pay the open-invoice offer only while its accepted card is still the account Auto Pay card. */
    public function chargeAutoPayAccepted(Invoice $invoice, $amount, BillingAgreement $billingAgreement)
    {
        return $this->chargeAccepted($invoice, $amount, $billingAgreement, true);
    }

    /** Record the first debit without creating a Stripe intent or taking over a customer payment. */
    private function scheduleNative(Invoice $invoice, int $agreementId): bool
    {
        return PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($agreementId) {
            if ($current->status !== 'pending' || Attempt::schedule($user, $current)) return true;
            $ids = Renewals::nativeRenewalServices($current) ?? throw new DisplayException(Rules::PAY_RENEWAL);
            $services = PaymentLock::lockPaymentServices($ids);
            if ($this->cancellation->lockedPaymentOpen($user, $current)) return true;
            $amount = Ledger::paymentBalance($current, $held);
            if ($held || $amount <= 0) return true;
            $renewal = Renewals::nativeRenewal($user, $current, $agreementId, $services, $this->settings->autoPayRetryDays(), $this->settings->suspendDays(), $amount)
                ?? throw new DisplayException(Rules::PAY_RENEWAL);
            Attempt::start($user, $current, $renewal);
            return true;
        });
    }

    private static function chargePayer(?int $acceptedAmount): Payer
    {
        if ($acceptedAmount !== null) return Payer::SavedCard;
        // CronJob and the invoice page pass identical arguments through ExtensionHelper::charge, with only cron in the console.
        return app()->runningInConsole() ? Payer::Renewal : Payer::SavedCard;
    }

    /** $amount is core's; the balance locked at reservation is charged. $autoPayConsent (Account::autoPayIntentConsent) is frozen in the intent metadata. */
    public function charge(Invoice $invoice, $amount, BillingAgreement $billingAgreement, ?int $acceptedAmount = null, bool $requireAutoPay = false, ?string $acceptedCurrency = null, ?array $autoPayConsent = null)
    {
        $payer = self::chargePayer($acceptedAmount);
        if ($payer === Payer::Renewal && Renewals::retainedRenewalInvoice($invoice)) Rules::paymentPending(Rules::AUTO_PAY_CHARGING); // Domains owns first dispatch.
        $reserved = false;
        $customer = Customers::id($invoice->user);
        if (!$customer) {
            throw new DisplayException('Could not find your saved payment details. Add a new payment method.');
        }
        if ($payer === Payer::Renewal && $this->settings->chargeOnDueDate()) {
            return $this->scheduleNative($invoice, (int) $billingAgreement->id);
        }
        try {
            // The consent is kept with the payment attempt, so every confirmation of it, recovered or not, carries it.
            $request = new PaymentRequest($payer, $customer, $billingAgreement->id, $acceptedAmount,
                $acceptedAmount === null ? null : strtolower($acceptedCurrency ?? $invoice->currency_code), $requireAutoPay, $autoPayConsent ?? []);
            if (!BundledGateway::takesPayments()) {
                $this->commands->reserveCommand($invoice, $request, paused: true);
                $reserved = true;
                Rules::paymentPending('Payments are paused. We will check this payment when payments resume.');
            }
            $payment = $this->commands->checkoutIntent($invoice, $request, reserved: $reserved);
            $command = $payment->command;
            $params = $command->request['confirm'] ?? ['off_session' => 'true'];
            // Only this request's own command: its key claims the one send of the frozen card, quote and consent.
            $new = $payment->outcome === null;
            if ($new) $payment = $this->commands->confirmAttempt($invoice, $payment->intent->id, $params, $command->key);
            // The customer's bank check passed and its Confirm was lost: the second Confirm, which needs no key
            // (Attempt::step), finishes it at the amount this Pay accepted.
            elseif ($payment->outcome === Outcome::Pending) $payment = $this->commands->confirmAttempt($invoice, $payment->intent->id, $params,
                expectedAmount: $request->acceptedAmount, expectedCurrency: $request->acceptedCurrency);
            $outcome = $payment->outcome;
            if ($outcome === Outcome::Paid) return $new ? $payment : true;
            if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
            if ($outcome === Outcome::Funds) Rules::paymentProcessing();
            if ($outcome === Outcome::Pending) Rules::paymentPending(Rules::CHECKING);
            if ($outcome === Outcome::Action) throw $this->checkout->bankCheck($invoice, $payment->intent, $request, $billingAgreement);
            throw new DisplayException(Rules::BANK_DECLINED);
        } catch (\PDOException | \Illuminate\Database\QueryException $e) {
            // Before reservation there is no durable retry: let core surface that failure.
            // Afterwards even a lost DB connection may follow a landed Stripe confirm.
            if (!$reserved) throw $e;
            report($e);
            if ($payer === Payer::Renewal) return true;
            Rules::paymentPending(Rules::CHECKING);
        } catch (PaymentPendingException $e) {
            // Core cron ignores the bool and emails failure for every thrown exception.
            if ($payer === Payer::Renewal) return true;
            throw $e;
        } catch (DisplayException $e) {
            if ($payer !== Payer::Renewal) throw $e;
            // The customer already knows, from our notice or from core's for the Failed payment; core's cron must not send another.
            if ($e instanceof PaymentRefusalNotifiedException || $e instanceof PaymentDeclinedException) return false;
            throw $e;
        }
    }
}
