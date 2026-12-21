<?php

// File generated from our OpenAPI spec

namespace Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\V1;

/**
 * Service factory class for API resources in the V1 namespace.
 *
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AccountLinkService $accountLinks
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AccountService $accounts
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AccountSessionService $accountSessions
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ApplePayDomainService $applePayDomains
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ApplicationFeeService $applicationFees
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Apps\AppsServiceFactory $apps
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\BalanceService $balance
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\BalanceSettingsService $balanceSettings
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\BalanceTransactionService $balanceTransactions
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Billing\BillingServiceFactory $billing
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\BillingPortal\BillingPortalServiceFactory $billingPortal
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ChargeService $charges
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Checkout\CheckoutServiceFactory $checkout
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Climate\ClimateServiceFactory $climate
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ConfirmationTokenService $confirmationTokens
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\CountrySpecService $countrySpecs
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\CouponService $coupons
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\CreditNoteService $creditNotes
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\CustomerService $customers
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\CustomerSessionService $customerSessions
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\DisputeService $disputes
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Entitlements\EntitlementsServiceFactory $entitlements
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\EphemeralKeyService $ephemeralKeys
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\EventService $events
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ExchangeRateService $exchangeRates
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\FileLinkService $fileLinks
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\FileService $files
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\FinancialConnections\FinancialConnectionsServiceFactory $financialConnections
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Forwarding\ForwardingServiceFactory $forwarding
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Identity\IdentityServiceFactory $identity
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\InvoiceItemService $invoiceItems
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\InvoicePaymentService $invoicePayments
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\InvoiceRenderingTemplateService $invoiceRenderingTemplates
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\InvoiceService $invoices
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Issuing\IssuingServiceFactory $issuing
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\MandateService $mandates
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentAttemptRecordService $paymentAttemptRecords
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentIntentService $paymentIntents
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentLinkService $paymentLinks
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentMethodConfigurationService $paymentMethodConfigurations
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentMethodDomainService $paymentMethodDomains
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentMethodService $paymentMethods
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentRecordService $paymentRecords
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PayoutService $payouts
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PlanService $plans
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PriceService $prices
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ProductCatalog\ProductCatalogServiceFactory $productCatalog
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ProductService $products
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PromotionCodeService $promotionCodes
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\QuoteService $quotes
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Radar\RadarServiceFactory $radar
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\RefundService $refunds
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Reporting\ReportingServiceFactory $reporting
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ReviewService $reviews
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\SetupAttemptService $setupAttempts
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\SetupIntentService $setupIntents
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ShippingRateService $shippingRates
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Sigma\SigmaServiceFactory $sigma
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\SourceService $sources
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\SubscriptionItemService $subscriptionItems
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\SubscriptionService $subscriptions
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\SubscriptionScheduleService $subscriptionSchedules
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Tax\TaxServiceFactory $tax
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TaxCodeService $taxCodes
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TaxIdService $taxIds
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TaxRateService $taxRates
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Terminal\TerminalServiceFactory $terminal
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TestHelpers\TestHelpersServiceFactory $testHelpers
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ThreeDSecure\ThreeDSecureServiceFactory $threeDSecure
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TokenService $tokens
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TopupService $topups
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TransferService $transfers
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Treasury\TreasuryServiceFactory $treasury
 * @property \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\WebhookEndpointService $webhookEndpoints
 */
