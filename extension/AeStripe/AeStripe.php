<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Paymenter\Extensions\Gateways\AeStripe\Contracts\{ReceiptOwner, SavedCardOwner};

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Models\BillingAgreement;
use App\Models\Extension;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\User;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Enrollment;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Renewals;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Bindings;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\{Disputes, EntryKind, Ledger, Reversals};

// Core autoloads installed extensions from extensions/; this finds the classes of a copy loaded from anywhere else, as
// the uploader and tests load it.
spl_autoload_register(function (string $class): void {
    if (!str_starts_with($class, __NAMESPACE__ . '\\')) return;

    $relative = strtr(substr($class, strlen(__NAMESPACE__) + 1), '\\', '/') . '.php';
    $directory = __DIR__;
    if (str_starts_with($relative, 'Sdk/Lib/')) {
        $relative = 'vendor/stripe-php/' . substr($relative, strlen('Sdk/'));
        // On fresh upload the gateway class stays loaded after its extracted files move into extensions/.
        if (!is_dir($directory)) $directory = base_path('extensions/Gateways/AeStripe');
    }

    $file = $directory . '/' . $relative;
    if (is_file($file)) require $file;
});
require_once __DIR__ . '/Contracts/ReceiptOwner.php';
require_once __DIR__ . '/Contracts/SavedCardOwner.php';
require_once __DIR__ . '/Contracts/AccountPolicy.php';

#[ExtensionMeta(
    name: 'AE Stripe',
    description: 'Stripe payments with saved cards.',
    version: '0.1.2',
    author: 'Autonomic Engineering',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA1MTIgNTEyIj48cmVjdCB3aWR0aD0iNTEyIiBoZWlnaHQ9IjUxMiIgZmlsbD0iIzUzM0FGRCIvPjxwYXRoIGQ9Ik0xMjAgMzkyTDM5MiAzMzRWMTEyTDEyMCAxNz hWMzk yWiIgZmlsbD0iI2ZmZiIvPjwvc3ZnPg=='
)]
class AeStripe extends Gateway implements ReceiptOwner, SavedCardOwner
{
    public const WEBHOOK_PATH = '/extensions/ae-stripe/webhook';
    // The Stripe form script Pay and Add card print inside their Livewire scripts.
    public const FORM_SCRIPT = __DIR__ . '/resources/js/stripe-form.js';
    public const AUTO_PAY_CONSENT = Account::AUTO_PAY_CONSENT;

    private Stripe\Settings $settings;
    private Stripe\Client $client;
    private Stripe\Endpoint $endpoint;
    private Payments\Fees $fees;
    private Cards\Customers $customers;
    private Cards\Saving $saving;
    private Cards\Removal $removal;
    private Cards\SavedNotices $savedNotices;
    private Cards\AfterPayment $afterPayment;
    private Cards\Duplicates $duplicates;
    private Cards\Setup $setup;
    private AutoPay\Inheritance $inheritance;
    private Receipts\Returns $returns;
    private Receipts\Observations $observations;
    private Payments\Refusals $refusals;
    private Payments\Intents $intents;
    private Payments\Cancellation $cancellation;
    private Payments\Commands $commands;
    private Payments\Charges $charges;
    private Payments\Checkout $checkout;
    private AutoPay\TurnOn $turnOn;
    private Webhook $webhook;
    private Move\Move $move;

    public function __construct($config = [])
    {
        parent::__construct($config);
        // Core finds the settings row through the calling class, so Settings reads and caches through this class.
        $this->settings = new Stripe\Settings(fn ($key) => parent::config($key),
            function (array ...$values) { $this->config = array_replace($this->config, ...$values); });
        $this->refusals = new Payments\Refusals($this->settings);
        $this->client = new Stripe\Client($this->settings, $this->refusals);
        $this->endpoint = new Stripe\Endpoint($this->settings);
        $this->fees = new Payments\Fees($this->client);
        $this->customers = new Cards\Customers($this->client);
        $this->saving = new Cards\Saving($this->client);
        $this->removal = new Cards\Removal($this->client, $this->saving);
        $this->savedNotices = new Cards\SavedNotices($this->settings);
        $this->afterPayment = new Cards\AfterPayment($this->client, $this->saving, $this->savedNotices);
        $this->duplicates = new Cards\Duplicates($this->client);
        $this->setup = new Cards\Setup($this->settings, $this->client, $this->customers, $this->saving);
        $this->inheritance = new AutoPay\Inheritance($this->savedNotices);
        $this->returns = new Receipts\Returns($this->client, $this->refusals);
        $this->observations = new Receipts\Observations($this->client, $this->fees, $this->returns, $this->settings);
        $this->intents = new Payments\Intents($this->client, $this->returns, $this->refusals);
        $this->cancellation = new Payments\Cancellation($this->client, $this->intents, $this->refusals);
        $this->commands = new Payments\Commands($this->client, $this->intents, $this->refusals, $this->cancellation, $this->settings);
        $this->checkout = new Payments\Checkout($this->settings, $this->client, $this->customers, $this->intents, $this->afterPayment, $this->commands);
        $this->charges = new Payments\Charges($this->commands, $this->cancellation, $this->checkout);
        $this->turnOn = new AutoPay\TurnOn($this->charges, $this->checkout);
        $this->webhook = new Webhook($this->endpoint, $this->fees, $this->saving, $this->savedNotices, $this->afterPayment, $this->returns, $this->observations, $this->intents);
        $this->move = new Move\Move($this->settings, $this->client, $this->endpoint, $this->intents);
    }

