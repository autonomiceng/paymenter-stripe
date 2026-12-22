<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Models\Service;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\RenewalAuthority;

final class DomainsRenewal
{
    // Keep the persisted identity of existing renewal attempts.
    public const CONTEXT = 'domains';

    public static function isService(Service $service): bool
    {
        return $service->product?->server?->extension === 'Domains';
    }

    /**
     * Whether paying the invoice pays for a domain: a line for a Domains service, or no line with a reference, as Domains
     * issues for a renewal or paid privacy. A staff invoice or dispute bill of plain lines reads as one too, on purpose: a
     * wrong yes only leaves a payment out of automatic refunds; a wrong no would refund a paid registration.
     */
    public static function paysForDomain($invoice): bool
    {
        $lines = iterator_to_array($invoice->items()->get());
        $named = array_filter($lines, fn ($line) => $line->reference_type !== null || $line->reference_id !== null);
        return $lines && !$named || self::domainServices($invoice) !== [];
    }

    /**
     * Whether the invoice buys a domain: a line for a Domains service still pending, a registration or transfer. Domains
     * renews through its own unreferenced line, and keeps its services' expiry empty, so core never bills a renewal line.
     */
    public static function buysDomain($invoice): bool
    {
        foreach (self::domainServices($invoice) as $service) if ($service->status === Service::STATUS_PENDING) return true;
        return false;
    }

    /** The domain a service was ordered for, from its checkout. */
    public static function domain(Service $service): ?string
    {
        return trim((string) $service->properties()->where('key', 'domain')->value('value')) ?: null;
    }

    /** The domain whose cancelled order is all this invoice charged for. Null when it charged for anything else. */
    public static function cancelledOrder($invoice): ?string
    {
        $services = self::domainServices($invoice);
        return count($services) === 1 && $services[0]->status === Service::STATUS_CANCELLED
            && $invoice->items->filter(fn ($item) => $item->price > 0)->count() === 1 ? self::domain($services[0]) : null;
    }

    /** @return list<Service> the Domains services the invoice has a line for */
    private static function domainServices($invoice): array
    {
        $services = [];
        foreach ($invoice->items as $item) {
            if ($item->reference_type === (new Service)->getMorphClass()
                && ($service = Service::where('id', $item->reference_id)->first()) && self::isService($service)) $services[] = $service;
        }
        return $services;
    }

    /** Retry scans ask on every scheduler run, each a new process, so a shared cache key reports it once an hour. */
    private const UNAVAILABLE_REPORTED = 'ae-stripe-domains-authority-unavailable';

    /** The published authority, or null after reporting that it is missing or broken. Its answers are the only denials. */
    private static function authority(): ?RenewalAuthority
    {
        $cause = null;
        try {
            $authority = app()->bound(RenewalAuthority::class) ? app(RenewalAuthority::class) : null;
            if ($authority instanceof RenewalAuthority) return $authority;
        } catch (\Throwable $e) { $cause = $e; }
        try { $first = Cache::add(self::UNAVAILABLE_REPORTED, true, 3600); } catch (\Throwable) { $first = true; }
        if ($first) {
            report(new \LogicException('Domain renewals are not charged automatically: the Domains renewal authority is unavailable. '
                . 'Install or restore the Domains release that publishes it; waiting retries resume, other renewals are paid by hand.', 0, $cause));
        }
        return null;
    }

    /** The Domains locking context is only acquired before entering payment transactions. */
    public static function context($invoice): ?array
    {
        if (DB::transactionLevel() !== 0) return null;
        try { return self::authority()?->renewalAutoPayContext((int) $invoice->id); }
        catch (\Throwable $e) { report($e); return null; }
    }

    /** False is a Domains denial; null means the authority is missing or broken and was reported. */
    public static function stillAllowed(int $invoiceId, array $expected): ?bool
    {
        return self::authority()?->renewalAutoPayStillAllowed($invoiceId, $expected);
    }

    /** Calendar fields and the next issue date, if any. */
    public static function calendar(Service $service, array $dates): array
    {
        try { return self::authority()?->calendar($service, $dates) ?? [$dates, null]; }
        catch (\Throwable $e) { report($e); return [$dates, null]; }
    }
}
