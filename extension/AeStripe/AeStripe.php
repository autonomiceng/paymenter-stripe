<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Paymenter\Extensions\Gateways\AeStripe\Contracts\{ReceiptOwner, SavedCardOwner};

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Events\Service\Updated;
use App\Events\ServiceCancellation\Created;
use App\Models\BillingAgreement;
use App\Models\Extension;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\User;
use Exception;
use Filament\Notifications\Notification;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Attempt;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Enrollment;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Bindings;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\{Disputes, Ledger, Reversals};

// Core autoloads installed extensions from extensions/; this finds the classes of a copy loaded from anywhere else, as
// the uploader and tests load it. A mail job queued before its class moved into Notices/ still names the old class.
spl_autoload_register(function (string $class): void {
    if ($class === __NAMESPACE__ . '\DeliverReturnMail') class_alias(Notices\DeliverReturnMail::class, $class);
    $file = __DIR__ . '/' . strtr(substr($class, strlen(__NAMESPACE__) + 1), '\\', '/') . '.php';
    if (str_starts_with($class, __NAMESPACE__ . '\\') && is_file($file)) require $file;
});
require_once __DIR__ . '/Contracts/ReceiptOwner.php';
require_once __DIR__ . '/Contracts/SavedCardOwner.php';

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
    private Payments\Refusals $refusals;
    private Payments\Intents $intents;
    private Payments\Cancellation $cancellation;
    private Payments\Commands $commands;
    private Payments\Charges $charges;
    private Payments\Checkout $checkout;
    private AutoPay\TurnOn $turnOn;
    private Subscriptions\Schedules $schedules;
    private Subscriptions\Invoices $invoices;
    private Webhook $webhook;

    public function __construct($config = [])
    {
        parent::__construct($config);
        // Core finds the settings row through the calling class, so Settings reads and caches through this class.
        $this->settings = new Stripe\Settings(fn ($key) => parent::config($key),
            function (array ...$values) { $this->config = array_replace($this->config, ...$values); });
        $this->client = new Stripe\Client($this->settings);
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
        $this->returns = new Receipts\Returns($this->client, $this->fees);
        $this->refusals = new Payments\Refusals($this->settings);
        $this->intents = new Payments\Intents($this->client, $this->returns, $this->refusals);
        $this->cancellation = new Payments\Cancellation($this->client, $this->intents, $this->refusals);
        $this->commands = new Payments\Commands($this->client, $this->intents, $this->refusals, $this->cancellation, $this->settings);
        $this->charges = new Payments\Charges($this->commands, $this->cancellation);
        $this->checkout = new Payments\Checkout($this->settings, $this->client, $this->customers, $this->intents, $this->afterPayment, $this->commands);
        $this->turnOn = new AutoPay\TurnOn($this->charges);
        $this->schedules = new Subscriptions\Schedules($this->client);
        $this->invoices = new Subscriptions\Invoices($this->client, $this->returns);
        $this->webhook = new Webhook($this->settings, $this->client, $this->endpoint, $this->fees, $this->saving, $this->savedNotices, $this->afterPayment, $this->returns, $this->intents, $this->schedules, $this->invoices);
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

    public function boot()
    {
        NativeMoneyGuard::boot();
        Notices\CustomerDisputeNotice::boot();
        Bindings::configureStaffAutoPay();
        $this->settings->configureSecretSettings();
        if (app()->runningInConsole()) {
            // Each deletion owns its provider guard. Recovery must also run on file-cache installations.
            app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $this->schedules->retrySubscriptionCancellations())
                ->name('ae-stripe:subscription-cancellations')->everyFiveMinutes());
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
                $artisan->resolve(AdoptBundledCommand::class);
            });
        }
        if (function_exists('Livewire\\on')) {
            app(\Livewire\EventBus::class)->before('hydrate', function ($component, $memo) {
                \Livewire\store($component)->set('aeStripePendingState', $memo['aeStripePendingState'] ?? null);
                \Livewire\store($component)->set('aeStripeSavedNotice', $memo['aeStripeSavedNotice'] ?? null);
                \Livewire\store($component)->set('aeStripeNoticeDone', $memo['aeStripeNoticeDone'] ?? false);
                \Livewire\store($component)->set('aeStripeNoticeDelay', $memo['aeStripeNoticeDelay'] ?? false);
            });
            app(\Livewire\EventBus::class)->on('render', function ($component) {
                return function ($html, $replaceHtml) use ($component) {
                    if ($interval = $this->savedNotices->savedNoticePollInterval($component)) {
                        // Skip non-element prefixes and respect quoted '>' inside the actual root tag.
                        $root = '/\A(?:\s|<!--.*?-->|<\?.*?\?>|<!DOCTYPE[^>]*>)*<[a-zA-Z][a-zA-Z0-9:-]*(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s';
                        $patched = preg_replace_callback($root, fn ($match) => $match[0] . '<span hidden data-ae-stripe-notice-poll wire:key="ae-stripe-notice-poll-' . $interval . '" wire:poll.' . $interval . 's="$refresh"></span>', $html, 1);
                        if (is_string($patched)) $replaceHtml($patched);
                    }
                };
            });
            app(\Livewire\EventBus::class)->before('dehydrate', function ($component, $context) {
                $this->settings->hideInternalSettings($component);
                $this->savedNotices->deliverSavedMethodNotice($component, $context);
                $this->inheritance->deliverAutoPayPendingNotice($component, $context);
            });
            app(\Livewire\EventBus::class)->before('call', function ($component, $method, $params, $context, $returnEarly) {
                Bindings::bindNativeSavedMethod($component, $method, $returnEarly);
            });
        }
        require __DIR__ . '/routes.php';
        // Register webhook route
        View::addNamespace('gateways.ae-stripe', __DIR__ . '/resources/views');
        FilamentView::registerRenderHook(PanelsRenderHook::CONTENT_START, fn () => Bundled::gatewayWarning());
        Event::listen(\App\Events\Invoice\Updated::class, function ($event) {
            if ($event->invoice->status === 'pending') return;
            Disputes::billClosed($event->invoice);
            \Illuminate\Support\Facades\DB::afterCommit(function () use ($event) {
                try { $this->cancellation->cancelInvoicePayments($event->invoice); }
                catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('AeStripe invoice cancellation will retry', ['invoice_id' => $event->invoice->id]); }
            });
        });
        Event::listen(\App\Events\Invoice\Deleted::class, fn ($event) => Disputes::billClosed($event->invoice, gone: true));
        Service::updating(fn ($service) => $this->inheritance->invalidatePendingAutoPay($service));
        Service::updating(fn ($service) => Disputes::resumed($service));
        Event::listen(\App\Events\Service\Created::class, fn ($event) => $this->inheritance->applyNewServiceAutoPay($event->service));
        // Core boots disabled gateways too. Let the bundled listener own legacy subscriptions.
        if (!Bundled::bundledInactive(requireAbsent: true)) {
            return;
        }

        Event::listen(Updated::class, function (Updated $event) {
            if ($event->service->properties->where('key', 'has_stripe_subscription')->first()?->value !== '1' || !$event->service->subscription_id) {
                // If the service is not a stripe subscription, skip
                return;
            }
            if (Bundled::gatewayEnabled() && ($event->service->isDirty('price') || $event->service->isDirty('expires_at'))) {
                try {
                    $this->schedules->updateSubscription($event->service);
                } catch (Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('AeStripe subscription sync failed', ['service_id' => $event->service->id]);
                }
            }
            // Check if the service is canceled
            if ($event->service->isDirty('status') && $event->service->status === Service::STATUS_CANCELLED) {
                $id = $event->service->id;
                \Illuminate\Support\Facades\DB::afterCommit(fn () => $this->schedules->attemptSubscriptionCancellation($id));
            }
        });

        Event::listen(Created::class, function (Created $event) {
            $service = $event->cancellation->service;
            if ($service->properties->where('key', 'has_stripe_subscription')->first()?->value !== '1' || !$service->subscription_id) {
                // If the service is not a stripe subscription, skip
                return;
            }
            $id = $service->id;
            \Illuminate\Support\Facades\DB::afterCommit(fn () => $this->schedules->attemptSubscriptionCancellation($id));
        });
    }

    public function canUseGateway($total, $currency, $type, $items): bool
    {
        return Bundled::gatewayEnabled() && Bundled::bundledInactive();
    }

    public function disableCore(Request $request)
    {
        $request->validate(['gateway_id' => 'required|integer']);
        $bundled = \App\Models\Gateway::where('extension', 'Stripe')->where('id', $request->input('gateway_id'))->firstOrFail();
        abort_unless(Auth::user()?->can('update', $bundled), 403);
        abort_unless(Bundled::gatewayEnabled() && !GatewayLifecycle::hasReferences($bundled), 409);
        GatewayLifecycle::disable($bundled);
        Notification::make()->title('Core Stripe was turned off.')->success()->send();
        return redirect()->route('filament.admin.resources.gateways.index');
    }

    public function enabled(Extension $gateway)
    {
        $this->updated($gateway);
        Bundled::disableEmptyBundled();
    }

    public function updated(Extension $gateway)
    {
        $this->endpoint->updateWebhookContinuity($gateway);

        if ($gateway->enabled && $gateway->wasChanged('enabled')) Bundled::disableEmptyBundled();
    }

    public function updateSubscription(Service $service)
    {
        return $this->schedules->updateSubscription($service);
    }

    public function cancelSubscription(Service $service)
    {
        return $this->schedules->cancelSubscription($service);
    }

    public function supportsBillingAgreements(): bool
    {
        return true;
    }

    public function createBillingAgreement($user)
    {
        return $this->setup->createBillingAgreement($user);
    }

    public function setupAgreement(Request $request)
    {
        return $this->setup->setupAgreement($request);
    }

    public function setupConsent(Request $request)
    {
        return $this->setup->setupConsent($request);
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

    public function autoPayConsent(?string $card = null): array
    {
        return Account::autoPayConsent($card);
    }

    // $lock stays for callers of the contract; these are plain reads, and the caller's user scope makes them current.
    public function autoPayGeneration(User $user, bool $lock = false): int
    {
        return Account::autoPayGeneration($user);
    }

    public function autoPayDefault(User $user, bool $lock = false): ?array
    {
        return Account::autoPayDefault($user);
    }

    public function autoPayCard(User $user, bool $lock = false): ?int
    {
        return Account::autoPayCard($user);
    }

    public function saveAutoPayDefault(Request $request)
    {
        return Enrollment::saveAutoPayDefault($request);
    }

    public function staffSetAutoPayCard(User $user, BillingAgreement $agreement, int $staffId, bool $customerAgreed = false): array
    {
        return Enrollment::staffSetAutoPayCard($user, $agreement, $staffId, $customerAgreed);
    }

    public function autoPayCardLabel(BillingAgreement $agreement): string
    {
        return Account::autoPayCardLabel($agreement);
    }

    public function autoPayDates(Service $service): array
    {
        return Account::autoPayDates($service);
    }

    public function autoPayCoversInvoice(Invoice $invoice): ?bool
    {
        return Account::autoPayCoversInvoice($invoice);
    }

    public function invoiceAutoPayDates(Invoice $invoice): array
    {
        return Account::invoiceAutoPayDates($invoice);
    }

    public function turnOnAutoPayAndPay(User $user, BillingAgreement $agreement, array $invoices, string $version): array
    {
        return $this->turnOn->turnOnAutoPayAndPay($user, $agreement, $invoices, $version);
    }

    public function withReceiptScope(int $ownerId, callable $callback): mixed
    {
        return $this->returns->withReceiptScope($ownerId, $callback);
    }

    public function prepareReceiptReturn(Invoice $invoice, string $paymentIntentId): ?array
    {
        return $this->returns->prepareReceiptReturn($invoice, $paymentIntentId);
    }

    public function allocateReceiptReturn(Invoice $invoice, string $paymentIntentId, string $allocationKey, int $amountMinor, ?array $preparedReceipt = null): array
    {
        return $this->returns->allocateReceiptReturn($invoice, $paymentIntentId, $allocationKey, $amountMinor, $preparedReceipt);
    }

    public function receiptPostingFacts(Invoice $invoice, bool $locked = false): array
    {
        return Ledger::receiptPostingFacts($invoice, $locked);
    }

    public function receiptLedger(Invoice $invoice): array
    {
        return $this->returns->receiptLedger($invoice);
    }

    public function receiptLedgerProjection(Invoice $invoice): array
    {
        return $this->returns->receiptLedgerProjection($invoice);
    }

    public function receiptReversalProjection(Invoice $invoice, string $paymentIntentId): array
    {
        return Reversals::receiptReversalProjection($invoice, $paymentIntentId);
    }

    public function lostDisputes(int $afterAt, string $afterKey, int $limit): array
    {
        return $this->returns->lostDisputes($afterAt, $afterKey, $limit);
    }

    public function accountDisputes(User $user): array
    {
        return Disputes::accountDisputes((int) $user->id);
    }

    public function receiptReturnStatus(Invoice $invoice, string $paymentIntentId, string $allocationKey): ?array
    {
        return $this->returns->receiptReturnStatus($invoice, $paymentIntentId, $allocationKey);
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

    /** The PaymentIntent of the invoice's current payment attempt, for callers outside the gateway. */
    public function invoicePaymentIntent(Invoice $invoice): ?string
    {
        return Attempt::find($invoice->user, $invoice)?->intent_id;
    }

    public function cancelInvoicePayments($invoice, bool $forCredit = false, ?string $expectedAttemptKey = null, ?array $scan = null, bool $automated = false): bool
    {
        return $this->cancellation->cancelInvoicePayments($invoice, $forCredit, $expectedAttemptKey, $scan, $automated);
    }

    public function webhook(Request $request)
    {
        return $this->webhook->webhook($request);
    }

}
