<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\{ExtensionLocks, SavedMethodRetryException};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;

use App\Models\{BillingAgreement, User};
use Illuminate\Support\Facades\{Cache, DB};

/** The saved-method lock and index: whether a saved method can be bound while it changes. */
final class Index
{
    public const BINDING_RETRY = 'Saved payment methods are being updated. Try again in a moment.';
    public const CHANGED_RETRY = 'Saved payment methods changed. Try again.';

    public static function savedMethodLock(int $userId)
    {
        if (!ExtensionLocks::sharedCache()) throw new SavedMethodRetryException('Payment methods cannot change right now. Open a ticket.');
        return Cache::lock('ae-stripe-save-method-' . $userId, 600);
    }

    private static function scoped($user, $customer, $gateway)
    {
        return DB::table('ae_stripe_card_methods')->where('user_id', $user->id)->where('customer', $customer)->where('gateway_id', $gateway->id);
    }

    public static function savedMethodIndex($user, string $reference, $customer, $gateway): array
    {
        return (array) self::scoped($user, $customer, $gateway)->where('reference', $reference)->first();
    }

    public static function methods($user, array $references, $customer, $gateway): array
    {
        return array_column([...self::scoped($user, $customer, $gateway)->whereIn('reference', $references)->get()], null, 'reference');
    }

    /** Replace the entire copy under the user lock. A removal keeps only evidence from this same scope. */
    public static function replace($user, string $reference, $customer, $gateway, ?string $identity, ?int $saveId, ?string $removing = null): void
    {
        $prior = $removing === null ? [] : self::savedMethodIndex($user, $reference, $customer, $gateway);
        DB::table('ae_stripe_card_methods')->updateOrInsert(['user_id' => $user->id, 'reference' => $reference], [
            'customer' => $customer, 'gateway_id' => $gateway->id, 'identity' => $identity, 'save_id' => $prior['save_id'] ?? $saveId,
            'missing' => $prior['missing'] ?? false, 'removed' => $prior['removed'] ?? false, 'removing' => $removing,
            'version' => bin2hex(random_bytes(16)),
        ]);
    }

    /** Under the user lock: a card its network changed takes the identity Stripe holds now. A known one keeps its save and marks. The revision is new. */
    public static function identify($user, string $reference, $customer, $gateway, ?string $identity): void
    {
        if (!self::savedMethodIndex($user, $reference, $customer, $gateway)) {
            self::replace($user, $reference, $customer, $gateway, $identity, null);
            return;
        }
        self::scoped($user, $customer, $gateway)->where('reference', $reference)->update(['identity' => $identity, 'version' => bin2hex(random_bytes(16))]);
    }

    /** The old agreement may predate the index. The mark commits with the new Auto Pay choice. */
    public static function markReplacement(User $user, BillingAgreement $old, int $next): void
    {
        $customer = Customers::id($user);
        $gateway = $old->gateway;
        if (!self::savedMethodIndex($user, $old->external_reference, $customer, $gateway)) {
            self::replace($user, $old->external_reference, $customer, $gateway, null, null);
        }
        self::scoped($user, $customer, $gateway)->where('reference', $old->external_reference)->update(['replaced_by' => $next]);
    }

    public static function replacements()
    {
        return DB::table('ae_stripe_card_methods')->whereNotNull('replaced_by');
    }

    /** Under the user lock: a removal that ended early no longer blocks its cards. */
    public static function release($user, string $clicked): void
    {
        DB::table('ae_stripe_card_methods')->where('user_id', $user->id)->where('removing', $clicked)
            ->update(['removing' => null, 'replaced_by' => null, 'version' => bin2hex(random_bytes(16))]);
    }

    public static function removedCount(User $user): int
    {
        return DB::table('ae_stripe_card_methods')->where('user_id', $user->id)->where('removed', true)->count();
    }

    public static function removed($user, string $reference, $customer, $gateway, string $clicked): void
    {
        self::scoped($user, $customer, $gateway)->where('reference', $reference)->where('removing', $clicked)
            ->update(['removing' => null, 'removed' => true, 'version' => bin2hex(random_bytes(16))]);
    }

