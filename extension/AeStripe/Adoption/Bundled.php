<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Adoption;

use Filament\Notifications\Notification;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\{Auth, Log};
use Paymenter\Extensions\Gateways\AeStripe\GatewayLifecycle;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;

/** Whether this gateway or core's bundled Stripe gateway owns payments, and turning the bundled one off. */
final class Bundled
{
    public const TURNED_OFF = 'Core Stripe was turned off.';
    public static function bundledInactive(bool $requireAbsent = false): bool
    {
        // Soft-deleted rows are excluded by the native model scope. Disabled rows still boot listeners.
        $bundled = \App\Models\Gateway::where('extension', 'Stripe');
        if (!$requireAbsent) $bundled->where('enabled', true);
        return !$bundled->exists();
    }

    /** Whether this gateway takes card payments: it is enabled and the bundled Stripe gateway is not. */
    public static function takesPayments(): bool
    {
        return self::gatewayEnabled() && self::bundledInactive();
    }

    public static function gatewayEnabled(): bool
    {
        return (bool) Settings::gatewayQuery()->first()?->enabled;
    }

    public static function ownsWebhookObject($object, string $type): bool
    {
        $metadata = $object->metadata ?? null;
        $subscriptionMetadata = $object->parent->subscription_details->metadata ?? null;
        if (($metadata->ae_stripe_gateway ?? null) === '1'
            || ($subscriptionMetadata->ae_stripe_gateway ?? null) === '1'
            || self::bundledInactive(requireAbsent: true)) return true;
        Log::info('AeStripe webhook ignored: bundled gateway owns unmarked event', [
            'event_type' => $type, 'invoice_id' => $metadata->invoice_id ?? $metadata->ae_stripe_invoice_id ?? null,
        ]);
        return false;
    }

    public static function disableEmptyBundled(): void
    {
        $disabled = false;
        foreach (\App\Models\Gateway::where('extension', 'Stripe')->where('enabled', true)->get() as $bundled) {
            if (!GatewayLifecycle::hasReferences($bundled)) {
                GatewayLifecycle::disable($bundled);
                $disabled = true;
            }
        }
        if ($disabled) Notification::make()->title(self::TURNED_OFF)->success()->send();
    }

    public static function gatewayWarning()
    {
        $panel = Filament::getCurrentPanel();
        $user = Auth::user();
        if (!$panel || $panel->getId() !== 'admin' || !$user || !$user->canAccessPanel($panel) || !self::gatewayEnabled()) return '';
        $gateways = [];
        foreach (\App\Models\Gateway::where('extension', 'Stripe')->where('enabled', true)->get() as $bundled) {
            $gateways[] = ['id' => $bundled->id, 'hasReferences' => GatewayLifecycle::hasReferences($bundled),
                'canUpdate' => $user->can('update', $bundled)];
        }
        return $gateways ? view('gateways.ae-stripe::gateway-warning', compact('gateways')) : '';
    }
}
