<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\BillingPortal;

/**
 * A portal configuration describes the functionality and behavior you embed in a portal session. Related guide: <a href="/customer-management/configure-portal">Configure the customer portal</a>.
 *
 * @property string $id Unique identifier for the object.
 * @property string $object String representing the object's type. Objects of the same type share the same value.
 * @property bool $active Whether the configuration is active and can be used to create portal sessions.
 * @property null|string|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Application $application ID of the Connect Application that created the configuration.
 * @property (object{headline: null|string, privacy_policy_url: null|string, terms_of_service_url: null|string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $business_profile
 * @property int $created Time at which the object was created. Measured in seconds since the Unix epoch.
 * @property null|string $default_return_url The default URL to redirect customers to when they click on the portal's link to return to your website. This can be <a href="https://docs.stripe.com/api/customer_portal/sessions/create#create_portal_session-return_url">overridden</a> when creating the session.
 * @property (object{browser_binding?: (object{enabled: bool}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), customer_update: (object{allowed_updates: string[], enabled: bool}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), invoice_history: (object{enabled: bool}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), payment_method_update: (object{enabled: bool, payment_method_configuration: null|string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), subscription_cancel: (object{cancellation_reason: (object{enabled: bool, feedback_options: null|(string|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Billing\FeedbackOption)[], options: string[]}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), enabled: bool, mode: string, proration_behavior: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), subscription_pause: (object{duration: (object{interval_options: (object{interval: string, interval_count: int}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject)[], type: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), enabled: bool}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), subscription_update: (object{billing_cycle_anchor: null|string, default_allowed_updates: string[], enabled: bool, products?: null|((object{adjustable_quantity: (object{enabled: bool, maximum: null|int, minimum: int}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), prices: string[], product: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject))[], proration_behavior: string, schedule_at_period_end: (object{conditions: (object{type: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject)[]}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), trial_update_behavior: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject)}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $features
 * @property bool $is_default Whether the configuration is the default. If <code>true</code>, this configuration can be managed in the Dashboard and portal sessions will use this configuration unless it is overriden when creating the session.
 * @property bool $livemode If the object exists in live mode, the value is <code>true</code>. Otherwise, the value is <code>false</code>, including for objects in a sandbox.
 * @property (object{enabled: bool, url: null|string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $login_page
 * @property null|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject $metadata Set of <a href="https://docs.stripe.com/api/metadata">key-value pairs</a> that you can attach to an object. This can be useful for storing additional information about the object in a structured format.
 * @property null|string $name The name of the configuration.
 * @property int $updated Time at which the object was last updated. Measured in seconds since the Unix epoch.
 */
class Configuration extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiResource
{
    const OBJECT_NAME = 'billing_portal.configuration';

    use \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiOperations\Update;

    /**
     * Creates a configuration that describes the functionality and behavior of a
     * PortalSession.
     *
     * @param null|array{business_profile?: array{headline?: null|string, privacy_policy_url?: string, terms_of_service_url?: string}, default_return_url?: null|string, expand?: string[], features: array{browser_binding?: array{enabled: bool}, customer_update?: array{allowed_updates?: null|string[], enabled: bool}, invoice_history?: array{enabled: bool}, payment_method_update?: array{enabled: bool, payment_method_configuration?: null|string}, subscription_cancel?: array{cancellation_reason?: array{enabled: bool, feedback_options?: null|string[], options: null|string[]}, enabled: bool, mode?: string, proration_behavior?: string}, subscription_pause?: array{duration?: array{interval_options?: null|array{interval: string, interval_count?: int}[], type: string}, enabled?: bool}, subscription_update?: array{billing_cycle_anchor?: string, default_allowed_updates?: null|string[], enabled: bool, products?: null|array{adjustable_quantity?: array{enabled: bool, maximum?: int, minimum?: int}, prices: string[], product: string}[], proration_behavior?: string, schedule_at_period_end?: array{conditions?: array{type: string}[]}, trial_update_behavior?: string}}, login_page?: array{enabled: bool}, metadata?: array<string, string>, name?: null|string} $params
     * @param null|array|string $options
     *
     * @return Configuration the created resource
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
     * Returns a list of configurations that describe the functionality of the customer
     * portal.
     *
     * @param null|array{active?: bool, ending_before?: string, expand?: string[], is_default?: bool, limit?: int, starting_after?: string} $params
     * @param null|array|string $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Collection<Configuration> of ApiResources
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
     * Retrieves a configuration that describes the functionality of the customer
     * portal.
     *
     * @param array|string $id the ID of the API resource to retrieve, or an options array containing an `id` key
     * @param null|array|string $opts
     *
     * @return Configuration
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
     * Updates a configuration that describes the functionality of the customer portal.
     *
     * @param string $id the ID of the resource to update
     * @param null|array{active?: bool, business_profile?: array{headline?: null|string, privacy_policy_url?: null|string, terms_of_service_url?: null|string}, default_return_url?: null|string, expand?: string[], features?: array{browser_binding?: array{enabled: bool}, customer_update?: array{allowed_updates?: null|string[], enabled?: bool}, invoice_history?: array{enabled: bool}, payment_method_update?: array{enabled: bool, payment_method_configuration?: null|string}, subscription_cancel?: array{cancellation_reason?: array{enabled: bool, feedback_options?: null|string[], options?: null|string[]}, enabled?: bool, mode?: string, proration_behavior?: string}, subscription_pause?: array{duration?: array{interval_options?: null|array{interval: string, interval_count?: int}[], type: string}, enabled?: bool}, subscription_update?: array{billing_cycle_anchor?: string, default_allowed_updates?: null|string[], enabled?: bool, products?: null|array{adjustable_quantity?: array{enabled: bool, maximum?: int, minimum?: int}, prices: string[], product: string}[], proration_behavior?: string, schedule_at_period_end?: array{conditions?: null|array{type: string}[]}, trial_update_behavior?: string}}, login_page?: array{enabled: bool}, metadata?: null|array<string, string>, name?: null|string} $params
     * @param null|array|string $opts
     *
     * @return Configuration the updated resource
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
