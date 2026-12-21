<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service;

use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiRequestor;
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\BaseStripeClient;
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeClient;
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions;

/**
 * Abstract base class for all services.
 */
abstract class AbstractService
{
    use SdkNamespaceTrait;

    /**
     * @var \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeClientInterface
     */
    protected $client;

    /**
     * @var \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeStreamingClientInterface
     */
    protected $streamingClient;

    /**
     * Initializes a new instance of the {@link AbstractService} class.
     *
     * @param \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeClientInterface $client
     */
    public function __construct($client)
    {
        $this->client = $client;
        $this->streamingClient = $client;
    }

    /**
     * Gets the client used by this service to send requests.
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeClientInterface
     */
    public function getClient()
    {
        return $this->client;
    }

    /**
     * Gets the client used by this service to send requests.
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeStreamingClientInterface
     */
    public function getStreamingClient()
    {
        return $this->streamingClient;
    }

    /**
     * Translate null values to empty strings for v1 API requests.
     * For v1, we interpret null as a request to unset the field,
     * which corresponds to sending an empty string in the
     * form-encoded body.
     *
     * For v2, null values are preserved as-is so they serialize
     * to JSON null, which is the v2 mechanism for clearing fields.
     *
     * @param null|array $params
     * @param 'v1'|'v2' $apiMode
     */
    private static function formatParams($params, $apiMode)
    {
        if (null === $params) {
            return null;
        }
        if ('v2' === $apiMode) {
            return $params;
        }
        \array_walk_recursive($params, static function (&$value, $key) {
            if (null === $value) {
                $value = '';
            }
        });

        return $params;
    }

    protected function request(
        $method,
        $path,
        #[\SensitiveParameter]
        $params,
        #[\SensitiveParameter]
        $opts,
        $schemas = null
    ) {
        $opts = RequestOptions::protect($opts);
        $params = ApiRequestor::protectOAuthParams($path, $params);
        $apiMode = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Util::getApiMode($path);
        $params = self::formatParams($params, $apiMode);
        if (null !== $schemas && isset($schemas['request_schema'])) {
            $params = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Int64::coerceRequestParams($params, $schemas['request_schema']);
        }

        $client = $this->getClient();
        if (!self::usesInternalClient($client)) {
            return $client->request($method, $path, ApiRequestor::forExternalClientParams($params), RequestOptions::forExternalClient($opts));
        }

        return $this->scoped($client)->request($method, $path, $params, $opts);
    }

    protected function requestStream(
        $method,
        $path,
        $readBodyChunkCallable,
        #[\SensitiveParameter]
        $params,
        #[\SensitiveParameter]
        $opts
    ) {
        $opts = RequestOptions::protect($opts);
        $params = ApiRequestor::protectOAuthParams($path, $params);
        $apiMode = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Util::getApiMode($path);

        $params = self::formatParams($params, $apiMode);
        $client = $this->getStreamingClient();
        if (!self::usesInternalClient($client)) {
            return $client->requestStream($method, $path, $readBodyChunkCallable, ApiRequestor::forExternalClientParams($params), RequestOptions::forExternalClient($opts));
        }

        return $this->scoped($client)->requestStream($method, $path, $readBodyChunkCallable, $params, $opts);
    }

    protected function requestCollection(
        $method,
        $path,
        #[\SensitiveParameter]
        $params,
        #[\SensitiveParameter]
        $opts,
        $schemas = null
    ) {
        $opts = RequestOptions::protect($opts);
        $params = ApiRequestor::protectOAuthParams($path, $params);
        $apiMode = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Util::getApiMode($path);
        $params = self::formatParams($params, $apiMode);
        if (null !== $schemas && isset($schemas['request_schema'])) {
            $params = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Int64::coerceRequestParams($params, $schemas['request_schema']);
        }

        $client = $this->getClient();
        if (!self::usesInternalClient($client)) {
            return $client->requestCollection($method, $path, ApiRequestor::forExternalClientParams($params), RequestOptions::forExternalClient($opts));
        }

        return $this->scoped($client)->requestCollection($method, $path, $params, $opts);
    }

    protected function requestSearchResult(
        $method,
        $path,
        #[\SensitiveParameter]
        $params,
        #[\SensitiveParameter]
        $opts,
        $schemas = null
    ) {
        $opts = RequestOptions::protect($opts);
        $params = ApiRequestor::protectOAuthParams($path, $params);
        $apiMode = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Util::getApiMode($path);
        $params = self::formatParams($params, $apiMode);
        if (null !== $schemas && isset($schemas['request_schema'])) {
            $params = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Int64::coerceRequestParams($params, $schemas['request_schema']);
        }

        $client = $this->getClient();
        if (!self::usesInternalClient($client)) {
            return $client->requestSearchResult($method, $path, ApiRequestor::forExternalClientParams($params), RequestOptions::forExternalClient($opts));
        }

        return $this->scoped($client)->requestSearchResult($method, $path, $params, $opts);
    }

    protected function buildPath($basePath, ...$ids)
    {
        foreach ($ids as $id) {
            if (null === $id || '' === \trim($id)) {
                $msg = 'The resource ID cannot be null or whitespace.';

                throw new \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\InvalidArgumentException($msg);
            }
        }

        return \sprintf($basePath, ...\array_map('\urlencode', $ids));
    }

    /**
     * Returns the client, tagged with the namespace this service was accessed through.
     *
     * @param mixed $client
     */
    private function scoped($client)
    {
        return $client->withSdkNamespace($this->sdkNamespace ?: 'not_applicable');
    }

    private static function usesInternalClient($client): bool
    {
        return \in_array(\get_class($client), [BaseStripeClient::class, StripeClient::class], true);
    }
}
