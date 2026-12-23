<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use App\Exceptions\DisplayException;

/**
 * The gateway's settings: the form fields, the saved values, and the account-checked API credentials that replace them
 * at runtime. Core finds the gateway row through the calling class, so the gateway passes its own reader and writer.
 */
final class Settings
{
    public const WEBHOOK_STATE = 'ae_stripe_webhook_continuity';
    public const SETUP_PENDING = 'ae_stripe_setup_pending';
    private const THREE_D_SECURE_OVER = '200';

    public function __construct(private \Closure $read, private \Closure $replace) {}

    /** The saved value as core reads it, before account-checked credentials replace it. */
    public function coreConfig($key)
    {
        return ($this->read)($key);
    }

    /** Values core's cached settings take for the rest of this request. */
    public function replaceConfig(array ...$values): void
    {
        ($this->replace)(...$values);
    }

    /** The query for this gateway's row: the one place that finds it. */
    public static function gatewayQuery()
    {
        return \App\Models\Gateway::where('extension', 'AeStripe');
    }

    // An earlier installation can have working keys but no continuity record until its first settings save.
    public static function firstVerificationPending(\App\Models\Extension $gateway): bool
    {
        return $gateway->settings()->where('key', self::SETUP_PENDING)->exists();
    }

    public function gatewayRowForUpdate(?int $id)
    {
        // The caller holds the gateway extension scope. Core gateway rows stay free for payment foreign keys.
        return self::gatewayQuery()->where('id', $id);
    }

    public function continuityState(): array
    {
        $value = $this->coreConfig(self::WEBHOOK_STATE);
        return $value ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : [];
    }

    public function savedContinuityState(): array
    {
        $gateway = self::gatewayQuery()->first();
        $stored = $gateway?->settings()->where('key', self::WEBHOOK_STATE)->first()?->value;
        return $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : $this->continuityState();
    }

    public function config($key)
    {
        // Runtime uses account-checked API credentials, including while an admin save is being checked.
        if (!in_array($key, ['stripe_secret_key', 'stripe_publishable_key', 'stripe_webhook_secret'], true)) return $this->coreConfig($key);
        return $this->savedContinuityState()['credentials'][$key] ?? $this->coreConfig($key);
    }

    public function stripeKeyMode(string $key): string
    {
        if (!preg_match('/^(?:sk|rk|pk)_(test|live)_/', $key, $match)) throw new DisplayException('Enter valid Stripe API and publishable keys from the same account and mode.');
        return $match[1];
    }

    // Paymenter's Company Name; null lets Stripe fall back to the account name.
    public function stripeBusinessName(): ?string
    {
        $name = trim((string) config('settings.company_name', ''));
        return $name === '' ? null : $name;
    }

    // Only the Add card form reads it: the pay form always offers the separate Link button.
    public function stripeLinkDisplay(): string
    {
        $value = $this->config('stripe_link_display');
        return in_array($value, ['above_card', 'inside_card', 'inside_card_with_email'], true) ? $value : 'above_card';
    }

    // An unset value reads as on.
    public function domainThreeDSecure(): bool
    {
        return (bool) ($this->config('stripe_domain_3ds') ?? true);
    }

    // In the invoice's own currency. An unset value reads the default; a cleared field saves as empty, which turns it off.
    public function threeDSecureOver(): ?float
    {
        $value = $this->config('stripe_3ds_over') ?? self::THREE_D_SECURE_OVER;
        return is_numeric($value) ? (float) $value : null;
    }

    // What a customer pays for a lost dispute, in the invoice's own currency. Unset or empty charges nothing.
    public function disputeFee(): ?float
    {
        $value = $this->config('stripe_dispute_fee');
        return is_numeric($value) ? (float) $value : null;
    }

