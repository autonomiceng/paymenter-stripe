<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\Payments\Attempt;
use Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException;

use App\Models\Gateway;
use Illuminate\Support\Facades\Cache;

/** The saved-method lock and index: whether a saved method can be bound while it changes. */
final class Index
{
    public const BINDING_RETRY = 'Saved payment methods are being updated. Try again in a moment.';

    public static function savedMethodLock(int $userId)
    {
        $driver = config('cache.stores.' . config('cache.default') . '.driver');
        if (!in_array($driver, ['database', 'redis', 'memcached', 'dynamodb'], true)) {
            throw new SavedMethodRetryException('Payment methods cannot change right now. Open a ticket.');
        }
        return Cache::lock('ae-stripe-save-method-' . $userId, 600);
    }

    public static function savedMethodIndex($user, string $reference, $customer, $gateway): array
    {
        $index = json_decode($user->properties()->where('key', 'ae_stripe_method_' . $reference)->first()?->value ?? 'null', true);
        if (($index['customer'] ?? null) !== $customer || ($index['gateway_id'] ?? null) != $gateway->id) return [];
        if (isset($index['identity']) && (!is_string($index['identity']) || !preg_match('/\A[0-9a-f]{64}\z/', $index['identity']))) unset($index['identity']);
        return $index;
    }

    public static function savedMethodCopiesInUse($user, array $copies): bool
    {
        return Attempt::sending($user, $copies);
    }

    public static function withSavedMethodBindingLock(int $userId, callable $change)
    {
        $lock = self::savedMethodLock($userId);
        if (!$lock->get()) throw new \Paymenter\Extensions\Gateways\AeStripe\SavedMethodBusyException(self::BINDING_RETRY);
        try { return $change(); } finally { $lock->release(); }
    }

    // Call under the user transaction, before changing any binding or consent, and under the shared lock. Settlement turning
    // Auto Pay on binds under the user lock alone, like a charge claim: every holder that moves bindings marks the card here first.
    public static function assertSavedMethodBindable($user, $agreement): void
    {
        $customer = $user->properties()->where('key', 'stripe_id')->first()?->value;
        $gateway = Gateway::where('extension', 'AeStripe')->firstOrFail();
        if (self::savedMethodUnavailable($user, $agreement->external_reference, $customer, $gateway)) throw new SavedMethodRetryException(self::BINDING_RETRY);
    }

    public static function savedMethodUnavailable($user, string $reference, $customer, $gateway): bool
    {
        $reservation = json_decode($user->properties()->where('key', 'ae_stripe_duplicate_' . $reference)->first()?->value ?? 'null', true);
        $index = self::savedMethodIndex($user, $reference, $customer, $gateway);
        return (($reservation['customer'] ?? null) === $customer && ($reservation['gateway'] ?? null) == $gateway->id)
            || ($index['removed'] ?? false) || isset($index['removing']);
    }
}
