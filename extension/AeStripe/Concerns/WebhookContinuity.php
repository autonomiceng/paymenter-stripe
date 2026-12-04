<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

use App\Exceptions\DisplayException;
use App\Models\Extension;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

trait WebhookContinuity
{
    private const WEBHOOK_STATE = 'ae_stripe_webhook_continuity';
    private const WEBHOOK_EVENTS = 'ae_stripe_webhook_events';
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

    private function reconcileWebhookSubscriptions(): void
    {
        $gateway = \App\Models\Gateway::where('extension', 'AeStripe')->first();
        if (!$gateway || $gateway->settings()->where('key', self::WEBHOOK_EVENTS)->first()?->value === 'ready') return;
        ExtensionLocks::provider('gateway:' . $gateway->id, fn () => $this->reconcileWebhookSubscriptionsLocked());
    }

    private function reconcileWebhookSubscriptionsLocked(): void
    {
        $gateway = \App\Models\Gateway::where('extension', 'AeStripe')->first();
        if (!$gateway || $gateway->settings()->where('key', self::WEBHOOK_EVENTS)->first()?->value === 'ready') return;
        $claim = ExtensionLocks::transaction('gateway', function () use ($gateway) {
            if ($gateway->settings()->where('key', self::WEBHOOK_EVENTS)->first()?->value === 'ready') return null;
            $stored = $gateway->settings()->where('key', self::WEBHOOK_CLAIM)->first()?->value;
            if ($stored) {
                $claim = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
                return ($claim['kind'] ?? null) === 'reconcile' ? $claim : null;
            }
            return $this->reserveContinuity($gateway, ['kind' => 'reconcile', 'state' => $this->savedContinuityState(), 'api_key' => $this->config('stripe_secret_key')]);
        });
        if (!$claim) return;
        try {
            $state = $claim['state']; $key = $claim['api_key']; $mode = $this->stripeKeyMode($key);
            $account = $this->continuityRequest($key, 'get', '/account');
            abort_unless(!empty($account->id) && ($state['account'] ?? $account->id) === $account->id && ($state['mode'] ?? $mode) === $mode, 409);
            $url = route('extensions.gateways.ae-stripe.webhook');
            $page = $this->continuityRequest($key, 'get', '/webhook_endpoints', ['limit' => 100]);
            abort_unless(is_array($page->data ?? null) && ($page->has_more ?? true) === false, 409);
            $matches = array_values(array_filter($page->data, fn ($e) => $e->id === ($state['endpoint'] ?? null) || $e->url === $url));
            abort_unless(count($matches) === 1 && $matches[0]->url === $url && ($state['endpoint'] ?? $matches[0]->id) === $matches[0]->id, 409);
            $endpoint = $matches[0]; $events = $this->webhookEvents($endpoint->enabled_events);
            if (array_diff($events, $endpoint->enabled_events)) $this->sendContinuityWrite($gateway, $claim, $key,
                '/webhook_endpoints/' . $endpoint->id, ['enabled_events' => $events]);
            $status = 'ready';
        } catch (\Throwable $e) { $status = 'retry'; }
        ExtensionLocks::transaction('gateway', function () use ($gateway, $claim, $status) {
            if (!$this->ownsContinuity($gateway, $claim)) return;
            $gateway->settings()->updateOrCreate(['key' => self::WEBHOOK_EVENTS], ['value' => $status]);
            $gateway->settings()->where('key', self::WEBHOOK_CLAIM)->delete();
        });
    }

    private function reserveContinuity($gateway, array $values): array
    {
        $claim = $values + ['key' => 'webhook_' . bin2hex(random_bytes(16)), 'created' => time()];
        $gateway->settings()->updateOrCreate(['key' => self::WEBHOOK_CLAIM], ['value' => json_encode($claim, JSON_THROW_ON_ERROR), 'encrypted' => true]);
        return $claim;
    }

