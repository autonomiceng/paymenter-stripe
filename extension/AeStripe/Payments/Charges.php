<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;
use Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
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
    public function __construct(private Commands $commands, private Cancellation $cancellation) {}

    public function retryChargeAttempts(): void
    {
        $collect = Bundled::gatewayEnabled();
        Outbox::retryPaymentNotices();
        $this->commands->paymentStripeUnavailable = false;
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
                if (!$attempt || $renewing && in_array($scan['schedule']->renewal, ['waiting', 'stopped'], true)) {
                    $attempt = $this->advanceRenewalRetry($invoice, $scan);
                    if (!$attempt) continue;
                    $renewing = true;
                }
                $this->recoverChargeAttempt($invoice, $attempt, $scan, $renewing ? $scan['schedule']->authority[DomainsRenewal::CONTEXT] ?? null : null);
                if ($this->commands->paymentStripeUnavailable) break;
            } catch (PaymentPendingException $e) {
                if ($this->commands->paymentStripeUnavailable) break; // One outage does not make the worker wait on every customer.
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
        [$attempt, $intent, $outcome] = $this->commands->checkoutIntent($invoice, [], expectedRenewalKey: $domains ? $attempt->key : null, resume: $attempt);
        if ($outcome !== Outcome::Action && $outcome !== Outcome::Pending) return; // Decided, or waiting on funds.
        $stored = PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::find($user, $current));
        if (!Attempt::same($stored, $attempt) || $stored->intent_id !== $intent->id) return;
        // Only the customer can authenticate or return from it; each scan's read recovers a missed webhook.
        if ($stored->state === 'action' || $outcome === Outcome::Action) return;
        if ($stored->agreement_id === null) {
            // An interrupted Elements send releases by verified cancel after the same cutoff as native retirement.
            $this->cancellation->cancelInvoicePayments($invoice, expectedAttemptKey: $stored->key, scan: $scan, automated: true);
            return;
        }
        $this->commands->confirmAttempt($invoice, $intent->id, ['off_session' => 'true'], $stored->key,
            expectedRenewalKey: $domains ? $stored->key : null, recovering: true, scan: $scan);
    }

    /** First retained renewal payment, called after the issuing transaction commits. */
    public function chargeDomainsRenewal(Invoice $invoice): bool
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        if (Bundled::gatewayEnabled() && Renewals::retainedRenewalInvoice($invoice)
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
                $attempt = Attempt::admit($user, $current, $this->commands->newCommand($current, ['customer' => $customer, 'agreement_id' => $agreementId], $amount));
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
        if ($scan['schedule']->renewal === 'waiting' && ($scan['schedule']->due_at ?? PHP_INT_MAX) <= time()
            && $before?->state !== 'funds' && $before?->step === null && $before?->agreement_id === null
            && !$this->cancellation->cancelInvoicePayments($invoice, expectedAttemptKey: $before?->key, scan: $scan)) return null;
        return PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($domains, $before) {
            $attempt = Attempt::find($user, $current);
            if ($attempt?->key !== $before?->key) return null;
            $renewal = Attempt::schedule($user, $current);
            if (!$renewal || $renewal->renewal === 'active') return null;
            if (in_array($attempt?->state, ['funds', 'hold'], true)) return $attempt;
            if ($renewal->renewal === 'stopped') return null;
            $frozen = $renewal->authority[DomainsRenewal::CONTEXT] ?? null;
            if ($renewal->retries >= Renewals::RENEWAL_RETRIES
                || ($frozen ? $frozen['cutoff'] <= time() : !Renewals::renewalAuthority($user, $current, $renewal))) {
                Attempt::move($current, ['renewal' => 'stopped']);
                return null;
            }
            if ($renewal->due_at > time()) return null;
            // Missing or revoked Domains authority defers this scan without consuming the schedule.
            if ($frozen && ($domains !== $frozen || !Renewals::renewalAuthority($user, $current, $renewal))) return null;
            // Never replace uncertainty, money in flight, or a newer customer's payment form.
            if ($attempt?->step !== null || $attempt?->agreement_id !== null) return $attempt;
            if ($attempt || $this->cancellation->lockedPaymentOpen($user, $current)) return null;
            $data = Rules::checkoutPaymentData($current, Ledger::paymentBalance($current),
                Customers::id($user) ?? throw new \UnexpectedValueException('No Stripe customer for this renewal retry.'))
                + ['agreement_id' => $renewal->agreement_id];
            [$next] = $this->commands->reserveCommand($current, $data);
            Attempt::move($current, ['renewal' => 'active', 'retries' => $renewal->retries + 1]);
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

    /** $autoPayConsent: a turn-on and pay's consent (Account::autoPayIntentConsent), frozen in the attempt's PaymentIntent metadata. */
    public function charge(Invoice $invoice, $amount, BillingAgreement $billingAgreement, ?int $acceptedAmount = null, bool $requireAutoPay = false, ?string $acceptedCurrency = null, ?array $autoPayConsent = null)
    {
        $renewalStart = app()->runningInConsole();
        if ($renewalStart && Renewals::retainedRenewalInvoice($invoice)) {
            if ($acceptedAmount === null) Rules::paymentPending(); // Domains owns first dispatch.
            $renewalStart = false;
        }
        $this->commands->paymentRetryReserved = false;
        $customer = Customers::id($invoice->user);
        if (!$customer) {
            throw new DisplayException('Could not find your saved payment details. Add a new payment method.');
        }
        try {
            $data = Rules::checkoutPaymentData($invoice, Money::toMinorUnits($amount, $invoice->currency_code), $customer)
                + ['agreement_id' => $billingAgreement->id, 'renewal_start' => $renewalStart];
            if ($acceptedAmount !== null) {
                $data['accepted_amount'] = $acceptedAmount;
                $data['accepted_currency'] = strtolower($acceptedCurrency ?? $invoice->currency_code);
            }
            if ($requireAutoPay) $data['auto_pay_agreement'] = (int) $billingAgreement->id;
            // Kept with the payment attempt, so every confirmation of it, recovered or not, carries the consent.
            if ($autoPayConsent) $data['auto_pay_consent'] = $autoPayConsent;
            if (!Bundled::gatewayEnabled()) {
                $this->commands->reserveCommand($invoice, $data, paused: true);
                Rules::paymentPending('Payments are paused. We will check this payment when payments resume.');
            }
            [$command, $intent, $outcome] = $this->commands->checkoutIntent($invoice, $data);
            // A Create that asks for 3D Secure (Commands::asksThreeDSecure) is the customer's own payment: confirming with them
            // present turns the bank step into an action the pay page finishes, where off session it would be a decline.
            $params = isset($command->request['create']['payment_method_options']['card']['request_three_d_secure'])
                ? ['return_url' => route('extensions.gateways.ae-stripe.payment-return', ['invoice' => $invoice->id]), 'use_stripe_sdk' => 'true']
                : ['off_session' => 'true'];
            // Only this request's own command: its key claims the one send of the frozen card, quote and consent.
            if ($outcome === null) $this->commands->confirmAttempt($invoice, $intent->id, $params, $command->key, outcome: $outcome);
            if ($outcome === Outcome::Paid) return true;
            if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
            if ($outcome === Outcome::Funds) Rules::paymentPending();
            if ($outcome === Outcome::Action) throw new DisplayException('Your bank needs you to confirm this payment. Pay with the card form to finish it.');
            throw new DisplayException('Your bank declined this card. Try a different card, or contact your bank.');
        } catch (\PDOException | \Illuminate\Database\QueryException $e) {
            // Before reservation there is no durable retry: let core surface that failure.
            // Afterwards even a lost DB connection may follow a landed Stripe confirm.
            if (!$this->commands->paymentRetryReserved) throw $e;
            report($e);
            if (app()->runningInConsole()) return true;
            Rules::paymentPending('We are checking this payment automatically. Refresh the invoice for its status.');
        } catch (PaymentPendingException $e) {
            // Core cron ignores the bool and emails failure for every thrown exception.
            if (app()->runningInConsole()) return true;
            throw $e;
        } catch (DisplayException $e) {
            if (app()->runningInConsole() && $e instanceof PaymentRefusalNotifiedException) return false;
            if (app()->runningInConsole() && isset($command) && PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($command) {
                return (Attempt::find($user, $current)?->key ?? $command->key) === $command->key && in_array(Attempt::schedule($user, $current)?->renewal, ['waiting', 'stopped'], true)
                    && Reviews::invoiceAuditExists($current, 'ae_stripe_payment_refused', ['notice_source' => $command->key]);
            })) return false; // This renewal refusal already has its linked notice; core must not send another.
            throw $e;
        }
    }
}
