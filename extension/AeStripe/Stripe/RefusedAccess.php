<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use Illuminate\Support\Facades\Cache;

/**
 * What Stripe refuses this store's key now: every request, or what a restricted key may not do. The same request working
 * again ends it. Each key has its own marks, so a late answer to a replaced key says nothing about the new one. It lives in
 * the cache: after a flush, or a day without a try, the next refusal marks it again.
 */
final class RefusedAccess
{
    private const KEY = 'ae-stripe-refused-access';
    private const WHOLE_KEY = '';

    /** Permissions of a restricted key are per resource, to read it or to write it. */
    public static function resource(string $method, string $url): string
    {
        return strtolower($method) . ' ' . strtok(ltrim($url, '/'), '/?');
    }

    public static function fingerprint(#[\SensitiveParameter] ?string $key): string
    {
        return hash('sha256', (string) $key);
    }

    public static function mark(RequestException $refused): void
    {
        $keys = Cache::get(self::KEY, []);
        $keys[$refused->key][$refused->error->status === 401 ? self::WHOLE_KEY : $refused->request] = true;
        Cache::put(self::KEY, $keys, now()->addDay());
    }

    /** Stripe has done what was asked, perhaps moved money, so a broken cache must not fail it here. */
    public static function worked(string $request, #[\SensitiveParameter] ?string $key): void
    {
        try {
            if (!$keys = Cache::get(self::KEY, [])) return;
            $marks = $keys[$print = self::fingerprint($key)] ?? [];
            $keys[$print] = array_diff_key($marks, [self::WHOLE_KEY => 0, $request => 0]);
            if (count($keys[$print]) !== count($marks)) Cache::put(self::KEY, array_filter($keys), now()->addDay());
        } catch (\Throwable) {}
    }

    /** Staff saved the gateway, perhaps with a new key. */
    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }

    /** Null while nothing is refused, no requests when the whole key is. @return ?list<string> */
    public static function now(): ?array
    {
        if (!$keys = Cache::get(self::KEY, [])) return null;
        $marks = $keys[self::fingerprint(Settings::savedSecretKey())] ?? [];
        return match (true) { !$marks => null, isset($marks[self::WHOLE_KEY]) => [], default => array_keys($marks) };
    }
}
