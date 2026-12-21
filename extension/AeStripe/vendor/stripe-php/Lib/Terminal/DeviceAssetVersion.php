<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Terminal;

/**
 * A DeviceAssetVersion defines a unique version of a DeviceAsset.
 *
 * @property string $id Unique identifier for the object.
 * @property string $object String representing the object's type. Objects of the same type share the same value.
 * @property null|(object{app_review: (object{instructions?: string, p2pe_compliance_status: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), version_code: null|int, version_name: null|string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $android_apk
 * @property string[] $compatible_device_types List of compatible device types for this object
 * @property int $created Time at which the object was created. Measured in seconds since the Unix epoch.
 * @property string $device_asset ID of this object's DeviceAsset
 * @property string $file ID of the File containing the APK used to create this DeviceAssetVersion.
 * @property bool $livemode If the object exists in live mode, the value is <code>true</code>. Otherwise, the value is <code>false</code>, including for objects in a sandbox.
 * @property string $status The status of this device asset version.
 * @property string $type The asset type of the File object used when creating this object
 */
class DeviceAssetVersion extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiResource
{
    const OBJECT_NAME = 'terminal.device_asset_version';

    use \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiOperations\Update;

    const STATUS_APPROVED = 'approved';
    const STATUS_ARCHIVED = 'archived';
    const STATUS_AWAITING_REVIEW = 'awaiting_review';
    const STATUS_REJECTED = 'rejected';

    const TYPE_ANDROID_APK = 'android_apk';

    /**
     * Creates a new <code>DeviceAssetVersion</code> object.
     *
     * @param null|array{app_review?: array{instructions?: null|string}, compatible_device_types: string[], device_asset: string, expand?: string[], file: string} $params
     * @param null|array|string $options
     *
     * @return DeviceAssetVersion the created resource
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public static function create(
        $params = null,
        #[\SensitiveParameter]
        $options = null
    ) {
        $options = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($options);
        self::_validateParams($params);
        $url = static::classUrl();

        list($response, $opts) = static::_staticRequest('post', $url, $params, $options);
        $obj = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Util::convertToStripeObject($response->json, $opts);
        $obj->setLastResponse($response);

        return $obj;
    }

    /**
     * Returns a list of <code>DeviceAssetVersion</code> objects.
     *
     * @param null|array{device_asset: string, ending_before?: string, expand?: string[], limit?: int, starting_after?: string} $params
     * @param null|array|string $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Collection<DeviceAssetVersion> of ApiResources
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public static function all(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);
        $url = static::classUrl();

        return static::_requestPage($url, \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Collection::class, $params, $opts);
    }

    /**
     * Retrieve a <code>DeviceAssetVersion</code> object.
     *
     * @param array|string $id the ID of the API resource to retrieve, or an options array containing an `id` key
     * @param null|array|string $opts
     *
     * @return DeviceAssetVersion
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public static function retrieve(
        $id,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::parse($opts);
        $instance = new static($id, $opts);
        $instance->refresh();

        return $instance;
    }

    /**
     * Update a <code>DeviceAssetVersion</code> object.
     *
     * @param string $id the ID of the resource to update
     * @param null|array{app_review?: array{instructions?: null|string}, expand?: string[]} $params
     * @param null|array|string $opts
     *
     * @return DeviceAssetVersion the updated resource
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public static function update(
        $id,
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);
        self::_validateParams($params);
        $url = static::resourceUrl($id);

        list($response, $opts) = static::_staticRequest('post', $url, $params, $opts);
        $obj = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Util::convertToStripeObject($response->json, $opts);
        $obj->setLastResponse($response);

        return $obj;
    }

    /**
     * @param null|array $params
     * @param null|array|string $opts
     *
     * @return DeviceAssetVersion the archived device asset version
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function archive(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);
        $url = $this->instanceUrl() . '/archive';
        list($response, $opts) = $this->_request('post', $url, $params, $opts);
        $this->refreshFrom($response, $opts);

        return $this;
    }

    /**
     * @param null|array $params
     * @param null|array|string $opts
     *
     * @return DeviceAssetVersion the unarchived device asset version
     *
     * @throws \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiErrorException if the request fails
     */
    public function unarchive(
        $params = null,
        #[\SensitiveParameter]
        $opts = null
    ) {
        $opts = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\RequestOptions::protect($opts);
        $url = $this->instanceUrl() . '/unarchive';
        list($response, $opts) = $this->_request('post', $url, $params, $opts);
        $this->refreshFrom($response, $opts);

        return $this;
    }
}
