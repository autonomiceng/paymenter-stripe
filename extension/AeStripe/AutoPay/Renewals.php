<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

use Paymenter\Extensions\Gateways\AeStripe\{BundledGateway, DomainsRenewal};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, AttemptState, PaymentLock, RenewalState};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Money;
use Paymenter\Extensions\Gateways\AeStripe\Contracts\RenewalCalendar;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Rules;

use App\Models\{BillingAgreement, Invoice, Service, User};
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Whether a renewal may still charge the Auto Pay card: native and Domains authority, and its retries. */
final class Renewals
{
    public const RENEWAL_RETRIES = 3;
    public const RENEWAL_RETRY_DAYS = 2;

    private static function calendar(): ?RenewalCalendar
    {
        return app()->bound(RenewalCalendar::class) ? app(RenewalCalendar::class) : null;
    }

    /** @return array{first_at:int,zone:string,day:string} */
    public static function timing(Invoice $invoice): array
    {
        $zone = self::calendar()?->timeZone($invoice) ?? date_default_timezone_get();
        $day = $invoice->due_at->format('Y-m-d');
        return ['first_at' => self::chargeTime($day, new \DateTimeZone($zone))->getTimestamp(), 'zone' => $zone, 'day' => $day];
    }

    private static function chargeTime(string $day, \DateTimeZone $zone): \DateTimeImmutable
    {
        return new \DateTimeImmutable("$day 09:00", $zone);
    }

    public static function wait(object $renewal, Invoice $invoice, array $timing, int $amount, int $stop): void
    {
        $renewal->state = RenewalState::Waiting;
        $renewal->due_at = $timing['first_at'];
        $renewal->authority += ['timing' => $timing, 'stop_at' => $stop, 'ceiling' => $amount,
            'billed' => Money::toMinorUnits($invoice->total, $invoice->currency_code), 'currency' => $invoice->currency_code];
    }

    public static function firstTry(object $renewal): bool
    {
        return isset($renewal->authority['timing']) && (int) $renewal->due_at === $renewal->authority['timing']['first_at'];
    }

    /** Whether the time to collect a due-date renewal ended before its first charge had an outcome. */
    public static function missedFirstTry(object $renewal): bool
    {
        return self::firstTry($renewal) && $renewal->authority['stop_at'] <= time();
    }

    /** Only advertise a confirmed schedule before the first attempt. */
    public static function firstCharge(Invoice $invoice): ?array
    {
        $user = $invoice->user;
        $renewal = $user ? Attempt::schedule($user, $invoice) : null;
        if ($renewal?->state !== RenewalState::Waiting || !self::firstTry($renewal) || !BundledGateway::takesPayments() || Rules::oneTimeOnly($user)
            || !DB::transaction(fn () => self::renewalAuthority($user, $invoice, $renewal, lock: false))) return null;
        $timing = $renewal->authority['timing'];
        $today = (new \DateTimeImmutable('@'.time()))->setTimezone(new \DateTimeZone($timing['zone']))->format('Y-m-d');
        return $today > $timing['day'] ? null : $timing + ['agreement_id' => (int) $renewal->agreement_id];
    }

    public static function retryDue(object $renewal): bool
    {
        return $renewal->state === RenewalState::Waiting && ($renewal->due_at ?? PHP_INT_MAX) <= time();
    }

    /**
     * When (epoch seconds) the retry job charges this renewal invoice's card again, or null when no try will come, payments
     * are paused, the account is one-time only or its time has passed. A cancelled or relinked service, Auto-renew off at
     * Domains and a payment made another way all leave the schedule waiting until the job looks, so this asks the job's own
     * authority too. An unknown Domains answer keeps the time.
     */
    public static function retryAt(Invoice $invoice): ?int
    {
        $user = $invoice->user;
        $renewal = $user ? Attempt::schedule($user, $invoice) : null;
        if ($renewal?->state !== RenewalState::Waiting || self::firstTry($renewal) || !BundledGateway::takesPayments() || Rules::oneTimeOnly($user)
            || self::retryRefused($user, $invoice, $renewal)) return null;
        return $renewal->due_at > time() ? (int) $renewal->due_at : null; // A payment hold can keep the job from trying.
    }

