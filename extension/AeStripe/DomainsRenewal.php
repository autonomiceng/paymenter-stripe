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

    public static function isService(Service $service): bool
    {
        return $service->product?->server?->extension === 'Domains';
    }

    private static function authorization(): ?object
    {
        return class_exists(self::DOMAINS_RENEWAL_AUTHORIZATION) ? app(self::DOMAINS_RENEWAL_AUTHORIZATION) : null;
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
        try { return self::authorization()?->calendar($service, $dates) ?? [$dates, null]; }
        catch (\Throwable $e) { report($e); return [$dates, null]; }
    }
}
