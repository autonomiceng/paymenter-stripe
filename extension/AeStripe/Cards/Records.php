<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

/** Saved-card records on the user (method indexes, save receipts, duplicate reservations, removal journals): keys, JSON and scope. */
final class Records
{
    public static function methodKey(string $reference): string { return 'ae_stripe_method_' . $reference; }
    public static function receiptKey(string $source, string $incomingId): string { return 'ae_stripe_saved_' . hash('sha256', $source . ':' . $incomingId); }
    public static function reservationKey(string $reference): string { return 'ae_stripe_duplicate_' . $reference; }
    public static function removalKey(string $reference): string { return 'ae_stripe_removal_' . $reference; }

    public static function value($user, string $key): ?string { return $user->properties()->where('key', $key)->first()?->value; }
    public static function read($user, string $key): mixed { return self::decode(self::value($user, $key)); }
    public static function decode(?string $value): mixed { return json_decode($value ?? 'null', true); }
    public static function encode(array $record): string { return json_encode($record, JSON_THROW_ON_ERROR); }
    public static function write($user, string $key, array $record) { return $user->properties()->updateOrCreate(['key' => $key], ['value' => self::encode($record)]); }

    /** Every save receipt of the user, by key, read now. */
    public static function receipts($user): array
    {
        $receipts = [];
        foreach ($user->properties()->where('key', 'like', 'ae_stripe_saved_%')->get() as $property) $receipts[$property->key] = self::decode($property->value);
        return $receipts;
    }

    /** A method index that names this customer and gateway, without an identity of the wrong form; otherwise empty. */
    public static function index(?string $value, $customer, $gateway): array
    {
        $index = self::decode($value);
        if (!self::scoped($index, $customer, $gateway)) return [];
        if (isset($index['identity']) && (!is_string($index['identity']) || !preg_match('/\A[0-9a-f]{64}\z/', $index['identity']))) unset($index['identity']);
        return $index;
    }

    /** Scope: a method index or removal journal, or a reservation, names this customer and gateway; a receipt or journal, this user. */
    public static function scoped($record, $customer, $gateway): bool { return ($record['customer'] ?? null) === $customer && ($record['gateway_id'] ?? null) == $gateway->id; }
    public static function reservedFor($reservation, $customer, $gateway): bool { return ($reservation['customer'] ?? null) === $customer && ($reservation['gateway'] ?? null) == $gateway->id; }
    public static function savedBy($receipt, $user): bool { return ($receipt['consent']['user_id'] ?? null) == $user->id; }
    public static function startedBy($journal, $user, $gateway): bool { return ($journal['gateway_id'] ?? null) == $gateway->id && ($journal['user_id'] ?? null) == $user->id; }
}
