<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Filament\Facades\Filament;
use Illuminate\Support\Facades\{Auth, Log};
use Paymenter\Extensions\Gateways\AeStripe\Move\{Move, Plan};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;

/** Whether this gateway or core's bundled Stripe gateway owns payments. */
final class BundledGateway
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
     * or a second confirmation. A first setup still awaiting verification cannot start payments.
     */
    public static function takesPayments(): bool
    {
        $gateway = Settings::gatewayQuery()->first();
        return $gateway?->enabled && self::bundledInactive() && !Settings::firstVerificationPending($gateway);
    }

    /**
     * Whether this gateway accepts general events and staff refunds. Bound payments and owed returns still finish while disabled. It is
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

    /** Move and retry are visible across the admin panel. Only Gateways offers Undo. */
    public static function gatewayWarning()
    {
        $panel = Filament::getCurrentPanel();
        $user = Auth::user();
        if (!$panel || $panel->getId() !== 'admin' || !$user || !$user->canAccessPanel($panel) || !self::recordsPayments()) return '';
        $plan = Plan::read();
        $move = $plan ? null : Move::last();
        $gateways = request()->routeIs('filament.admin.resources.gateways.index');
        $finished = $move?->finished_at !== null;
        $justMoved = session()->pull('ae_stripe_moved', false);
        if (!$plan && (!$move || $move->undone_at !== null || ($finished && !$gateways && !$justMoved))) return '';
        $undo = $move && $gateways && !Move::undoRefusal($move);
        if ($finished && !$undo && !$justMoved) return '';
        return view('gateways.ae-stripe::gateway-warning', [
            'plan' => $plan, 'cards' => $move ? Move::cardCount($move) : 0, 'finished' => $finished,
            'undo' => $undo, 'restoresGateway' => $undo && json_decode($move->bundled_gateway_ids) !== [],
            'canMove' => $user->hasPermission('admin.gateways.update'),
        ]);
    }
}
