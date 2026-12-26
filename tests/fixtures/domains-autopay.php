<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use Paymenter\Extensions\Servers\Domains\Contracts\RenewalAuthority;

// The optional pairing runs these same cases against the published interface. A missing or changed contract must fail.
if ($contract = getenv('PAY_DOMAINS_CONTRACT')) {
    require $contract;
} else {
    interface TestRenewalAuthority
    {
        public function renewalAutoPayContext(int $invoiceId): ?array;
        public function renewalAutoPayStillAllowed(int $invoiceId, array $expected): bool;
    }
    class_alias(TestRenewalAuthority::class, RenewalAuthority::class);
}

class TestDomainsAutoPay implements RenewalAuthority
{
    public static ?array $context = null;
    public static bool $ownerOn = true;
    public static int $checks = 0;
    public static bool $unavailable = false;
    /** Whether the case reads the next try, which takes no locks, rather than charging. */
    public static bool $planned = false;
    public static function bind(bool $bound = true): void
    {
        if ($bound) $GLOBALS['fakeBindings'][RenewalAuthority::class] = self::class;
        else unset($GLOBALS['fakeBindings'][RenewalAuthority::class]);
    }
    public function renewalAutoPayContext(int $invoiceId): ?array
    {
        check(\Illuminate\Support\Facades\DB::transactionLevel() === 0, 'Domains enrollment runs outside payment transactions');
        return self::$ownerOn ? self::$context : null;
    }
    public function renewalAutoPayStillAllowed(int $invoiceId, array $expected): bool
    {
        if (\Illuminate\Support\Facades\DB::transactionLevel() === 0) return false; // As Domains does: it reads only inside a transaction.
        check(self::$planned || \Illuminate\Support\Facades\DB::$userLocked, 'Domains final authority is checked under the existing payment locks');
        ++self::$checks;
        if (self::$unavailable) throw new RuntimeException('Domains authority temporarily unavailable');
        return self::$ownerOn && self::$context !== null && self::$context === $expected;
    }
}
