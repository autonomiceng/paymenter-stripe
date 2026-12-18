<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;
use Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Renewals;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Customers;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{ErrorRead, Money};
use Paymenter\Extensions\Gateways\AeStripe\PaymentRefusalNotifiedException;

use App\Models\Invoice;
use App\Exceptions\DisplayException;
use Illuminate\Support\Facades\{DB, Log};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use App\Models\BillingAgreement;

/** Saved-card charges: customer and Auto Pay payments, Domains renewals, renewal retries and the recovery scan. */
class Charges
{
    public function __construct(private Commands $commands, private Cancellation $cancellation, private Checkout $checkout) {}

    public function retryChargeAttempts(): void
    {
        $collect = BundledGateway::takesPayments();
        Outbox::retryPaymentNotices();
        foreach (Attempt::due(100) as $invoiceId) {
            $attempt = null;
            try {
                $invoice = Invoice::findOrFail($invoiceId);
                $scan = PaymentLock::withPaymentLock($invoice, function ($user, $current) {
                    // A schedule with no stored debit is scanned with no command.
                    $attempt = Attempt::find($user, $current);
                    $schedule = Attempt::schedule($user, $current);
                    if (!$attempt && !$schedule) return null;
                    return ['attempt' => $attempt, 'schedule' => $schedule, 'retire' => $this->cancellation->shouldRetireScannedAttempt($current, $attempt)];
                });
                if (!$scan) continue;
                $attempt = $scan['attempt'];
                if ($scan['retire']) {
                    $this->cancellation->cancelInvoicePayments($invoice, scan: $scan);
                    continue;
                }
                if (!$collect) continue; // Paused collection still retires old forms.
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
                // Each refusal ends its own command and sends its own notice.
            } catch (RequestException | ConnectionException $e) {
                Log::warning('AeStripe charge retries paused: Stripe request failed', ['invoice_id' => $invoiceId] + ErrorRead::ofRequest($e)->context());
                break;
            } catch (\Throwable $e) { ErrorRead::report($e, 'charge retry', ['invoice_id' => $invoiceId]); }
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
        if ($stored->agreement_id === null) {
            // An interrupted Elements send releases by verified cancel after the same cutoff as native retirement.
            $this->cancellation->cancelInvoicePayments($invoice, expectedAttemptKey: $stored->key, scan: $scan, automated: true);
            return;
        }
        $this->commands->confirmAttempt($invoice, $resumed->intent->id, ['off_session' => 'true'], $stored->key,
            expectedRenewalKey: $domains ? $stored->key : null, recovering: true, scan: $scan);
    }

    /** First retained renewal payment, called after the issuing transaction commits. */
    public function chargeDomainsRenewal(Invoice $invoice): bool
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        if (BundledGateway::takesPayments() && Renewals::retainedRenewalInvoice($invoice)
            && ($domains = DomainsRenewal::context($invoice))) {
            $attempt = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($domains) {
                $agreementId = $domains['agreement_id'] ?? null;
                if (!is_int($agreementId)) return null;
                $renewal = Renewals::renewalEnrollment($agreementId, $domains);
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
                $attempt = Attempt::admit($user, $current, $this->commands->newCommand($current, new PaymentRequest(Payer::Renewal, agreementId: $agreementId), $customer, $amount));
                Attempt::start($user, $current, $renewal);
                return $attempt;
            });
            if ($attempt) {
                // The durable attempt owns recovery, and each refusal sends its own notice.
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
            if (in_array($attempt?->state, [AttemptState::Funds, AttemptState::Hold], true)) return $attempt;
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
            Attempt::moveSchedule($current, RenewalState::Active, retries: $renewal->retries + 1);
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

    /** Pay the open-invoice offer only while its accepted card is still the account Auto Pay card. */
    public function chargeAutoPayAccepted(Invoice $invoice, $amount, BillingAgreement $billingAgreement)
    {
        return $this->chargeAccepted($invoice, $amount, $billingAgreement, true);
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
            // A Create that asks for 3D Secure (Commands::asksThreeDSecure) is the customer's own payment: confirming with them
            // present turns the bank step into an action the page that sent this Pay finishes (Checkout::bankCheck), where
            // off session it would be a decline.
            $params = isset($command->request['create']['payment_method_options']['card']['request_three_d_secure'])
                ? ['return_url' => route('extensions.gateways.ae-stripe.payment-return', ['invoice' => $invoice->id]), 'use_stripe_sdk' => 'true']
                : ['off_session' => 'true'];
            // Only this request's own command: its key claims the one send of the frozen card, quote and consent.
            if ($payment->outcome === null) $payment = $this->commands->confirmAttempt($invoice, $payment->intent->id, $params, $command->key);
            // The customer's bank check passed and its Confirm was lost: the second Confirm, which needs no key
            // (Attempt::step), finishes it at the amount this Pay accepted.
            elseif ($payment->outcome === Outcome::Pending) $payment = $this->commands->confirmAttempt($invoice, $payment->intent->id, $params,
                expectedAmount: $request->acceptedAmount, expectedCurrency: $request->acceptedCurrency);
            $outcome = $payment->outcome;
            if ($outcome === Outcome::Paid) return true;
            if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
            if ($outcome === Outcome::Funds) Rules::paymentPending(Rules::PROCESSING);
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
            if ($e instanceof PaymentRefusalNotifiedException) return false;
            if (isset($command) && PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($command) {
                return (Attempt::find($user, $current)?->key ?? $command->key) === $command->key
                    && in_array(Attempt::schedule($user, $current)?->state, [RenewalState::Waiting, RenewalState::Stopped], true)
                    && Outbox::queued(['kind' => 'ae_stripe_payment_refused', 'source' => $command->key]);
            })) return false; // This renewal refusal already has its linked notice; core must not send another.
            throw $e;
        }
    }
}
