<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use App\Exceptions\DisplayException;
use App\Models\{BillingAgreement, Invoice, Service};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException;

trait RenewalRetry
{
    // Three retries 48 hours apart let temporary card problems clear within a seven-day renewal window.
    private const RENEWAL_RETRIES = 3;
    private const RENEWAL_RETRY_SECONDS = 48 * 3600;
    private const DOMAINS_RENEWAL_AUTHORIZATION = 'Paymenter\\Extensions\\Servers\\Domains\\Renewal\\AutoPayAuthorization';

    /** First retained renewal payment, called after the issuing transaction commits. */
    public function chargeDomainsRenewal(Invoice $invoice): bool
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        if (class_exists(self::DOMAINS_RENEWAL_AUTHORIZATION) && $this->gatewayEnabled() && $this->retainedRenewalInvoice($invoice)
            && ($domains = $this->domainsRenewalContext($invoice))) {
            $attempt = $this->withPaymentLock($invoice, function ($user, $current) use ($domains) {
                $agreementId = $domains['agreement_id'] ?? null;
                if (!is_int($agreementId)) return null;
                $renewal = $this->renewalEnrollment($current, $agreementId, $domains, null);
                if (!$renewal || !$this->retainedRenewalInvoice($current)) return null;
                $services = $this->lockPaymentServices([$domains['service_id']]);
                if ($this->lockedUserProperty($user, 'ae_stripe_renewal_' . $current->id) || $this->readPaymentAttempt($user, $current)) return null;
                foreach ($this->lockedTransactions($current->transactions()) as $payment) {
                    if (($payment->gateway->extension ?? null) === 'AeStripe') return null;
                }
                if (!$this->renewalAuthority($current, $renewal, $services)) return null;
                $customer = $this->lockedUserProperty($user, 'stripe_id')?->value;
                if (!$customer) return null;
                $amount = $this->paymentBalance($current);
                $attempt = $this->newPaymentAttempt($current, ['customer' => $customer], $amount) + [
                    'renewal' => $renewal, 'automatic_renewal' => true, 'agreement_id' => $agreementId,
                    'agreement_pending' => true, 'retry' => true,
                ];
                $this->writePaymentAttempt($user, $current, $attempt);
                $user->properties()->updateOrCreate(['key' => 'ae_stripe_renewal_' . $current->id], ['value' => 'started']);
                return $attempt;
            });
            if ($attempt) {
                try { $this->recoverChargeAttempt($invoice, $attempt); }
                catch (PaymentPendingException) { /* The durable attempt owns recovery. */ }
                catch (DisplayException $e) { $this->notifyRecoveryRefusal($invoice, $e->getMessage(), $attempt); }
            }
        }
        return $this->withPaymentLock($invoice, fn ($user, $current) => $this->lockedPaymentOpen($user, $current, includeScheduledRenewal: true));
    }

    private function requireDomainsRenewalAttempt(?array $attempt, ?string $key): void
    {
        if ($key !== null && (($attempt['key'] ?? null) !== $key || empty($attempt['renewal']['domains'])
            || !empty($attempt['retire']))) $this->paymentPending();
    }

    /** Retained Domains invoices have exactly one line without a native service reference. */
    private function retainedRenewalInvoice($invoice): bool
    {
        $items = $invoice->items()->get();
        $rows = iterator_to_array($items);
        return count($rows) === 1 && $rows[0]->reference_type === null && $rows[0]->reference_id === null;
    }

    private function domainsAutoPay(): ?object
    {
        $class = class_exists(self::DOMAINS_RENEWAL_AUTHORIZATION) ? self::DOMAINS_RENEWAL_AUTHORIZATION
            : 'Paymenter\\Extensions\\Servers\\Domains\\Services\\RenewalAutoPay';
        if (!class_exists($class) || !method_exists($class, 'renewalAutoPayContext')
            || !method_exists($class, 'renewalAutoPayStillAllowed')) return null;
        return app($class);
    }

    /** The Domains locking context is only acquired before entering payment transactions. */
    private function domainsRenewalContext($invoice): ?array
    {
        if (DB::transactionLevel() !== 0) return null;
        try { return $this->domainsAutoPay()?->renewalAutoPayContext((int) $invoice->id); }
        catch (\Throwable $e) { report($e); return null; }
    }

    private function renewalEnrollment($invoice, int $agreementId, ?array $domains, ?array $services): ?array
    {
        if ($services !== null) return $this->nativeRenewal($invoice, $agreementId, $services);
        if (!$domains || ($domains['agreement_id'] ?? null) !== $agreementId || !is_int($domains['service_id'] ?? null)
            || !is_int($domains['cutoff'] ?? null) || $domains['cutoff'] <= time()) return null;
        return ['domains' => $domains, 'agreement_id' => $agreementId, 'cutoff' => date('Y-m-d', $domains['cutoff']),
            'retries' => 0, 'state' => 'active'];
    }

    /** Only native scheduled renewals. Account defaults never authorize an existing invoice. */
    private function nativeRenewal($invoice, int $agreementId, array $services): ?array
    {
        $cutoff = $invoice->due_at?->format('Y-m-d');
        if (!$cutoff) return null;
        $overdue = $cutoff <= now()->format('Y-m-d');
        $ids = $this->nativeRenewalServices($invoice);
        if (!$ids) return null;
        $renewal = ['services' => $ids, 'agreement_id' => $agreementId,
            'cutoff' => $cutoff, 'retries' => $overdue ? self::RENEWAL_RETRIES : 0, 'state' => 'active'];
        if ($overdue) $renewal['overdue_once'] = true; // Native cron still owns one first debit after a missed billing run.
        return $this->renewalAuthority($invoice, $renewal, $services) ? $renewal : null;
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
    private function renewalAuthority($invoice, array $renewal, ?array $services = null): ?bool
    {
        if ($invoice->status !== 'pending') return false;
        if (isset($renewal['domains'])) {
            try {
                if (!is_int($renewal['domains']['cutoff'] ?? null) || $renewal['domains']['cutoff'] <= time()) return false;
                $id = $renewal['domains']['service_id'];
                $services ??= $this->lockPaymentServices([$id]);
                $service = $services[$id] ?? null;
                if (!$service || $service->user_id != $invoice->user_id
                    || $service->billing_agreement_id != $renewal['agreement_id']) return false;
                if ($this->paymentBalance($invoice) <= 0) return false;
                $agreement = BillingAgreement::where('id', $renewal['agreement_id'])->lockForUpdate()->first();
                if (!$agreement || $agreement->user_id != $invoice->user_id
                    || ($agreement->gateway->extension ?? null) !== 'AeStripe') return false;
                // Revocation during an in-flight confirm may lose that race; normal refunds apply.
                return $this->domainsAutoPay()?->renewalAutoPayStillAllowed((int) $invoice->id, $renewal['domains']);
            } catch (\PDOException | \Illuminate\Database\QueryException $e) { throw $e; }
            catch (\Throwable $e) { report($e); return null; }
        }
        if ((empty($renewal['overdue_once']) && $renewal['cutoff'] <= now()->format('Y-m-d'))
            || $invoice->due_at?->format('Y-m-d') !== $renewal['cutoff']) return false;
        if ($this->nativeRenewalServices($invoice) !== $renewal['services']) return false;
        $services ??= $this->lockPaymentServices($renewal['services']);
        if ($this->paymentBalance($invoice) <= 0) return false;
        foreach ($renewal['services'] as $id) {
            $service = $services[$id] ?? null;
            if (!$service || $service->user_id != $invoice->user_id || $service->status !== 'active'
                || ($service->plan?->type ?? null) !== 'recurring' || $service->subscription_id
                || $service->cancellation || $service->billing_agreement_id != $renewal['agreement_id']
                || $service->expires_at?->format('Y-m-d') !== $renewal['cutoff']
                || $service->product?->server?->extension === 'Domains') return false;
        }
        $agreement = BillingAgreement::where('id', $renewal['agreement_id'])->lockForUpdate()->first();
        return $agreement && $agreement->user_id == $invoice->user_id && ($agreement->gateway->extension ?? null) === 'AeStripe';
    }

    /** A fresh, definite zero-money failure alone arms a new debit; repeated webhooks cannot move its date. */
    private function renewalRefused($invoice, array $attempt, $intent): array
    {
        if (($attempt['renewal']['state'] ?? null) !== 'active' || $intent->status !== 'requires_payment_method'
            || ($intent->amount_received ?? null) !== 0) return $attempt;
        $error = $intent->last_payment_error ?? null;
        $retryable = in_array($error->code ?? null, ['card_declined', 'processing_error'], true)
            && in_array($error->decline_code ?? null, [null, 'generic_decline', 'insufficient_funds', 'issuer_not_available', 'processing_error', 'try_again_later'], true)
            && !in_array($error->advice_code ?? null, ['do_not_try_again', 'confirm_card_data'], true);
        $attempt['renewal']['next_at'] = time() + self::RENEWAL_RETRY_SECONDS;
        $willRetry = $retryable && $attempt['renewal']['retries'] < self::RENEWAL_RETRIES
            && (isset($attempt['renewal']['domains'])
                ? $attempt['renewal']['next_at'] < $attempt['renewal']['domains']['cutoff']
                : date('Y-m-d', $attempt['renewal']['next_at']) < $attempt['renewal']['cutoff']);
        $attempt['renewal']['state'] = $willRetry ? 'waiting' : 'stopped';
        $attempt['failure_reason'] = $this->paymentFailureReason($intent->last_payment_error->code ?? null)
            . ' Open the invoice to pay now, or change the Auto Pay card in Payment methods.'
            . ($willRetry
                ? ' We may retry in two days, before the renewal due date.' : ' Automatic retries have stopped.');
        $attempt['failure_notified'] = false;
        DB::afterCommit(fn () => $this->notifyRecoveryRefusal($invoice, $attempt['failure_reason'],
            array_replace($attempt, ['confirmation' => null]), storedRefusal: true));
        return $attempt;
    }

    private function stopRenewal(array $renewal): array
    {
        $renewal['state'] = 'stopped';
        unset($renewal['retry_due']);
        return $renewal;
    }

    /** Reserve the next shared attempt atomically. HTTP confirmation belongs to ordinary recovery. */
    private function advanceRenewalRetry($invoice, array $scan): ?array
    {
        $domains = $this->retainedRenewalInvoice($invoice) ? $this->domainsRenewalContext($invoice) : null;
        $before = $scan['attempt'];
        if (($before['renewal']['state'] ?? null) === 'waiting' && ($before['renewal']['next_at'] ?? PHP_INT_MAX) <= time()
            && empty($before['funds_pending']) && empty($before['confirmation']) && empty($before['agreement_id'])
            && !$this->cancelInvoicePayments($invoice, expectedAttemptKey: $before['key'], scan: $scan)) return null;
        return $this->withPaymentLock($invoice, function ($user, $current) use ($domains, $before) {
            $attempt = $this->readPaymentAttempt($user, $current);
            if (($attempt['key'] ?? null) !== $before['key'] || ($attempt['scanned_at'] ?? null) !== $before['scanned_at']) return null;
            $renewal = $attempt['renewal'] ?? null;
            if (!$renewal || $renewal['state'] === 'active') return null;
            if (!empty($attempt['funds_pending']) || ($attempt['state'] ?? null) === 'reconcile') return $attempt;
            if ($renewal['state'] === 'stopped') return null;
            if ($renewal['retries'] >= self::RENEWAL_RETRIES
                || (isset($renewal['domains']) ? $renewal['domains']['cutoff'] <= time()
                    : !$this->renewalAuthority($current, $renewal))) {
                $attempt['renewal']['state'] = 'stopped';
                $this->writePaymentAttempt($user, $current, $attempt);
                return null;
            }
            if ($renewal['next_at'] > time()) return null;
            // Missing or revoked Domains authority defers this scan without consuming the schedule.
            if (isset($renewal['domains']) && ($domains !== $renewal['domains']
                || !$this->renewalAuthority($current, $renewal))) return null;
            // Never replace uncertainty, money in flight, or a newer customer's payment form.
            if (!empty($attempt['confirmation']) || !empty($attempt['agreement_id'])) return $attempt;
            if (empty($attempt['renewal_only']) || $this->lockedPaymentOpen($user, $current)) return null;
            $user->properties()->where('key', 'ae_stripe_checkout_' . $current->id)->delete();
            $data = $this->checkoutPaymentData($current, $this->paymentBalance($current),
                $user->properties()->where('key', 'stripe_id')->firstOrFail()->value)
                + ['agreement_id' => $renewal['agreement_id']];
            $next = $this->reservePaymentAttempt($current, $data);
            $next['automatic_renewal'] = true;
            $next['renewal'] = array_replace($renewal, ['state' => 'active', 'retry_due' => true]);
            $this->writePaymentAttempt($user, $current, $next);
            return $next;
        });
    }
}
