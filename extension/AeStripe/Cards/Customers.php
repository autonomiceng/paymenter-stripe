<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;

use App\Exceptions\DisplayException;
use Illuminate\Http\Client\RequestException;

/** The Stripe customer a user pays as: the stored one, or one created once even when Stripe's reply is lost. */
final class Customers
{
    private const CUSTOMER_POST_CUTOFF_SECONDS = 23 * 3600;
    private const CUSTOMER_RECOVERY_AFTER_SECONDS = 25 * 3600;

    public function __construct(private Client $client) {}

    /** The user's Stripe customer id, kept in the `stripe_id` property the bundled gateway also reads; null before one exists. */
    public static function id($user): ?string
    {
        return $user->properties()->where('key', 'stripe_id')->first()?->value;
    }

    /** Whether a customer id, or a Stripe object's customer, is the user's Stripe customer. A user without one owns nothing. */
    public static function owns($user, object|string|null $customer): bool
    {
        $id = self::id($user);
        return (string) $id !== '' && (is_object($customer) ? $customer->customer ?? null : $customer) === $id;
    }

    /**
     * Ensure a Stripe Customer exists for the given user. If a customer already
     * exists it will be returned; otherwise a new customer will be created.
     *
     * @param  bool  $includeDetails  Whether to include address, phone, and company details
     * @return object Stripe customer object
     */
    public function createOrGetStripeCustomer($user, $includeDetails = true)
    {
        $previous = ExtensionLocks::transaction('user:' . $user->id, function () use ($user) {
            $stored = PaymentLock::lockedUserProperty($user, 'ae_stripe_customer_create');
            if ($stored) {
                $age = time() - json_decode($stored->value, true, flags: JSON_THROW_ON_ERROR)['created'];
                // The quiet interval also excludes provider reads of the previous binding.
                abort_unless($age < self::CUSTOMER_POST_CUTOFF_SECONDS || $age >= self::CUSTOMER_RECOVERY_AFTER_SECONDS, 409);
            }
            return self::id($user);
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
            abort_unless(self::id($user) === $previous, 409);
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
                abort_unless(self::id($user) === $previous, 409);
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
            try {
                $customer = $this->client->request('post', '/customers', $claim['payload'], $claim['key']);
            } catch (RequestException $e) {
                if ($e->response->status() !== 400 || $e->response->json('error.type') !== 'invalid_request_error') throw $e;
                // Stripe keeps no result for a request that failed validation, so the next try sends the corrected profile.
                ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $claim) {
                    $stored = PaymentLock::lockedUserProperty($user, 'ae_stripe_customer_create');
                    if ($stored && json_decode($stored->value, true)['key'] === $claim['key']) $stored->delete();
                });
                \Illuminate\Support\Facades\Log::warning('AeStripe customer create refused', [
                    'user_id' => $user->id, 'code' => $e->response->json('error.code'), 'param' => $e->response->json('error.param'),
                ]);
                throw new DisplayException('We could not use your billing details. Check the ' . ($includeDetails ? 'address and phone' : 'name and email') . ' in your account details, then try again.', previous: $e);
            }
        }
        return ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $previous, $claim, $customer) {
            $current = self::id($user);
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

            // Paymenter stores the country name; Stripe takes the two-letter code, as Paymenter's tax lookup converts it.
            $country = $props['country'] ?? null;
            $address = array_filter([
                'line1' => $props['address'] ?? null,
                'line2' => $props['address2'] ?? null,
                'city' => $props['city'] ?? null,
                'state' => $props['state'] ?? null,
                'postal_code' => $props['zip'] ?? null,
                'country' => array_search($country, config('app.countries', []), true) ?: $country,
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
}
