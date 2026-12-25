<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Illuminate\Support\Facades\DB;

/** One acceptance per save. Only its result, retirement and notice delivery can change. */
final class Saves
{
    private static function of($user)
    {
        return DB::table('ae_stripe_card_saves')->where('user_id', $user->id);
    }

    public static function find($user, string $source, string $incoming): ?object
    {
        return self::of($user)->where('source', $source)->where('incoming', $incoming)->first();
    }

    public static function reserve($user, string $source, string $incoming, array $consent): object
    {
        if ($save = self::find($user, $source, $incoming)) return $save;
        $row = ['user_id' => $user->id, 'source' => $source, 'incoming' => $incoming,
            'consent_version' => $consent['version'] ?? null, 'consent_staff_id' => $consent['staff_id'] ?? null,
            'accepted_at' => $consent['accepted_at'] ?? time()];
        $id = DB::table('ae_stripe_card_saves')->insertGetId($row);
        return (object) ($row + ['id' => $id, 'kept' => null, 'retired' => false]);
    }

    public static function finish($user, $save, string $kept, ?string $message): void
    {
        abort_unless(self::of($user)->where('id', $save->id)->whereNull('kept')->where('retired', false)
            ->update(compact('kept', 'message')) === 1, 409);
    }

    public static function incoming($user, bool $includeRetired = false): array
    {
        $rows = self::of($user);
        if (!$includeRetired) $rows->where('retired', false);
        return $rows->distinct()->pluck('incoming')->all();
    }

    public static function acceptanceTimes($user, array $ids): array
    {
        return self::of($user)->whereIn('id', $ids)->pluck('accepted_at', 'id')->all();
    }

    public static function redirect($user, string $duplicate, string $kept): void
    {
        self::of($user)->where('kept', $duplicate)->update(compact('kept'));
    }

    public static function retire($user, array $references): void
    {
        foreach (['incoming', 'kept'] as $column) self::of($user)->whereIn($column, $references)->update(['retired' => true]);
    }

    public static function consumeNotice($user, $notice): void
    {
        if ($user && $notice->incoming) self::of($user)->where('source', $notice->intent_id)->where('incoming', $notice->incoming)->update(['notice_consumed' => true]);
    }
}
