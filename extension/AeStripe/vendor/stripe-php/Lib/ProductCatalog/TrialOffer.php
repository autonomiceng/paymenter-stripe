<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ProductCatalog;

/**
 * Trial offers let you define free or paid introductory pricing for a subscription item.
 * A TrialOffer specifies the price to charge during the trial, how many billing intervals
 * the trial lasts, and what price the subscription item transitions to when the trial ends.
 * You attach a TrialOffer to a subscription item
 * using <code>items[current_trial][trial_offer]</code> when creating or updating a subscription.
 *
 * @property string $id Unique identifier for the object.
 * @property string $object String representing the object's type. Objects of the same type share the same value.
 * @property bool $active Whether the trial offer is active. Set to false to archive the trial offer.
 * @property (object{relative?: (object{iterations: int}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), type: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $duration
 * @property (object{transition?: (object{price: string|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Price}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), type: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $end_behavior
 * @property bool $livemode If the object exists in live mode, the value is <code>true</code>. Otherwise, the value is <code>false</code>, including for objects in a sandbox.
 * @property null|string $nickname A brief description of the trial offer, hidden from customers.
 * @property string|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Price $price The price during the trial offer.
 */
class TrialOffer extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiResource
{
    const OBJECT_NAME = 'product_catalog.trial_offer';

    use \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiOperations\Update;

    /**
     * Creates a trial offer.
     *
     * @param null|array{active?: bool, duration: array{relative?: array{iterations: int}, type: string}, end_behavior: array{transition: array{price: string}}, expand?: string[], nickname?: string, price: string} $params
     * @param null|array|string $options
     *
     * @return TrialOffer the created resource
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
     * Returns a list of trial offers.
     *
     * @param null|array{active?: bool, created?: array{gt?: int, gte?: int, lt?: int, lte?: int}|int, ending_before?: string, expand?: string[], limit?: int, prices?: string[], starting_after?: string} $params
     * @param null|array|string $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Collection<TrialOffer> of ApiResources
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
     * Retrieves the trial offer with the given ID.
     *
     * @param array|string $id the ID of the API resource to retrieve, or an options array containing an `id` key
     * @param null|array|string $opts
     *
     * @return TrialOffer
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
     * Updates the specified trial offer by setting the values of the parameters
     * passed. Any parameters not provided are left unchanged.
     *
     * @param string $id the ID of the resource to update
     * @param null|array{active?: bool, expand?: string[]} $params
     * @param null|array|string $opts
     *
     * @return TrialOffer the updated resource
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
}
