<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\UnexpectedValueException;
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\HttpClient\ClientInterface;

final class HttpClient implements ClientInterface
{
    public function __construct(private ClientInterface $client) {}

    public function request($method, $url, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        [$body, $status, $responseHeaders] = $this->client->request($method, $url, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
        // The SDK turns this provider header into a PHP warning before inspecting the response.
        foreach ($responseHeaders as $name => $value) {
            if (strcasecmp($name, 'Stripe-Notice') === 0) unset($responseHeaders[$name]);
        }
        if ($status < 200 || $status >= 300) {
            $reply = json_decode($body);
            $error = $reply->error ?? null;
            if (!is_object($error) || (!is_string($error->type ?? null) && !is_string($error->code ?? null)
                && !is_string($error->message ?? null)) || (isset($error->message) && !is_string($error->message))) {
                throw new UnexpectedValueException('Invalid Stripe error response', $status);
            }
            // The SDK passes a missing error message to PHP's exception constructor.
            if (!isset($error->message)) {
                $error->message = '';
                $body = json_encode($reply, JSON_THROW_ON_ERROR);
            }
        }
        return [$body, $status, $responseHeaders];
    }
}
