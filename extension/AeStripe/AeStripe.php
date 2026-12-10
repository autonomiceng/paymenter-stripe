<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Contracts\ReceiptOwner;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Events\Service\Updated;
use App\Events\ServiceCancellation\Created;
use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\BillingAgreement;
use App\Models\Extension;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\Service;
use App\Models\User;
use Carbon\Carbon;
use Exception;
use Filament\Notifications\Notification;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\Checkout;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\CardDuplicates;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\CheckoutIntent;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\ChargeRecovery;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\SetupConsent;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\SetupIntent;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\SubscriptionAttempt;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\SubscriptionPayments;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\Webhooks;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\TransactionMethod;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Outcome, PaymentLock, Reviews};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Money;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Consent;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Enrollment;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Index;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\{Ledger, Reversals};

// Core autoloads installed extensions from extensions/; this finds the classes of a copy loaded from anywhere else, as
// the uploader and tests load it.
spl_autoload_register(function (string $class): void {
    $file = __DIR__ . '/' . strtr(substr($class, strlen(__NAMESPACE__) + 1), '\\', '/') . '.php';
    if (str_starts_with($class, __NAMESPACE__ . '\\') && is_file($file)) require $file;
});
require_once __DIR__ . '/Contracts/ReceiptOwner.php';
require_once __DIR__ . '/Concerns/Checkout.php';
require_once __DIR__ . '/Concerns/CardDuplicates.php';
require_once __DIR__ . '/Concerns/SavedMethods.php';
require_once __DIR__ . '/Concerns/SavedMethodBindings.php';
require_once __DIR__ . '/Concerns/SubscriptionAttempt.php';
require_once __DIR__ . '/Concerns/SubscriptionPayments.php';
require_once __DIR__ . '/Concerns/CheckoutIntent.php';
require_once __DIR__ . '/Concerns/PaymentActions.php';
require_once __DIR__ . '/Concerns/ChargeRecovery.php';
require_once __DIR__ . '/Concerns/RenewalRetry.php';
require_once __DIR__ . '/Concerns/InvoicePayments.php';
require_once __DIR__ . '/Concerns/SetupConsent.php';
require_once __DIR__ . '/Concerns/AutoPayInheritance.php';
require_once __DIR__ . '/Concerns/SavedMethodNotices.php';
require_once __DIR__ . '/Concerns/SetupIntent.php';
require_once __DIR__ . '/Concerns/Webhooks.php';
require_once __DIR__ . '/Concerns/TransactionMethod.php';

#[ExtensionMeta(
    name: 'AE Stripe',
    description: 'Stripe payments with saved cards.',
    version: '0.1.2',
    author: 'Autonomic Engineering',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA1MTIgNTEyIj48cmVjdCB3aWR0aD0iNTEyIiBoZWlnaHQ9IjUxMiIgZmlsbD0iIzUzM0FGRCIvPjxwYXRoIGQ9Ik0xMjAgMzkyTDM5MiAzMzRWMTEyTDEyMCAxNz hWMzk yWiIgZmlsbD0iI2ZmZiIvPjwvc3ZnPg=='
)]
class AeStripe extends Gateway implements ReceiptOwner
{
    use Concerns\PaymentActions, Concerns\SavedMethodNotices, Concerns\AutoPayInheritance, Concerns\RenewalRetry, Concerns\InvoicePayments, CardDuplicates, Concerns\SavedMethods, Concerns\SavedMethodBindings, Checkout, SubscriptionAttempt, SubscriptionPayments, CheckoutIntent, ChargeRecovery, SetupConsent, SetupIntent, Webhooks, TransactionMethod;

    public const WEBHOOK_PATH = '/extensions/ae-stripe/webhook';
    public const AUTO_PAY_CONSENT = Account::AUTO_PAY_CONSENT;
    private const API_VERSION = StripeRequest::API_VERSION;
    private const CUSTOMER_POST_CUTOFF_SECONDS = 23 * 3600;
    private const CUSTOMER_RECOVERY_AFTER_SECONDS = 25 * 3600;

    private Stripe\Settings $settings;
    private Stripe\Client $client;
    private Stripe\Endpoint $endpoint;
    private Payments\Fees $fees;
    private Receipts\Returns $returns;

    public function __construct($config = [])
    {
        parent::__construct($config);
        // Core finds the settings row through the calling class, so Settings reads and caches through this class.
        $this->settings = new Stripe\Settings(fn ($key) => parent::config($key),
            function (array ...$values) { $this->config = array_replace($this->config, ...$values); });
        $this->client = new Stripe\Client($this->settings);
        $this->endpoint = new Stripe\Endpoint($this->settings);
        $this->fees = new Payments\Fees($this->client);
        $this->returns = new Receipts\Returns($this->client, $this->fees);
    }

    public function installed()
    {
        $this->upgraded();
    }

    public function upgraded($oldVersion = null)
    {
        app(\Illuminate\Database\Migrations\Migrator::class)->run(base_path('extensions/Gateways/AeStripe/database/migrations'));
    }

