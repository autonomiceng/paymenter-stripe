<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Exceptions\DisplayException;
use App\Models\{Invoice, InvoiceItem};
use Paymenter\Extensions\Gateways\AeStripe\Notices\{Outbox, Staff};
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, RateLimiter};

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
    private const SHOP_FAILURES_PER_HOUR = 30;
    private const SHOP = self::NAME . ':failed-shop';
    private const FAILED = 'ae_stripe_card_failed';

    public static function register(): void
    {
        RateLimiter::for(self::NAME, function (Request $request) {
            $userId = $request->user()->getAuthIdentifier();
            $account = 'account:' . $userId;
            $ip = 'ip:' . $request->ip();
            $failed = fn () => $request->attributes->get(self::FAILED) === true;
            return array_map(fn (Limit $limit) => $limit->response(self::refusal(...)), [
                Limit::perHour(self::ACCOUNT_REQUESTS_PER_HOUR)->by($account),
                Limit::perHour(self::IP_REQUESTS_PER_HOUR)->by($ip),
                Limit::perHour(self::ACCOUNT_FAILURES_PER_HOUR)->by('failed-' . $account)->after(function () use ($failed, $userId) {
                    if (!$failed()) return false;
                    self::shopFailure($userId);
                    return true;
                }),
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
        self::shopFailure($userId);
    }

    /** Partial payments count. Imported paid invoices may have no transactions, so check their line totals too. */
    private static function hasPaid(string $userId): bool
    {
        $lineTotal = InvoiceItem::selectRaw('SUM(quantity * price)')->whereColumn('invoice_id', 'invoices.id');
        return Invoice::where('user_id', $userId)->where(fn ($invoices) => $invoices
            ->where('status', Invoice::STATUS_PAID)->where($lineTotal, '>', 0)
            ->orWhereHas('transactions', fn ($payments) => $payments->where('status', 'succeeded')->where('amount', '>', 0)))->exists();
    }

    private static function shopFailure(string $userId): void
    {
        if (self::hasPaid($userId) || RateLimiter::hit(self::SHOP, 3600) !== self::SHOP_FAILURES_PER_HOUR) return;
        $until = now()->addSeconds(RateLimiter::availableIn(self::SHOP));
        $identity = ['kind' => 'ae_stripe_card_testing', 'source' => (string) $until->getTimestamp()];
        $notice = [
            'title' => 'Card testing suspected',
            'body' => self::SHOP_FAILURES_PER_HOUR . ' card attempts failed in the last hour. Until ' . $until->format('g:i A')
                . ", customers who have never paid can't add a card or pay with a new one.",
        ];
        rescue(fn () => DB::transaction(fn () => Outbox::queuePaymentNotices($identity, Staff::staffPaymentNotices('gateway', $notice))));
    }

    /** When customers who never paid can use a new card again (epoch seconds), or null while they can. */
    public static function pausedUntil(): ?int
    {
        return RateLimiter::tooManyAttempts(self::SHOP, self::SHOP_FAILURES_PER_HOUR) ? now()->addSeconds(RateLimiter::availableIn(self::SHOP))->getTimestamp() : null;
    }

    /** Pause only new cards. Saved cards already passed the bank check, and payments under way can finish. */
    public static function checkNewCard(string $userId, ?Request $request = null)
    {
        if (!RateLimiter::tooManyAttempts(self::SHOP, self::SHOP_FAILURES_PER_HOUR) || self::hasPaid($userId)) return null;
        $retry = RateLimiter::availableIn(self::SHOP);
        // Opening Add card is a component action. Both forms submit by HTTP.
        if (!$request) throw new DisplayException(self::message($retry));
        return self::refusal($request, ['Retry-After' => $retry]);
    }

    private static function message(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));
        return 'Too many card attempts. Try again in ' . $minutes . ' ' . ($minutes === 1 ? 'minute.' : 'minutes.');
    }

    /** A 429 with Retry-After: JSON for the card forms, a notification on the payment methods page for the Add card return. */
    private static function refusal(Request $request, array $headers)
    {
        $message = self::message($headers['Retry-After'] ?? 60);
        if ($request->expectsJson()) return response()->json(['message' => $message], 429, $headers);
        return redirect()->route('account.payment-methods')->withHeaders($headers)
            ->with('notification', ['type' => 'danger', 'message' => $message]);
    }
}
