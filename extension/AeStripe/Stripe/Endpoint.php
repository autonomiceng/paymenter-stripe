<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\SignatureVerificationException;
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\WebhookSignature;
use Paymenter\Extensions\Gateways\AeStripe\AeStripe;
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;
use Paymenter\Extensions\Gateways\AeStripe\Webhook;

use App\Admin\Resources\GatewayResource\Pages\{CreateGateway, EditGateway};
use App\Exceptions\DisplayException;
use App\Models\Extension;
use Filament\Notifications\Notification;
use Filament\Resources\Events\RecordSaved;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * The gateway's Stripe webhook endpoint: verifying keys and registering the endpoint when settings are saved, and
 * checking delivery signatures across secret rotation.
 */
final class Endpoint
{
    private const WEBHOOK_STATE = Settings::WEBHOOK_STATE;
    private const WEBHOOK_CLAIM = 'ae_stripe_webhook_claim';
    private const WEBHOOK_OVERLAP = 72 * 3600;
    private const SETTINGS_CHANGED = 'Stripe settings changed during verification. Save again.';

    /**
     * The rights a restricted key needs, as docs/settings.md lists them: the level, then a request that Stripe refuses
     * without the right, before it looks anything up. Every write is an update without fields, which changes nothing even if
     * the object exists. Customer Sessions has no update, so its request names a customer that can't exist.
     */
    public const KEY_RIGHTS = [
        'Accounts under Connect' => ['Read', 'get', '/account', []],
        'Balance' => ['Read', 'get', '/balance_transactions', ['limit' => 1]],
        'Charges and Refunds' => ['Write', 'post', '/refunds/re_keycheck0000', []],
        'Customer Sessions' => ['Write', 'post', '/customer_sessions', ['customer' => 'cus_keycheck0000']],
        'Customers' => ['Write', 'post', '/customers/cus_keycheck0000', []],
        'Payment Disputes' => ['Read', 'get', '/disputes', ['limit' => 1]],
        'Payment Intents' => ['Write', 'post', '/payment_intents/pi_keycheck0000', []],
        'Payment Methods' => ['Write', 'post', '/payment_methods/pm_keycheck0000', []],
        'Setup Intents' => ['Write', 'post', '/setup_intents/seti_keycheck0000', []],
        'Webhook Endpoints, Event Destinations' => ['Write', 'post', '/webhook_endpoints/we_keycheck0000', []],
    ];

    public function __construct(private Settings $settings) {}

    private function webhookEvents(array $existing = []): array
    {
        return in_array('*', $existing, true) ? $existing : array_values(array_unique(array_merge($existing, array_keys(Webhook::EVENTS))));
    }

    private function reserveContinuity($gateway): array
    {
        $claim = ['key' => Claim::key('webhook')];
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
        return StripeRequest::send($key, 'post', $path, $data, $idempotencyKey);
    }

    public function validWebhookSignature($payload, $header): bool
    {
        $state = $this->settings->savedContinuityState();
        $current = $state['credentials']['stripe_webhook_secret'] ?? $this->settings->coreConfig('stripe_webhook_secret');
        if (!$this->isValidSignature($payload, $header, $current)) return $this->signedByPrevious($state, $payload, $header);
        if (!array_filter($state['previous'] ?? [], fn ($entry) => $entry['until'] === null)) return true;

        // Serialize proof with settings saves so an in-flight old request cannot retire a newer secret.
        return ExtensionLocks::transaction('gateway', function () use ($payload, $header) {
            $gateway = Settings::gatewayQuery()->first();
            $state = $this->settings->storedContinuityState($gateway) ?? $this->settings->continuityState();
            $current = $state['credentials']['stripe_webhook_secret'] ?? $this->settings->coreConfig('stripe_webhook_secret');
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
            return $this->signedByPrevious($state, $payload, $header);
        });
    }