    public function retryPaymentFees(): void
    {
        $this->fees->retryPaymentFees();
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
        CustomerDisputeNotice::boot();
        $this->configureStaffAutoPay();
        $this->settings->configureSecretSettings();
        if (app()->runningInConsole()) {
            // Each deletion owns its provider guard. Recovery must also run on file-cache installations.
            app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $this->retrySubscriptionCancellations())
                ->name('ae-stripe:subscription-cancellations')->everyFiveMinutes());
            app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $this->retryAutoPayInheritance())
                ->name('ae-stripe:auto-pay-inheritance')->everyMinute()->onOneServer()->withoutOverlapping(5));
            app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => Consent::retryAutoPayConsents())
                ->name('ae-stripe:auto-pay-consents')->everyMinute()->onOneServer()->withoutOverlapping(5));
            app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(function () {
                $this->retryChargeAttempts();
                $this->retrySavedMethodNotices();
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
                    if ($interval = $this->savedNoticePollInterval($component)) {
                        // Skip non-element prefixes and respect quoted '>' inside the actual root tag.
                        $root = '/\A(?:\s|<!--.*?-->|<\?.*?\?>|<!DOCTYPE[^>]*>)*<[a-zA-Z][a-zA-Z0-9:-]*(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s';
                        $patched = preg_replace_callback($root, fn ($match) => $match[0] . '<span hidden data-ae-stripe-notice-poll wire:key="ae-stripe-notice-poll-' . $interval . '" wire:poll.' . $interval . 's="$refresh"></span>', $html, 1);
                        if (is_string($patched)) $replaceHtml($patched);
                    }
                };
            });
            app(\Livewire\EventBus::class)->before('dehydrate', function ($component, $context) {
                $this->settings->hideInternalSettings($component);
                $this->deliverSavedMethodNotice($component, $context);
                $this->deliverAutoPayPendingNotice($component, $context);
            });
            app(\Livewire\EventBus::class)->before('call', function ($component, $method, $params, $context, $returnEarly) {
                $this->bindNativeSavedMethod($component, $method, $returnEarly);
            });
        }
        require __DIR__ . '/routes.php';
        // Register webhook route
        View::addNamespace('gateways.ae-stripe', __DIR__ . '/resources/views');
        FilamentView::registerRenderHook(PanelsRenderHook::CONTENT_START, fn () => Bundled::gatewayWarning());
        Event::listen(\App\Events\Invoice\Updated::class, function ($event) {
            if ($event->invoice->status === 'pending') return;
            \Illuminate\Support\Facades\DB::afterCommit(function () use ($event) {
                try { $this->cancelInvoicePayments($event->invoice); }
                catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('AeStripe invoice cancellation will retry', ['invoice_id' => $event->invoice->id]); }
            });
        });
        Service::updating(fn ($service) => $this->invalidatePendingAutoPay($service));
        Event::listen(\App\Events\Service\Created::class, fn ($event) => $this->applyNewServiceAutoPay($event->service));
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
                    $this->updateSubscription($event->service);
                } catch (Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('AeStripe subscription sync failed', ['service_id' => $event->service->id]);
                }
            }
            // Check if the service is canceled
            if ($event->service->isDirty('status') && $event->service->status === Service::STATUS_CANCELLED) {
                $id = $event->service->id;
                \Illuminate\Support\Facades\DB::afterCommit(fn () => $this->attemptSubscriptionCancellation($id));
            }
        });

        Event::listen(Created::class, function (Created $event) {
            $service = $event->cancellation->service;
            if ($service->properties->where('key', 'has_stripe_subscription')->first()?->value !== '1' || !$service->subscription_id) {
                // If the service is not a stripe subscription, skip
                return;
            }
            $id = $service->id;
            \Illuminate\Support\Facades\DB::afterCommit(fn () => $this->attemptSubscriptionCancellation($id));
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

    private function setupSubscription($setupIntent)
    {
        $invoice = Invoice::findOrFail($setupIntent->metadata->invoice_id);
        $user = $invoice->user;
        $stripeCustomerId = $user->properties->where('key', 'stripe_id')->first();
        // Create customer if not exists
        if (!$stripeCustomerId) {
            throw new \Exception('Stripe customer not found');
        } else {
            $customer = $this->client->request('get', '/customers/' . $stripeCustomerId->value);
        }

        if (($setupIntent->customer ?? null) !== $customer->id) {
            \Illuminate\Support\Facades\Log::warning('AeStripe subscription setup customer mismatch', ['invoice_id' => $invoice->id]);
            return;
        }
        $method = $this->client->request('get', '/payment_methods/' . $setupIntent->payment_method);
        if (!$this->methodCustomerMatches($user, $method)) return;

        // Make payment method default
        $paymentMethod = $this->client->request('post', '/customers/' . $customer->id, [
            'invoice_settings' => ['default_payment_method' => $setupIntent->payment_method],
        ]);

        // Create subscription
        foreach ($invoice->items as $item) {
            if ($item->reference_type !== Service::class) {
                continue;
            }
            $service = $item->reference;
            if ($service->status === Service::STATUS_CANCELLED) continue;
            if ($service->subscription_id) {
                $service->properties()->updateOrCreate(['key' => 'has_stripe_subscription'], ['value' => true]);
                continue;
            }
            $product = $service->product;

            // Check if the service->product already exists in Stripe
            $stripeProduct = $this->client->request('get', '/products/search', ['query' => 'metadata[\'product_id\']:\'' . $product->id . '\'']);

            if (empty($stripeProduct->data)) {
                // Create product
                $stripeProduct = $this->client->request('post', '/products', [
                    'name' => $product->name,
                    'metadata' => ['product_id' => $product->id],
                ]);
            } else {
                $stripeProduct = $stripeProduct->data[0];
            }

            $phases = [];
            // Check if current invoice item price is bigger then service price (then we have a setup fee)
            if ($item->price != $service->price) {
                $phases[] = [
                    'items' => [
                        [
                            'price_data' => [
                                'currency' => $invoice->currency_code,
                                'product' => $stripeProduct->id,
                                'unit_amount' => Money::toMinorUnits($item->price, $invoice->currency_code),
                                'recurring' => [
                                    'interval' => $service->plan->billing_unit,
                                    'interval_count' => $service->plan->billing_period,
                                ],
                            ],
                            'quantity' => 1,
                        ],
                    ],
                    'duration' => [
                        'interval' => $service->plan->billing_unit,
                        'interval_count' => $service->plan->billing_period,
                    ],
                    'metadata' => [
                        'service_id' => $service->id, 'ae_stripe_gateway' => '1',
                    ],
                    'proration_behavior' => 'none',
                ];
            }
            $phases[] = [
                'items' => [
                    [
                        'price_data' => [
                            'currency' => $invoice->currency_code,
                            'product' => $stripeProduct->id,
                            'unit_amount' => Money::toMinorUnits($service->price * $service->quantity, $invoice->currency_code),
                            'recurring' => [
                                'interval' => $service->plan->billing_unit,
                                'interval_count' => $service->plan->billing_period,
                            ],
                        ],
                        'quantity' => 1,
                    ],
                ],
                'metadata' => [
                    'service_id' => $service->id, 'ae_stripe_gateway' => '1',
                ],
                'proration_behavior' => 'none',
            ];

            $subscriptionId = $this->subscriptionAttempt($user, $setupIntent, $service, [
                'customer' => $customer->id,
                'start_date' => 'now',
                'billing_mode' => ['type' => 'classic'],
                'phases' => $phases,
                'metadata' => ['service_id' => $service->id, 'ae_stripe_gateway' => '1'],
            ]);

            // Update service with subscription id
            $service->update(['subscription_id' => $subscriptionId]);
            $service->properties()->updateOrCreate(['key' => 'has_stripe_subscription'], ['value' => true]);
        }
    }

    public function updateSubscription(Service $service)
    {
        // Grab the schedule from Stripe
        $scheduleId = $this->client->request('get', '/subscriptions/' . $service->subscription_id);

        if ($service->isDirty('price')) {
            if ($scheduleId->schedule) {

                $oldPhases = $this->client->request('get', '/subscription_schedules/' . $scheduleId->schedule)->phases;
                // Overwrite phase 2 item 0 with the new price
                $phases = [];
                // Only keep items and end, start date
                foreach ($oldPhases as $phase) {
                    $phases[] = [
                        'items' => $phase->items,
                        'end_date' => $phase->end_date,
                        'start_date' => $phase->start_date,
                    ];
                }
                // Check if the service->product already exists in Stripe
                $product = $service->product;
                $stripeProduct = $this->client->request('get', '/products/search', ['query' => 'metadata[\'product_id\']:\'' . $product->id . '\'']);

                if (empty($stripeProduct->data)) {
                    // Create product
                    $stripeProduct = $this->client->request('post', '/products', [
                        'name' => $product->name,
                        'metadata' => ['product_id' => $product->id],
                    ]);
                } else {
                    $stripeProduct = $stripeProduct->data[0];
                }
                // Latest phase is the current one
                $key = count($phases) - 1;
                $phases[$key]['items'][0]->price_data = [
                    'currency' => $service->currency->code,
                    'unit_amount' => Money::toMinorUnits($service->price * $service->quantity, $service->currency->code),
                    'product' => $stripeProduct->id,
                    'recurring' => [
                        'interval' => $service->plan->billing_unit,
                        'interval_count' => $service->plan->billing_period,
                    ],
                ];
                $phases[$key]['items'][0]->price = null;
                $phases[$key]['items'][0]->plan = null;

                // Update the schedule
                $this->client->request('post', '/subscription_schedules/' . $scheduleId->schedule, [
                    'phases' => $phases,
                    'proration_behavior' => 'none',
                ]);
            } else {
                // Get subscription
                $subscription = $this->client->request('get', '/subscriptions/' . $service->subscription_id);
                // Get first item
                $item = $subscription->items->data[0];
                // Update price
                $this->client->request('post', '/subscription_items/' . $item->id, [
                    'price_data' => [
                        'currency' => $service->currency->code,
                        'unit_amount' => Money::toMinorUnits($service->price * $service->quantity, $service->currency->code),
                        'product' => $item->price->product,
                        'recurring' => [
                            'interval' => $service->plan->billing_unit,
                            'interval_count' => $service->plan->billing_period,
                        ],
                    ],
                    'proration_behavior' => 'none',
                ]);
            }
        }

        if ($service->isDirty('expires_at')) {
            $periodEnd = $scheduleId->items->data[0]->current_period_end ?? null;
            if ($periodEnd === null) {
                throw new \UnexpectedValueException('Stripe subscription item has no period end');
            }
            $subDate = Carbon::createFromTimestamp($periodEnd)->startOfDay();
            // Check if current date is before the end date of the subscription
            if ($subDate == $service->expires_at || $service->expires_at <= $subDate) {
                return;
            }

            if ($scheduleId->schedule) {
                // As phases are only used for the setup fee, we can remove the phases
                $this->client->request('post', '/subscription_schedules/' . $scheduleId->schedule . '/release', []);

                // Get subscription
                $subscription = $this->client->request('get', '/subscriptions/' . $service->subscription_id);
                // Get first item
                $item = $subscription->items->data[0];
                // Update price
                $this->client->request('post', '/subscription_items/' . $item->id, [
                    'price_data' => [
                        'currency' => $service->currency->code,
                        'unit_amount' => Money::toMinorUnits($service->price * $service->quantity, $service->currency->code),
                        'product' => $item->price->product,
                        'recurring' => [
                            'interval' => $service->plan->billing_unit,
                            'interval_count' => $service->plan->billing_period,
                        ],
                    ],
                    'proration_behavior' => 'none',
                ]);
            }
            // Update the subscription
            $this->client->request('post', '/subscriptions/' . $service->subscription_id, [
                'trial_end' => $service->expires_at->timestamp,
                'proration_behavior' => 'none',
            ]);
        }
    }

    public function cancelSubscription(Service $service)
    {
        if (!$service->subscription_id) {
            return;
        }
        return ExtensionLocks::provider('subscription:' . $service->user_id, function () use ($service) {
            $subscription = ExtensionLocks::transaction('user:' . $service->user_id, function () use ($service) {
                $fresh = Service::where('id', $service->id)->lockForUpdate()->firstOrFail();
                abort_unless($fresh->user_id === $service->user_id, 409);
                return $fresh->subscription_id;
            });
            if (!$subscription) return;
            try { $cancelled = $this->client->request('delete', '/subscriptions/' . $subscription); }
            catch (\Illuminate\Http\Client\ConnectionException | RequestException $e) {
                // A lost DELETE response or a repeated DELETE is not proof. Retrieve the same subscription.
                $cancelled = $this->client->request('get', '/subscriptions/' . $subscription);
            }
            abort_unless(($cancelled->id ?? null) === $subscription && ($cancelled->status ?? null) === 'canceled', 409);
            ExtensionLocks::transaction('user:' . $service->user_id, function () use ($service, $subscription) {
                $fresh = Service::where('id', $service->id)->lockForUpdate()->firstOrFail();
                if ($fresh->user_id !== $service->user_id || $fresh->subscription_id !== $subscription) return;
                $fresh->update(['subscription_id' => null]);
                $fresh->properties()->where('key', 'has_stripe_subscription')->delete();
            });
            return true;
        }, cancellation: true);
    }

    private function attemptSubscriptionCancellation(int $id): void
    {
        try {
            if (!Bundled::bundledInactive(requireAbsent: true)) return;
            $service = Service::where('id', $id)->first();
            if (!$service || !$service->subscription_id
                || $service->properties()->where('key', 'has_stripe_subscription')->first()?->value !== '1'
                || ($service->status !== Service::STATUS_CANCELLED && !$service->cancellation()->exists())) return;
            $this->cancelSubscription($service);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('AeStripe subscription cancellation will retry', ['service_id' => $id]);
        }
    }

    public function retrySubscriptionCancellations(): void
    {
        if (!Bundled::bundledInactive(requireAbsent: true)) return;
        Service::whereNotNull('subscription_id')
            ->whereHas('properties', fn ($query) => $query->where('key', 'has_stripe_subscription')->where('value', '1'))
            ->where(fn ($query) => $query->where('status', Service::STATUS_CANCELLED)->orWhereHas('cancellation'))
            ->chunkById(100, function ($services) {
                foreach ($services as $service) $this->attemptSubscriptionCancellation($service->id);
            });
    }

    public function supportsBillingAgreements(): bool
    {
        return true;
    }

    /**
     * Ensure a Stripe Customer exists for the given user. If a customer already
     * exists it will be returned; otherwise a new customer will be created.
     *
     * @param  bool  $includeDetails  Whether to include address, phone, and company details
     * @return object Stripe customer object
     */
    private function createOrGetStripeCustomer($user, $includeDetails = true)
    {
        $previous = ExtensionLocks::transaction('user:' . $user->id, function () use ($user) {
            $stored = PaymentLock::lockedUserProperty($user, 'ae_stripe_customer_create');
            if ($stored) {
                $age = time() - json_decode($stored->value, true, flags: JSON_THROW_ON_ERROR)['created'];
                // The quiet interval also excludes provider reads of the previous binding.
                abort_unless($age < self::CUSTOMER_POST_CUTOFF_SECONDS || $age >= self::CUSTOMER_RECOVERY_AFTER_SECONDS, 409);
            }
            return PaymentLock::lockedUserProperty($user, 'stripe_id')?->value;
        });
        if ($previous) {
            try {
                $customer = $this->client->request('get', '/customers/' . $previous);
                if (($customer->deleted ?? false) !== true) return $customer;
            } catch (RequestException $e) {
                if ($e->response->status() !== 404 || $e->response->json('error.code') !== 'resource_missing') throw $e;
            }
        }
        $claim = ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $includeDetails, $previous) {
            abort_unless(PaymentLock::lockedUserProperty($user, 'stripe_id')?->value === $previous, 409);
            $stored = PaymentLock::lockedUserProperty($user, 'ae_stripe_customer_create');
            if ($stored) return json_decode($stored->value, true, flags: JSON_THROW_ON_ERROR);
            $claim = $this->customerCreationClaim($user, $includeDetails, $previous);
            $user->properties()->updateOrCreate(['key' => 'ae_stripe_customer_create'], ['value' => json_encode($claim, JSON_THROW_ON_ERROR)]);
            return $claim;
        });
        abort_unless($claim['previous'] === $previous, 409);
        $customer = null;
        $age = time() - $claim['created'];
        if ($age >= self::CUSTOMER_POST_CUTOFF_SECONDS) {
            // Stripe can finish a POST after our client timeout. Allow a two-hour gap before recovery;
            // only Stripe processing delayed beyond two hours could still duplicate a customer.
            abort_unless($age >= self::CUSTOMER_RECOVERY_AFTER_SECONDS, 409);
            $customer = $this->recoverCustomerCreation($user, $claim);
            $claim = ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $previous, $claim, $customer, $includeDetails) {
                abort_unless(PaymentLock::lockedUserProperty($user, 'stripe_id')?->value === $previous, 409);
                $stored = PaymentLock::lockedUserProperty($user, 'ae_stripe_customer_create');
                abort_unless($stored && json_decode($stored->value, true)['key'] === $claim['key'], 409);
                if ($customer) return $claim;
                // A complete listing found no customer from this claim. Never replay its expired key.
                $next = $this->customerCreationClaim($user, $includeDetails, $previous);
                $stored->update(['value' => json_encode($next, JSON_THROW_ON_ERROR)]);
                return $next;
            });
        }
        if (!$customer) {
            // Recheck immediately before sending, including when the earlier age check was still before expiry.
            abort_unless(time() - $claim['created'] < self::CUSTOMER_POST_CUTOFF_SECONDS, 409);
            $customer = $this->client->request('post', '/customers', $claim['payload'], $claim['key']);
        }
        return ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $previous, $claim, $customer) {
            $current = PaymentLock::lockedUserProperty($user, 'stripe_id')?->value;
            abort_unless(in_array($current, [$previous, $customer->id], true), 409);
            $stored = PaymentLock::lockedUserProperty($user, 'ae_stripe_customer_create');
            abort_unless($stored ? json_decode($stored->value, true)['key'] === $claim['key'] : $current === $customer->id, 409);
            $user->properties()->updateOrCreate(['key' => 'stripe_id'], ['value' => $customer->id]);
            $user->properties()->where('key', 'ae_stripe_customer_create')->delete();
            return $customer;
        });
    }

    private function customerCreationClaim($user, bool $includeDetails, ?string $previous): array
    {
        $key = 'customer_' . bin2hex(random_bytes(16));
        $payload = $this->customerPayload($user, $includeDetails);
        $payload['metadata']['ae_stripe_customer_claim'] = $key;
        return ['key' => $key, 'previous' => $previous, 'created' => time(), 'payload' => $payload];
    }

    private function recoverCustomerCreation($user, array $claim): ?object
    {
        // Search is eventually consistent. Enumerate the entire customer list before declaring creation absent.
        // Old claims lack a marker: only a unique customer with this owner, excluding the old binding, is safe.
        $marker = $claim['payload']['metadata']['ae_stripe_customer_claim'] ?? null;
        $params = ['limit' => 100];
        $matches = [];
        do {
            $page = $this->client->request('get', '/customers', $params);
            abort_unless(is_array($page->data ?? null) && is_bool($page->has_more ?? null), 409);
            foreach ($page->data as $candidate) {
                if (($candidate->deleted ?? false) || $candidate->id === $claim['previous']
                    || (string) ($candidate->metadata->user_id ?? '') !== (string) $user->id) continue;
                if ($marker !== null && ($candidate->metadata->ae_stripe_customer_claim ?? null) !== $marker) continue;
                $matches[$candidate->id] = $candidate;
            }
            if ($page->has_more) {
                $last = end($page->data)->id ?? null;
                abort_unless($last && $last !== ($params['starting_after'] ?? null), 409);
                $params['starting_after'] = $last;
            }
        } while ($page->has_more);
        abort_unless(count($matches) <= 1, 409);
        return $matches ? reset($matches) : null;
    }

    private function customerPayload($user, bool $includeDetails): array
    {
        // Build basic payload
        $payload = [
            'email' => $user->email,
            'name' => $user->name,
            'metadata' => ['user_id' => $user->id],
        ];

        // Add detailed information if requested
        if ($includeDetails) {
            $props = $user->properties()->pluck('value', 'key')->toArray();

            if (!empty($props['company_name'])) {
                $payload['description'] = $props['company_name'];
            }

            $address = array_filter([
                'line1' => $props['address'] ?? null,
                'line2' => $props['address2'] ?? null,
                'city' => $props['city'] ?? null,
                'state' => $props['state'] ?? null,
                'postal_code' => $props['zip'] ?? null,
                'country' => $props['country'] ?? null,
            ]);

            if ($address) {
                $payload['address'] = $address;
            }

            if (!empty($props['phone'])) {
                $payload['phone'] = $props['phone'];
            }
        }

        return $payload;
    }

    public function createBillingAgreement($user)
    {
        abort_unless(Bundled::gatewayEnabled(), 409);
        abort_unless(Auth::id() == $user->id, 403);
        // Create or fetch a Stripe customer for this user, use detailed info based on setting
        $includeDetails = (bool) $this->settings->config('stripe_create_customers');
        $customer = $this->createOrGetStripeCustomer($user, $includeDetails);

        $setupIntent = $this->accountSetupIntent($user, [
            'metadata' => [
                'user_id' => $user->id,
                'is_billing_agreement' => '1',
                'ae_stripe_gateway' => '1',
            ],
            'usage' => 'off_session',
            'customer' => $customer->id,
            // Auto Pay charges a saved card or Link later, so the form offers only those.
            'allowed_payment_method_types' => ['card', 'link'],
        ]);

        // Return the client secret to the frontend to complete the setup
        return view('gateways.ae-stripe::billing-agreement', ['intent' => $setupIntent, 'type' => 'setup', 'stripePublishableKey' => $this->settings->config('stripe_publishable_key'),
            'linkDisplay' => $this->settings->stripeLinkDisplay(), 'businessName' => $this->settings->stripeBusinessName(),
            'saveConsentVersion' => self::SAVE_CONSENT,
            'autoPayConsentVersion' => Account::AUTO_PAY_CONSENT, 'autoPayDefault' => Account::autoPayDefault($user)]);
    }

    public function cancelBillingAgreement(BillingAgreement $billingAgreement): bool
    {
        try {
            $lock = Index::savedMethodLock((int) $billingAgreement->user_id);
        } catch (SavedMethodRetryException $e) {
            return false;
        }
        if (!$lock->get()) return false;
        try {
            return $this->removeSavedMethodCopies($billingAgreement);
        } finally {
            $lock->release();
        }
    }

    public function setupAgreement(Request $request)
    {
        abort_unless(Bundled::gatewayEnabled(), 409);
        $request->validate([
            'setup_intent' => 'required|string|regex:/^seti_[a-zA-Z0-9]{24,}$/|max:255',
        ]);

        $setupIntent = $this->client->request('get', '/setup_intents/' . $request->input('setup_intent'));

        if ($setupIntent->status !== 'succeeded') {
            return redirect()->route('account.payment-methods')->with('notification', [
                'type' => 'danger',
                'message' => 'Could not add your payment method. Try again.',
            ]);
        }
        // Validate if user id matches
        if (Auth::id() != $setupIntent->metadata->user_id) {
            abort(403, 'Unauthorized');
        }

        try {
            $saved = $this->setupBillingAgreement($setupIntent);
            abort_unless($saved, 409);
        } catch (DisplayException | SavedMethodRetryException $e) {
            return redirect()->route('account.payment-methods')->with('notification', [
                'type' => 'danger', 'message' => $e->getMessage(),
            ]);
        }

        if (is_array($saved)) return redirect()->route('account.payment-methods')->with('notification', [
            'type' => 'success', 'message' => $saved['message'],
        ]);
        return redirect()->route('account.payment-methods')->with('notification', [
            'type' => 'success',
            'message' => 'Payment method added successfully.',
        ]);
    }

    private function setupBillingAgreement($setupIntent)
    {
        // Get setup intent with expanded data
        $setupIntent = $this->client->request('get', '/setup_intents/' . $setupIntent->id, [
            'expand' => ['latest_attempt'],
        ]);

        if (($setupIntent->metadata->is_billing_agreement ?? null) !== '1'
            || !in_array($setupIntent->metadata->ae_stripe_setup_consent ?? null, self::SAVE_CONSENTS, true)
            || empty($setupIntent->metadata->ae_stripe_setup_consent_at)
            || ($setupIntent->metadata->ae_stripe_setup_consent_user ?? null) != ($setupIntent->metadata->user_id ?? null)
            || $setupIntent->status !== 'succeeded') return false;
        $user = User::findOrFail($setupIntent->metadata->user_id);
        $customer = $user->properties()->where('key', 'stripe_id')->first()?->value;
        if (!$customer || ($setupIntent->customer ?? null) !== $customer) return false;

        // Get the actual payment method that will be used for future charges
        $actualPaymentMethod = $this->getActualPaymentMethod($setupIntent);

        return $this->persistAgreement($user, $actualPaymentMethod, ['source' => $setupIntent->id,
            'version' => $setupIntent->metadata->ae_stripe_setup_consent,
            'accepted_at' => (int) $setupIntent->metadata->ae_stripe_setup_consent_at, 'user_id' => $user->id]);
    }

    private function getActualPaymentMethod($setupIntent)
    {
        $latestAttempt = $setupIntent->latest_attempt;

        // Check if the payment method was converted to another type
        if ($latestAttempt && isset($latestAttempt->payment_method_details)) {
            $details = $latestAttempt->payment_method_details;

            if (in_array($details->type, ['ideal', 'bancontact', 'sofort'])) {
                // These payment methods can be converted to SEPA Direct Debit
                return $this->client->request('get', '/payment_methods/' . $details->{$details->type}->generated_sepa_debit);
            }
        }

        // If no conversion, use the original payment method
        return $this->client->request('get', '/payment_methods/' . $setupIntent->payment_method);
    }

    public function autoPayConsent(?string $card = null): array
    {
        return Account::autoPayConsent($card);
    }

    public function autoPayOffered(User $user): bool
    {
        return Account::autoPayOffered($user);
    }

    public function autoPayGeneration(User $user, bool $lock = false): int
    {
        return Account::autoPayGeneration($user, $lock);
    }

    public function autoPayDefault(User $user, bool $lock = false): ?array
    {
        return Account::autoPayDefault($user, $lock);
    }

    public function autoPayCard(User $user, bool $lock = false): ?int
    {
        return Account::autoPayCard($user, $lock);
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

    public function retryAutoPayConsents(): void
    {
        Consent::retryAutoPayConsents();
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

    /**
     * Turn on and pay, from the one consent in the Turn on dialog. The consent is stored before any charge, bound to
     * this payment: user, invoice, card, words, time, the Auto Pay choice count and a random id that goes on the
     * PaymentIntent. Only recordIntentPayment() decides what it is worth: a success of that exact intent with that
     * card marks it paid, and its failure, or another payment of the invoice, ends it. Auto Pay turns on from a paid
     * consent only (enrollPaidAutoPayConsent), never from the invoice's status. Once it is on, the other invoices
     * are paid as Auto Pay payments, each under the gateway's Auto Pay card check. The caller checks that each
     * invoice is the customer's own, open, and at the amount shown.
     *
     * @param  array<int, array{0: Invoice, 1: string}>  $invoices  invoice and accepted amount, oldest first
     * @return array{enabled: bool, invoices: array<int, array{id: int, status: string, message?: string}>, message: ?string}
     */
    public function turnOnAutoPayAndPay(User $user, BillingAgreement $agreement, array $invoices, string $version): array
    {
        $result = ['enabled' => false, 'invoices' => [], 'message' => null];
        if ($version !== Account::AUTO_PAY_CONSENT || !$invoices) {
            return ['message' => 'Refresh the page and try again.'] + $result;
        }
        if (!Bundled::gatewayEnabled() || !Bundled::bundledInactive()) {
            return ['message' => 'Payments are paused. Please check back later.'] + $result;
        }
        [$first, $amount] = $invoices[0];
        $key = Account::AUTO_PAY_CONSENT_KEY . $first->id;
        // The dialog was offered while Auto Pay was off; a choice made since then is newer than this consent.
        $consent = ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $agreement, $first, $key) {
            $locked = User::where('id', $user->id)->firstOrFail();
            if (Account::autoPayOn($locked, lock: true)) return null;
            $consent = ['id' => 'apc_' . bin2hex(random_bytes(12)), 'user_id' => (int) $locked->id, 'invoice_id' => (int) $first->id,
                'agreement_id' => (int) $agreement->id, 'version' => Account::AUTO_PAY_CONSENT, 'accepted_at' => time(),
                'generation' => Account::autoPayGeneration($locked, lock: true), 'state' => 'charging', 'intent' => null];
            $locked->properties()->updateOrCreate(['key' => $key], ['value' => json_encode($consent, JSON_THROW_ON_ERROR)]);
            return $consent;
        });
        if (!$consent) return ['message' => 'Auto Pay changed. Refresh the invoice before paying.'] + $result;
        $pay = function (Invoice $invoice, string $amount, bool $autoPay, ?string $consentId = null) use ($agreement): array {
            try {
                $autoPay ? $this->chargeAutoPayAccepted($invoice, $amount, $agreement) : $this->chargeAccepted($invoice, $amount, $agreement, false, $consentId);
            } catch (\Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) {
                return ['id' => (int) $invoice->id, 'status' => 'processing'];
            } catch (\App\Exceptions\DisplayException $e) {
                return ['id' => (int) $invoice->id, 'status' => $invoice->fresh()->status, 'message' => $e->getMessage()];
            } catch (\Throwable $e) {
                report($e);
                return ['id' => (int) $invoice->id, 'status' => $invoice->fresh()->status, 'message' => 'Could not take this payment. Try again or contact support.'];
            }
            return ['id' => (int) $invoice->id, 'status' => $invoice->fresh()->status];
        };
        $paid = $pay($first, $amount, false, $consent['id']);
        $result['invoices'][] = ['id' => $paid['id'], 'status' => $paid['status']];
        // The settlement already acted on this consent; only its record says whether this payment turned Auto Pay on.
        Consent::enrollPaidAutoPayConsent((int) $user->id, $key, $consent['id']);
        $state = ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $key, $consent, $paid) {
            $locked = User::where('id', $user->id)->firstOrFail();
            $stored = json_decode(PaymentLock::lockedUserProperty($locked, $key)?->value ?? 'null', true);
            if (($stored['id'] ?? null) !== $consent['id']) return 'ended';
            // A paid consent stays for retryAutoPayConsents() when this enrollment could not finish.
            if (in_array($stored['state'], ['enrolled', 'changed', 'failed'], true) || $stored['state'] === 'charging' && $paid['status'] !== 'processing') {
                $locked->properties()->where('key', $key)->delete();
            }
            return $stored['state'];
        });
        if ($state === 'enrolled') {
            $result['enabled'] = true;
            foreach (array_slice($invoices, 1) as [$invoice, $amount]) {
                // A later invoice that is not paid keeps its own reason.
                $result['invoices'][] = array_intersect_key($pay($invoice, $amount, true), array_flip(['id', 'status', 'message']));
            }
            return $result;
        }
        if ($state === 'changed') return ['message' => 'The payment went through. Auto Pay was changed in another window, so that choice stays.'] + $result;
        if ($state === 'paid') return ['message' => 'The payment went through. Auto Pay turns on in a few minutes.'] + $result;
        if ($state === 'failed') return ['message' => 'The payment went through, but this card is no longer saved, so Auto Pay is still off. Add a card in Payment methods to turn it on.'] + $result;
        if ($state === 'charging' && $paid['status'] === 'processing') return ['message' => 'The payment is processing. Auto Pay turns on once it goes through.'] + $result;
        if (isset($paid['message'])) return ['message' => $paid['message']] + $result;
        // Ended without this payment: it failed, or another payment paid the invoice first.
        return ['message' => $paid['status'] === 'paid' ? 'This invoice was already paid, so Auto Pay was not turned on.' : 'This payment was not completed.'] + $result;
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

    public function receiptReturnStatus(Invoice $invoice, string $paymentIntentId, string $allocationKey): ?array
    {
        return $this->returns->receiptReturnStatus($invoice, $paymentIntentId, $allocationKey);
    }

    public function retryReceiptReturns(): void
    {
        $this->returns->retryReceiptReturns();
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

    /**
     * A customer's saved-method payment of the amount they accepted. Unlike charge(), which always confirms today's
     * balance, confirmation refuses a different balance under the payment lock, so a raised invoice is never charged.
     */
    public function chargeAccepted(Invoice $invoice, $amount, BillingAgreement $billingAgreement, bool $requireAutoPay = false, ?string $autoPayConsent = null)
    {
        return $this->charge($invoice, $amount, $billingAgreement, Money::toMinorUnits($amount, $invoice->currency_code), $requireAutoPay, strtolower($invoice->currency_code), $autoPayConsent);
    }

    /** Pay the open-invoice offer only while its accepted card is still the account Auto Pay card. */
    public function chargeAutoPayAccepted(Invoice $invoice, $amount, BillingAgreement $billingAgreement)
    {
        return $this->chargeAccepted($invoice, $amount, $billingAgreement, true);
    }

    /** $autoPayConsent: a turn-on and pay's consent id. The attempt keeps it and every confirmation puts it on the PaymentIntent. */
    public function charge(Invoice $invoice, $amount, BillingAgreement $billingAgreement, ?int $acceptedAmount = null, bool $requireAutoPay = false, ?string $acceptedCurrency = null, ?string $autoPayConsent = null)
    {
        $renewalStart = app()->runningInConsole();
        if ($renewalStart && $this->retainedRenewalInvoice($invoice)) {
            if ($acceptedAmount === null) $this->paymentPending(); // Domains owns first dispatch.
            $renewalStart = false;
        }
        $this->paymentRetryReserved = false;
        $customer = $invoice->user->properties()->where('key', 'stripe_id')->first()?->value;
        if (!$customer) {
            throw new DisplayException('Could not find your saved payment details. Add a new payment method.');
        }
        try {
            $data = $this->checkoutPaymentData($invoice, Money::toMinorUnits($amount, $invoice->currency_code), $customer)
                + ['agreement_id' => $billingAgreement->id, 'renewal_start' => $renewalStart];
            if ($acceptedAmount !== null) {
                $data['accepted_amount'] = $acceptedAmount;
                $data['accepted_currency'] = strtolower($acceptedCurrency ?? $invoice->currency_code);
            }
            if ($requireAutoPay) $data['auto_pay_agreement'] = (int) $billingAgreement->id;
            // Kept with the payment attempt, so every confirmation of it, recovered or not, carries the consent.
            if ($autoPayConsent) $data['auto_pay_consent'] = $autoPayConsent;
            if (!Bundled::gatewayEnabled()) {
                $this->reserveCommand($invoice, $data, paused: true);
                $this->paymentPending('Payments are paused. We will check this payment when payments resume.');
            }
            [$command, $intent, $outcome] = $this->checkoutIntent($invoice, $data);
            // Only this request's own command: its key claims the one send of the frozen card, quote and consent.
            if ($outcome === null) $this->confirmAttempt($invoice, $intent->id, ['off_session' => 'true'], $command->key, outcome: $outcome);
            if ($outcome === Outcome::Paid) return true;
            if ($outcome === Outcome::Hold) $this->paymentReconcileMessage();
            if ($outcome === Outcome::Funds) $this->paymentPending();
            if ($outcome === Outcome::Action) throw new DisplayException('This payment needs authentication. Use the one-time payment option to finish it.');
            throw new DisplayException('Your bank declined this card. Try a different card, or contact your bank.');
        } catch (\PDOException | \Illuminate\Database\QueryException $e) {
            // Before reservation there is no durable retry: let core surface that failure.
            // Afterwards even a lost DB connection may follow a landed Stripe confirm.
            if (!$this->paymentRetryReserved) throw $e;
            report($e);
            if (app()->runningInConsole()) return true;
            $this->paymentPending('We are checking this payment automatically. Refresh the invoice for its status.');
        } catch (PaymentPendingException $e) {
            // Core cron ignores the bool and emails failure for every thrown exception.
            if (app()->runningInConsole()) return true;
            throw $e;
        } catch (DisplayException $e) {
            if (app()->runningInConsole() && $e instanceof PaymentRefusalNotifiedException) return false;
            if (app()->runningInConsole() && isset($command) && PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($command) {
                return (Attempt::find($user, $current)?->key ?? $command->key) === $command->key && in_array(Attempt::schedule($user, $current)?->renewal, ['waiting', 'stopped'], true)
                    && Reviews::invoiceAuditExists($current, 'ae_stripe_payment_refused', ['notice_source' => $command->key]);
            })) return false; // This renewal refusal already has its linked notice; core must not send another.
            throw $e;
        }
    }

}
