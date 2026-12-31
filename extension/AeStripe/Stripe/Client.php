<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use Paymenter\Extensions\Gateways\AeStripe\Cards\SavedCardCheck;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Refusals;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Disputes;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

/** Stripe API calls with the gateway's verified secret key, and how their objects are read. */
final class Client
{
    public function __construct(private Settings $settings, private Refusals $refusals) {}

    public function request($method, #[\SensitiveParameter] $url, #[\SensitiveParameter] $data = [], #[\SensitiveParameter] ?string $idempotencyKey = null)
    {
        $key = $this->settings->config('stripe_secret_key');
        try {
            $reply = StripeRequest::send($key, $method, $url, $data, $idempotencyKey);
            RefusedAccess::worked(RefusedAccess::resource($method, $url), $key);
            return $reply;
        } catch (RequestException $e) {
            if ($e->error->accessRefused()) $this->refusals->notifyPaymentAccessRefusal($e);
            throw $e;
        }
    }

    /** Every refund or dispute for a payment. A partial history cannot prove that money is available. */
    public function paymentHistory(string $path, string $id, int $incomplete = 409): \Generator
    {
        $cursor = null;
        for ($page = 0; $page < 10; $page++) {
            $list = $this->request('get', $path, array_filter(['payment_intent' => $id, 'limit' => 100, 'starting_after' => $cursor]));
            abort_unless(is_array($list->data ?? null) && is_bool($list->has_more ?? null), $incomplete);
            yield from $list->data;
            if (!$list->has_more) return;
            $next = end($list->data)->id ?? null;
            abort_unless($next && $next !== $cursor, $incomplete); $cursor = $next;
        }
        abort($incomplete);
    }

    /** A success webhook can carry an old copy even when the charge is expanded. Read the charge outside locks. */
    private function capturedCharge(object $intent, array $params = [], bool $expanded = false): ?object
    {
        $id = $intent->latest_charge->id ?? $intent->latest_charge ?? null;
        if (!is_string($id) || !preg_match('/^(ch|py)_[a-zA-Z0-9]+$/D', $id)) return null;
        $charge = $expanded && is_object($intent->latest_charge) ? $intent->latest_charge : $this->request('get', '/charges/' . $id, $params);
        if (($charge->id ?? null) !== $id || ($charge->payment_intent ?? null) !== $intent->id
            || ($charge->currency ?? null) !== $intent->currency || ($charge->amount_captured ?? null) !== $intent->amount_received
            || ($charge->paid ?? null) !== true || !is_bool($charge->disputed ?? null)) return null;
        return $charge;
    }

    /** One read on an ordinary payment. Pending refunds can reserve money even when amount_refunded is zero. */
    public function settlementFunds(object $intent, bool $expanded): array
    {
        $charge = $this->capturedCharge($intent, ['expand' => ['refunds']], $expanded);
        if (!$charge || ($charge->customer ?? null) !== ($intent->customer ?? null)
            || !is_int($charge->amount_refunded ?? null) || !is_bool($charge->refunded ?? null)) return [];
        $list = $charge->refunds ?? null;
        $refunds = $cases = [];
        $refunded = $possible = 0;
        // A truncated list can hide pending refunds even when the total is zero.
        $history = is_array($list->data ?? null) ? $list->data : [];
        $more = $list->has_more ?? null;
        if ($more === true || ($charge->amount_refunded || $charge->refunded) && ($more !== false || !$history)) {
            $history = $this->paymentHistory('/refunds', $intent->id, 503);
        }
        foreach ($history as $refund) {
            if (!self::matchesCharge($refund, $charge) || isset($refunds[$refund->id]) || $refund->amount > $intent->amount_received) return [];
            $refunds[$refund->id] = $refund;
            $status = RefundRead::classify($refund);
            if ($status === RefundRead::Succeeded) $refunded += $refund->amount;
            if (!$status->failed()) $possible += $refund->amount;
        }
        // Stripe can already include pending refunds in the total. Never spend a difference we cannot explain.
        if ($refunded > $charge->amount_refunded || $possible < $charge->amount_refunded || $possible > $intent->amount_received
            || $charge->refunded && $possible !== $intent->amount_received) return [];
        $blocked = $possible === $intent->amount_received;
        if ($charge->disputed) {
            foreach ($this->paymentHistory('/disputes', $intent->id, 503) as $case) {
                if (!self::matchesCharge($case, $charge) || isset($cases[$case->id]) || DisputeRead::refunded($case) && !$possible) return [];
                $status = DisputeRead::classify($case);
                if ($status === DisputeRead::Lost && DisputeRead::kept($case, $intent->currency) === null) return [];
                $cases[$case->id] = $case;
                $blocked = $blocked || in_array($status, [DisputeRead::Open, DisputeRead::Lost], true) || DisputeRead::refunded($case);
            }
            if (!$cases) return [];
        }
        return compact('charge', 'refunds', 'cases', 'refunded', 'blocked');
    }

    private static function matchesCharge(mixed $row, object $charge): bool
    {
        return ($row->charge ?? null) === $charge->id && ($row->payment_intent ?? null) === $charge->payment_intent
            && ($row->currency ?? null) === $charge->currency && is_int($row->amount ?? null) && $row->amount > 0
            && is_string($row->id ?? null) && preg_match('/^[a-zA-Z0-9_]+$/D', $row->id) && is_string($row->status ?? null) && $row->status !== '';
    }

    /** Outside locks. Keep the fresh charge for the normal transaction label. */
    public function readHeldFunds(object $intent): array
    {
        if (!$charge = $this->capturedCharge($intent)) return [];
        $id = $charge->id;
        $refunded = $lost = 0;
        $pending = $disputed = false;
        $refunds = $cases = [];
        foreach ($this->paymentHistory('/refunds', $intent->id) as $refund) {
            $status = RefundRead::classify($refund);
            if ($status->failed()) continue;
            if (($refund->charge ?? null) !== $id || ($refund->payment_intent ?? null) !== $intent->id
                || ($refund->currency ?? null) !== $intent->currency || !is_int($refund->amount ?? null)
                || $refund->amount <= 0 || empty($refund->id) || isset($refunds[$refund->id])) return [];
            $refunds[$refund->id] = $refund->amount;
            if ($status === RefundRead::Succeeded) $refunded += $refund->amount;
            else $pending = true;
        }
        foreach ($this->paymentHistory('/disputes', $intent->id) as $case) {
            if (($case->charge ?? null) !== $id || ($case->payment_intent ?? null) !== $intent->id || empty($case->id)) return [];
            $status = DisputeRead::classify($case);
            $cases[$case->id] = $status->value;
            if (DisputeRead::refunded($case) && !$refunded) $pending = true;
            if (!in_array($status->value, Disputes::CLOSED_WITHOUT_LOSS, true)) $disputed = true;
            if ($status === DisputeRead::Lost) $lost += DisputeRead::kept($case, $intent->currency) ?? 0;
        }
        $disputed = $disputed || $charge->disputed && !$cases;
        $pending = $pending || ($charge->amount_refunded ?? null) !== $refunded || ($charge->refunded ?? false) && !$refunded;
        return compact('charge', 'refunded', 'lost', 'pending', 'disputed', 'refunds', 'cases');
    }

    /** Check the card against its expected customer. An inconclusive request throws. */
    public function readSavedCard(string $reference, ?string $customer): SavedCardCheck
    {
        $method = $this->readSavedMethod($reference);
        return $method ? SavedCardCheck::ofReply($method, $reference, $customer) : SavedCardCheck::Gone;
    }

    /** The method as Stripe returns it, or null when Stripe says it has none. */
    public function readSavedMethod(string $reference): ?object
    {
        try {
            return $this->request('get', '/payment_methods/' . $reference);
        } catch (RequestException $e) {
            if (!$e->error->missing()) throw $e;
            return null;
        }
    }
}