class V1ServiceFactory extends \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AbstractServiceFactory
{
    /**
     * @var array<string, string>
     */
    private static $classMap = [
        'accountLinks' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AccountLinkService::class,
        'accounts' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AccountService::class,
        'accountSessions' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\AccountSessionService::class,
        'applePayDomains' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ApplePayDomainService::class,
        'applicationFees' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ApplicationFeeService::class,
        'apps' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Apps\AppsServiceFactory::class,
        'balance' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\BalanceService::class,
        'balanceSettings' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\BalanceSettingsService::class,
        'balanceTransactions' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\BalanceTransactionService::class,
        'billing' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Billing\BillingServiceFactory::class,
        'billingPortal' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\BillingPortal\BillingPortalServiceFactory::class,
        'charges' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ChargeService::class,
        'checkout' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Checkout\CheckoutServiceFactory::class,
        'climate' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Climate\ClimateServiceFactory::class,
        'confirmationTokens' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ConfirmationTokenService::class,
        'countrySpecs' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\CountrySpecService::class,
        'coupons' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\CouponService::class,
        'creditNotes' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\CreditNoteService::class,
        'customers' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\CustomerService::class,
        'customerSessions' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\CustomerSessionService::class,
        'disputes' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\DisputeService::class,
        'entitlements' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Entitlements\EntitlementsServiceFactory::class,
        'ephemeralKeys' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\EphemeralKeyService::class,
        'events' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\EventService::class,
        'exchangeRates' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ExchangeRateService::class,
        'fileLinks' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\FileLinkService::class,
        'files' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\FileService::class,
        'financialConnections' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\FinancialConnections\FinancialConnectionsServiceFactory::class,
        'forwarding' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Forwarding\ForwardingServiceFactory::class,
        'identity' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Identity\IdentityServiceFactory::class,
        'invoiceItems' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\InvoiceItemService::class,
        'invoicePayments' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\InvoicePaymentService::class,
        'invoiceRenderingTemplates' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\InvoiceRenderingTemplateService::class,
        'invoices' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\InvoiceService::class,
        'issuing' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Issuing\IssuingServiceFactory::class,
        'mandates' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\MandateService::class,
        'paymentAttemptRecords' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentAttemptRecordService::class,
        'paymentIntents' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentIntentService::class,
        'paymentLinks' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentLinkService::class,
        'paymentMethodConfigurations' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentMethodConfigurationService::class,
        'paymentMethodDomains' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentMethodDomainService::class,
        'paymentMethods' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentMethodService::class,
        'paymentRecords' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PaymentRecordService::class,
        'payouts' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PayoutService::class,
        'plans' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PlanService::class,
        'prices' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PriceService::class,
        'productCatalog' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ProductCatalog\ProductCatalogServiceFactory::class,
        'products' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ProductService::class,
        'promotionCodes' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\PromotionCodeService::class,
        'quotes' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\QuoteService::class,
        'radar' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Radar\RadarServiceFactory::class,
        'refunds' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\RefundService::class,
        'reporting' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Reporting\ReportingServiceFactory::class,
        'reviews' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ReviewService::class,
        'setupAttempts' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\SetupAttemptService::class,
        'setupIntents' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\SetupIntentService::class,
        'shippingRates' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ShippingRateService::class,
        'sigma' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Sigma\SigmaServiceFactory::class,
        'sources' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\SourceService::class,
        'subscriptionItems' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\SubscriptionItemService::class,
        'subscriptions' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\SubscriptionService::class,
        'subscriptionSchedules' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\SubscriptionScheduleService::class,
        'tax' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Tax\TaxServiceFactory::class,
        'taxCodes' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TaxCodeService::class,
        'taxIds' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TaxIdService::class,
        'taxRates' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TaxRateService::class,
        'terminal' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Terminal\TerminalServiceFactory::class,
        'testHelpers' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TestHelpers\TestHelpersServiceFactory::class,
        'threeDSecure' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\ThreeDSecure\ThreeDSecureServiceFactory::class,
        'tokens' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TokenService::class,
        'topups' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TopupService::class,
        'transfers' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\TransferService::class,
        'treasury' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\Treasury\TreasuryServiceFactory::class,
        'webhookEndpoints' => \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Service\WebhookEndpointService::class,
    ];

    protected function getServiceClass($name)
    {
        return \array_key_exists($name, self::$classMap) ? self::$classMap[$name] : null;
    }
}