    /** Whether the job's own authority refuses this waiting retry now. An unknown Domains answer refuses nothing. Read only. */
    public static function retryRefused(User $user, Invoice $invoice, object $renewal): bool
    {
        // Domains answers only inside a transaction, and a page or mail has none open.
        return DB::transaction(fn () => self::renewalAuthority($user, $invoice, $renewal, lock: false)) === false;
    }

    /**
     * After a definite decline of a renewal debit: whether its card is tried again, and when the next try is due. Only a
     * temporary decline retries, while retries remain and the next try falls before the cutoff. The caller still checks
     * Auto Pay authority before it schedules the retry.
     */
    public static function nextRetry(object $renewal, bool $temporary, int $now): array
    {
        // A schedule without a saved spacing keeps its original 48 hours, and a due-date Domains one its single retry.
        $spacing = $renewal->authority['retry_days'] ?? null;
        $due = $now + ($spacing ?? self::RENEWAL_RETRY_DAYS) * 86400;
        $domains = $renewal->authority[DomainsRenewal::CONTEXT] ?? null;
        $stop = $renewal->authority['stop_at'] ?? $domains['cutoff'] ?? null;
        $limit = $spacing === null && isset($domains['timing']) ? 1 : self::RENEWAL_RETRIES;
        $retry = $temporary && $renewal->retries < $limit && ($stop ? $due < $stop : date('Y-m-d', $due) < $renewal->cutoff);
        return [$retry, $due];
    }

