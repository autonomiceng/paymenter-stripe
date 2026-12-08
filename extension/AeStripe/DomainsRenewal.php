<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Models\Service;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\RenewalAuthority;

final class DomainsRenewal
{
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

    /** When this process last reported the authority unavailable. Retry scans ask on every pass, so it is reported once an hour. */
    private static int $unavailableReportedAt = 0;

    /** The published authority, or null after reporting that it is missing or broken. Its answers are the only denials. */
    private static function authority(): ?RenewalAuthority
    {
        $cause = null;
        try {
            $authority = app()->bound(RenewalAuthority::class) ? app(RenewalAuthority::class) : null;
            if ($authority instanceof RenewalAuthority) return $authority;
        } catch (\Throwable $e) { $cause = $e; }
        if (time() - self::$unavailableReportedAt >= 3600) {
            self::$unavailableReportedAt = time();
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
