<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Models\Service;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Money;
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
     * Classify the locked lines once. A pending domain service is a purchase (registration or transfer).
     * A renewal or paid privacy can have only plain lines. Treat a plain staff invoice or dispute bill the
     * same way to keep a paid registration out of automatic refunds.
     * @return array{paysForDomain: bool, buysDomain: bool}
     */
    public static function paymentFacts($invoice): array
    {
        $services = self::domainServices($invoice);
        $plain = count($invoice->items) && collect($invoice->items)->every(fn ($line) => $line->reference_type === null && $line->reference_id === null);
        return ['paysForDomain' => $plain || $services->isNotEmpty(), 'buysDomain' => $services->containsStrict('status', Service::STATUS_PENDING)];
    }

    /** The domain a service was ordered for, from its checkout. */
    public static function domain(Service $service): ?string
    {
        return trim((string) $service->properties()->where('key', 'domain')->value('value')) ?: null;
    }

    /**
     * The domain whose cancelled order a return of $minor gave back: the invoice's only cancelled domain, when it was all the
     * invoice charged for or the return is exactly the line's share. The share is the credit note Domains puts on the invoice
     * for the line, after any earlier notes, before it returns the money. Null otherwise. Why it was cancelled is not known
     * here: Domains cancels a refused registration, a refused transfer and an order staff closed the same way.
     */
    public static function cancelledOrder($invoice, int $minor, string $currency): ?string
    {
        $cancelled = self::domainServices($invoice)->whereStrict('status', Service::STATUS_CANCELLED)->values();
        if (count($cancelled) !== 1) return null;
        $priced = $invoice->items->filter(fn ($item) => $item->price > 0);
        $line = $priced->first(fn ($item) => $item->reference_type === (new Service)->getMorphClass() && $item->reference_id == $cancelled[0]->id);
        if (!$line) return null;
        $share = $invoice->adjustmentNotes()->where('type', 'credit')->where('status', 'active')->where('description', 'Waived domain line #' . $line->id)->value('amount');
        return $priced->count() === 1 || Money::toMinorUnits($share ?? 0, $currency) === -$minor ? self::domain($cancelled[0]) : null;
    }

    /** Keep line order and repeated references. Two cancelled lines cannot identify a single cancelled order. */
    private static function domainServices($invoice): \Illuminate\Support\Collection
    {
        $ids = collect($invoice->items)->whereStrict('reference_type', (new Service)->getMorphClass())->pluck('reference_id');
        $services = Service::with('product.server')->findMany($ids)->filter(self::isService(...))->keyBy('id');
        return $ids->map(fn ($id) => $services->get($id))->filter();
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
}
