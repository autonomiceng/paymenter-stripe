<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\Payments\Attempt;
use Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/** The saved-method lock and index: whether a saved method can be bound while it changes. */
final class Index
{
    public const BINDING_RETRY = 'Saved payment methods are being updated. Try again in a moment.';
    public const CHANGED_RETRY = 'Saved payment methods changed. Try again.';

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
        return self::scopedIndex(self::indexValue($user, $reference), $customer, $gateway);
    }

    /** Saved-card state for other extensions, keyed by agreement id; docs/saved-cards.md names the contract. No Stripe calls. */
    public static function savedCards(User $user, iterable $agreements): array
    {
        $gateway = Settings::gatewayQuery()->first();
        $customer = Customers::id($user);
        $cards = [];
        foreach ($agreements as $agreement) {
            if (!$gateway || $agreement->user_id != $user->id || $agreement->gateway_id != $gateway->id || $agreement->trashed()) continue;
            $value = self::indexValue($user, $agreement->external_reference);
            $index = $customer ? self::scopedIndex($value, $customer, $gateway) : [];
            $cards[$agreement->id] = ['identity' => $index['identity'] ?? null, 'usable' => self::saved($index), 'version' => hash('sha256', (string) $value)];
        }
        return $cards;
    }

    /** Marks a saved card missing at Stripe while its record still has this version; a later verified save clears it. */
    public static function markSavedCardMissing(User $user, string $reference, string $version): bool
    {
        $value = self::indexValue($user, $reference);
        $gateway = Settings::gatewayQuery()->first();
        $customer = Customers::id($user);
        if ($value === null || !$gateway || !$customer || !hash_equals(hash('sha256', $value), $version)) return false;
        $index = self::scopedIndex($value, $customer, $gateway);
        if (!$index || !self::saved($index)) return false;
        // A concurrent write changes the value and wins.
        $record = json_decode($value, true);
        $record['missing'] = true;
        return $user->properties()->where('key', 'ae_stripe_method_' . $reference)->where('value', $value)
            ->update(['value' => json_encode($record, JSON_THROW_ON_ERROR)]) === 1;
    }

    private static function indexValue($user, string $reference): ?string
    {
        return $user->properties()->where('key', 'ae_stripe_method_' . $reference)->first()?->value;
    }

    private static function scopedIndex(?string $value, $customer, $gateway): array
    {
        $index = json_decode($value ?? 'null', true);
        if (($index['customer'] ?? null) !== $customer || ($index['gateway_id'] ?? null) != $gateway->id) return [];
        if (isset($index['identity']) && (!is_string($index['identity']) || !preg_match('/\A[0-9a-f]{64}\z/', $index['identity']))) unset($index['identity']);
        return $index;
    }

    private static function saved(array $index): bool
    {
        return !($index['removed'] ?? false) && !isset($index['removing']) && !($index['missing'] ?? false);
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
        $customer = Customers::id($user);
        $gateway = Settings::gatewayQuery()->firstOrFail();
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