    public function installed()
    {
        $this->upgraded();
    }

    public function upgraded($oldVersion = null)
    {
        app(\Illuminate\Database\Migrations\Migrator::class)->run(base_path('extensions/Gateways/AeStripe/database/migrations'));
    }

    public function config($key)
    {
        return $this->settings->config($key);
    }

    public function getConfig($values = [])
    {
        return $this->settings->getConfig($values);
    }

    /** True while this gateway's first setup has not passed verification. Hosts read this instead of the settings store. */
    public static function firstVerificationPending(Extension $gateway): bool
    {
        return Stripe\Settings::firstVerificationPending($gateway);
    }

    public function boot()
    {
        NativeMoneyGuard::boot();
        Bindings::configureStaffAutoPay();
        $this->settings->configureSecretSettings();
        if (app()->runningInConsole()) $this->registerConsole();
        if (function_exists('Livewire\\on')) $this->registerPageHooks();
        CardLimits::register();
        require __DIR__ . '/routes.php';
        // Register webhook route
        View::addNamespace('gateways.ae-stripe', __DIR__ . '/resources/views');
        FilamentView::registerRenderHook(PanelsRenderHook::CONTENT_START, fn () => BundledGateway::gatewayWarning());
        $this->cancellation->register();
        $this->registerServiceListeners();
    }

