<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Illuminate\Support\Facades\DB;

final class ExtensionLocks
{
    private static ?string $scope = null;
    private static bool $currentReads = false;

    /** Enclosing transactions may already have a repeatable-read snapshot from before the payment lock. */
    public static function currentRead($query)
    {
        return self::$currentReads ? $query->lockForUpdate() : $query;
    }

    private static function holds(string $scope): bool
    {
        return DB::transactionLevel() > 0 && self::$scope === $scope;
    }

    /** Runs $callback under the user's scope: the one lock on a user, held while reading or changing what AE stores for them. */
    public static function user($userId, callable $callback, int $attempts = 1): mixed
    {
        return self::transaction('user:' . $userId, $callback, $attempts);
    }

    public static function holdsUser($userId): bool
    {
        return self::holds('user:' . $userId);
    }

    /** Whether Paymenter's cache is shared by every process, so a cache lock holds across them. */
    public static function sharedCache(): bool
    {
        return in_array(config('cache.stores.' . config('cache.default') . '.driver'), ['database', 'redis', 'memcached', 'dynamodb'], true);
    }

    /** Serialize remote writes through finalization without holding database row locks over HTTP. */
    public static function provider(string $scope, callable $callback): mixed
    {
        if (!self::sharedCache()) {
            throw new \App\Exceptions\DisplayException(str_starts_with($scope, 'gateway:')
                ? 'Stripe needs a shared cache. Set Paymenter to use the database cache, then save again.'
                : 'Stripe changes cannot run right now. Open a ticket.');
        }
        abort_unless(DB::transactionLevel() === 0, 409);
        $lock = \Illuminate\Support\Facades\Cache::lock('ae-stripe-provider-' . $scope, 600);
        try { $lock->block(5); }
        catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            throw new \App\Exceptions\DisplayException('Another Stripe update is in progress. Try again.');
        }
        try { return $callback(); }
        finally { $lock->release(); }
    }

    public static function transaction(string $scope, callable $callback, int $attempts = 1): mixed
    {
        if (DB::transactionLevel() > 0 && self::$scope !== null) {
            if (self::$scope !== $scope) throw new \LogicException('Stripe transactions cannot combine lock scopes.');
            return DB::transaction($callback, $attempts);
        }
        $enclosing = DB::transactionLevel() > 0;
        // Normally autocommit; a core caller may already own a transaction. Never select a missing lock key.
        DB::table('ae_stripe_locks')->insertOrIgnore(['scope' => $scope]);
        // Only the next transaction: do not change a caller's transaction or the session default. Current reads in
        // an owned transaction avoid shared index-gap locks; an enclosing snapshot still needs locking discovery.
        if (!$enclosing && in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        $round = 0;
        return DB::transaction(function () use ($scope, $callback, $enclosing, &$round) {
            ++$round;
            DB::table('ae_stripe_locks')->where('scope', $scope)->lockForUpdate()->firstOrFail();
            $previous = self::$scope;
            $previousReads = self::$currentReads;
            // A deadlock retry starts a new transaction after the one-shot isolation setting has been consumed.
            self::$currentReads = $enclosing || $round > 1;
            self::$scope = $scope;
            try { return $callback(); }
            finally { self::$scope = $previous; self::$currentReads = $previousReads; }
        }, $attempts);
    }
}