    /** Whether a previous secret still inside its overlap signed this delivery. */
    private function signedByPrevious(array $state, $payload, $header): bool
    {
        foreach ($state['previous'] ?? [] as $entry) {
            if (self::works($entry) && $this->isValidSignature($payload, $header, $entry['secret'])) return true;
        }
        return false;
    }

    /** A replaced secret works until its overlap ends, and without a deadline until the new one signs a delivery. */
    private static function works(array $previous): bool
    {
        return $previous['until'] === null || $previous['until'] > time();
    }

    /**
     * When (epoch seconds) the last replaced secret stops working, or null while one still waits for the new secret's
     * first delivery or none works.
     */
    public static function oldSecretEnds(array $state): ?int
    {
        $ends = array_column(array_filter($state['previous'] ?? [], self::works(...)), 'until');
        return $ends && !in_array(null, $ends, true) ? max($ends) : null;
    }

    public function oldSecretWorks(\App\Models\Extension $gateway): bool
    {
        return (bool) array_filter($this->settings->storedContinuityState($gateway)['previous'] ?? [], self::works(...));
    }

    /** The Stripe account a key belongs to. Stripe's refusal is thrown. */
    public function accountOf(string $key): ?string
    {
        return StripeRequest::send($key, 'get', '/account', [])->id ?? null;
    }

    /** The rights this key lacks. Only Stripe's code for a missing right counts: a 403 can have other causes. */
    private function missingRights(string $key): array
    {
        $missing = [];
        foreach (self::KEY_RIGHTS as $right => [$level, $method, $path, $data]) {
            try {
                StripeRequest::send($key, $method, $path, $data);
            } catch (RequestException $e) {
                if ($e->error->code === 'more_permissions_required') $missing[] = "$right ($level)";
                elseif ($e->error->stopsRun()) throw $e;
            }
        }
        return $missing;
    }

    private function webhookUrl(): string
    {
        return url()->toRoute(new \Illuminate\Routing\Route('POST', AeStripe::WEBHOOK_PATH, [AeStripe::class, 'webhook']), [], true);
    }

    private function findEndpoint(string $key, ?string $id, string $url): ?object
    {
        $endpoint = null; $after = null;
        do {
            $listing = StripeRequest::send($key, 'get', '/webhook_endpoints', ['limit' => 100] + ($after ? ['starting_after' => $after] : []));
            foreach ($listing->data as $candidate) {
                if ($candidate->id !== $id && $candidate->url !== $url) continue;
                if ($endpoint && $endpoint->id !== $candidate->id) {
                    throw new DisplayException('More than one Stripe webhook matches this gateway. Keep one delivery endpoint and save its signing secret.');
                }
                $endpoint = $candidate;
            }
            $last = end($listing->data); $after = $last->id ?? null;
            if (($listing->has_more ?? false) && !$after) throw new DisplayException('Stripe returned an incomplete webhook list. Save again.');
        } while ($listing->has_more ?? false);
        if ($endpoint && !StripeRequest::sameRelease($endpoint->api_version ?? null)) {
            throw new DisplayException('In Stripe, create a webhook endpoint at this URL using API version ' . StripeRequest::API_VERSION
                . ', delete the old endpoint, then save with the new endpoint\'s signing secret.');
        }
        if ($endpoint && ($endpoint->status ?? null) !== 'enabled') {
            throw new DisplayException('The AE Stripe webhook is not enabled. Enable it in the Stripe Dashboard before trying again.');
        }
        return $endpoint;
    }

