<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Adoption;

use Filament\Facades\Filament;
use Illuminate\Support\Facades\{Auth, Log};
use Paymenter\Extensions\Gateways\AeStripe\GatewayLifecycle;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;

/** Whether this gateway or core's bundled Stripe gateway owns payments. */
final class Bundled
{
    /**
     * Whether no bundled Stripe gateway row is installed. Core boots and lists a disabled row too, and its webhook records
     * any PaymentIntent that carries an invoice id, so only a deleted row is out of the way.
     */
    public static function bundledInactive(): bool
    {
        // Soft-deleted rows are excluded by the native model scope.
        return !\App\Models\Gateway::where('extension', 'Stripe')->exists();
    }

    /**
     * Whether this gateway may start or change something: a Stripe send that can move money, a saved card, a renewal link
     * or a second confirmation. It is enabled and no bundled Stripe gateway is installed.
     */
    public static function takesPayments(): bool
    {
        return self::recordsPayments() && self::bundledInactive();
    }

    /**
     * Whether this gateway records and returns money Stripe already took (settlement, fees, refunds, disputes): it is
     * enabled, even beside a bundled Stripe gateway. Anything that starts or changes a payment asks takesPayments().
     */
    public static function recordsPayments(): bool
    {
        return (bool) Settings::gatewayQuery()->first()?->enabled;
    }

    public static function ownsWebhookObject($object, string $type): bool
    {
        $metadata = $object->metadata ?? null;
        $subscriptionMetadata = $object->parent->subscription_details->metadata ?? null;
        if (($metadata->ae_stripe_gateway ?? null) === '1'
            || ($subscriptionMetadata->ae_stripe_gateway ?? null) === '1'
            || self::bundledInactive()) return true;
        Log::info('AeStripe webhook ignored: bundled gateway owns unmarked event', [
            'event_type' => $type, 'invoice_id' => $metadata->invoice_id ?? $metadata->ae_stripe_invoice_id ?? null,
        ]);
        return false;
    }

    public static function gatewayWarning()
    {
        $panel = Filament::getCurrentPanel();
        $user = Auth::user();
        if (!$panel || $panel->getId() !== 'admin' || !$user || !$user->canAccessPanel($panel) || !self::recordsPayments()) return '';
        $gateways = [];
        foreach (\App\Models\Gateway::where('extension', 'Stripe')->get() as $bundled) {
            $gateways[] = ['id' => $bundled->id, 'hasReferences' => GatewayLifecycle::hasReferences($bundled)];
        }
        return $gateways ? view('gateways.ae-stripe::gateway-warning', compact('gateways')) : '';
    }
}
