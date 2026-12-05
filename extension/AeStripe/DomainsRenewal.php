<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Models\Service;
use Illuminate\Support\Facades\DB;

final class DomainsRenewal
{
    private const DOMAINS_RENEWAL_AUTHORIZATION = 'Paymenter\\Extensions\\Servers\\Domains\\Renewal\\AutoPayAuthorization';

    // Keep the persisted identity of existing renewal attempts.
    public const CONTEXT = 'domains';

    public static function staffZone(): mixed
    {
        return config('domains.time_zone') ?: config('app.timezone');
    }

    public static function published(): bool
    {
        return class_exists(self::DOMAINS_RENEWAL_AUTHORIZATION);
    }

    public static function isService(Service $service): bool
    {
        return $service->product?->server?->extension === 'Domains';
    }

    private static function authorization(): ?object
    {
        $class = self::published() ? self::DOMAINS_RENEWAL_AUTHORIZATION
            : 'Paymenter\\Extensions\\Servers\\Domains\\Services\\RenewalAutoPay';
        if (!class_exists($class) || !method_exists($class, 'renewalAutoPayContext')
            || !method_exists($class, 'renewalAutoPayStillAllowed')) return null;
        return app($class);
    }

    /** The Domains locking context is only acquired before entering payment transactions. */
    public static function context($invoice): ?array
    {
        if (DB::transactionLevel() !== 0) return null;
        try { return self::authorization()?->renewalAutoPayContext((int) $invoice->id); }
        catch (\Throwable $e) { report($e); return null; }
    }

    public static function stillAllowed(int $invoiceId, array $expected): ?bool
    {
        return self::authorization()?->renewalAutoPayStillAllowed($invoiceId, $expected);
    }

    /** Calendar fields and the next issue date, if any. */
    public static function calendar(Service $service, array $dates): array
    {
        // Use Domains' calendar, never the hosting cron offset or a watched hosting domain.
        $presenter = \Paymenter\Extensions\Servers\Domains\Services\NativePresenter::class;
        if (!class_exists($presenter) || !app()->bound($presenter)) return [$dates, null];
        $adapter = app($presenter);
        $domain = $adapter->service($service->user, (int) $service->id);
        if (!$domain) return [$dates, null];
        if (isset($domain->renewNow['invoice'])) return [array_replace($dates, ['state' => 'existing_invoice',
            'invoice_url' => $domain->renewNow['invoice']]), null];
        if ($domain->renewal !== 'On') return [array_replace($dates, ['state' => $domain->renewal === 'Off' ? 'not_scheduled' : 'missing']), null];
        // The owner record carries the saved calendar's next issue date. The full summary builds the whole domain
        // card, prices included, and is slow over a long list, so it is read only when the record has no date
        // (a past issue date, or a Domains release without renewalSchedule).
        $issue = $domain->renewalSchedule['issue'] ?? null;
        if (!$issue) {
            $summary = $adapter->domainSummaries($service->user, [(int) $service->id])[$service->id] ?? null;
            $issue = $summary?->renewalIssueAt;
        }
        return [$dates, $issue];
    }
}