    /** Saved-card state for other extensions, keyed by agreement id; docs/saved-cards.md names the contract. No Stripe calls. */
    public static function savedCards(User $user, iterable $agreements): array
    {
        $gateway = Settings::gatewayQuery()->first();
        if (!$gateway) return [];
        $references = [];
        foreach ($agreements as $row) {
            if ($row->user_id == $user->id && $row->gateway_id == $gateway->id && !$row->trashed()) $references[$row->id] = $row->external_reference;
        }
        $methods = self::methods($user, array_values($references), Customers::id($user), $gateway);
        $cards = [];
        foreach ($references as $id => $reference) {
            $method = $methods[$reference] ?? null;
            $cards[$id] = ['identity' => $method?->identity, 'usable' => !$method?->missing && !$method?->removed && !isset($method->removing),
                'version' => $method?->version ?? '0'];
        }
        return $cards;
    }

    /** Marks a saved card missing at Stripe while its record still has this version; a later verified save clears it. */
    public static function markSavedCardMissing(User $user, string $reference, string $version): bool
    {
        $gateway = Settings::gatewayQuery()->first();
        $customer = Customers::id($user);
        if (!$gateway || !$customer) return false;
        return self::scoped($user, $customer, $gateway)->where('reference', $reference)->where('version', $version)
            ->whereNotNull('save_id')->where('missing', false)->whereNull('removing')->where('removed', false)
            ->update(['missing' => true, 'version' => bin2hex(random_bytes(16))]) === 1;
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

    public static function reservations($user, array $references): array
    {
        $rows = DB::table('ae_stripe_card_reservations')->where('user_id', $user->id)->whereIn('reference', $references)->get();
        $reservations = [];
        foreach ($rows as $row) $reservations[$row->reference] = (array) $row;
        ksort($reservations);
        return $reservations;
    }

    public static function reservedFor(?array $reservation, $customer, int $gatewayId): bool
    {
        return $reservation && $reservation['customer'] === $customer && $reservation['gateway_id'] == $gatewayId;
    }

    public static function reserve($user, string $reference, string $customer, $gateway, string $kept): void
    {
        DB::table('ae_stripe_card_reservations')->updateOrInsert(['user_id' => $user->id, 'reference' => $reference],
            ['customer' => $customer, 'gateway_id' => $gateway->id, 'kept' => $kept]);
    }

    public static function cancelReservation(array $reservation): void
    {
        DB::table('ae_stripe_card_reservations')->where($reservation)->delete();
    }

    /** Whether a stored debit may still charge its card, under the user lock. A card reserved for a duplicate cleanup still can. */
    public static function chargeable($user, $agreementId, $reference, $customer): bool
    {
        $agreement = BillingAgreement::where('id', $agreementId)->lockForUpdate()->first();
        if (!$agreement || $agreement->user_id != $user->id || ($agreement->gateway->extension ?? null) !== 'AeStripe'
            || $agreement->external_reference !== $reference) return false;
        $index = self::savedMethodIndex($user, $reference, $customer, $agreement->gateway);
        return empty($index['removing']) && empty($index['removed']);
    }

    public static function savedMethodUnavailable($user, string $reference, $customer, $gateway): bool
    {
        return isset(self::unavailableMethods($user, [$reference], $customer, $gateway)[$reference]);
    }

    /** References we cannot bind. A missing copy can still bind, but a cleanup reservation blocks it. */
    public static function unavailableMethods($user, array $references, $customer, $gateway): array
    {
        $reservations = self::reservations($user, $references);
        $methods = self::methods($user, $references, $customer, $gateway);
        $blocked = [];
        foreach ($references as $reference) {
            $method = $methods[$reference] ?? null;
            if (self::reservedFor($reservations[$reference] ?? null, $customer, $gateway->id)
                || $method?->removed || isset($method->removing)) $blocked[$reference] = true;
        }
        return $blocked;
    }
}
