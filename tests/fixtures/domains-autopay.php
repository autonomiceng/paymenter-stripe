<?php
// Synthetic Domains renewal authority on the pinned published contract; MIT, Copyright (c) 2026 Autonomic Engineering.
use Paymenter\Extensions\Servers\Domains\Contracts\RenewalAuthority;

// The contract is read from the pinned Domains commit, never copied, so a renamed or changed method fails here.
(function () {
    require_once dirname(__DIR__) . '/temporary-root.php';
    $pin = trim(file_get_contents(__DIR__ . '/domains.pin'));
    $source = (string) getenv('DOMAINS_SRC');
    $refusal = "Domains renewal tests need paymenter-domains $pin: set DOMAINS_SRC to a checkout that has it.";
    if ($source === '') throw new RuntimeException($refusal);
    $git = proc_open(['git', '-C', $source, 'show', $pin . ':Domains/Contracts/RenewalAuthority.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $contract = stream_get_contents($pipes[1]);
    $error = trim(stream_get_contents($pipes[2]));
    if (proc_close($git) !== 0) throw new RuntimeException($refusal . ' ' . $error);
    $file = TemporaryRoot::create('ae-domains-contract-') . '/RenewalAuthority.php';
    file_put_contents($file, $contract);
    require $file;
})();

class TestDomainsAutoPay implements RenewalAuthority
{
    public static ?array $context = null;
    public static bool $ownerOn = true;
    public static int $checks = 0;
    public static bool $unavailable = false;
    /** Whether the case reads the next try, which takes no locks, rather than charging. */
    public static bool $planned = false;
    public static array $calendar = [[], null];
    public static function bind(bool $bound = true): void
    {
        if ($bound) $GLOBALS['fakeBindings'][RenewalAuthority::class] = self::class;
        else unset($GLOBALS['fakeBindings'][RenewalAuthority::class]);
    }
    public function calendar(\App\Models\Service $service, array $dates): array
    {
        return [array_replace($dates, self::$calendar[0]), self::$calendar[1]];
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
