<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

/** Saved-card records on the user (duplicate reservations and removal journals): keys, JSON and scope. */
final class Records
{
    public static function reservationKey(string $reference): string { return 'ae_stripe_duplicate_' . $reference; }
    public static function removalKey(string $reference): string { return 'ae_stripe_removal_' . $reference; }

    public static function value($user, string $key): ?string { return $user->properties()->where('key', $key)->first()?->value; }
    public static function read($user, string $key): mixed { return self::decode(self::value($user, $key)); }
    public static function decode(?string $value): mixed { return json_decode($value ?? 'null', true); }
    public static function encode(array $record): string { return json_encode($record, JSON_THROW_ON_ERROR); }
    public static function write($user, string $key, array $record) { return $user->properties()->updateOrCreate(['key' => $key], ['value' => self::encode($record)]); }

    public static function scoped($record, $customer, $gateway): bool { return ($record['customer'] ?? null) === $customer && ($record['gateway_id'] ?? null) == $gateway->id; }
    public static function reservedFor($reservation, $customer, $gateway): bool { return ($reservation['customer'] ?? null) === $customer && ($reservation['gateway'] ?? null) == $gateway->id; }
    public static function startedBy($journal, $user, $gateway): bool { return ($journal['gateway_id'] ?? null) == $gateway->id && ($journal['user_id'] ?? null) == $user->id; }
}
