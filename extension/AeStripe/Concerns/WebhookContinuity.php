<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

use App\Exceptions\DisplayException;
use App\Models\Extension;
use Filament\Notifications\Notification;
use Filament\Resources\Events\RecordUpdated;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

trait WebhookContinuity
{
    private const WEBHOOK_STATE = 'ae_stripe_webhook_continuity';
    private const WEBHOOK_CLAIM = 'ae_stripe_webhook_claim';
    private const WEBHOOK_OVERLAP = 72 * 3600;

    private function gatewayRowForUpdate(?int $id)
    {
        // The caller holds the gateway extension scope. Core gateway rows stay free for payment foreign keys.
        return \App\Models\Gateway::where('extension', 'AeStripe')->where('id', $id);
    }

    private function webhookEvents(array $existing = []): array
    {
        return in_array('*', $existing, true) ? $existing : array_values(array_unique(array_merge($existing, [
            'payment_intent.succeeded', 'payment_intent.payment_failed', 'payment_intent.processing',
            'setup_intent.succeeded', 'subscription_schedule.canceled', 'invoice.created', 'invoice.payment_succeeded', 'charge.updated', 'charge.succeeded', 'refund.failed', 'refund.updated', 'refund.created',
            'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed'])));
    }

    private function reserveContinuity($gateway): array
    {
        $claim = ['key' => 'webhook_' . bin2hex(random_bytes(16))];
        $gateway->settings()->updateOrCreate(['key' => self::WEBHOOK_CLAIM], ['value' => json_encode($claim, JSON_THROW_ON_ERROR), 'encrypted' => true]);
        return $claim;
    }

    private function ownsContinuity($gateway, array $claim): bool
    {
        $stored = $gateway->settings()->where('key', self::WEBHOOK_CLAIM)->first()?->value;
        return $stored && json_decode($stored, true, flags: JSON_THROW_ON_ERROR)['key'] === $claim['key'];
    }

    private function sendContinuityWrite($gateway, array $claim, string $key, string $path, array $data)
    {
        $idempotencyKey = 'webhook_write_' . hash('sha256', $claim['key'] . ':' . $path . ':' . json_encode($data, JSON_THROW_ON_ERROR));
        ExtensionLocks::transaction('gateway', function () use ($gateway, $claim) {
            abort_unless($this->ownsContinuity($gateway, $claim), 409);
        });
        return $this->continuityRequest($key, 'post', $path, $data, $idempotencyKey);
    }

    private function continuityState(): array
    {
        $value = parent::config(self::WEBHOOK_STATE);
        return $value ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : [];
    }

    private function savedContinuityState(): array
    {
        $gateway = \App\Models\Gateway::where('extension', 'AeStripe')->first();
        $stored = $gateway?->settings()->where('key', self::WEBHOOK_STATE)->first()?->value;
        return $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : $this->continuityState();
    }

    public function config($key)
    {
        // Runtime uses account-checked API credentials, including while an admin save is being checked.
        if (!in_array($key, ['stripe_secret_key', 'stripe_publishable_key', 'stripe_webhook_secret'], true)) return parent::config($key);
        return $this->savedContinuityState()['credentials'][$key] ?? parent::config($key);
    }

