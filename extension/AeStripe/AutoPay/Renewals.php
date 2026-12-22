<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, AttemptState, PaymentLock, RenewalState};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Rules;

use App\Models\{BillingAgreement, Invoice, Service, User};

/** Whether a renewal may still charge the Auto Pay card: native and Domains authority, and its retries. */
final class Renewals
{
    // Three retries two days apart let temporary card problems clear within a seven-day renewal window.
    public const RENEWAL_RETRIES = 3;
    public const RENEWAL_RETRY_DAYS = 2;

    /** The delay in the refusal notice's words; a delay it cannot name fails the renewal retry tests. */
    public static function retryDelayWords(): string
    {
        return match (self::RENEWAL_RETRY_DAYS) { 1 => 'one day', 2 => 'two days', 3 => 'three days', 4 => 'four days', 5 => 'five days', 6 => 'six days' };
    }

    public static function retryDue(object $renewal): bool
    {
        return $renewal->state === RenewalState::Waiting && ($renewal->due_at ?? PHP_INT_MAX) <= time();
    }

    /**
     * The day (Y-m-d) the retry job charges this renewal invoice's card again, or null when no try will come or its day
     * has passed. A cancelled or relinked service, Auto-renew off at Domains and a payment made another way all leave the
     * schedule waiting until the job looks, so this asks the job's own authority too. An unknown Domains answer keeps the day.
     */
    public static function retryOn(Invoice $invoice): ?string
    {
        $user = $invoice->user;
        $renewal = $user ? Attempt::schedule($user, $invoice) : null;
        if ($renewal?->state !== RenewalState::Waiting || self::renewalAuthority($user, $invoice, $renewal, lock: false) === false) return null;
        $day = date('Y-m-d', $renewal->due_at);
        return $day < date('Y-m-d', time()) ? null : $day; // Paused payments or a payment hold can keep the job from trying.
    }

    /**
     * After a definite decline of a renewal debit: whether its card is tried again, and when the next try is due. Only a
     * temporary decline retries, while retries remain and the next try falls before the cutoff. The caller still checks
     * Auto Pay authority before it promises the retry.
     */
    public static function nextRetry(object $renewal, object $error, int $now): array
    {
        $due = $now + self::RENEWAL_RETRY_DAYS * 86400;
        $domains = $renewal->authority[DomainsRenewal::CONTEXT] ?? null;
        $retry = in_array($error->code, ['card_declined', 'processing_error'], true)
            && in_array($error->decline, [null, 'generic_decline', 'insufficient_funds', 'issuer_not_available', 'processing_error', 'try_again_later'], true)
            && !in_array($error->advice, ['do_not_try_again', 'confirm_card_data'], true)
            && $renewal->retries < self::RENEWAL_RETRIES
            && ($domains ? $due < $domains['cutoff'] : date('Y-m-d', $due) < $renewal->cutoff);
        return [$retry, $due];
    }

    public static function requireDomainsRenewalAttempt(?object $attempt, ?object $renewal, ?string $key): void
    {
        if ($key !== null && ($attempt?->key !== $key || empty($renewal->authority[DomainsRenewal::CONTEXT])
            || $attempt->state === AttemptState::Retiring)) Rules::paymentPending();
    }

    /** Retained Domains invoices have exactly one line without a native service reference. */
    public static function retainedRenewalInvoice($invoice): bool
    {
        $items = $invoice->items()->get();
        $rows = iterator_to_array($items);
        return count($rows) === 1 && $rows[0]->reference_type === null && $rows[0]->reference_id === null;
    }

    public static function renewalEnrollment(int $agreementId, array $domains): ?object
    {
        if (($domains['agreement_id'] ?? null) !== $agreementId || !is_int($domains['service_id'] ?? null)
            || !is_int($domains['cutoff'] ?? null) || $domains['cutoff'] <= time()) return null;
        return (object) ['state' => RenewalState::Active, 'retries' => 0, 'cutoff' => date('Y-m-d', $domains['cutoff']),
            'agreement_id' => $agreementId, 'authority' => [DomainsRenewal::CONTEXT => $domains]];
    }

