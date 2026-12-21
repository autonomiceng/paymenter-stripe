<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\V2\Core;

/**
 * @phpstan-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 *
 * @psalm-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 */
class ClaimableSandboxService extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AbstractService
{
    /**
     * Create a claimable sandbox with prefilled data. The response includes an
     * onboarding link that lets a user claim the sandbox into a new or existing Stripe
     * account.
     *
     * @param null|array{channel?: string, enable_mcp_access: bool, onboarding_link_details: array{refresh_url: string, return_url?: string}, prefill: array{country: string, email: string, name?: string}} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Core\ClaimableSandbox
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\RateLimitException
     */
    public function create(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('post', '/v2/core/claimable_sandboxes', $params, $opts);
    }

    /**
     * Renew the claimable sandbox onboarding link. This invalidates the existing
     * onboarding link. The endpoint only works on a claimable sandbox with status
     * `unclaimed` or `claimed`.
     *
     * @param string $id
     * @param null|array{onboarding_link_details?: array{refresh_url?: string, return_url?: string}} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Core\ClaimableSandbox
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function renewOnboardingLink(
        $id,
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('post', $this->buildPath('/v2/core/claimable_sandboxes/%s/renew_onboarding_link', $id), $params, $opts);
    }

    /**
     * Retrieves the details of a claimable sandbox that was previously been created.
     * Supply the unique claimable sandbox ID that was returned from your creation
     * request, and Stripe will return the corresponding sandbox information.
     *
     * @param string $id
     * @param null|array{include?: string[]} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\Core\ClaimableSandbox
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function retrieve(
        $id,
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('get', $this->buildPath('/v2/core/claimable_sandboxes/%s', $id), $params, $opts);
    }
}