    private function validWebhookSignature($payload, $header): bool
    {
        $state = $this->savedContinuityState();
        $current = $state['credentials']['stripe_webhook_secret'] ?? parent::config('stripe_webhook_secret');
        if (!$this->isValidSignature($payload, $header, $current)) {
            foreach ($state['previous'] ?? [] as $entry) {
                if (($entry['until'] === null || $entry['until'] > time()) && $this->isValidSignature($payload, $header, $entry['secret'])) return true;
            }
            return false;
        }
        if (!array_filter($state['previous'] ?? [], fn ($entry) => $entry['until'] === null)) return true;

        // Serialize proof with settings saves so an in-flight old request cannot retire a newer secret.
        $id = \App\Models\Gateway::where('extension', 'AeStripe')->first()?->id;
        return ExtensionLocks::transaction('gateway', function () use ($payload, $header, $id) {
            $gateway = $this->gatewayRowForUpdate($id)->first();
            $stored = $gateway?->settings()->where('key', self::WEBHOOK_STATE)->first()?->value;
            $state = $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : $this->continuityState();
            $current = $state['credentials']['stripe_webhook_secret'] ?? parent::config('stripe_webhook_secret');
            if ($this->isValidSignature($payload, $header, $current)) {
                $changed = false;
                foreach ($state['previous'] ?? [] as $index => $entry) {
                    if ($entry['until'] === null) {
                        $state['previous'][$index]['until'] = time() + self::WEBHOOK_OVERLAP;
                        $changed = true;
                    }
                }
                // Saving a secret cannot prove it works. Only its first signed delivery starts overlap.
                if ($changed && $gateway) $gateway->settings()->updateOrCreate(['key' => self::WEBHOOK_STATE], [
                    'value' => json_encode($state, JSON_THROW_ON_ERROR), 'encrypted' => true,
                ]);
                return true;
            }
            foreach ($state['previous'] ?? [] as $entry) {
                if (($entry['until'] === null || $entry['until'] > time()) && $this->isValidSignature($payload, $header, $entry['secret'])) return true;
            }
            return false;
        });
    }

    private function continuityRequest(string $key, string $method, string $path, array $data = [], ?string $idempotencyKey = null)
    {
        return StripeRequest::send($key, $method, $path, $data, $idempotencyKey)->object();
    }

    private function updateWebhookContinuity(Extension $gateway): void
    {
        // A claim check cannot stop an older HTTP write after a replacement claim finishes.
        ExtensionLocks::provider('gateway:' . $gateway->id, fn () => $this->updateWebhookContinuityLocked($gateway));
    }