    /** Only native scheduled renewals. Account defaults never authorize an existing invoice. */
    public static function nativeRenewal(User $user, $invoice, int $agreementId, array $services): ?object
    {
        $cutoff = $invoice->due_at?->format('Y-m-d');
        if (!$cutoff) return null;
        $overdue = $cutoff <= now()->format('Y-m-d');
        $ids = self::nativeRenewalServices($invoice);
        if (!$ids) return null;
        $renewal = (object) ['state' => RenewalState::Active, 'retries' => $overdue ? self::RENEWAL_RETRIES : 0, 'cutoff' => $cutoff,
            'agreement_id' => $agreementId, 'authority' => ['services' => $ids, 'generation' => Account::autoPayGeneration($user)]];
        if ($overdue) $renewal->authority['overdue_once'] = true; // Native cron still owns one first debit after a missed billing run.
        return self::renewalAuthority($user, $invoice, $renewal, $services) ? $renewal : null;
    }

    public static function nativeRenewalServices($invoice): ?array
    {
        $ids = [];
        foreach ($invoice->items as $item) {
            if ($item->reference_type !== (new Service)->getMorphClass()) return null;
            $ids[] = (int) $item->reference_id;
        }
        sort($ids);
        return $ids ? array_values(array_unique($ids)) : null;
    }

    /**
     * Check consent, calendar and balance. Initial native reservations already hold the order and service locks. Only a
     * page or mail that says when the next try is reads without locks; the debit checks again under them.
     */
    public static function renewalAuthority(User $user, $invoice, object $renewal, ?array $services = null, bool $lock = true): ?bool
    {
        if ($invoice->status !== 'pending') return false;
        if ($domains = $renewal->authority[DomainsRenewal::CONTEXT] ?? null) {
            try {
                if (!is_int($domains['cutoff'] ?? null) || $domains['cutoff'] <= time()) return false;
                $id = $domains['service_id'];
                $services ??= self::services([$id], $lock);
                $service = $services[$id] ?? null;
                if (!$service || $service->user_id != $invoice->user_id
                    || $service->billing_agreement_id != $renewal->agreement_id) return false;
                if (Ledger::paymentBalance($invoice, locked: $lock) <= 0) return false;
                $agreement = self::agreement($renewal, $lock);
                if (!$agreement || $agreement->user_id != $invoice->user_id
                    || ($agreement->gateway->extension ?? null) !== 'AeStripe') return false;
                // Revocation during an in-flight confirm may lose that race; normal refunds apply.
                return DomainsRenewal::stillAllowed((int) $invoice->id, $domains);
            } catch (\PDOException | \Illuminate\Database\QueryException $e) { throw $e; }
            catch (\Throwable $e) { report($e); return null; }
        }
        if (($renewal->authority['generation'] ?? null) !== Account::autoPayGeneration($user)) return false;
        if ((empty($renewal->authority['overdue_once']) && $renewal->cutoff <= now()->format('Y-m-d'))
            || $invoice->due_at?->format('Y-m-d') !== $renewal->cutoff) return false;
        if (self::nativeRenewalServices($invoice) !== $renewal->authority['services']) return false;
        $services ??= self::services($renewal->authority['services'], $lock);
        if (Ledger::paymentBalance($invoice, locked: $lock) <= 0) return false;
        foreach ($renewal->authority['services'] as $id) {
            $service = $services[$id] ?? null;
            if (!$service || $service->user_id != $invoice->user_id || $service->status !== 'active'
                || ($service->plan?->type ?? null) !== 'recurring' || $service->subscription_id
                || $service->cancellation || $service->billing_agreement_id != $renewal->agreement_id
                || $service->expires_at?->format('Y-m-d') !== $renewal->cutoff
                || DomainsRenewal::isService($service)) return false;
        }
        $agreement = self::agreement($renewal, $lock);
        return $agreement && $agreement->user_id == $invoice->user_id && ($agreement->gateway->extension ?? null) === 'AeStripe';
    }

    private static function services(array $ids, bool $lock): array
    {
        if ($lock) return PaymentLock::lockPaymentServices($ids);
        $services = [];
        foreach ($ids as $id) $services[$id] = Service::where('id', $id)->first();
        return $services;
    }

    private static function agreement(object $renewal, bool $lock): ?BillingAgreement
    {
        $query = BillingAgreement::where('id', $renewal->agreement_id);
        return ($lock ? $query->lockForUpdate() : $query)->first();
    }
}