    /** Move may only read the saved destination. A settings save can repair its subscriptions. Neither enables an endpoint that is off. */
    public function verifyMoveDestination(): void
    {
        $state = $this->settings->savedContinuityState();
        $key = $state['credentials']['stripe_secret_key'] ?? '';
        $mode = $this->settings->stripeKeyMode($key);
        try {
            if (empty($state['account']) || ($state['mode'] ?? null) !== $mode || $this->accountOf($key) !== $state['account']) {
                throw new DisplayException('AE Stripe could not confirm its saved account and mode. Check its API key under Gateways and save again.');
            }
            if (empty($state['credentials']['stripe_webhook_secret'])) {
                throw new DisplayException('Save the Stripe webhook signing secret on AE Stripe under Gateways before moving.');
            }
            if ($mode === 'test' && ($state['delivery'] ?? null) === 'stripe_cli' && empty($state['endpoint'])) return;

            $url = $this->webhookUrl();
            $endpoint = $this->findEndpoint($key, $state['endpoint'] ?? null, $url);
        } catch (DisplayException $e) {
            throw $e;
        } catch (\Throwable $e) {
            ErrorRead::report($e, 'move destination check');
            throw new DisplayException('Stripe did not confirm the AE Stripe webhook. Check that the API key can read the account and webhooks, then try again.');
        }
        if (($state['delivery'] ?? null) !== 'endpoint' || empty($state['endpoint'])
            || $endpoint?->id !== $state['endpoint'] || $endpoint->url !== $url
            || ($endpoint->livemode ?? null) !== ($mode === 'live')) {
            throw new DisplayException('The saved AE Stripe webhook does not match this store. Check its address and mode in Stripe and save its signing secret under Gateways.');
        }
        $events = $endpoint->enabled_events ?? [];
        if (!is_array($events) || $this->webhookEvents($events) !== $events) {
            throw new DisplayException('The AE Stripe webhook is missing events. In the Stripe Dashboard, add the events listed in docs/stripe-setup.md and try again.');
        }
    }

    public function updateWebhookContinuity(Extension $gateway): void
    {
        // The native edit page retains submitted form data, including after credential restoration.
        $page = \Livewire\Livewire::current();
        if ($page instanceof EditGateway && $page->getRecord()->id === $gateway->id) {
            $page->data['settings']['stripe_revoke_previous_secrets'] = false;
        }
        // Paymenter saves both new gateways and changes of gateway type before calling this hook.
        if ((($gateway->wasRecentlyCreated ?? false) || $gateway->wasChanged('extension')) && !$gateway->settings()->where('key', self::WEBHOOK_STATE)->exists()) {
            $gateway->settings()->updateOrCreate(['key' => Settings::SETUP_PENDING], ['value' => '1']);
        }
        try {
            ExtensionLocks::provider('gateway:' . $gateway->id, fn () => $this->updateWebhookContinuityLocked($gateway));
        } catch (\Exception $error) {
            $failure = $error instanceof DisplayException ? $error->getMessage() : 'Stripe setup failed. Check the server log and save again.';
            if ($page instanceof CreateGateway || $page instanceof EditGateway && $page->getRecord()->id === $gateway->id) {
                // Paymenter catches the hook exception. Both forms dispatch RecordSaved before reporting success.
                $editor = \WeakReference::create($page);
                Event::listen(RecordSaved::class, static function ($record, $data, $savedPage) use ($editor, &$failure) {
                    if ($editor->get() !== $savedPage || $failure === null) return;
                    if ($savedPage instanceof CreateGateway) {
                        // The gateway row already exists. Retry on Edit instead of creating a duplicate.
                        $canEdit = $savedPage::getResource()::canEdit($record);
                        $savedPage->redirect($canEdit ? $savedPage->getResourceUrl('edit', ['record' => $record]) : $savedPage->getResourceUrl());
                        if (!$canEdit) $failure = 'Ask a gateway administrator to finish Stripe setup.';
                    }
                    Notification::make()->title($failure)->danger()->send();
                    $failure = null;
                    throw new Halt;
                });
            }
            throw $error;
        }
    }