    private function updateWebhookContinuityLocked(Extension $gateway): void
    {
        // The native edit page retains submitted form data, including after credential restoration.
        $page = \Livewire\Livewire::current();
        if ($page instanceof \App\Admin\Resources\GatewayResource\Pages\EditGateway && $page->getRecord()->id === $gateway->id) {
            $page->data['settings']['stripe_revoke_previous_secrets'] = false;
        }
        $verification = ExtensionLocks::transaction('gateway', function () use ($gateway) {
            \App\Models\Gateway::where('extension', 'AeStripe')->where('id', $gateway->id)->firstOrFail();
            $stored = $gateway->settings()->where('key', self::WEBHOOK_STATE)->first()?->value;
            $state = $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : [];
            $names = ['stripe_secret_key', 'stripe_publishable_key', 'stripe_webhook_secret'];
            $credentials = [];
            foreach ($names as $name) $credentials[$name] = (string) ($gateway->settings()->where('key', $name)->first()?->value ?? '');
            $revokePrevious = (bool) $gateway->settings()->where('key', 'stripe_revoke_previous_secrets')->first()?->value;
            $pending = $gateway->settings()->where('key', self::WEBHOOK_CLAIM)->exists();
            $submitted = $credentials;
            // Compare persisted fields under the same scope, rather than the form snapshot.
            if (!$pending && $state && !$revokePrevious && !array_diff_assoc($credentials, $state['credentials'] ?? [])) return null;
            $gateway->settings()->updateOrCreate(['key' => 'stripe_revoke_previous_secrets'], ['value' => false]);
            $old = $state['credentials'] ?? $submitted;
            foreach ($state['previous'] ?? [] as $entry) {
                if ($entry['until'] !== null && $entry['secret'] === $credentials['stripe_webhook_secret']) {
                    $credentials['stripe_webhook_secret'] = $old['stripe_webhook_secret'];
                    break;
                }
            }
            $claim = $this->reserveContinuity($gateway);
            return compact('claim', 'state', 'old', 'credentials', 'submitted', 'revokePrevious');
        });
        if (!$verification) return;
        ['claim' => $claim, 'state' => $state, 'old' => $old, 'credentials' => $credentials,
            'submitted' => $submitted, 'revokePrevious' => $revokePrevious] = $verification;
        $failure = null;
            try {
                $key = $credentials['stripe_secret_key'];
                $mode = $this->stripeKeyMode($key);
                if (!preg_match('/^(sk|rk)_/', $key) || !str_starts_with($credentials['stripe_publishable_key'], 'pk_')) throw new DisplayException('Use a restricted or secret API key and a publishable key in their matching fields.');
                if ($this->stripeKeyMode($credentials['stripe_publishable_key']) !== $mode) throw new DisplayException('Use API and publishable keys from the same Stripe mode.');
                $account = $this->continuityRequest($key, 'get', '/account')->id ?? null;
                if (!$account) throw new DisplayException('Stripe did not identify the account. Check the API key permissions and save again.');
                if ($state && ($state['account'] !== $account || $state['mode'] !== $mode)) throw new DisplayException('Keep this gateway on its original Stripe account and mode. Use a separate gateway for another account.');
                if (!Route::has('extensions.gateways.ae-stripe.webhook')) require __DIR__ . '/../routes.php';
                $url = route('extensions.gateways.ae-stripe.webhook');
                $endpoint = null; $after = null;
                do {
                    $listing = $this->continuityRequest($key, 'get', '/webhook_endpoints', ['limit' => 100] + ($after ? ['starting_after' => $after] : []));
                    foreach ($listing->data as $candidate) {
                        if ($candidate->id === ($state['endpoint'] ?? null)
                            || $candidate->url === $url) {
                            if ($endpoint && $endpoint->id !== $candidate->id) throw new DisplayException('More than one Stripe webhook matches this gateway. Keep one delivery endpoint and save its signing secret.');
                            $endpoint = $candidate;
                        }
                    }
                    $last = end($listing->data); $after = $last->id ?? null;
                    if (($listing->has_more ?? false) && !$after) throw new DisplayException('Stripe returned an incomplete webhook list. Save again.');
                } while ($listing->has_more ?? false);
                if ($endpoint && ($endpoint->api_version ?? null) !== self::API_VERSION) {
                    throw new DisplayException('In Stripe, create a webhook endpoint at this URL using API version ' . self::API_VERSION
                        . ', delete the old endpoint, then save with the new endpoint\'s signing secret.');
                }
                $events = $this->webhookEvents();
                $params = ['url' => $url, 'enabled_events' => $events];
                if ($endpoint) {
                    // Stripe signs endpoint deliveries with the endpoint's own secret, not the CLI one.
                    $keepsCliSecret = ($state['delivery'] ?? null) === 'stripe_cli' && $credentials['stripe_webhook_secret'] === $old['stripe_webhook_secret'];
                    if ($credentials['stripe_webhook_secret'] === '' || $keepsCliSecret) throw new DisplayException('Copy this endpoint\'s signing secret from Stripe, then save again. Its existing deliveries have been preserved.');
                    // Editing the existing endpoint keeps its signing secret and pending deliveries.
                    $existingEvents = $endpoint->enabled_events ?? [];
                    $params['enabled_events'] = $this->webhookEvents($existingEvents);
                    if ($endpoint->url !== $url || !in_array('*', $existingEvents, true) && array_diff($events, $existingEvents)) {
                        $this->sendContinuityWrite($gateway, $claim, $key, '/webhook_endpoints/' . $endpoint->id, $params);
                    }
                } elseif ($mode !== 'test' || $credentials['stripe_webhook_secret'] === '') {
                    // Only a test-mode secret may come from Stripe CLI without a registered endpoint.
                    if ($credentials['stripe_webhook_secret'] !== '' || !empty($state['endpoint'])) throw new DisplayException('The saved Stripe webhook is missing. Restore its endpoint or verify its delivery history before changing setup.');
                    $endpoint = $this->sendContinuityWrite($gateway, $claim, $key, '/webhook_endpoints', $params + ['api_version' => self::API_VERSION]);
                    if (empty($endpoint->id) || empty($endpoint->secret)) throw new DisplayException('Stripe did not return the new webhook details. Check the endpoint in Stripe before saving again.');
                    $credentials['stripe_webhook_secret'] = $endpoint->secret;
                }
                $previous = array_values(array_filter($state['previous'] ?? [], fn ($entry) =>
                    ($entry['until'] === null || $entry['until'] > time())
                    && $entry['secret'] !== $credentials['stripe_webhook_secret']
                    && $entry['secret'] !== $old['stripe_webhook_secret']));
                if ($old['stripe_webhook_secret'] !== '' && $old['stripe_webhook_secret'] !== $credentials['stripe_webhook_secret']) {
                    $previous[] = ['secret' => $old['stripe_webhook_secret'], 'until' => null];
                }
                if ($revokePrevious || ($state && ($endpoint->id ?? null) !== ($state['endpoint'] ?? null))) $previous = [];
                $state = ['account' => $account, 'mode' => $mode, 'endpoint' => $endpoint->id ?? null,
                    'delivery' => $endpoint ? 'endpoint' : 'stripe_cli',
                    'credentials' => $credentials, 'previous' => $previous];
            } catch (\Throwable $e) {
                $failure = $e instanceof DisplayException ? $e->getMessage() : 'Stripe setup could not be verified. The previous credentials were kept. Check the API key permissions and save again.';
            }
        ExtensionLocks::transaction('gateway', function () use ($gateway, $claim, $credentials, $state, $old, $submitted, &$failure) {
            if (!$this->ownsContinuity($gateway, $claim)) {
                $failure = 'Stripe settings changed during verification. Save again.';
                return;
            }
            // A later native form save can persist fields before its hook obtains our scope.
            foreach ($submitted as $name => $value) {
                if ((string) ($gateway->settings()->where('key', $name)->first()?->value ?? '') !== $value) {
                    $failure = 'Stripe settings changed during verification. Save again.';
                    return;
                }
            }
            $values = $failure === null ? $credentials : $old;
            foreach ($values as $name => $value) $gateway->settings()->updateOrCreate(['key' => $name], [
                'value' => $value, 'encrypted' => $name !== 'stripe_publishable_key',
            ]);
            if ($failure === null) {
                // A signed delivery during verification may already have started a previous secret's clock.
                $stored = $gateway->settings()->where('key', self::WEBHOOK_STATE)->first()?->value;
                $live = $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : [];
                foreach ($state['previous'] as &$entry) foreach ($live['previous'] ?? [] as $current) {
                    if ($entry['secret'] === $current['secret'] && $entry['until'] === null) $entry['until'] = $current['until'];
                }
                unset($entry);
                $gateway->settings()->updateOrCreate(['key' => self::WEBHOOK_STATE], ['value' => json_encode($state, JSON_THROW_ON_ERROR), 'encrypted' => true]);
                $this->config = array_replace($this->config, $credentials, [self::WEBHOOK_STATE => json_encode($state, JSON_THROW_ON_ERROR), 'stripe_revoke_previous_secrets' => false]);
            }
            $gateway->settings()->where('key', self::WEBHOOK_CLAIM)->delete();
        });
        if ($failure !== null) {
            if ($page instanceof \App\Admin\Resources\GatewayResource\Pages\EditGateway && $page->getRecord()->id === $gateway->id) {
                // Paymenter catches the hook exception. Filament dispatches RecordUpdated before reporting success.
                $editor = \WeakReference::create($page);
                Event::listen(RecordUpdated::class, static function ($record, $data, $savedPage) use ($editor, &$failure) {
                    if ($editor->get() !== $savedPage || $failure === null) return;
                    Notification::make()->title($failure)->danger()->send();
                    $failure = null;
                    throw new Halt;
                });
            }
            throw new DisplayException($failure);
        }
    }

    private function stripeKeyMode(string $key): string
    {
        if (!preg_match('/^(?:sk|rk|pk)_(test|live)_/', $key, $match)) throw new DisplayException('Enter valid Stripe API and publishable keys from the same account and mode.');
        return $match[1];
    }
}
