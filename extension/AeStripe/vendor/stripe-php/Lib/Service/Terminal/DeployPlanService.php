<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Terminal;

/**
 * @phpstan-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 *
 * @psalm-import-type RequestOptionsArray from \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions
 */
class DeployPlanService extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AbstractService
{
    /**
     * Moving <code>DeployPlan</code> to activated state.
     *
     * @param string $id
     * @param null|array{expand?: string[]} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Terminal\DeployPlan
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function activate(
        $id,
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('post', $this->buildPath('/v1/terminal/deploy_plans/%s/activate', $id), $params, $opts);
    }

    /**
     * Advancing progress <code>DeployPlan</code> object to next rollout stage.
     *
     * @param string $id
     * @param null|array{expand?: string[], target_rollout_percentage: int} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Terminal\DeployPlan
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function advance(
        $id,
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('post', $this->buildPath('/v1/terminal/deploy_plans/%s/advance', $id), $params, $opts);
    }

    /**
     * Returns a list of <code>DeployPlan</code> objects.
     *
     * @param null|array{device_deploy_group?: string, ending_before?: string, expand?: string[], limit?: int, starting_after?: string, status?: string[]} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Collection<\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Terminal\DeployPlan>
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function all(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->requestCollection('get', '/v1/terminal/deploy_plans', $params, $opts);
    }

    /**
     * Creates a new <code>DeployPlan</code> object.
     *
     * @param null|array{description?: string, device_asset_versions_to_install?: string[], device_assets_to_uninstall?: string[], device_deploy_group: string, expand?: string[], mandatory_update_configuration: array{deferred?: array{mandatory_at: int}, immediate?: array{}, never?: array{}, type: string}, name?: string, preferred_device_assets?: array{android_apk: array{default_launch_app?: string}}, rollout_percentages?: int[]} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Terminal\DeployPlan
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function create(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('post', '/v1/terminal/deploy_plans', $params, $opts);
    }

    /**
     * Moving <code>DeployPlan</code> to paused state.
     *
     * @param string $id
     * @param null|array{expand?: string[]} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Terminal\DeployPlan
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function pause(
        $id,
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);

        return $this->request('post', $this->buildPath('/v1/terminal/deploy_plans/%s/pause', $id), $params, $opts);
    }

    /**
     * Retrieve a <code>DeployPlan</code> object.
     *
     * @param string $id
     * @param null|array{expand?: string[]} $params
     * @param null|RequestOptionsArray|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Terminal\DeployPlan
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

        return $this->request('get', $this->buildPath('/v1/terminal/deploy_plans/%s', $id), $params, $opts);
    }
}
