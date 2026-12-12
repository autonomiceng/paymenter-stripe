<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use Illuminate\Support\Facades\DB;

/**
 * A request claim: the idempotency key stored before a Stripe request, so a lost answer is replayed rather than repeated,
 * and the time Stripe started keeping that key.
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

    /** Whether Stripe still keeps a key claimed at $created, so sending it again replays the first answer. */
    public static function live(int $created): bool
    {
        return time() - $created < self::WINDOW_SECONDS;
    }

    public static function customer($user): ?array
    {
        $row = DB::table('ae_stripe_customer_claims')->where('user_id', $user->id)->first();
        if (!$row) return null;
        $row->payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        return (array) $row;
    }

    public static function reserveCustomer($user, ?string $previous, array $payload): array
    {
        $key = self::key('customer');
        $payload['metadata']['ae_stripe_customer_claim'] = $key;
        $claim = ['key' => $key, 'created' => time(), 'previous' => $previous];
        DB::table('ae_stripe_customer_claims')->updateOrInsert(['user_id' => $user->id],
            $claim + ['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        return $claim + ['payload' => $payload];
    }

    public static function clearCustomer($user, string $key): void
    {
        DB::table('ae_stripe_customer_claims')->where('user_id', $user->id)->where('key', $key)->delete();
    }

    public static function setup($user): ?object
    {
        return DB::table('ae_stripe_setup_claims')->where('user_id', $user->id)->first();
    }

    public static function reserveSetup($user, string $digest): object
    {
        $claim = ['key' => self::key('setup'), 'created' => time(), 'digest' => $digest, 'intent' => null];
        DB::table('ae_stripe_setup_claims')->updateOrInsert(['user_id' => $user->id], $claim);
        return (object) $claim;
    }

    public static function recordSetup($user, string $key, string $intent): void
    {
        abort_unless(self::setup($user)?->key === $key, 409);
        DB::table('ae_stripe_setup_claims')->where('user_id', $user->id)->where('key', $key)->update(['intent' => $intent]);
    }
}
