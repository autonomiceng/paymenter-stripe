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
        $fields = [];
        foreach ($headers as $header) {
            [$name, $value] = explode(': ', $header, 2);
            $fields[$name] = $value;
        }
        [$body, $status, $headers] = ($this->respond)($method, $url, $fields, $params, $maxNetworkRetries);
        return [$body, $status, new CaseInsensitiveArray($headers)];
    }
}