    public function getConfig($values = [])
    {
        // Paymenter's config reader requires a saved gateway. Create builds its fields before that row exists.
        $state = self::gatewayQuery()->exists() ? $this->savedContinuityState() : [];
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
                'description' => fn () => new \Illuminate\Support\HtmlString('Find your API keys in the '
                    . self::externalLink('https://dashboard.stripe.com/apikeys', 'Stripe dashboard') . '. What else to set in Stripe: '
                    . self::externalLink('https://github.com/autonomiceng/paymenter-stripe/blob/main/docs/stripe-setup.md', 'setup guide') . '.'),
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
                'name' => 'stripe_send_address',
                'label' => 'Send address and phone to Stripe',
                'type' => 'checkbox',
                'description' => 'Sent once with the company name, when the customer is first created in Stripe. Stripe prints them on receipts.',
                'required' => false,
            ],
            [
                'name' => 'stripe_link_display',
                'label' => 'Stripe Link on the Add card form',
                'type' => 'select',
                'options' => ['above_card' => 'Small Link button above the card fields', 'inside_card' => 'Inside the card fields',
                    'inside_card_with_email' => 'Inside the card fields, email filled in'],
                'default' => 'above_card',
                'required' => false,
            ],
            [
                'name' => 'stripe_domain_3ds',
                'label' => 'Request 3D Secure for domain purchases',
                'type' => 'checkbox',
                'default' => true,
                'description' => 'A domain cannot be taken back once registered, and a fraud dispute on a payment that passed 3D Secure usually falls on the card issuer.',
                'required' => false,
            ],
            [
                'name' => 'stripe_3ds_over',
                'label' => 'Request 3D Secure for payments over',
                'type' => 'number',
                'min_value' => 0,
                'default' => self::THREE_D_SECURE_OVER,
                'description' => 'Compared with the amount in the invoice\'s own currency, with no conversion; leave empty to turn it off.',
                'required' => false,
            ],
            [
                'name' => 'stripe_dispute_fee',
                'label' => 'Dispute fee charged to the customer',
                'type' => 'number',
                'min_value' => 0,
                'description' => 'Added to the new invoice for a lost dispute when Stripe charged you a fee for it. In that invoice\'s own currency, with no conversion; leave empty to charge nothing.',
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
            // Read only: core shows a placeholder's label as its text. Lazy, like the key hint.
            ['name' => 'stripe_library', 'type' => 'placeholder', 'label' => fn () => self::libraryLine()],
        ];
    }

    /** The bundled stripe-php version and the Stripe API version it sends, read from the code. */
    public static function libraryLine(): \Illuminate\Support\HtmlString
    {
        $version = \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Stripe::VERSION;
        return new \Illuminate\Support\HtmlString('stripe-php ' . e($version) . ' with Stripe API version '
            . e(\Paymenter\Extensions\Gateways\AeStripe\StripeRequest::API_VERSION) . '. '
            . self::externalLink('https://github.com/stripe/stripe-php/releases/tag/v' . rawurlencode($version), 'Release notes', arrow: false));
    }

    private static function externalLink(string $href, string $text, bool $arrow = true): string
    {
        return '<a class="domains-link font-medium" style="text-decoration: underline" href="' . $href . '" target="_blank" rel="noopener noreferrer">' . $text
            . (!$arrow ? '' : '<svg aria-hidden="true" viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2"'
            . ' style="display: inline; margin-inline-start: 3px; vertical-align: -1px"><path d="M7 17 17 7M8 7h9v9"/></svg>')
            . '<span style="position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap">'
            . ' (opens in a new tab)</span></a>';
    }

    private const SECRET_SETTINGS = ['stripe_secret_key', 'stripe_webhook_secret'];

    private function savedSecretSetting(string $name): string
    {
        return (string) (self::gatewayQuery()->first()?->settings()->where('key', $name)->first()?->value ?? '');
    }

    private function savedSecretPlaceholder(string $value): string
    {
        return 'Saved, ends in ' . substr($value, -4) . '. Leave blank to keep it.';
    }

    // The native gateway editor fills every saved setting into the page and saves blank fields as empty.
    // Keep saved secrets out of the page, and keep the saved value when the field is left blank.
    public function configureSecretSettings(): void
    {
        if (!class_exists(\Filament\Forms\Components\TextInput::class)) return;
        \Filament\Forms\Components\TextInput::configureUsing(function ($field) {
            $name = preg_replace('/^settings\./', '', $field->getName(), 1, $count);
            $isAeStripe = fn ($record) => $record instanceof \App\Models\Gateway && $record->extension === 'AeStripe';
            // Core saves a blank field as null, which reads as the default, so a cleared one saves as empty.
            if ($count && $name === 'stripe_3ds_over') self::showDefaultWhenNeverSaved($field, self::THREE_D_SECURE_OVER)
                ->dehydrateStateUsing(fn ($state) => blank($state) ? '' : $state);
            if (!$count || !in_array($name, self::SECRET_SETTINGS, true)) return;
            $saved = fn ($record) => $record->settings()->where('key', $name)->first()?->value;
            $field->afterStateHydrated(function ($component, $record) use ($isAeStripe, $saved) {
                if ($isAeStripe($record) && filled($saved($record))) $component->state(null);
            })->dehydrateStateUsing(fn ($state, $record) => $isAeStripe($record) && blank($state) ? $saved($record) : $state);
        });
        \Filament\Forms\Components\Checkbox::configureUsing(function ($field) {
            if ($field->getName() === 'settings.stripe_domain_3ds') self::showDefaultWhenNeverSaved($field, true);
        });
    }

    // The editor fills no default for a setting never saved, so it shows it here and a save keeps it.
    private static function showDefaultWhenNeverSaved($field, mixed $default)
    {
        $name = preg_replace('/^settings\./', '', $field->getName(), 1);
        return $field->afterStateHydrated(function ($component, $record) use ($name, $default) {
            if ($record instanceof \App\Models\Gateway && $record->extension === 'AeStripe'
                && !$record->settings()->where('key', $name)->exists()) $component->state($default);
        });
    }

    // The native gateway editor also fills internal settings into the page, such as the webhook
    // state with every credential. Send only the editor's own fields.
    public function hideInternalSettings($component): void
    {
        if (!$component instanceof \App\Admin\Resources\GatewayResource\Pages\EditGateway || !is_array($component->data['settings'] ?? null)
            || $component->getRecord()?->extension !== 'AeStripe') return;
        $component->data['settings'] = array_intersect_key($component->data['settings'], array_flip(array_column($this->getConfig(), 'name')));
    }
}