    /**
     * The days, first charge included, when a renewal would be tried if every try were refused for a temporary reason.
     * @return list<string> Y-m-d in the first day's own zone
     */
    public static function tryDays(\DateTimeInterface $firstDay, int $cutoff, int $retryDays): array
    {
        $try = self::chargeTime($firstDay->format('Y-m-d'), $firstDay->getTimezone());
        $renewal = (object) ['retries' => 0, 'authority' => ['retry_days' => $retryDays, 'stop_at' => $cutoff]];
        $days = [];
        for ($more = $try->getTimestamp() < $cutoff; $more; ++$renewal->retries) {
            $days[] = $try->format('Y-m-d');
            [$more, $due] = self::nextRetry($renewal, true, $try->getTimestamp());
            $try = $try->setTimestamp($due);
        }
        return $days;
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

    public static function renewalEnrollment(int $agreementId, array $domains, int $retryDays): ?object
    {
        if (($domains['agreement_id'] ?? null) !== $agreementId || !is_int($domains['service_id'] ?? null)
            || !is_int($domains['cutoff'] ?? null) || $domains['cutoff'] <= time()) return null;
        return (object) ['state' => RenewalState::Active, 'retries' => 0, 'cutoff' => date('Y-m-d', $domains['cutoff']),
            'agreement_id' => $agreementId, 'authority' => [DomainsRenewal::CONTEXT => $domains]
                + (isset($domains['timing']) ? ['retry_days' => $retryDays] : [])];
    }

    /** Only native scheduled renewals. Account defaults never authorize an existing invoice. */
    public static function nativeRenewal(User $user, $invoice, int $agreementId, array $services, int $retryDays, int $suspendDays, ?int $scheduleAmount = null): ?object
    {
        $cutoff = $invoice->due_at?->format('Y-m-d');
        if (!$cutoff) return null;
        $calendar = self::calendar();
        // With a billing calendar the due day starts in its zone, not the shop's.
        $dueStart = $calendar ? (new \DateTimeImmutable($cutoff, new \DateTimeZone($calendar->timeZone($invoice))))->getTimestamp() : null;
        $overdue = $scheduleAmount === null && ($dueStart === null ? $cutoff <= now()->format('Y-m-d') : $dueStart <= time());
        $ids = self::nativeRenewalServices($invoice);
        if (!$ids) return null;
        $renewal = (object) ['state' => RenewalState::Active, 'retries' => $overdue ? self::RENEWAL_RETRIES : 0, 'cutoff' => $cutoff,
            'agreement_id' => $agreementId, 'authority' => [
                'services' => $ids, 'generation' => Account::autoPayGeneration($user), 'retry_days' => $retryDays,
            ]];
        $stop = PHP_INT_MAX;
        foreach ($ids as $id) {
            $service = $services[$id] ?? null;
            $end = $service?->expires_at?->format('Y-m-d');
            if (!$end || ($calendar ? $calendar->dueDay($service) : $end) !== $cutoff) return null;
            $renewal->authority['ends'][$id] = $end;
            $stop = min($stop, strtotime("$end +$suspendDays days"));
        }
        if ($scheduleAmount !== null) {
            $timing = self::timing($invoice);
            $days = self::RENEWAL_RETRIES * $retryDays + 1;
            $until = (new \DateTimeImmutable($cutoff, new \DateTimeZone($timing['zone'])))->modify("+$days days");
            self::wait($renewal, $invoice, $timing, $scheduleAmount, min($until->getTimestamp(), $stop));
        } elseif ($dueStart !== null && !$overdue) {
            $renewal->authority['stop_at'] = $dueStart;
        }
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
     * page or mail that says whether and when the next try comes reads without locks; the debit checks again under them.
     */
    public static function renewalAuthority(User $user, $invoice, object $renewal, ?array $services = null, bool $lock = true): ?bool
    {
        if ($invoice->status !== 'pending') return false;
        $stop = $renewal->authority['stop_at'] ?? null;
        if ($stop !== null && $stop <= time()) return false;
        if (isset($renewal->authority['timing']) && ($renewal->authority['timing']['day'] !== $invoice->due_at?->format('Y-m-d')
            || $renewal->authority['currency'] !== $invoice->currency_code)) return false;
        if ($domains = $renewal->authority[DomainsRenewal::CONTEXT] ?? null) {
            try {
                if (!is_int($domains['cutoff'] ?? null) || $domains['cutoff'] <= time()) return false;
                $id = $domains['service_id'];
                $services ??= self::services([$id], $lock);
                $service = $services[$id] ?? null;
                if (!$service || $service->user_id != $invoice->user_id
                    || $service->billing_agreement_id != $renewal->agreement_id) return false;
                if (!self::withinBalance($invoice, $renewal, $lock)) return false;
                if (!self::cardHolds($renewal, $invoice, $lock)) return false;
                // Revocation during an in-flight confirm may lose that race; normal refunds apply.
                return DomainsRenewal::stillAllowed((int) $invoice->id, $domains);
            } catch (\PDOException | \Illuminate\Database\QueryException $e) { throw $e; }
            catch (\Throwable $e) { report($e); return null; }
        }
        if (($renewal->authority['generation'] ?? null) !== Account::autoPayGeneration($user)) return false;
        if (($stop === null && empty($renewal->authority['overdue_once']) && $renewal->cutoff <= now()->format('Y-m-d'))
            || $invoice->due_at?->format('Y-m-d') !== $renewal->cutoff) return false;
        if (self::nativeRenewalServices($invoice) !== $renewal->authority['services']) return false;
        $services ??= self::services($renewal->authority['services'], $lock);
        if (!self::withinBalance($invoice, $renewal, $lock)) return false;
        if (count($services) > 1) (new Collection($services))->load(['plan', 'cancellation', 'product.server']);
        foreach ($renewal->authority['services'] as $id) {
            $service = $services[$id] ?? null;
            if (!$service || $service->user_id != $invoice->user_id || $service->status !== 'active'
                || ($service->plan?->type ?? null) !== 'recurring' || $service->subscription_id
                || $service->cancellation || $service->billing_agreement_id != $renewal->agreement_id
                || $service->expires_at?->format('Y-m-d') !== ($renewal->authority['ends'][$id] ?? $renewal->cutoff)
                || DomainsRenewal::isService($service)) return false;
        }
        return self::cardHolds($renewal, $invoice, $lock);
    }

    private static function withinBalance($invoice, object $renewal, bool $lock): bool
    {
        $amount = Ledger::paymentBalance($invoice, locked: $lock);
        return $amount > 0 && $amount <= ($renewal->authority['ceiling'] ?? PHP_INT_MAX)
            && (!isset($renewal->authority['billed'])
                || Money::toMinorUnits($invoice->total, $invoice->currency_code) <= $renewal->authority['billed']);
    }

    private static function services(array $ids, bool $lock): array
    {
        return $lock ? PaymentLock::lockPaymentServices($ids) : Service::findMany($ids)->keyBy('id')->all();
    }

    /** Whether the renewal's card still belongs to the invoice's owner, on this gateway. */
    private static function cardHolds(object $renewal, $invoice, bool $lock): bool
    {
        $query = BillingAgreement::where('id', $renewal->agreement_id);
        $agreement = ($lock ? $query->lockForUpdate() : $query)->first();
        return $agreement && $agreement->user_id == $invoice->user_id && ($agreement->gateway->extension ?? null) === 'AeStripe';
    }
}
