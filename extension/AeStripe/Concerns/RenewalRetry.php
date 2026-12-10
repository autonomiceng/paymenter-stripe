<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use App\Exceptions\DisplayException;
use App\Models\{BillingAgreement, Invoice, Service, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\{DomainsRenewal, PaymentPendingException};
use Paymenter\Extensions\Gateways\AeStripe\Payments\Attempt;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account;

trait RenewalRetry
{
    // Three retries 48 hours apart let temporary card problems clear within a seven-day renewal window.
    private const RENEWAL_RETRIES = 3;
    private const RENEWAL_RETRY_SECONDS = 48 * 3600;
    /** First retained renewal payment, called after the issuing transaction commits. */
    public function chargeDomainsRenewal(Invoice $invoice): bool
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        if (Bundled::gatewayEnabled() && $this->retainedRenewalInvoice($invoice)
            && ($domains = DomainsRenewal::context($invoice))) {
            $attempt = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($domains) {
                $agreementId = $domains['agreement_id'] ?? null;
                if (!is_int($agreementId)) return null;
                $renewal = $this->renewalEnrollment($agreementId, $domains);
                if (!$renewal || !$this->retainedRenewalInvoice($current)) return null;
                $services = PaymentLock::lockPaymentServices([$domains['service_id']]);
                if (PaymentLock::lockedUserProperty($user, 'ae_stripe_renewal_' . $current->id) || Attempt::find($user, $current)
                    || Attempt::schedule($user, $current)) return null;
                foreach (PaymentLock::lockedTransactions($current->transactions()) as $payment) {
                    if (($payment->gateway->extension ?? null) === 'AeStripe') return null;
                }
                if (!$this->renewalAuthority($user, $current, $renewal, $services)) return null;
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

    private function requireDomainsRenewalAttempt(?object $attempt, ?object $renewal, ?string $key): void
    {
        if ($key !== null && ($attempt?->key !== $key || empty($renewal->authority[DomainsRenewal::CONTEXT])
            || $attempt->state === 'retiring')) $this->paymentPending();
    }

    /** Retained Domains invoices have exactly one line without a native service reference. */
    private function retainedRenewalInvoice($invoice): bool
    {
        $items = $invoice->items()->get();
        $rows = iterator_to_array($items);
        return count($rows) === 1 && $rows[0]->reference_type === null && $rows[0]->reference_id === null;
    }

    private function renewalEnrollment(int $agreementId, array $domains): ?object
    {
        if (($domains['agreement_id'] ?? null) !== $agreementId || !is_int($domains['service_id'] ?? null)
            || !is_int($domains['cutoff'] ?? null) || $domains['cutoff'] <= time()) return null;
        return (object) ['renewal' => 'active', 'retries' => 0, 'cutoff' => date('Y-m-d', $domains['cutoff']),
            'agreement_id' => $agreementId, 'authority' => [DomainsRenewal::CONTEXT => $domains]];
    }

    /** Only native scheduled renewals. Account defaults never authorize an existing invoice. */
    private function nativeRenewal(User $user, $invoice, int $agreementId, array $services): ?object
    {
        $cutoff = $invoice->due_at?->format('Y-m-d');
        if (!$cutoff) return null;
        $overdue = $cutoff <= now()->format('Y-m-d');
        $ids = $this->nativeRenewalServices($invoice);
        if (!$ids) return null;
        $renewal = (object) ['renewal' => 'active', 'retries' => $overdue ? self::RENEWAL_RETRIES : 0, 'cutoff' => $cutoff,
            'agreement_id' => $agreementId, 'authority' => ['services' => $ids, 'generation' => Account::autoPayGeneration($user, lock: true)]];
        if ($overdue) $renewal->authority['overdue_once'] = true; // Native cron still owns one first debit after a missed billing run.
        return $this->renewalAuthority($user, $invoice, $renewal, $services) ? $renewal : null;
    }

    private function nativeRenewalServices($invoice): ?array
    {
        $ids = [];
        foreach ($invoice->items as $item) {
            if ($item->reference_type !== (new Service)->getMorphClass()) return null;
            $ids[] = (int) $item->reference_id;
        }
        sort($ids);
        return $ids ? array_values(array_unique($ids)) : null;
    }

    /** Check consent, calendar and balance. Initial native reservations already hold the order and service locks. */
    private function renewalAuthority(User $user, $invoice, object $renewal, ?array $services = null): ?bool
    {
        if ($invoice->status !== 'pending') return false;
        if ($domains = $renewal->authority[DomainsRenewal::CONTEXT] ?? null) {
            try {
                if (!is_int($domains['cutoff'] ?? null) || $domains['cutoff'] <= time()) return false;
                $id = $domains['service_id'];
                $services ??= PaymentLock::lockPaymentServices([$id]);
                $service = $services[$id] ?? null;
                if (!$service || $service->user_id != $invoice->user_id
                    || $service->billing_agreement_id != $renewal->agreement_id) return false;
                if (Ledger::paymentBalance($invoice) <= 0) return false;
                $agreement = BillingAgreement::where('id', $renewal->agreement_id)->lockForUpdate()->first();
                if (!$agreement || $agreement->user_id != $invoice->user_id
                    || ($agreement->gateway->extension ?? null) !== 'AeStripe') return false;
                // Revocation during an in-flight confirm may lose that race; normal refunds apply.
                return DomainsRenewal::stillAllowed((int) $invoice->id, $domains);
            } catch (\PDOException | \Illuminate\Database\QueryException $e) { throw $e; }
            catch (\Throwable $e) { report($e); return null; }
        }
        if (($renewal->authority['generation'] ?? null) !== Account::autoPayGeneration($user, lock: true)) return false;
        if ((empty($renewal->authority['overdue_once']) && $renewal->cutoff <= now()->format('Y-m-d'))
            || $invoice->due_at?->format('Y-m-d') !== $renewal->cutoff) return false;
        if ($this->nativeRenewalServices($invoice) !== $renewal->authority['services']) return false;
        $services ??= PaymentLock::lockPaymentServices($renewal->authority['services']);
        if (Ledger::paymentBalance($invoice) <= 0) return false;
        foreach ($renewal->authority['services'] as $id) {
            $service = $services[$id] ?? null;
            if (!$service || $service->user_id != $invoice->user_id || $service->status !== 'active'
                || ($service->plan?->type ?? null) !== 'recurring' || $service->subscription_id
                || $service->cancellation || $service->billing_agreement_id != $renewal->agreement_id
                || $service->expires_at?->format('Y-m-d') !== $renewal->cutoff
                || DomainsRenewal::isService($service)) return false;
        }
        $agreement = BillingAgreement::where('id', $renewal->agreement_id)->lockForUpdate()->first();
        return $agreement && $agreement->user_id == $invoice->user_id && ($agreement->gateway->extension ?? null) === 'AeStripe';
    }

    /** Called for a declined read only: a fresh, definite zero-money failure alone arms a new debit; repeated webhooks cannot move its date. */
    private function renewalRefused($user, $invoice, object $attempt, $intent): void
    {
        $renewal = Attempt::schedule($user, $invoice);
        if ($renewal?->renewal !== 'active') return;
        $error = $intent->last_payment_error ?? null;
        $retryable = in_array($error->code ?? null, ['card_declined', 'processing_error'], true)
            && in_array($error->decline_code ?? null, [null, 'generic_decline', 'insufficient_funds', 'issuer_not_available', 'processing_error', 'try_again_later'], true)
            && !in_array($error->advice_code ?? null, ['do_not_try_again', 'confirm_card_data'], true);
        $next = time() + self::RENEWAL_RETRY_SECONDS;
        $domains = $renewal->authority[DomainsRenewal::CONTEXT] ?? null;
        $willRetry = $retryable && $renewal->retries < self::RENEWAL_RETRIES
            && ($domains ? $next < $domains['cutoff'] : date('Y-m-d', $next) < $renewal->cutoff)
            // Promise a retry only while Auto Pay still covers it; an unknown Domains answer keeps the schedule.
            && $this->renewalAuthority($user, $invoice, $renewal) !== false;
        Attempt::move($invoice, ['renewal' => $willRetry ? 'waiting' : 'stopped', 'due_at' => $next]);
        if ($invoice->status === 'pending' && Ledger::paymentBalance($invoice) > 0) $this->queueRefusalNotice($invoice,
            $this->paymentFailureReason($intent->last_payment_error->code ?? null)
            . ($willRetry ? ' We will try this card again in two days, before the renewal due date. To pay now with another card, open the invoice.'
                . ' Changing your Auto Pay card applies to future renewals and stops these retries.'
                : ' We will not try this card again. Open the invoice to pay it. A new Auto Pay card applies from the next renewal.'),
            $attempt->key);
    }

    /** Reserve the next shared attempt atomically. HTTP confirmation belongs to ordinary recovery. */
    private function advanceRenewalRetry($invoice, array $scan): ?object
    {
        $domains = $this->retainedRenewalInvoice($invoice) ? DomainsRenewal::context($invoice) : null;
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
            if ($renewal->retries >= self::RENEWAL_RETRIES
                || ($frozen ? $frozen['cutoff'] <= time() : !$this->renewalAuthority($user, $current, $renewal))) {
                Attempt::move($current, ['renewal' => 'stopped']);
                return null;
            }
            if ($renewal->due_at > time()) return null;
            // Missing or revoked Domains authority defers this scan without consuming the schedule.
            if ($frozen && ($domains !== $frozen || !$this->renewalAuthority($user, $current, $renewal))) return null;
            // Never replace uncertainty, money in flight, or a newer customer's payment form.
            if ($attempt?->step !== null || $attempt?->agreement_id !== null) return $attempt;
            if ($attempt || $this->lockedPaymentOpen($user, $current)) return null;
            $data = $this->checkoutPaymentData($current, Ledger::paymentBalance($current),
                $user->properties()->where('key', 'stripe_id')->firstOrFail()->value)
                + ['agreement_id' => $renewal->agreement_id];
            [$next] = $this->reserveCommand($current, $data);
            Attempt::move($current, ['renewal' => 'active', 'retries' => $renewal->retries + 1]);
            return $next;
        });
    }
}
