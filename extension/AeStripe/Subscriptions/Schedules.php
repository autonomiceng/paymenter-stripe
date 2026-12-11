<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Subscriptions;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Claim, Money};
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\Cards\{Customers, Details};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;

use App\Models\User;
use Illuminate\Http\Client\{ConnectionException, RequestException};
use App\Models\Invoice;
use App\Models\Service;
use Carbon\Carbon;
use App\Events\Service\Updated;
use App\Events\ServiceCancellation\Created;
use Exception;
use Illuminate\Support\Facades\Event;

/** Stripe subscriptions of services: the schedule created once per setup, price and renewal date changes, and cancellation with its retry. */
final class Schedules
{
    public function __construct(private Client $client) {}

    public function register(): void
    {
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

    public function setupSubscription($setupIntent)
    {
        $invoice = Invoice::findOrFail($setupIntent->metadata->invoice_id);
        $user = $invoice->user;
        $stripeCustomerId = Customers::id($user);
        // Create customer if not exists
        if (!$stripeCustomerId) {
            throw new \Exception('Stripe customer not found');
        } else {
            $customer = $this->client->request('get', '/customers/' . $stripeCustomerId);
        }

        if (($setupIntent->customer ?? null) !== $customer->id) {
            \Illuminate\Support\Facades\Log::warning('AeStripe subscription setup customer mismatch', ['invoice_id' => $invoice->id]);
            return;
        }
        $method = $this->client->request('get', '/payment_methods/' . $setupIntent->payment_method);
        if (!Details::methodCustomerMatches($user, $method)) return;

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
            $subscription = ExtensionLocks::user($service->user_id, function () use ($service) {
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
            ExtensionLocks::user($service->user_id, function () use ($service, $subscription) {
                $fresh = Service::where('id', $service->id)->lockForUpdate()->firstOrFail();
                if ($fresh->user_id !== $service->user_id || $fresh->subscription_id !== $subscription) return;
                $fresh->update(['subscription_id' => null]);
                $fresh->properties()->where('key', 'has_stripe_subscription')->delete();
            });
            return true;
        }, cancellation: true);
    }

    public function attemptSubscriptionCancellation(int $id): void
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

    private function subscriptionAttempt($user, $setupIntent, $service, array $data): string
    {
        $property = 'ae_stripe_subscription_' . $service->id;
        $key = 'sched_' . $setupIntent->id . '_' . $service->id;
        // This transaction commits before any remote schedule creation. Its immutable
        // payload survives later service-write failures and partial multi-service setup.
        $attempt = ExtensionLocks::user($user->id, function () use ($user, $property, $key, $data) {
            $user = User::where('id', $user->id)->firstOrFail();
            $attempt = Claim::stored($user, $property);
            if ($attempt) {
                if ($attempt['key'] === $key) return $attempt;
                abort_unless(isset($attempt['subscription']), 409);
                return $attempt;
            }
            return Claim::store($user, $property, Claim::make($key, ['data' => $data]));
        });
        if ($attempt['key'] !== $key) {
            // A failed service write can leave a live subscription on another setup key.
            try {
                $subscription = $this->client->request('get', '/subscriptions/' . $attempt['subscription']);
            } catch (ConnectionException | RequestException | \JsonException $e) {
                abort(409);
            }
            abort_unless(($subscription->id ?? null) === $attempt['subscription']
                && is_string($subscription->status ?? null) && $subscription->status !== '', 409);
            $ended = in_array($subscription->status, ['canceled', 'incomplete_expired'], true);
            $attempt = ExtensionLocks::user($user->id, function () use ($user, $property, $key, $data, $attempt, $ended, $setupIntent, $subscription) {
                $user = User::where('id', $user->id)->firstOrFail();
                // The Stripe read ran without a lock. Refuse if another request changed the attempt.
                abort_unless(Claim::stored($user, $property) === $attempt, 409);
                if (!$ended) return $attempt;
                abort_unless(is_int($setupIntent->created ?? null) && is_int($subscription->created ?? null)
                    && $setupIntent->created > $subscription->created, 409);
                return Claim::store($user, $property, Claim::make($key, ['data' => $data]));
            });
        }
        if (isset($attempt['subscription'])) return $attempt['subscription'];
        abort_unless(Claim::live($attempt['created']), 409);
        $schedule = $this->client->request('post', '/subscription_schedules', $attempt['data'], $attempt['key']);
        $attempt['subscription'] = $schedule->subscription;
        ExtensionLocks::user($user->id, function () use ($user, $property, $attempt) {
            User::where('id', $user->id)->firstOrFail();
            Claim::store($user, $property, $attempt);
        });
        return $attempt['subscription'];
    }
}
