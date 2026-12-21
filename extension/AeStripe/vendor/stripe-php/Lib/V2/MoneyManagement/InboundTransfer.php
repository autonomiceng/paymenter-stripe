<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\MoneyManagement;

/**
 * An InboundTransfer object, representing a money movement from a
 * user owned PaymentMethod to a FinancialAccount belonging to the same user.
 *
 * @property string $id Unique identifier for the InboundTransfer.
 * @property string $object String representing the object's type. Objects of the same type share the same value of the object field.
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject $amount The amount in specified currency that will land in the FinancialAccount balance.
 * @property string $created Creation time of the InboundTransfer. Represented as a RFC 3339 date &amp; time UTC value in millisecond precision, for example: 2022-09-18T13:22:18.123Z.
 * @property string $description A freeform text field provided by user, containing metadata.
 * @property (object{debited: \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject, payment_method: (object{type: string, us_bank_account?: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject)}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $from A nested object containing information about the origin of the InboundTransfer.
 * @property bool $livemode Has the value <code>true</code> if the object exists in live mode or the value <code>false</code> if the object exists in test mode.
 * @property null|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject $metadata Set of key-value pairs that you can attach to an object. This can be useful for storing additional information about the object in a structured format.
 * @property (object{credited: \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject, financial_account: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $to A nested object containing information about the destination of the InboundTransfer.
 * @property (object{bank_debit_failed?: (object{failure_reason: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), bank_debit_processing?: (object{}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), bank_debit_queued?: (object{}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), bank_debit_returned?: (object{return_reason: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), bank_debit_succeeded?: (object{}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), created: string, effective_at: string, id: string, type: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject)[] $transfer_history A list of history objects, representing changes in the state of the InboundTransfer. The most recent entry's type indicates the current status of the InboundTransfer.
 */
class InboundTransfer extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiResource
{
    const OBJECT_NAME = 'v2.money_management.inbound_transfer';
}
