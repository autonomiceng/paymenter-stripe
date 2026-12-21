<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\V2\MoneyManagement;

/**
 * PayoutIntent represents an intent to send funds from a Financial Account to a payout method.
 *
 * @property string $id Unique identifier for the PayoutIntent.
 * @property string $object String representing the object's type. Objects of the same type share the same value of the object field.
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject $amount The monetary amount to be sent.
 * @property string $confirmation_method Controls whether the PayoutIntent requires explicit confirmation before transitioning to <code>pending</code>. Even when <code>automatic</code>, regulatory requirements may require confirmation. See <a href="https://docs.stripe.com/global-payouts/send-money">Send money with Global Payouts</a> for details.
 * @property string $created Time at which the PayoutIntent was created. Represented as a RFC 3339 date &amp; time UTC value in millisecond precision, for example: 2022-09-18T13:22:18.123Z.
 * @property null|string $description An arbitrary string attached to the PayoutIntent. Often useful for displaying to users.
 * @property null|(object{amount: \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject, network_fee_details?: (object{network: string, network_options: (object{ach?: (object{submission?: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject)}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject)}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), tax_amount?: (object{currency: string, value_decimal: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), type: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject)[] $estimated_fees Estimated fees and taxes.
 * @property (object{currency: string, debited?: \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject, financial_account: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $from The FinancialAccount that funds are pulled from.
 * @property null|(object{lock_duration: string, lock_expires_at?: string, lock_status: string, rates: \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject, to_currency: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $fx_quote FX rate information for fee transparency.
 * @property null|(object{outbound_payment?: string, outbound_transfer?: string, type: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $latest_payout Details about the latest payout associated with this PayoutIntent.
 * @property bool $livemode Has the value <code>true</code> if the object exists in live mode or the value <code>false</code> if the object exists in test mode.
 * @property null|\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject $metadata Set of key-value pairs that you can attach to an object. This can be useful for storing additional information about the object in a structured format.
 * @property null|(object{confirm?: (object{fields_to_review?: string[], reason: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), handle_failure?: (object{failure_message?: string, failure_reason: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), type: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $next_action Next action required for a PayoutIntent in the <code>requires_action</code> state. Populated when <code>status</code> is <code>requires_action</code>.
 * @property null|(object{setting: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $recipient_notification Recipient notification settings for the PayoutIntent. Only applicable when the PayoutIntent creates an OutboundPayment.
 * @property null|(object{match_result: string, match_result_details: (object{matched_business_type?: string, matched_name?: string, message: string, provided_business_type?: string, provided_name: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject)}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $recipient_verification Recipient verification details for this PayoutIntent.
 * @property null|(object{execute_on?: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $schedule_options Scheduling options for the payout. If omitted, the payout is scheduled for immediate execution.
 * @property null|string $statement_descriptor The description that appears on the receiving end for the payout (for example, on a bank statement).
 * @property string $status Current status of the PayoutIntent.
 * @property null|(object{canceled_at?: string, posted_at?: string, processing_at?: string, requires_action_at?: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $status_transitions Hash containing timestamps of when transitioned to a particular status.
 * @property (object{credited?: \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject, currency?: string, payout_method?: string, payout_method_options?: (object{bank_account?: (object{preferred_network_options?: (object{ach?: (object{submission?: string, transaction_purpose?: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject)}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), preferred_networks?: string[]}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject)}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject), recipient?: string}&\Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\StripeObject) $to To which payout method the payout is sent.
 */
class PayoutIntent extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiResource
{
    const OBJECT_NAME = 'v2.money_management.payout_intent';

    const CONFIRMATION_METHOD_AUTOMATIC = 'automatic';
    const CONFIRMATION_METHOD_MANUAL = 'manual';

    const STATUS_CANCELED = 'canceled';
    const STATUS_PENDING = 'pending';
    const STATUS_POSTED = 'posted';
    const STATUS_PROCESSING = 'processing';
    const STATUS_REQUIRES_ACTION = 'requires_action';
}