    /** Each owner's retry on its schedule, and the commands. */
    private function registerConsole(): void
    {
        app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $this->inheritance->retryAutoPayInheritance())
            ->name('ae-stripe:auto-pay-inheritance')->everyMinute()->onOneServer()->withoutOverlapping(5));
        app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(function () {
            $this->charges->retryChargeAttempts();
            $this->afterPayment->retrySavedMethodNotices();
        })
            ->name('ae-stripe:charge-attempts')->everyFiveMinutes()->onOneServer()->withoutOverlapping(60));
        app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $this->returns->retryReceiptReturns())
            ->name('ae-stripe:receipt-returns')->everyFiveMinutes()->onOneServer()->withoutOverlapping(60));
        app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $this->fees->retryPaymentFees())
            ->name('ae-stripe:payment-fees')->hourly()->onOneServer()->withoutOverlapping(55));
        \Illuminate\Console\Application::starting(function ($artisan) {
            $artisan->resolve(ResolveChargeCommand::class);
            $artisan->resolve(DeduplicateCardsCommand::class);
            $artisan->resolve(MoveCommand::class);
        });
    }

    /** Livewire page hooks: notice state kept between requests, the notice poll, settings hidden, notices delivered, a bank check's toast dropped, and the saved method binding. */
    private function registerPageHooks(): void
    {
        app(\Livewire\EventBus::class)->before('hydrate', function ($component, $memo) {
            \Livewire\store($component)->set('aeStripePendingState', $memo['aeStripePendingState'] ?? null);
            \Livewire\store($component)->set('aeStripeSavedNotice', $memo['aeStripeSavedNotice'] ?? null);
            \Livewire\store($component)->set('aeStripeNoticeDone', $memo['aeStripeNoticeDone'] ?? false);
            \Livewire\store($component)->set('aeStripeNoticeDelay', $memo['aeStripeNoticeDelay'] ?? false);
        });
        app(\Livewire\EventBus::class)->on('render', function ($component) {
            return fn ($html, $replaceHtml) => $this->savedNotices->addNoticePoll($component, $html, $replaceHtml);
        });
        app(\Livewire\EventBus::class)->before('dehydrate', function ($component, $context) {
            $this->settings->hideInternalSettings($component);
            $this->savedNotices->deliverSavedMethodNotice($component, $context);
            $this->inheritance->deliverAutoPayPendingNotice($component, $context);
            Payments\Checkout::withoutBankCheckToast($component);
        });
        app(\Livewire\EventBus::class)->before('call', function ($component, $method, $params, $context, $returnEarly) {
            Bindings::bindNativeSavedMethod($component, $method, $returnEarly);
        });
    }

    /** Service listeners: a changed owner or card drops pending Auto Pay, a dispute hold resumes, and a new service inherits Auto Pay. */
    private function registerServiceListeners(): void
    {
        Service::updating(fn ($service) => $this->inheritance->invalidatePendingAutoPay($service));
        Service::updating(fn ($service) => Disputes::resumed($service));
        Event::listen(\App\Events\Service\Created::class, fn ($event) => $this->inheritance->applyNewServiceAutoPay($event->service));
    }

    public function canUseGateway($total, $currency, $type, $items): bool
    {
        return BundledGateway::takesPayments();
    }

    public function enabled(Extension $gateway)
    {
        $this->updated($gateway);
    }

    public function updated(Extension $gateway)
    {
        $this->endpoint->updateWebhookContinuity($gateway);
    }

    public function supportsBillingAgreements(): bool
    {
        return BundledGateway::takesPayments();
    }

    public function createBillingAgreement($user)
    {
        return $this->setup->createBillingAgreement($user);
    }

    public function setupAgreement(Request $request)
    {
        return $this->setup->setupAgreement($request);
    }

    public function confirmSetup(Request $request)
    {
        return $this->setup->confirmSetup($request);
    }

    public function deduplicateCards(bool $apply, callable $report): int
    {
        return $this->duplicates->deduplicateCards($apply, $report);
    }

    public function cancelBillingAgreement(BillingAgreement $billingAgreement): bool
    {
        return $this->removal->cancelBillingAgreement($billingAgreement);
    }

    public function savedMethodIdentities($user, iterable $agreements): array
    {
        return $this->saving->savedMethodIdentities($user, $agreements);
    }

    public function savedCards(User $user, iterable $agreements): array
    {
        return Cards\Index::savedCards($user, $agreements);
    }

    public function markSavedCardMissing(User $user, string $reference, string $version): bool
    {
        return Cards\Index::markSavedCardMissing($user, $reference, $version);
    }

    /** Asks Stripe whether a saved card can still be charged; docs/saved-cards.md says what a caller may do with each answer. */
    public function checkSavedCard(User $user, BillingAgreement $agreement): Cards\SavedCardCheck
    {
        return $this->saving->checkSavedCard($user, $agreement);
    }

    public function autoPayConsent(?string $card = null): array
    {
        return Account::autoPayConsent($card);
    }

    public function autoPayGeneration(User $user): int
    {
        return Account::autoPayGeneration($user);
    }

    public function autoPayDefault(User $user): ?array
    {
        return Account::autoPayDefault($user);
    }

    public function autoPayCard(User $user): ?int
    {
        return Account::autoPayCard($user);
    }

    public function saveAutoPayDefault(Request $request)
    {
        return Enrollment::saveAutoPayDefault($request);
    }

    /** Auto Pay off for the account, as the customer's Off does, with no Stripe call. Safe to repeat. */
    public function turnOffAutoPay(User $user): void
    {
        Enrollment::turnOffAutoPay($user);
    }

    public function staffSetAutoPayCard(User $user, BillingAgreement $agreement, int $staffId, bool $customerAgreed = false): array
    {
        return Enrollment::staffSetAutoPayCard($user, $agreement, $staffId, $customerAgreed);
    }

    public function autoPayCardLabel(BillingAgreement $agreement): string
    {
        return Account::autoPayCardLabel($agreement);
    }

    /** Whether a page may offer Turn on Auto Pay: turnOnAutoPayAndPay() refuses it otherwise. */
    public function autoPayOffered(User $user): bool
    {
        return Account::autoPayOffered($user);
    }

    public function autoPayCoversInvoice(Invoice $invoice): ?bool
    {
        return Account::autoPayCoversInvoice($invoice);
    }

    public function autoPayRetryAt(Invoice $invoice): ?int
    {
        return Renewals::retryAt($invoice);
    }

    public function turnOnAutoPayAndPay(User $user, BillingAgreement $agreement, array $invoices, string $version, ?string $intent = null): array
    {
        return $this->turnOn->turnOnAutoPayAndPay($user, $agreement, $invoices, $version, $intent);
    }

    public function withReceiptScope(int $ownerId, callable $callback): mixed
    {
        return Ledger::withReceiptScope($ownerId, $callback);
    }

    public function allocateReceiptReturn(Invoice $invoice, string $paymentIntentId, string $allocationKey, int $amountMinor): array
    {
        return $this->returns->allocateReceiptReturn($invoice, $paymentIntentId, $allocationKey, $amountMinor);
    }

    public function refundPayment(Invoice $invoice, int $transactionId, string $key, int $minor, string $reason): array
    {
        return $this->returns->refundPayment($invoice, $transactionId, $key, $minor, $reason);
    }

    public function refundToMinorUnits(string|int|float $amount, string $currency): int
    {
        return Stripe\Money::toMinorUnits($amount, $currency);
    }

    public function refundFromMinorUnits(int $minor, string $currency): float
    {
        return Stripe\Money::fromMinorUnits($minor, $currency);
    }

    public function refundCurrencyDecimals(string $currency): int
    {
        return Stripe\Money::currencyDecimals($currency);
    }

    public function displayRefundAmount(int $minor, string $currency, ?Invoice $invoice = null): string
    {
        return Stripe\Money::display($minor, $currency, $invoice);
    }

    public function receiptPostingFacts(Invoice $invoice, bool $locked = false): array
    {
        return Ledger::receiptPostingFacts($invoice, $locked);
    }

    public function receiptPostingFactsFor(iterable $invoices): array
    {
        return Ledger::receiptPostingFactsFor($invoices);
    }

    public function cardRefusals(iterable $invoices): array
    {
        return $this->checkout->cardRefusals($invoices);
    }

    public function receiptLedger(Invoice $invoice): array
    {
        return Ledger::receiptLedger($invoice);
    }

    public function receiptLedgerProjection(Invoice $invoice): array
    {
        return Ledger::receiptLedgerProjectionFor([$invoice])[$invoice->id];
    }

    public function receiptLedgerProjectionFor(iterable $invoices): array
    {
        return Ledger::receiptLedgerProjectionFor($invoices);
    }

    public function receiptReversalProjection(Invoice $invoice, string $paymentIntentId): array
    {
        return Reversals::receiptReversalProjection($invoice, $paymentIntentId);
    }

    public function lostDisputes(int $afterAt, string $afterKey, int $limit): array
    {
        return Ledger::lostDisputes($afterAt, $afterKey, $limit);
    }

    public function accountDisputes(User $user): array
    {
        return Disputes::accountDisputesFor([$user->id])[$user->id];
    }

    public function accountDisputesFor(iterable $users): array
    {
        return Disputes::accountDisputesFor(collect($users)->pluck('id'));
    }

    /** @return list<int> Services held until the account's disputes and bills are settled. */
    public function heldServiceIds(User $user): array
    {
        return Disputes::heldServices((int) $user->id)->pluck('id')->all();
    }

    public function receiptReturnStatus(Invoice $invoice, string $paymentIntentId, string $allocationKey): ?array
    {
        return Ledger::receiptReturnStatus($invoice, $paymentIntentId, $allocationKey);
    }

    public function invoiceReversalHistory(Invoice $invoice): array
    {
        return Reversals::invoiceReversalHistory($invoice);
    }

    public function invoiceReversalSummary(Invoice $invoice): array
    {
        return Reversals::invoiceReversalSummary($invoice);
    }

    public function invoiceReversalReviews(Invoice $invoice): array
    {
        return Reversals::invoiceReversalReviews($invoice);
    }

    /** Read-only staff counts: each invoice with an open dispute that still needs evidence => its earliest due date (epoch seconds). */
    public static function evidenceDue(): array
    {
        return Ledger::receiptRows()->where('kind', EntryKind::Dispute->value)->where('state', 'open')->whereNotNull('evidence_due_at')
            ->groupBy('ae_stripe_receipts.invoice_id')->selectRaw('ae_stripe_receipts.invoice_id, min(evidence_due_at) as due')
            ->pluck('due', 'invoice_id')->map(fn ($due): int => (int) $due)->all();
    }

    /** Read-only: the invoices with a dispute or a bank inquiry still open, so a list can tell them from paid ones in one read. @return list<int> */
    public static function openDisputes(): array
    {
        return self::invoicesWith([EntryKind::Dispute], ['open', 'inquiry']);
    }

    /** Read-only: the invoices with a lost dispute, for the same lists. @return list<int> */
    public static function lostDisputeInvoices(): array
    {
        return self::invoicesWith([EntryKind::Dispute], ['lost']);
    }

    /** Read-only: the invoices with a refund still on its way, ours or one started in Stripe, for the same lists. Ours in review counts until Stripe says how it ended. @return list<int> */
    public static function pendingRefundInvoices(): array
    {
        return self::invoicesWith([EntryKind::Refund, EntryKind::Allocation], ['reserved', 'pending', 'open', 'review'], undecided: true);
    }

    /** Read-only: whether everything paid for the service's current term went back to the customer. A dispute's loss does not count while its bill covers it. */
    public static function paymentReturned(Service $service): bool
    {
        return Receipts\Disputes::paymentReturned($service);
    }

    private static function invoicesWith(array $kinds, array $states, bool $undecided = false): array
    {
        return Ledger::receiptRows()->whereIn('kind', array_column($kinds, 'value'))->whereIn('state', $states)
            ->when($undecided, fn ($rows) => $rows->whereNull('cash_status'))
            ->distinct()->pluck('ae_stripe_receipts.invoice_id')->map(intval(...))->all();
    }

    /** Read-only staff counts: the invoices with a refund that needs review: ours until it settles, an outside one until staff mark it resolved. @return array<int> */
    public static function refundReviews(): array
    {
        $refunded = Invoice::whereIn('id', Ledger::receiptRows()->where('kind', EntryKind::Refund->value)->select('ae_stripe_receipts.invoice_id'))->get();
        $outside = array_filter(Reversals::invoiceReversalReviewsFor($refunded, [EntryKind::Refund]), fn (array $reviews): bool => in_array(true, array_column($reviews, 'needs_review'), true));
        return array_values(array_unique([...self::invoicesWith([EntryKind::Allocation], ['review']), ...array_keys($outside)]));
    }

    public function resolveReceiptReversal(Invoice $invoice, string $paymentId, string $id, string $kind, string $reviewKey, string $note): void
    {
        Reversals::resolveReceiptReversal($invoice, $paymentId, $id, $kind, $reviewKey, $note);
    }

    public function chargeAccepted(Invoice $invoice, $amount, BillingAgreement $billingAgreement, bool $requireAutoPay = false, ?array $autoPayConsent = null)
    {
        return $this->charges->chargeAccepted($invoice, $amount, $billingAgreement, $requireAutoPay, $autoPayConsent);
    }

    public function chargeAutoPayAccepted(Invoice $invoice, $amount, BillingAgreement $billingAgreement)
    {
        return $this->charges->chargeAutoPayAccepted($invoice, $amount, $billingAgreement);
    }

    public function charge(Invoice $invoice, $amount, BillingAgreement $billingAgreement, ?int $acceptedAmount = null, bool $requireAutoPay = false, ?string $acceptedCurrency = null, ?array $autoPayConsent = null)
    {
        return $this->charges->charge($invoice, $amount, $billingAgreement, $acceptedAmount, $requireAutoPay, $acceptedCurrency, $autoPayConsent);
    }

    public function pay($invoice, $total)
    {
        return $this->checkout->pay($invoice, $total);
    }

    public function confirmPayment(Request $request)
    {
        return $this->checkout->confirmPayment($request);
    }

    public function finishPayment(Request $request)
    {
        return $this->checkout->finishPayment($request);
    }

    public function retryChargeAttempts(): void
    {
        $this->charges->retryChargeAttempts();
    }

    public function chargeDomainsRenewal(Invoice $invoice): bool
    {
        return $this->charges->chargeDomainsRenewal($invoice);
    }

    public function resolveChargeAttempt($invoice, ?string $intentId, string $evidence = '', string $accountedEvidence = '', string $checkedConfirmKey = ''): void
    {
        $this->cancellation->resolveChargeAttempt($invoice, $intentId, $evidence, $accountedEvidence, $checkedConfirmKey);
    }

    public function invoicePaymentOpen(Invoice $invoice): bool
    {
        return $this->cancellation->invoicePaymentOpen($invoice);
    }

    public function cancelInvoicePayments($invoice): bool
    {
        return $this->cancellation->cancelInvoicePayments($invoice);
    }

    public function webhook(Request $request)
    {
        return $this->webhook->webhook($request);
    }

    public function moveFromBundled(?int $staffId = null): Move\Result
    {
        return $this->move->move($staffId);
    }

    public function undoMoveFromBundled(): Move\Result
    {
        return $this->move->undo();
    }

    public function pressMove(Request $request)
    {
        return $this->move->press($request, undo: false);
    }

    public function pressUndoMove(Request $request)
    {
        return $this->move->press($request, undo: true);
    }

}