    private function ownsContinuity($gateway, array $claim): bool
    {
        $stored = $gateway->settings()->where('key', self::WEBHOOK_CLAIM)->first()?->value;
        return $stored && json_decode($stored, true, flags: JSON_THROW_ON_ERROR)['key'] === $claim['key'];
    }

    private function sendContinuityWrite($gateway, array $claim, string $key, string $path, array $data, ?string $idempotencyKey = null)
    {
        $idempotencyKey ??= 'webhook_write_' . hash('sha256', $claim['key'] . ':' . $path . ':' . json_encode($data, JSON_THROW_ON_ERROR));
        ExtensionLocks::transaction('gateway', function () use ($gateway, $claim, $path, $data, $idempotencyKey) {
            abort_unless($this->ownsContinuity($gateway, $claim), 409);
            $stored = json_decode($gateway->settings()->where('key', self::WEBHOOK_CLAIM)->first()->value, true, flags: JSON_THROW_ON_ERROR);
            $stored['writes'][$idempotencyKey] = ['path' => $path, 'data' => $data];
            $gateway->settings()->updateOrCreate(['key' => self::WEBHOOK_CLAIM], ['value' => json_encode($stored, JSON_THROW_ON_ERROR), 'encrypted' => true]);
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
        $claim = ExtensionLocks::transaction('gateway', function () use ($gateway) {
            \App\Models\Gateway::where('extension', 'AeStripe')->where('id', $gateway->id)->firstOrFail();
            $stored = $gateway->settings()->where('key', self::WEBHOOK_STATE)->first()?->value;
            $state = $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : [];
            $names = ['stripe_secret_key', 'stripe_publishable_key', 'stripe_webhook_secret'];
            $credentials = [];
            foreach ($names as $name) $credentials[$name] = (string) ($gateway->settings()->where('key', $name)->first()?->value ?? '');
            $revokePrevious = (bool) $gateway->settings()->where('key', 'stripe_revoke_previous_secrets')->first()?->value;
            // The retry notice asks staff to save, so that save must verify even with unchanged credentials.
            $eventsRetry = $gateway->settings()->where('key', self::WEBHOOK_EVENTS)->first()?->value === 'retry';
            $pending = $gateway->settings()->where('key', self::WEBHOOK_CLAIM)->first()?->value;
            $submitted = $credentials;
            // Compare persisted fields under the same scope, rather than the form snapshot.
            if (!$pending && $state && empty($state['replace_endpoint']) && !$revokePrevious && !$eventsRetry && !array_diff_assoc($credentials, $state['credentials'] ?? [])) return null;
            $gateway->settings()->updateOrCreate(['key' => 'stripe_revoke_previous_secrets'], ['value' => false]);
            // Paymenter's edit hook runs after settings writes, with its previously loaded settings
            // still supplied to this instance. Keep that snapshot on the first upgraded save too.
            $old = $state['credentials'] ?? array_combine($names, array_map(fn ($name) => (string) parent::config($name), $names));
            foreach ($state['previous'] ?? [] as $entry) {
                if ($entry['until'] !== null && $entry['secret'] === $credentials['stripe_webhook_secret']) {
                    $credentials['stripe_webhook_secret'] = $old['stripe_webhook_secret'];
                    break;
                }
            }
            if ($pending) {
                $claim = json_decode($pending, true, flags: JSON_THROW_ON_ERROR);
                if (($claim['submitted'] ?? null) === $submitted && ($claim['revokePrevious'] ?? false) === $revokePrevious) return $claim;
            }
            return $this->reserveContinuity($gateway, compact('state', 'old', 'credentials', 'submitted', 'revokePrevious') + ['kind' => 'settings']);
        });
        if (!$claim) return;
        ['state' => $state, 'old' => $old, 'credentials' => $credentials, 'revokePrevious' => $revokePrevious] = $claim;
        $failure = $unpinned = null;
            try {
                $key = $credentials['stripe_secret_key'];
                $mode = $this->stripeKeyMode($key);
                if (!preg_match('/^(sk|rk)_/', $key) || !str_starts_with($credentials['stripe_publishable_key'], 'pk_')) throw new DisplayException('Use a restricted or secret API key and a publishable key in their matching fields.');
                if ($this->stripeKeyMode($credentials['stripe_publishable_key']) !== $mode) throw new DisplayException('Use API and publishable keys from the same Stripe mode.');
                $account = $this->continuityRequest($key, 'get', '/account')->id ?? null;
                if (!$account) throw new DisplayException('Stripe did not identify the account. Check the API key permissions and save again.');
                $oldAccount = $state['account'] ?? null;
                if (!$oldAccount && $old['stripe_secret_key'] !== '' && $old['stripe_secret_key'] !== $key) {
                    try {
                        $oldAccount = $this->continuityRequest($old['stripe_secret_key'], 'get', '/account')->id ?? null;
                        if (!$oldAccount) throw new DisplayException('Verify the existing Stripe account before replacing its API key.');
                    } catch (\Illuminate\Http\Client\RequestException $e) {
                        if ($e->response->status() !== 401) throw $e;
                    }
                }
                $oldMode = $state['mode'] ?? ($old['stripe_secret_key'] !== '' ? $this->stripeKeyMode($old['stripe_secret_key']) : $mode);
                if ($oldAccount && ($oldAccount !== $account || $oldMode !== $mode)) throw new DisplayException('Keep this gateway on its original Stripe account and mode. Use a separate gateway for another account.');
                if (!Route::has('extensions.gateways.ae-stripe.webhook')) require __DIR__ . '/../routes.php';
                $url = route('extensions.gateways.ae-stripe.webhook');
                $replacement = $state['replace_endpoint'] ?? null;
                $replaceId = ($replacement['account'] ?? null) === $account && $replacement['mode'] === $mode ? $replacement['id'] : null;
                $endpoint = null; $after = null;
                do {
                    $page = $this->continuityRequest($key, 'get', '/webhook_endpoints', ['limit' => 100] + ($after ? ['starting_after' => $after] : []));
                    foreach ($page->data as $candidate) {
                        if ($candidate->id === ($state['endpoint'] ?? null) || $candidate->id === $replaceId
                            || $candidate->url === $url) {
                            if ($endpoint && $endpoint->id !== $candidate->id) throw new DisplayException('More than one Stripe webhook matches this gateway. Keep one delivery endpoint and save its signing secret.');
                            $endpoint = $candidate;
                        }
                    }
                    $last = end($page->data); $after = $last->id ?? null;
                    if (($page->has_more ?? false) && !$after) throw new DisplayException('Stripe returned an incomplete webhook list. Save again.');
                } while ($page->has_more ?? false);
                if ($endpoint && ($endpoint->api_version ?? null) !== self::API_VERSION) {
                    $unpinned = ['account' => $account, 'mode' => $mode, 'id' => $endpoint->id];
                    throw new DisplayException('Delete the Stripe webhook endpoint that uses the old API version, then save again to create its replacement.');
                }
                $events = $this->webhookEvents();
                $params = ['url' => $url, 'enabled_events' => $events];
                $createKey = 'ae_webhook_' . hash('sha256', $gateway->id . ':' . $account . ':' . $url . ($replaceId ? ':' . $replaceId : ''));
                $createParams = $params + ['api_version' => self::API_VERSION, 'metadata' => ['ae_stripe_create_key' => $createKey]];
                if ($endpoint && ($endpoint->metadata->ae_stripe_create_key ?? null) === $createKey
                    && ($endpoint->created ?? 0) > time() - 23 * 3600) {
                    // Recover a lost creation response with its original key, never another endpoint.
                    $recovered = $this->sendContinuityWrite($gateway, $claim, $key, '/webhook_endpoints', $createParams, $createKey);
                    if (($recovered->id ?? null) === $endpoint->id) $credentials['stripe_webhook_secret'] = $recovered->secret ?? '';
                }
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
                } elseif ($replaceId || $mode !== 'test' || $credentials['stripe_webhook_secret'] === '') {
                    // Only a test-mode secret may come from Stripe CLI without a registered endpoint.
                    if (!$replaceId && ($credentials['stripe_webhook_secret'] !== '' || !empty($state['endpoint']))) throw new DisplayException('The saved Stripe webhook is missing. Restore its endpoint or verify its delivery history before changing setup.');
                    $endpoint = $this->sendContinuityWrite($gateway, $claim, $key, '/webhook_endpoints', $createParams, $createKey);
                    if (empty($endpoint->id) || empty($endpoint->secret)) throw new DisplayException('Stripe did not return the new webhook details. Save again to recover the same endpoint.');
                    $credentials['stripe_webhook_secret'] = $endpoint->secret;
                }
                $previous = array_values(array_filter($state['previous'] ?? [], fn ($entry) =>
                    ($entry['until'] === null || $entry['until'] > time())
                    && $entry['secret'] !== $credentials['stripe_webhook_secret']
                    && $entry['secret'] !== $old['stripe_webhook_secret']));
                if ($old['stripe_webhook_secret'] !== '' && $old['stripe_webhook_secret'] !== $credentials['stripe_webhook_secret']) {
                    $previous[] = ['secret' => $old['stripe_webhook_secret'], 'until' => null];
                }
                if ($revokePrevious) $previous = [];
                $state = ['account' => $account, 'mode' => $mode, 'endpoint' => $endpoint->id ?? null,
                    'delivery' => $endpoint ? 'endpoint' : 'stripe_cli',
                    'credentials' => $credentials, 'previous' => $previous];
            } catch (\Throwable $e) {
                $failure = $e instanceof DisplayException ? $e->getMessage() : 'Stripe setup could not be verified. The previous credentials were kept. Check the API key permissions and save again.';
            }
        ExtensionLocks::transaction('gateway', function () use ($gateway, $claim, $credentials, $state, $old, $unpinned, &$failure) {
            if (!$this->ownsContinuity($gateway, $claim)) {
                $failure = 'Stripe settings changed during verification. Save again.';
                return;
            }
            // A later native form save can persist fields before its hook obtains our scope.
            foreach ($claim['submitted'] as $name => $value) {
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
                $live = $this->savedContinuityState();
                foreach ($state['previous'] as &$entry) foreach ($live['previous'] ?? [] as $current) {
                    if ($entry['secret'] === $current['secret'] && $entry['until'] === null) $entry['until'] = $current['until'];
                }
                unset($entry);
                $gateway->settings()->updateOrCreate(['key' => self::WEBHOOK_STATE], ['value' => json_encode($state, JSON_THROW_ON_ERROR), 'encrypted' => true]);
                $gateway->settings()->updateOrCreate(['key' => self::WEBHOOK_EVENTS], ['value' => 'ready']);
                $this->config = array_replace($this->config, $credentials, [self::WEBHOOK_STATE => json_encode($state, JSON_THROW_ON_ERROR), 'stripe_revoke_previous_secrets' => false]);
            } elseif ($unpinned) {
                $state = array_replace($this->savedContinuityState(), ['credentials' => $old, 'replace_endpoint' => $unpinned]);
                $gateway->settings()->updateOrCreate(['key' => self::WEBHOOK_STATE], ['value' => json_encode($state, JSON_THROW_ON_ERROR), 'encrypted' => true]);
            }
            $gateway->settings()->where('key', self::WEBHOOK_CLAIM)->delete();
        });
        if ($failure !== null) throw new DisplayException($failure);
    }

    private function stripeKeyMode(string $key): string
    {
        if (!preg_match('/^(?:sk|rk|pk)_(test|live)_/', $key, $match)) throw new DisplayException('Enter valid Stripe API and publishable keys from the same account and mode.');
        return $match[1];
    }
}
