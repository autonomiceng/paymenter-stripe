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
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\Amounts;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\Checkout;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\CardDuplicates;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\PaymentFees;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\CheckoutIntent;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\ChargeRecovery;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\SetupConsent;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\SetupIntent;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\Signature;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\SubscriptionAttempt;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\SubscriptionPayments;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\Webhooks;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\StripeMetadata;
use Paymenter\Extensions\Gateways\AeStripe\Concerns\TransactionMethod;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentRead;

require_once __DIR__ . '/ExtensionLocks.php';
require_once __DIR__ . '/Stripe/IntentRead.php';
require_once __DIR__ . '/DomainsRenewal.php';
require_once __DIR__ . '/StripeRequest.php';
require_once __DIR__ . '/GatewayLifecycle.php';
require_once __DIR__ . '/NativeMoneyGuard.php';
require_once __DIR__ . '/CustomerDisputeNotice.php';
require_once __DIR__ . '/ReceiptPresence.php';
require_once __DIR__ . '/TransactionMethods.php';
require_once __DIR__ . '/Contracts/ReceiptOwner.php';
require_once __DIR__ . '/Concerns/StripeMetadata.php';
require_once __DIR__ . '/Concerns/Signature.php';
require_once __DIR__ . '/Concerns/Checkout.php';
require_once __DIR__ . '/Concerns/CardDuplicates.php';
require_once __DIR__ . '/Concerns/SavedMethods.php';
require_once __DIR__ . '/SavedMethodRetryException.php';
require_once __DIR__ . '/Concerns/SavedMethodBindings.php';
require_once __DIR__ . '/Concerns/Amounts.php';
require_once __DIR__ . '/Concerns/SubscriptionAttempt.php';
require_once __DIR__ . '/Concerns/SubscriptionPayments.php';
require_once __DIR__ . '/Concerns/CheckoutIntent.php';
require_once __DIR__ . '/Concerns/PaymentActions.php';
require_once __DIR__ . '/PaymentPendingException.php';
require_once __DIR__ . '/PaymentDeclinedException.php';
require_once __DIR__ . '/PaymentRefusalNotifiedException.php';
require_once __DIR__ . '/Concerns/ChargeRecovery.php';
require_once __DIR__ . '/Concerns/PaymentNotices.php';
require_once __DIR__ . '/Concerns/RenewalRetry.php';
require_once __DIR__ . '/Concerns/InvoicePayments.php';
require_once __DIR__ . '/Concerns/ReceiptReversals.php';
require_once __DIR__ . '/Concerns/ReversalReview.php';
require_once __DIR__ . '/Concerns/WebhookContinuity.php';
require_once __DIR__ . '/Concerns/SetupConsent.php';
require_once __DIR__ . '/Concerns/AutoPay.php';
require_once __DIR__ . '/Concerns/AutoPayInheritance.php';
require_once __DIR__ . '/Concerns/SavedMethodNotices.php';
require_once __DIR__ . '/Concerns/SetupIntent.php';
require_once __DIR__ . '/Concerns/Webhooks.php';
require_once __DIR__ . '/Concerns/PaymentFees.php';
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
    use Concerns\PaymentActions, Concerns\PaymentNotices, Concerns\SavedMethodNotices, Concerns\AutoPayInheritance, Concerns\ReversalReview, Concerns\ReceiptReversals, Concerns\RenewalRetry, Concerns\AutoPay, Concerns\InvoicePayments, Concerns\WebhookContinuity, CardDuplicates, Concerns\SavedMethods, Concerns\SavedMethodBindings, PaymentFees, Signature, Checkout, Amounts, SubscriptionAttempt, SubscriptionPayments, CheckoutIntent, ChargeRecovery, SetupConsent, SetupIntent, Webhooks, StripeMetadata, TransactionMethod;

    public const WEBHOOK_PATH = '/extensions/ae-stripe/webhook';
    private const API_VERSION = StripeRequest::API_VERSION;
    private const CUSTOMER_POST_CUTOFF_SECONDS = 23 * 3600;
    private const CUSTOMER_RECOVERY_AFTER_SECONDS = 25 * 3600;

    private function adminInvoiceUrl(Invoice $invoice): string
    {
        // Paymenter places InvoiceResource inside InvoiceCluster.
        return url('/admin/invoice/invoices/' . $invoice->id . '/edit');
    }

    private function invoiceLabel(Invoice $invoice): string
    {
        return $invoice->number ? (string) $invoice->number : __('invoices.proforma_invoice', ['id' => $invoice->id]);
    }

    /** Whether a staff member can open a notice destination, so no page shows details or links they cannot follow. */
    public static function canOpen(User $staff, string $destination): bool
    {
        // Filament checks resource viewAny before the edit page's own permissions.
        $permissions = match ($destination) {
            'invoice' => ['admin.invoices.viewAny', 'admin.invoices.view', 'admin.invoices.update'],
            'audit' => ['admin.audit.viewAny'],
            'gateway' => ['admin.gateways.viewAny', 'admin.gateways.update'],
        };
        return $staff->role_id !== null && !array_filter($permissions, fn ($permission) => !$staff->hasPermission($permission));
    }

    private function noticeStaff(string $destination): array
    {
        $recipients = [];
        foreach (User::whereNotNull('role_id')->get() as $candidate) if (self::canOpen($candidate, $destination)) $recipients[] = $candidate;
        return $recipients;
    }

    private function invoiceNoticeBody(string $type, string $short, string $details): string
    {
        // These types have their complete next step in the native invoice Audit Log.
        // Payment/return reviews retain their full body until the destination has a resolution action/return state.
        return in_array($type, ['reversal', 'fee'], true) ? $short : $details;
    }

    public function boot()
    {
        NativeMoneyGuard::boot($this, $this->settleReleasedFundingAfterCommit(...));
        CustomerDisputeNotice::boot($this);
        $this->configureStaffAutoPay();
        $this->configureSecretSettings();
        if (app()->runningInConsole()) {
            // Each deletion owns its provider guard. Recovery must also run on file-cache installations.
            app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $this->retrySubscriptionCancellations())
                ->name('ae-stripe:subscription-cancellations')->everyFiveMinutes());
            app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $this->retryAutoPayInheritance())
                ->name('ae-stripe:auto-pay-inheritance')->everyMinute()->onOneServer()->withoutOverlapping(5));
            app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $this->retryAutoPayConsents())
                ->name('ae-stripe:auto-pay-consents')->everyMinute()->onOneServer()->withoutOverlapping(5));
            app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(function () {
                $this->retryChargeAttempts();
                $this->retrySavedMethodNotices();
            })
                ->name('ae-stripe:charge-attempts')->everyFiveMinutes()->onOneServer()->withoutOverlapping(60));
            app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $this->retryReceiptReturns())
                ->name('ae-stripe:receipt-returns')->everyFiveMinutes()->onOneServer()->withoutOverlapping(60));
            app()->booted(fn () => \Illuminate\Support\Facades\Schedule::call(fn () => $this->retryPaymentFees())
                ->name('ae-stripe:payment-fees')->hourly()->onOneServer()->withoutOverlapping(55));
            require_once __DIR__ . '/ResolveChargeCommand.php';
            require_once __DIR__ . '/BackfillOutboxCommand.php';
            require_once __DIR__ . '/DeduplicateCardsCommand.php';
            require_once __DIR__ . '/AdoptBundledCommand.php';
            \Illuminate\Console\Application::starting(function ($artisan) {
                $artisan->resolve(ResolveChargeCommand::class);
                $artisan->resolve(BackfillOutboxCommand::class);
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
                $this->hideInternalSettings($component);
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
        FilamentView::registerRenderHook(PanelsRenderHook::CONTENT_START, fn () => $this->gatewayWarning());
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
        if (!$this->bundledInactive(requireAbsent: true)) {
            return;
        }

        Event::listen(Updated::class, function (Updated $event) {
            if ($event->service->properties->where('key', 'has_stripe_subscription')->first()?->value !== '1' || !$event->service->subscription_id) {
                // If the service is not a stripe subscription, skip
                return;
            }
            if ($this->gatewayEnabled() && ($event->service->isDirty('price') || $event->service->isDirty('expires_at'))) {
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

    private function bundledInactive(bool $requireAbsent = false): bool
    {
        // Soft-deleted rows are excluded by the native model scope. Disabled rows still boot listeners.
        $bundled = \App\Models\Gateway::where('extension', 'Stripe');
        if (!$requireAbsent) $bundled->where('enabled', true);
        return !$bundled->exists();
    }

    public function canUseGateway($total, $currency, $type, $items): bool
    {
        return $this->gatewayEnabled() && $this->bundledInactive();
    }

    public function gatewayWarning()
    {
        $panel = Filament::getCurrentPanel();
        $user = Auth::user();
        if (!$panel || $panel->getId() !== 'admin' || !$user || !$user->canAccessPanel($panel) || !$this->gatewayEnabled()) return '';
        $gateways = [];
        foreach (\App\Models\Gateway::where('extension', 'Stripe')->where('enabled', true)->get() as $bundled) {
            $gateways[] = ['id' => $bundled->id, 'hasReferences' => GatewayLifecycle::hasReferences($bundled),
                'canUpdate' => $user->can('update', $bundled)];
        }
        return $gateways ? view('gateways.ae-stripe::gateway-warning', compact('gateways')) : '';
    }

    public function disableCore(Request $request)
    {
        $request->validate(['gateway_id' => 'required|integer']);
        $bundled = \App\Models\Gateway::where('extension', 'Stripe')->where('id', $request->input('gateway_id'))->firstOrFail();
        abort_unless(Auth::user()?->can('update', $bundled), 403);
        abort_unless($this->gatewayEnabled() && !GatewayLifecycle::hasReferences($bundled), 409);
        GatewayLifecycle::disable($bundled);
        Notification::make()->title('Core Stripe was turned off.')->success()->send();
        return redirect()->route('filament.admin.resources.gateways.index');
    }

    public function getConfig($values = [])
    {
        $state = $this->savedContinuityState();
        $webhookDescription = ($state['mode'] ?? null) === 'test' && ($state['delivery'] ?? null) === 'stripe_cli'
            ? 'Webhooks: Stripe CLI forwarding (test mode)' : 'Created automatically when you enable the gateway.';
        $savedKey = $this->savedSecretSetting('stripe_secret_key');
        $savedWebhookSecret = $this->savedSecretSetting('stripe_webhook_secret');
        return [
            [
                'name' => 'stripe_secret_key',
                'label' => 'Stripe restricted API key',
                'placeholder' => $savedKey === '' ? 'Enter your restricted API key' : $this->savedSecretPlaceholder($savedKey),
                'type' => 'password',
                'encrypted' => true,
                // One link for both keys: they sit side by side and come from the same Stripe page. Lazy, like a hint.
                'description' => fn () => new \Illuminate\Support\HtmlString('Find your API keys in the <a class="domains-link font-medium" style="text-decoration: underline"'
                    . ' href="https://dashboard.stripe.com/apikeys" target="_blank" rel="noopener noreferrer">Stripe dashboard'
                    . '<svg aria-hidden="true" viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2"'
                    . ' style="display: inline; margin-inline-start: 3px; vertical-align: -1px"><path d="M7 17 17 7M8 7h9v9"/></svg>'
                    . '<span style="position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap">'
                    . ' (opens in a new tab)</span></a>.'),
                // A saved key stays when the field is left blank.
                'required' => $savedKey === '',
            ],
            [
                'name' => 'stripe_publishable_key',
                'label' => 'Stripe publishable key',
                'placeholder' => 'Enter your publishable key',
                'type' => 'text',
                'required' => true,
            ],
            [
                'name' => 'stripe_create_customers',
                'label' => 'Send address and phone to Stripe',
                'type' => 'checkbox',
                'description' => 'Copy the customer\'s address, phone and company to Stripe when their Stripe customer is first created. Used on Stripe receipts. Later profile changes are not sent.',
                'required' => false,
            ],
            [
                'name' => 'stripe_link_display',
                'label' => 'Link at checkout',
                'type' => 'select',
                'options' => ['above_card' => 'Small Link button below the form', 'inside_card' => 'Inside card form',
                    'stripe_default' => 'Stripe default'],
                'default' => 'above_card',
                'description' => 'Stripe default also prefills the customer email.',
                // Gateways saved before this setting have no value; they read as the default.
                'required' => false,
            ],
            [
                'name' => 'stripe_webhook_secret',
                'label' => 'Stripe webhook signing secret',
                'placeholder' => $savedWebhookSecret === '' ? null : $this->savedSecretPlaceholder($savedWebhookSecret),
                'type' => 'password',
                'encrypted' => true,
                'description' => $webhookDescription,
                'required' => false,
            ],
            [
                'name' => 'stripe_revoke_previous_secrets',
                'label' => 'Revoke previous signing secrets',
                'type' => 'checkbox',
                'description' => 'If a secret leaked, save its replacement and select this to stop accepting old secrets immediately. Clears after saving.',
                'required' => false,
            ],
        ];
    }

    private const SECRET_SETTINGS = ['stripe_secret_key', 'stripe_webhook_secret'];

    private function savedSecretSetting(string $name): string
    {
        return (string) (\App\Models\Gateway::where('extension', 'AeStripe')->first()?->settings()->where('key', $name)->first()?->value ?? '');
    }

    private function savedSecretPlaceholder(string $value): string
    {
        return 'Saved, ends in ' . substr($value, -4) . '. Leave blank to keep it.';
    }

    // The native gateway editor fills every saved setting into the page and saves blank fields as empty.
    // Keep saved secrets out of the page, and keep the saved value when the field is left blank.
    private function configureSecretSettings(): void
    {
        if (!class_exists(\Filament\Forms\Components\TextInput::class)) return;
        \Filament\Forms\Components\TextInput::configureUsing(function ($field) {
            $name = preg_replace('/^settings\./', '', $field->getName(), 1, $count);
            if (!$count || !in_array($name, self::SECRET_SETTINGS, true)) return;
            $isAeStripe = fn ($record) => $record instanceof \App\Models\Gateway && $record->extension === 'AeStripe';
            $saved = fn ($record) => $record->settings()->where('key', $name)->first()?->value;
            $field->afterStateHydrated(function ($component, $record) use ($isAeStripe, $saved) {
                if ($isAeStripe($record) && filled($saved($record))) $component->state(null);
            })->dehydrateStateUsing(fn ($state, $record) => $isAeStripe($record) && blank($state) ? $saved($record) : $state);
        });
    }

    // The native gateway editor also fills internal settings into the page, such as the webhook
    // state with every credential. Send only the editor's own fields.
    private function hideInternalSettings($component): void
    {
        if (!$component instanceof \App\Admin\Resources\GatewayResource\Pages\EditGateway || !is_array($component->data['settings'] ?? null)
            || $component->getRecord()?->extension !== 'AeStripe') return;
        $component->data['settings'] = array_intersect_key($component->data['settings'], array_flip(array_column($this->getConfig(), 'name')));
    }

    public function enabled(Extension $gateway)
    {
        $this->updated($gateway);
        $this->disableEmptyBundled();
    }

    private function disableEmptyBundled(): void
    {
        $disabled = false;
        foreach (\App\Models\Gateway::where('extension', 'Stripe')->where('enabled', true)->get() as $bundled) {
            if (!GatewayLifecycle::hasReferences($bundled)) {
                GatewayLifecycle::disable($bundled);
                $disabled = true;
            }
        }
        if ($disabled) Notification::make()->title('Core Stripe was turned off.')->success()->send();
    }

    public function updated(Extension $gateway)
    {
        $this->updateWebhookContinuity($gateway);

        if ($gateway->enabled && $gateway->wasChanged('enabled')) $this->disableEmptyBundled();
    }

    private static function matchesRequestedMethodTypes(array $returned, array $requested): bool
    {
        return $returned !== [] && array_diff($returned, $requested) === [];
    }

    private function request($method, $url, $data = [], ?string $idempotencyKey = null)
    {
        $response = StripeRequest::send($this->config('stripe_secret_key'), $method, $url, $data, $idempotencyKey);
        return $this->readStripeObject($response->object());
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
            $customer = $this->request('get', '/customers/' . $stripeCustomerId->value);
        }

        if (($setupIntent->customer ?? null) !== $customer->id) {
            \Illuminate\Support\Facades\Log::warning('AeStripe subscription setup customer mismatch', ['invoice_id' => $invoice->id]);
            return;
        }
        $method = $this->request('get', '/payment_methods/' . $setupIntent->payment_method);
        if (!$this->methodCustomerMatches($user, $method)) return;

        // Make payment method default
        $paymentMethod = $this->request('post', '/customers/' . $customer->id, [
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
            $stripeProduct = $this->request('get', '/products/search', ['query' => 'metadata[\'product_id\']:\'' . $product->id . '\'']);

            if (empty($stripeProduct->data)) {
                // Create product
                $stripeProduct = $this->request('post', '/products', [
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
                                'unit_amount' => $this->toMinorUnits($item->price, $invoice->currency_code),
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
                            'unit_amount' => $this->toMinorUnits($service->price * $service->quantity, $invoice->currency_code),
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
        $scheduleId = $this->request('get', '/subscriptions/' . $service->subscription_id);

        if ($service->isDirty('price')) {
            if ($scheduleId->schedule) {

                $oldPhases = $this->request('get', '/subscription_schedules/' . $scheduleId->schedule)->phases;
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
                $stripeProduct = $this->request('get', '/products/search', ['query' => 'metadata[\'product_id\']:\'' . $product->id . '\'']);

                if (empty($stripeProduct->data)) {
                    // Create product
                    $stripeProduct = $this->request('post', '/products', [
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
                    'unit_amount' => $this->toMinorUnits($service->price * $service->quantity, $service->currency->code),
                    'product' => $stripeProduct->id,
                    'recurring' => [
                        'interval' => $service->plan->billing_unit,
                        'interval_count' => $service->plan->billing_period,
                    ],
                ];
                $phases[$key]['items'][0]->price = null;
                $phases[$key]['items'][0]->plan = null;

                // Update the schedule
                $this->request('post', '/subscription_schedules/' . $scheduleId->schedule, [
                    'phases' => $phases,
                    'proration_behavior' => 'none',
                ]);
            } else {
                // Get subscription
                $subscription = $this->request('get', '/subscriptions/' . $service->subscription_id);
                // Get first item
                $item = $subscription->items->data[0];
                // Update price
                $this->request('post', '/subscription_items/' . $item->id, [
                    'price_data' => [
                        'currency' => $service->currency->code,
                        'unit_amount' => $this->toMinorUnits($service->price * $service->quantity, $service->currency->code),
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
                $this->request('post', '/subscription_schedules/' . $scheduleId->schedule . '/release', []);

                // Get subscription
                $subscription = $this->request('get', '/subscriptions/' . $service->subscription_id);
                // Get first item
                $item = $subscription->items->data[0];
                // Update price
                $this->request('post', '/subscription_items/' . $item->id, [
                    'price_data' => [
                        'currency' => $service->currency->code,
                        'unit_amount' => $this->toMinorUnits($service->price * $service->quantity, $service->currency->code),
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
            $this->request('post', '/subscriptions/' . $service->subscription_id, [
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
            try { $cancelled = $this->request('delete', '/subscriptions/' . $subscription); }
            catch (\Illuminate\Http\Client\ConnectionException | RequestException $e) {
                // A lost DELETE response or a repeated DELETE is not proof. Retrieve the same subscription.
                $cancelled = $this->request('get', '/subscriptions/' . $subscription);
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
            if (!$this->bundledInactive(requireAbsent: true)) return;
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
        if (!$this->bundledInactive(requireAbsent: true)) return;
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
            $stored = $this->lockedUserProperty($user, 'ae_stripe_customer_create');
            if ($stored) {
                $age = time() - json_decode($stored->value, true, flags: JSON_THROW_ON_ERROR)['created'];
                // The quiet interval also excludes provider reads of the previous binding.
                abort_unless($age < self::CUSTOMER_POST_CUTOFF_SECONDS || $age >= self::CUSTOMER_RECOVERY_AFTER_SECONDS, 409);
            }
            return $this->lockedUserProperty($user, 'stripe_id')?->value;
        });
        if ($previous) {
            try {
                $customer = $this->request('get', '/customers/' . $previous);
                if (($customer->deleted ?? false) !== true) return $customer;
            } catch (RequestException $e) {
                if ($e->response->status() !== 404 || $e->response->json('error.code') !== 'resource_missing') throw $e;
            }
        }
        $claim = ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $includeDetails, $previous) {
            abort_unless($this->lockedUserProperty($user, 'stripe_id')?->value === $previous, 409);
            $stored = $this->lockedUserProperty($user, 'ae_stripe_customer_create');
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
                abort_unless($this->lockedUserProperty($user, 'stripe_id')?->value === $previous, 409);
                $stored = $this->lockedUserProperty($user, 'ae_stripe_customer_create');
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
            $customer = $this->request('post', '/customers', $claim['payload'], $claim['key']);
        }
        return ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $previous, $claim, $customer) {
            $current = $this->lockedUserProperty($user, 'stripe_id')?->value;
            abort_unless(in_array($current, [$previous, $customer->id], true), 409);
            $stored = $this->lockedUserProperty($user, 'ae_stripe_customer_create');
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
            $page = $this->request('get', '/customers', $params);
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
        abort_unless($this->gatewayEnabled(), 409);
        abort_unless(Auth::id() == $user->id, 403);
        // Create or fetch a Stripe customer for this user, use detailed info based on setting
        $includeDetails = (bool) $this->config('stripe_create_customers');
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
        return view('gateways.ae-stripe::billing-agreement', ['intent' => $setupIntent, 'type' => 'setup', 'stripePublishableKey' => $this->config('stripe_publishable_key'),
            'linkDisplay' => $this->stripeLinkDisplay(), 'businessName' => $this->stripeBusinessName(),
            'saveConsentVersion' => self::SAVE_CONSENT,
            'autoPayConsentVersion' => self::AUTO_PAY_CONSENT, 'autoPayDefault' => $this->autoPayDefault($user)]);
    }

    public function cancelBillingAgreement(BillingAgreement $billingAgreement): bool
    {
        try {
            $lock = $this->savedMethodLock((int) $billingAgreement->user_id);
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
        abort_unless($this->gatewayEnabled(), 409);
        $request->validate([
            'setup_intent' => 'required|string|regex:/^seti_[a-zA-Z0-9]{24,}$/|max:255',
        ]);

        $setupIntent = $this->request('get', '/setup_intents/' . $request->input('setup_intent'));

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
        $setupIntent = $this->request('get', '/setup_intents/' . $setupIntent->id, [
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
                return $this->request('get', '/payment_methods/' . $details->{$details->type}->generated_sepa_debit);
            }
        }

        // If no conversion, use the original payment method
        return $this->request('get', '/payment_methods/' . $setupIntent->payment_method);
    }

    private function getPaymentDetails($paymentMethod)
    {
        $linkEmail = $paymentMethod->link->email ?? $paymentMethod->billing_details->email ?? null;
        if (is_string($linkEmail) && filter_var($linkEmail, FILTER_VALIDATE_EMAIL)) {
            [$local, $domain] = explode('@', $linkEmail, 2);
            $linkEmail = substr($local, 0, 1) . '***@' . $domain;
        } else {
            $linkEmail = null;
        }
        $name = match ($paymentMethod->type) {
            'link' => $linkEmail ? 'Link · ' . $linkEmail : 'Link',
            'card' => match ($paymentMethod->card->brand) {
                'amex' => 'American Express',
                'diners' => 'Diners Club',
                'discover' => 'Discover',
                'jcb' => 'JCB',
                'mastercard' => 'Mastercard',
                'unionpay' => 'UnionPay',
                'visa' => 'Visa',
                default => ucfirst($paymentMethod->card->brand),
            } . ' **** ' . $paymentMethod->card->last4,

            'sepa_debit' => 'SEPA Direct Debit **** ' . $paymentMethod->sepa_debit->last4,
            'ideal' => 'iDEAL **** ' . $paymentMethod->ideal->bank_code,
            'bancontact' => 'Bancontact **** ' . $paymentMethod->bancontact->bank_code,
            'sofort' => 'SOFORT **** ' . strtoupper($paymentMethod->sofort->country),
            'us_bank_account' => 'US Bank Account **** ' . $paymentMethod->us_bank_account->last4,
            'bacs_debit' => 'Bacs Direct Debit **** ' . $paymentMethod->bacs_debit->last4,
            'au_becs_debit' => 'BECS Direct Debit **** ' . $paymentMethod->au_becs_debit->last4,

            default => ucfirst(str_replace('_', ' ', $paymentMethod->type)),
        };
        $type = match ($paymentMethod->type) {
            'card' => $paymentMethod->card->brand,
            // For the others, just return the type as is
            default => $paymentMethod->type,
        };
        $expiry = null;
        if ($paymentMethod->type === 'card' && isset($paymentMethod->card->exp_year, $paymentMethod->card->exp_month)) {
            $expiry = Carbon::createFromDate(
                $paymentMethod->card->exp_year,
                $paymentMethod->card->exp_month,
                1
            )->endOfMonth()->format('Y-m-d');
        }

        return [
            'name' => $name,
            'type' => $type,
            'expiry' => $expiry,
        ];

    }

    /**
     * A customer's saved-method payment of the amount they accepted. Unlike charge(), which always confirms today's
     * balance, confirmation refuses a different balance under the payment lock, so a raised invoice is never charged.
     */
    public function chargeAccepted(Invoice $invoice, $amount, BillingAgreement $billingAgreement, bool $requireAutoPay = false, ?string $autoPayConsent = null)
    {
        return $this->charge($invoice, $amount, $billingAgreement, $this->toMinorUnits($amount, $invoice->currency_code), $requireAutoPay, strtolower($invoice->currency_code), $autoPayConsent);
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
            $data = $this->checkoutPaymentData($invoice, $this->toMinorUnits($amount, $invoice->currency_code), $customer)
                + ['agreement_id' => $billingAgreement->id, 'renewal_start' => $renewalStart];
            if ($acceptedAmount !== null) {
                $data['accepted_amount'] = $acceptedAmount;
                $data['accepted_currency'] = strtolower($acceptedCurrency ?? $invoice->currency_code);
            }
            if ($requireAutoPay) $data['auto_pay_agreement'] = (int) $billingAgreement->id;
            // Kept with the payment attempt, so every confirmation of it, recovered or not, carries the consent.
            if ($autoPayConsent) $data['auto_pay_consent'] = $autoPayConsent;
            if (!$this->gatewayEnabled()) {
                $this->reservePaymentAttempt($invoice, $data, paused: true);
                $this->paymentPending('Payments are paused. We will check this payment when payments resume.');
            }
            [$command, $intent] = $this->checkoutIntent($invoice, $data);
            if (IntentRead::classify($intent)->confirmable()) {
                // Only this request's own command: its key claims the one send of the frozen card, quote and consent.
                $intent = $this->confirmAttempt($invoice, $intent->id, ['off_session' => 'true'], $command['key']);
            }
            $read = IntentRead::classify($intent);
            if ($read === IntentRead::Succeeded) {
                try { $this->recordIntentPayment($intent, 'succeeded'); }
                catch (\Throwable $e) {
                    report($e);
                    if (!InvoiceTransaction::where('transaction_id', $intent->id)->where('status', 'succeeded')->exists()) {
                        $this->paymentPending('Stripe received this payment. We will finish recording it automatically.');
                    }
                }
                if (InvoiceTransaction::where('transaction_id', $intent->id)->where('status', 'succeeded')->exists()) return true;
                $this->paymentReconcileMessage();
            }
            if ($read->fundsPending()) $this->paymentPending();
            if ($read === IntentRead::NeedsAction) throw new DisplayException('This payment needs authentication. Use the one-time payment option to finish it.');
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
            if (app()->runningInConsole() && isset($command) && $this->withPaymentLock($invoice, function ($user, $current) use ($command) {
                $attempt = $this->readPaymentAttempt($user, $current);
                return ($attempt['key'] ?? null) === $command['key'] && in_array($attempt['renewal']['state'] ?? null, ['waiting', 'stopped'], true)
                    && $this->invoiceAuditExists($current, 'ae_stripe_payment_refused', ['notice_source' => $command['key']]);
            })) return false; // This renewal refusal already has its linked notice; core must not send another.
            throw $e;
        }
    }

}
