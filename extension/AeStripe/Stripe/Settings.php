<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

use App\Exceptions\DisplayException;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Renewals;

/**
 * The gateway's settings: the form fields, the saved values, and the account-checked API credentials that replace them
 * at runtime. Core finds the gateway row through the calling class, so the gateway passes its own reader and writer.
 */
final class Settings
{
    public const WEBHOOK_STATE = 'ae_stripe_webhook_continuity';
    public const DISPUTE_SCAN = 'ae_stripe_dispute_scan';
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

    public function continuityState(): array
    {
        $value = $this->coreConfig(self::WEBHOOK_STATE);
        return $value ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : [];
    }

    public function savedContinuityState(?\App\Models\Extension $gateway = null): array
    {
        return $this->storedContinuityState($gateway ?? self::gatewayQuery()->first()) ?? $this->continuityState();
    }

    /** The continuity record saved on this gateway's row, or null while it has none. */
    public static function storedContinuityState($gateway): ?array
    {
        $stored = $gateway?->settings()->where('key', self::WEBHOOK_STATE)->first()?->value;
        return $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public function config($key)
    {
        // Runtime uses account-checked API credentials, including while an admin save is being checked.
        if (!in_array($key, ['stripe_secret_key', 'stripe_publishable_key', 'stripe_webhook_secret'], true)) return $this->coreConfig($key);
        return $this->savedContinuityState()['credentials'][$key] ?? $this->coreConfig($key);
    }

    /** The key config() gives a request that starts now, for a reader without the gateway object. */
    public static function savedSecretKey(): ?string
    {
        $gateway = self::gatewayQuery()->first();
        return self::storedContinuityState($gateway)['credentials']['stripe_secret_key'] ?? $gateway?->settings()->where('key', 'stripe_secret_key')->first()?->value;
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

    public function chargeOnDueDate(): bool
    {
        return $this->config('auto_pay_timing') === 'due';
    }

    public function autoPayRetryDays(): int
    {
        return filter_var($this->config('auto_pay_retry_days'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 7, 'default' => Renewals::RENEWAL_RETRY_DAYS],
        ]);
    }

    // How long Paymenter leaves an unpaid service active after its term end.
    public function suspendDays(): int
    {
        return max(0, (int) config('settings.cronjob_order_suspend', 2));
    }

    // Only the Add card form reads it: the pay form always offers the separate Link button.
    public function stripeLinkDisplay(): string
    {
        $value = $this->config('stripe_link_display');
        return in_array($value, ['above_card', 'inside_card', 'inside_card_with_email'], true) ? $value : 'above_card';
    }

    // Read only for domain_and_large_payments, in the invoice's own currency.
    public function threeDSecureOver(): float
    {
        $value = $this->config('stripe_3ds_over');
        return (float) (is_numeric($value) ? $value : self::THREE_D_SECURE_OVER);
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
        $gateway = self::gatewayQuery()->first();
        $state = $gateway ? $this->savedContinuityState($gateway) : [];
        $secrets = collect($gateway?->settings()->whereIn('key', self::SECRET_SETTINGS)->get())->pluck('value', 'key');
        $savedKey = (string) ($secrets['stripe_secret_key'] ?? '');
        $savedWebhookSecret = (string) ($secrets['stripe_webhook_secret'] ?? '');
        $webhookDescription = match (true) {
            ($state['mode'] ?? null) === 'test' && ($state['delivery'] ?? null) === 'stripe_cli' => 'Webhooks: Stripe CLI forwarding (test mode)',
            $savedWebhookSecret === '' => 'Proves that payment updates come from Stripe. If this shop’s webhook already exists in Stripe, copy its secret from there.',
            default => 'Proves that payment updates come from Stripe. Change it here only after changing it in Stripe.',
        };
        $oldSecretEnds = Endpoint::oldSecretEnds($state);
        return [
            [
                'name' => 'stripe_secret_key',
                'label' => 'Restricted key',
                'placeholder' => $savedKey === '' ? 'rk_…' : $this->savedSecretPlaceholder($savedKey),
                'type' => 'password',
                'encrypted' => true,
                // One link for both keys: they sit side by side and come from the same Stripe page. Lazy, like a hint.
                'description' => fn () => new \Illuminate\Support\HtmlString('<span style="display: inline-flex; flex-wrap: wrap; column-gap: 16px"><span>'
                    . self::externalLink('https://dashboard.stripe.com/apikeys', 'Stripe Dashboard') . '</span><span>'
                    . self::externalLink('https://github.com/autonomiceng/paymenter-stripe/blob/main/docs/stripe-setup.md', 'Setup guide') . '</span></span>'),
                // A saved key stays when the field is left blank.
                'required' => $savedKey === '',
            ],
            [
                'name' => 'stripe_publishable_key',
                'label' => 'Publishable key',
                'placeholder' => 'pk_…',
                'type' => 'text',
                'required' => true,
            ],
            [
                'name' => 'stripe_send_address',
                'label' => 'Send address, phone and company name to Stripe',
                'type' => 'checkbox',
                'description' => 'For customers new to Stripe. Name and email always go.',
                'required' => false,
            ],
            [
                'name' => 'auto_pay_timing',
                'label' => 'Charge saved cards',
                'type' => 'select',
                'options' => ['issue' => 'When the invoice is issued', 'due' => 'On the invoice due date'],
                'default' => 'issue',
                'required' => false,
            ],
            [
                'name' => 'auto_pay_retry_days',
                'label' => 'Days between tries',
                'type' => 'number',
                'min_value' => 1,
                'max_value' => 7,
                'default' => Renewals::RENEWAL_RETRY_DAYS,
                'description' => 'Auto Pay tries up to 3 more times, only after a temporary decline.',
                'required' => true,
            ],
            [
                'name' => 'stripe_link_display',
                'label' => 'Link wallet',
                'type' => 'select',
                'description' => 'Where Link appears on the Add card form.',
                'options' => ['above_card' => 'Button above the card fields', 'inside_card' => 'Inside the card fields',
                    'inside_card_with_email' => 'In the card fields, email prefilled'],
                'default' => 'above_card',
                'required' => false,
            ],
            [
                'name' => 'stripe_3ds_when',
                'label' => '3D Secure',
                'type' => 'select',
                'options' => ['domain_and_large_payments' => 'Domains or large payments',
                    'every_payment' => 'Every customer payment', 'bank_decides' => 'Let Stripe and the bank decide'],
                'default' => 'domain_and_large_payments',
                'live' => true,
                'description' => fn ($get) => match ($get('settings.stripe_3ds_when')) {
                    'domain_and_large_payments' => 'The customer’s bank can ask them to confirm. Domain registrations and transfers count at any amount.',
                    'every_payment' => 'The customer’s bank can ask them to confirm.',
                    default => null,
                },
                'required' => false,
            ],
            // Shown only for the choice that reads it (configureFields).
            [
                'name' => 'stripe_3ds_over',
                'label' => 'Large payments are over',
                'type' => 'number',
                'min_value' => 1,
                'default' => self::THREE_D_SECURE_OVER,
                'description' => 'In the invoice currency.',
                'required' => true,
            ],
            [
                'name' => 'stripe_dispute_fee',
                'label' => 'Lost dispute fee',
                'placeholder' => '0',
                'type' => 'number',
                'min_value' => 0,
                'description' => 'The customer pays it on the invoice for a lost dispute, if Stripe charged a fee. In the invoice currency.',
                'required' => false,
            ],
            [
                'name' => 'stripe_webhook_secret',
                'label' => 'Webhook secret',
                'placeholder' => $savedWebhookSecret === '' ? 'Created when you save' : $this->savedSecretPlaceholder($savedWebhookSecret),
                'type' => 'password',
                'encrypted' => true,
                'description' => $webhookDescription,
                'required' => false,
            ],
            [
                'name' => 'stripe_revoke_previous_secrets',
                'label' => 'Stop accepting old secrets on save',
                'type' => 'checkbox',
                // A secret typed over the current one starts a new wait.
                'description' => fn ($get) => $oldSecretEnds && blank($get('settings.stripe_webhook_secret'))
                    ? 'Otherwise they work until ' . date('M j, Y, g:i A T', $oldSecretEnds) . '.'
                    : 'Otherwise they work for 72 hours after the new one is first used.',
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
        return new \Illuminate\Support\HtmlString('stripe-php ' . e($version) . ', Stripe API '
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

    private function savedSecretPlaceholder(string $value): string
    {
        return 'Leave blank to keep ••••' . substr($value, -4);
    }

    // The native gateway editor fills every saved setting into the page and saves blank fields as empty.
    // Keep saved secrets out of the page, and keep the saved value when the field is left blank.
    public function configureFields(): void
    {
        if (!class_exists(\Filament\Forms\Components\TextInput::class)) return;
        \Filament\Forms\Components\TextInput::configureUsing(function ($field) {
            $name = preg_replace('/^settings\./', '', $field->getName(), 1, $count);
            $isAeStripe = fn ($record) => $record instanceof \App\Models\Gateway && $record->extension === 'AeStripe';
            if ($count && $name === 'auto_pay_retry_days') {
                self::showDefaultWhenBlank($field, (string) Renewals::RENEWAL_RETRY_DAYS)->integer()
                    ->validationMessages(array_fill_keys(['required', 'numeric', 'integer', 'min', 'max'], 'Enter a whole number from 1 to 7.'));
            }
            // Kept while hidden, so the amount is still there when its choice is picked again.
            if ($count && $name === 'stripe_3ds_over') self::showDefaultWhenBlank($field, self::THREE_D_SECURE_OVER)
                ->validationMessages(array_fill_keys(['required', 'numeric', 'min'], 'Enter 1 or more.'))
                ->visible(fn ($get) => $get('settings.stripe_3ds_when') === 'domain_and_large_payments')->dehydratedWhenHidden();
            // Starts a row, so it stays put when the amount above it hides.
            if ($count && $name === 'stripe_dispute_fee') $field->columnStart(1);
            if (!$count || !in_array($name, self::SECRET_SETTINGS, true)) return;
            $saved = fn ($record) => $record->settings()->where('key', $name)->first()?->value;
            // A browser offers to save a plain password field as this site's login. It leaves a one-time-code field alone.
            $field->autocomplete('one-time-code')->afterStateHydrated(function ($component, $record) use ($isAeStripe, $saved) {
                if ($isAeStripe($record) && filled($saved($record))) $component->state(null);
            })->dehydrateStateUsing(fn ($state, $record) => $isAeStripe($record) && blank($state) ? $saved($record) : $state);
        });
        \Filament\Forms\Components\Select::configureUsing(function ($field) {
            $default = ['settings.auto_pay_timing' => 'issue', 'settings.stripe_link_display' => 'above_card', 'settings.stripe_3ds_when' => 'domain_and_large_payments'][$field->getName()] ?? null;
            if ($default) self::showDefaultWhenBlank($field, $default)->selectablePlaceholder(false);
            // The amount may hide with this choice, and a hidden field with no valid amount would stop the save without a visible reason.
            if ($field->getName() === 'settings.stripe_3ds_when') $field->afterStateUpdated(fn ($get, $set) => $get('settings.stripe_3ds_over') >= 1
                || $set('settings.stripe_3ds_over', self::THREE_D_SECURE_OVER));
        });
    }

    // The editor fills no default for a setting never saved, so it shows the one in use here and a save keeps it.
    private static function showDefaultWhenBlank($field, string $default)
    {
        return $field->afterStateHydrated(function ($component, $state) use ($default) {
            if (blank($state)) $component->state($default);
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
