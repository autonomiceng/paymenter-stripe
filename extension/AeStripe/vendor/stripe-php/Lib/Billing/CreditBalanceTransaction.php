<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Billing;

/**
 * A credit balance transaction is a resource representing a transaction (either a credit or a debit) against an existing credit grant.
 *
 * @property string $id Unique identifier for the object.
 * @property string $object String representing the object's type. Objects of the same type share the same value.
 * @property int $created Time at which the object was created. Measured in seconds since the Unix epoch.
 * @property null|(object{amount: (object{monetary: null|(object{currency: string, value: int}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), type: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), credits_application_invoice_voided: null|(object{invoice: string|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Invoice, invoice_line_item: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), type: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $credit Credit details for this credit balance transaction. Only present if type is <code>credit</code>.
 * @property CreditGrant|string $credit_grant The credit grant associated with this credit balance transaction.
 * @property null|(object{amount: (object{monetary: null|(object{currency: string, value: int}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), type: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), credits_applied: null|(object{invoice: string|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Invoice, invoice_line_item: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), type: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $debit Debit details for this credit balance transaction. Only present if type is <code>debit</code>.
 * @property int $effective_at The effective time of this credit balance transaction.
 * @property bool $livemode If the object exists in live mode, the value is <code>true</code>. Otherwise, the value is <code>false</code>, including for objects in a sandbox.
 * @property null|string|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\TestHelpers\TestClock $test_clock ID of the test clock this credit balance transaction belongs to.
 * @property null|string $type The type of credit balance transaction (credit or debit).
 */
class CreditBalanceTransaction extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiResource
{
    const OBJECT_NAME = 'billing.credit_balance_transaction';

    const TYPE_CREDIT = 'credit';
    const TYPE_DEBIT = 'debit';

    /**
     * Retrieve a list of credit balance transactions.
     *
     * @param null|array{credit_grant?: string, customer?: string, customer_account?: string, ending_before?: string, expand?: string[], limit?: int, starting_after?: string} $params
     * @param null|array|string $opts
     *
     * @return \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Collection<CreditBalanceTransaction> of ApiResources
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
     * Retrieves a credit balance transaction.
     *
     * @param array|string $id the ID of the API resource to retrieve, or an options array containing an `id` key
     * @param null|array|string $opts
     *
     * @return CreditBalanceTransaction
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
}
