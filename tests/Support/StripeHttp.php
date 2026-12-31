<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiRequestor;
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiConnectionException;
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\HttpClient\ClientInterface;
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\{CaseInsensitiveArray, Util};

/** Reuses the offline and native response fixtures at the SDK's HTTP client seam. */
final class StripeHttp implements ClientInterface
{
    public function __construct(private Closure $respond) {}

    /** A captured charge for tests that do not issue refunds or disputes. */
    public static function charge(object $intent): array
    {
        return ['id' => $intent->latest_charge->id ?? $intent->latest_charge, 'payment_intent' => $intent->id,
            'customer' => $intent->customer ?? null, 'currency' => $intent->currency, 'amount_captured' => $intent->amount_received,
            'paid' => true, 'disputed' => false, 'amount_refunded' => 0, 'refunded' => false, 'refunds' => ['data' => [], 'has_more' => false]]
            + (is_object($intent->latest_charge) ? (array) $intent->latest_charge : []);
    }

    private static array $charges = [];

    /** Give a short payment fixture its own charge. Explicit charge IDs still use the case's HTTP handler. */
    public static function withCharge(object $intent): object
    {
        if (empty($intent->amount_received) || (property_exists($intent, 'latest_charge')
            && (!is_object($intent->latest_charge) || isset($intent->latest_charge->id)))) return $intent;
        $intent = clone $intent;
        $id = 'ch_fixture' . count(self::$charges);
        $intent->latest_charge = (object) (['id' => $id] + (array) ($intent->latest_charge ?? []));
        $intent->latest_charge = (object) (self::$charges['/v1/charges/' . $id] = self::charge($intent));
        return $intent;
    }

    public static function installNative(): void
    {
        ApiRequestor::setHttpClient(new self(function ($verb, $url, $headers, $params) {
            try {
                $request = Http::withHeaders($headers);
                if ($verb === 'post') {
                    $request->withBody(Util::encodeParameters($params), 'application/x-www-form-urlencoded');
                }
                $reply = $request->send(strtoupper($verb), $url);
            } catch (ConnectionException) {
                throw new ApiConnectionException('Synthetic lost reply');
            }
            return [$reply->body(), $reply->status(), array_map(fn (array $values) => $values[0], $reply->headers())];
        }));
    }

    public function request($method, $url, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        if ($method === 'get' && $charge = self::$charges[parse_url($url, PHP_URL_PATH)] ?? null) {
            return [json_encode($charge, JSON_THROW_ON_ERROR), 200, new CaseInsensitiveArray([])];
        }
        $fields = [];
        foreach ($headers as $header) {
            [$name, $value] = explode(': ', $header, 2);
            $fields[$name] = $value;
        }
        [$body, $status, $headers] = ($this->respond)($method, $url, $fields, $params, $maxNetworkRetries);
        return [$body, $status, new CaseInsensitiveArray($headers)];
    }
}
