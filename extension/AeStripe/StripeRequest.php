<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.

namespace Paymenter\Extensions\Gateways\AeStripe;

use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\{ApiRequestor, Stripe, StripeClient};
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\{ApiErrorException, InvalidArgumentException, UnexpectedValueException};
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\HttpClient\CurlClient;
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Util;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{ErrorRead, HttpClient, RefusedAccess, RequestException};

final class StripeRequest
{
    public const API_VERSION = '2026-12-16.endive';

    /** Stripe keeps every version with the same release name compatible, webhook contents included. */
    public static function sameRelease(mixed $version): bool
    {
        return is_string($version) && strrchr($version, '.') === strrchr(self::API_VERSION, '.');
    }

    public static function send(
        #[\SensitiveParameter] ?string $key,
        string $method,
        #[\SensitiveParameter] string $path,
        #[\SensitiveParameter] array $data,
        #[\SensitiveParameter] ?string $idempotencyKey = null,
    ): object {
        self::configureHttp();
        $request = RefusedAccess::resource($method, $path);
        $path = '/v1' . $path;
        if ($method !== 'post' && $data !== []) $path .= '?' . Util::encodeParameters($data);
        $options = $idempotencyKey === null ? [] : ['idempotency_key' => $idempotencyKey];

        try {
            $client = new StripeClient(['api_key' => $key, 'stripe_version' => self::API_VERSION]);
            $reply = $client->rawRequest($method, $path, $method === 'post' ? $data : null, $options, 0);
            $object = json_decode($reply->body);
            if (is_object($object)) return $object;
            $error = ErrorRead::ofReply(null);
        } catch (ApiErrorException $e) {
            $error = ErrorRead::ofReply($e);
        } catch (UnexpectedValueException | InvalidArgumentException) {
            $error = ErrorRead::ofReply(null);
        }

        throw new RequestException($error, $request, RefusedAccess::fingerprint($key));
    }

    private static function configureHttp(): void
    {
        static $configured = false;
        if ($configured) return;

        $http = ApiRequestor::httpClient();
        if ($http instanceof CurlClient) {
            $http->setTimeout(5);
            $http->setConnectTimeout(2);
        }
        ApiRequestor::setHttpClient(new HttpClient($http));
        Stripe::setEnableTelemetry(false);
        $configured = true;
    }
}
