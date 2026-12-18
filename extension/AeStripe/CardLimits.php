<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** Rate limits on the Add card and Pay routes, so a signed-in script cannot test stolen cards through them. */
final class CardLimits
{
    public const NAME = 'ae-stripe-cards';
    // Every card request: adding a card and paying makes about five.
    public const ACCOUNT_REQUESTS_PER_HOUR = 30;
    // Every card request from one network, which may hold a few customers.
    public const IP_REQUESTS_PER_HOUR = 60;
    // Declined or failed cards: a customer fixing a typo fails once or twice, a card tester fails on most cards.
    public const ACCOUNT_FAILURES_PER_HOUR = 5;
    // Failed cards from one network, so a tester cannot reset the count with new accounts.
    public const IP_FAILURES_PER_HOUR = 10;
    private const FAILED = 'ae_stripe_card_failed';

    public static function register(): void
    {
        RateLimiter::for(self::NAME, function (Request $request) {
            $account = 'account:' . $request->user()?->getAuthIdentifier();
            $ip = 'ip:' . $request->ip();
            $failed = fn () => $request->attributes->get(self::FAILED) === true;
            return array_map(fn (Limit $limit) => $limit->response(self::refusal(...)), [
                Limit::perHour(self::ACCOUNT_REQUESTS_PER_HOUR)->by($account),
                Limit::perHour(self::IP_REQUESTS_PER_HOUR)->by($ip),
                Limit::perHour(self::ACCOUNT_FAILURES_PER_HOUR)->by('failed-' . $account)->after($failed),
                Limit::perHour(self::IP_FAILURES_PER_HOUR)->by('failed-' . $ip)->after($failed),
            ]);
        });
    }

    /** Count this request as a failed card attempt. */
    public static function failed(Request $request): void
    {
        $request->attributes->set(self::FAILED, true);
    }

    /**
     * Whether Stripe's error code is a failed bank check rather than a card decline. Stripe reports every failed bank
     * check by webhook, even one run during a server confirm, so the webhooks count these and the routes count declines.
     */
    public static function bankCheck(?string $code): bool
    {
        return in_array($code, ['payment_intent_authentication_failure', 'setup_intent_authentication_failure'], true);
    }

    /**
     * Count a failed bank check on Add card or Pay, which Stripe reports by webhook, against its owner's account. The webhook
     * does not know the customer's network.
     */
    public static function bankCheckFailed(string $userId): void
    {
        // The throttle middleware keys a named limit as md5(limiter name . limit key).
        RateLimiter::hit(md5(self::NAME . 'failed-account:' . $userId), 3600);
    }

    /** A 429 with Retry-After: JSON for the card forms, a notification on the payment methods page for the Add card return. */
    private static function refusal(Request $request, array $headers)
    {
        $minutes = max(1, (int) ceil(($headers['Retry-After'] ?? 60) / 60));
        $message = 'Too many card attempts. Try again in ' . $minutes . ' ' . ($minutes === 1 ? 'minute.' : 'minutes.');
        if ($request->expectsJson()) return response()->json(['message' => $message], 429, $headers);
        return redirect()->route('account.payment-methods')->withHeaders($headers)
            ->with('notification', ['type' => 'danger', 'message' => $message]);
    }
}