    private function updateWebhookContinuityLocked(Extension $gateway): void
    {
        $verification = ExtensionLocks::transaction('gateway', function () use ($gateway) {
            Settings::gatewayQuery()->where('id', $gateway->id)->firstOrFail();
            $state = $this->settings->storedContinuityState($gateway) ?? [];
            $names = ['stripe_secret_key', 'stripe_publishable_key', 'stripe_webhook_secret'];
            $stored = [];
            foreach ($gateway->settings()->whereIn('key', [self::WEBHOOK_CLAIM, 'stripe_revoke_previous_secrets', ...$names])->get() as $setting) {
                $stored[$setting->key] = $setting->value;
            }
            $credentials = [];
            foreach ($names as $name) $credentials[$name] = (string) ($stored[$name] ?? '');
            $revokePrevious = (bool) ($stored['stripe_revoke_previous_secrets'] ?? null);
            $pending = array_key_exists(self::WEBHOOK_CLAIM, $stored);
            $submitted = $credentials;
            // Compare persisted fields under the same scope, rather than the form snapshot. An update can add events to subscribe to.
            if (!$pending && $state && !$revokePrevious && !array_diff_assoc($credentials, $state['credentials'] ?? [])
                && ($state['events'] ?? null) === $this->webhookEvents()) return null;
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
                $mode = $this->settings->stripeKeyMode($key);
                if (!preg_match('/^(sk|rk)_/', $key) || !str_starts_with($credentials['stripe_publishable_key'], 'pk_')) throw new DisplayException('Use a restricted or secret API key and a publishable key in their matching fields.');
                if ($this->settings->stripeKeyMode($credentials['stripe_publishable_key']) !== $mode) throw new DisplayException('Use API and publishable keys from the same Stripe mode.');
                if (str_starts_with($key, 'rk_') && $key !== ($state['credentials']['stripe_secret_key'] ?? null) && $missing = $this->missingRights($key)) {
                    throw new DisplayException('Missing Stripe permissions: ' . implode(', ', $missing) . '. Edit this key in Stripe, then save again here.'
                        . ($state ? ' Your current key is still in use.' : ''));
                }
                $account = $this->accountOf($key);
                if (!$account) throw new DisplayException('Stripe did not identify the account. Check the API key permissions and save again.');
                if ($state && ($state['account'] !== $account || $state['mode'] !== $mode)) throw new DisplayException('Keep this gateway on its original Stripe account and mode. Use a separate gateway for another account.');
                $url = $this->webhookUrl();
                $endpoint = $this->findEndpoint($key, $state['endpoint'] ?? null, $url);
                $events = $this->webhookEvents();
                $params = ['url' => $url, 'enabled_events' => $events];
                if ($endpoint) {
                    // Stripe signs endpoint deliveries with the endpoint's own secret, not the CLI one.
                    $keepsCliSecret = ($state['delivery'] ?? null) === 'stripe_cli' && $credentials['stripe_webhook_secret'] === $old['stripe_webhook_secret'];
                    if ($credentials['stripe_webhook_secret'] === '' || $keepsCliSecret) throw new DisplayException('Copy this endpoint\'s signing secret from Stripe, then save again. Its deliveries were kept.');
                    // Editing the existing endpoint keeps its signing secret and pending deliveries.
                    $existingEvents = $endpoint->enabled_events ?? [];
                    $params['enabled_events'] = $this->webhookEvents($existingEvents);
                    if ($endpoint->url !== $url || !in_array('*', $existingEvents, true) && array_diff($events, $existingEvents)) {
                        $this->sendContinuityWrite($gateway, $claim, $key, '/webhook_endpoints/' . $endpoint->id, $params);
                    }
                } elseif ($mode !== 'test' || $credentials['stripe_webhook_secret'] === '') {
                    // Only a test-mode secret may come from Stripe CLI without a registered endpoint.
                    if ($credentials['stripe_webhook_secret'] !== '' || !empty($state['endpoint'])) throw new DisplayException('The saved Stripe webhook is missing. Restore its endpoint or verify its delivery history before changing setup.');
                    $endpoint = $this->sendContinuityWrite($gateway, $claim, $key, '/webhook_endpoints', $params + ['api_version' => StripeRequest::API_VERSION]);
                    if (empty($endpoint->id) || empty($endpoint->secret)) throw new DisplayException('Stripe did not return the new webhook details. Check the endpoint in Stripe before saving again.');
                    $credentials['stripe_webhook_secret'] = $endpoint->secret;
                }
                $previous = array_values(array_filter($state['previous'] ?? [], fn ($entry) =>
                    self::works($entry)
                    && $entry['secret'] !== $credentials['stripe_webhook_secret']
                    && $entry['secret'] !== $old['stripe_webhook_secret']));
                if ($old['stripe_webhook_secret'] !== '' && $old['stripe_webhook_secret'] !== $credentials['stripe_webhook_secret']) {
                    $previous[] = ['secret' => $old['stripe_webhook_secret'], 'until' => null];
                }
                if ($revokePrevious || ($state && ($endpoint->id ?? null) !== ($state['endpoint'] ?? null))) $previous = [];
                $state = ['account' => $account, 'mode' => $mode, 'endpoint' => $endpoint->id ?? null,
                    'delivery' => $endpoint ? 'endpoint' : 'stripe_cli',
                    'credentials' => $credentials, 'previous' => $previous, 'events' => $events];
            } catch (\Throwable $e) {
                $failure = $e instanceof DisplayException ? $e->getMessage() : match (true) {
                    (bool) $state => 'Stripe setup could not be verified. The previous credentials were kept. Check the API key permissions and save again.',
                    Settings::firstVerificationPending($gateway) => 'Stripe payments are off. Check the connection and API key permissions, then save again.',
                    default => 'Could not verify Stripe. Check the connection and API key permissions, then save again.',
                };
            }
        ExtensionLocks::transaction('gateway', function () use ($gateway, $claim, $credentials, $state, $old, $submitted, &$failure) {
            if (!$this->ownsContinuity($gateway, $claim)) {
                $failure = self::SETTINGS_CHANGED;
                return;
            }
            // A later native form save can persist fields before its hook obtains our scope.
            foreach ($submitted as $name => $value) {
                if ((string) ($gateway->settings()->where('key', $name)->first()?->value ?? '') !== $value) {
                    $failure = self::SETTINGS_CHANGED;
                    return;
                }
            }
            $values = $failure === null ? $credentials : $old;
            foreach ($values as $name => $value) $gateway->settings()->updateOrCreate(['key' => $name], [
                'value' => $value, 'encrypted' => $name !== 'stripe_publishable_key',
            ]);
            if ($failure === null) {
                // A signed delivery during verification may already have started a previous secret's clock.
                $live = $this->settings->storedContinuityState($gateway) ?? [];
                foreach ($state['previous'] as &$entry) foreach ($live['previous'] ?? [] as $current) {
                    if ($entry['secret'] === $current['secret'] && $entry['until'] === null) $entry['until'] = $current['until'];
                }
                unset($entry);
                $gateway->settings()->updateOrCreate(['key' => self::WEBHOOK_STATE], ['value' => json_encode($state, JSON_THROW_ON_ERROR), 'encrypted' => true]);
                $this->settings->replaceConfig($credentials, [self::WEBHOOK_STATE => json_encode($state, JSON_THROW_ON_ERROR), 'stripe_revoke_previous_secrets' => false]);
                $gateway->settings()->where('key', Settings::SETUP_PENDING)->delete();
            }
            $gateway->settings()->where('key', self::WEBHOOK_CLAIM)->delete();
        });
        if ($failure !== null) throw new DisplayException($failure);
    }

    private function isValidSignature($payload, $header, $secret)
    {
        if (!is_string($header) || !is_string($secret) || $secret === '') {
            return false;
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);
            if ($key === 't' && preg_match('/^[0-9]+$/D', $value ?? '')) {
                $timestamp = $value;
            } elseif ($key === 'v1' && is_string($value)) {
                $signatures[] = $value;
            }
        }
        if ($timestamp === null || $signatures === []) return false;
        $normalized = 't=' . $timestamp . ',v1=' . implode(',v1=', $signatures);
        try {
            return WebhookSignature::verifyHeader($payload, $normalized, $secret, 300);
        } catch (SignatureVerificationException) {
            return false;
        }
    }
}
