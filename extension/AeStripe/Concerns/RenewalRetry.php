<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use App\Exceptions\DisplayException;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\{DomainsRenewal, PaymentPendingException};
use Paymenter\Extensions\Gateways\AeStripe\Payments\Attempt;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Rules;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Renewals;

trait RenewalRetry
{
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
                if (PaymentLock::lockedUserProperty($user, 'ae_stripe_renewal_' . $current->id) || Attempt::find($user, $current)
                    || Attempt::schedule($user, $current)) return null;
                foreach (PaymentLock::lockedTransactions($current->transactions()) as $payment) {
                    if (($payment->gateway->extension ?? null) === 'AeStripe') return null;
                }
                if (!Renewals::renewalAuthority($user, $current, $renewal, $services)) return null;
                $customer = PaymentLock::lockedUserProperty($user, 'stripe_id')?->value;
                if (!$customer) return null;
                $amount = Ledger::paymentBalance($current, $held);
                if ($held) return null;
                $attempt = Attempt::admit($user, $current, $this->newCommand($current, ['customer' => $customer, 'agreement_id' => $agreementId], $amount));
                Attempt::start($user, $current, $renewal);
                $user->properties()->updateOrCreate(['key' => 'ae_stripe_renewal_' . $current->id], ['value' => 'started']);
                return $attempt;
            });
            if ($attempt) {
                // The durable attempt owns recovery, and each refusal sends its own notice.
                try { $this->recoverChargeAttempt($invoice, $attempt, null, $domains); }
                catch (PaymentPendingException | DisplayException) {}
            }
        }
        return PaymentLock::withPaymentLock($invoice, fn ($user, $current) => $this->lockedPaymentOpen($user, $current, includeScheduledRenewal: true));
    }

    /** Reserve the next shared attempt atomically. HTTP confirmation belongs to ordinary recovery. */
    private function advanceRenewalRetry($invoice, array $scan): ?object
    {
        $domains = Renewals::retainedRenewalInvoice($invoice) ? DomainsRenewal::context($invoice) : null;
        $before = $scan['attempt'];
        if ($scan['schedule']->renewal === 'waiting' && ($scan['schedule']->due_at ?? PHP_INT_MAX) <= time()
            && $before?->state !== 'funds' && $before?->step === null && $before?->agreement_id === null
            && !$this->cancelInvoicePayments($invoice, expectedAttemptKey: $before?->key, scan: $scan)) return null;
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
            if ($attempt || $this->lockedPaymentOpen($user, $current)) return null;
            $data = Rules::checkoutPaymentData($current, Ledger::paymentBalance($current),
                $user->properties()->where('key', 'stripe_id')->firstOrFail()->value)
                + ['agreement_id' => $renewal->agreement_id];
            [$next] = $this->reserveCommand($current, $data);
            Attempt::move($current, ['renewal' => 'active', 'retries' => $renewal->retries + 1]);
            return $next;
        });
    }
}
