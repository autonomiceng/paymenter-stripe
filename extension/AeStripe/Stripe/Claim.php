<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

/**
 * A request claim: the idempotency key stored before a Stripe request, so a lost answer is replayed rather than repeated,
 * and the time Stripe started keeping that key. Claims stored by earlier versions read as they were written.
 */
final class Claim
{
    // Stripe keeps a key for at least 24 hours. A claim stops sending an hour earlier, so a slow send still replays.
    private const WINDOW_SECONDS = 23 * 3600;

    /** A fresh key: the request's prefix and 32 random hex digits. */
    public static function key(string $prefix): string
    {
        return $prefix . '_' . bin2hex(random_bytes(16));
    }

    /** A new claim for $key with the facts it freezes, created now. */
    public static function make(string $key, array $facts = []): array
    {
        return ['key' => $key] + $facts + ['created' => time()];
    }

    /** Whether Stripe still keeps a key claimed at $created, so sending it again replays the first answer. */
    public static function live(int $created): bool
    {
        return time() - $created < self::WINDOW_SECONDS;
    }

    /** The claim stored in a user property, or null. */
    public static function stored($user, string $property): ?array
    {
        $value = $user->properties()->where('key', $property)->first()?->value;
        return $value ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public static function store($user, string $property, array $claim): array
    {
        $user->properties()->updateOrCreate(['key' => $property], ['value' => json_encode($claim, JSON_THROW_ON_ERROR)]);
        return $claim;
    }
}
