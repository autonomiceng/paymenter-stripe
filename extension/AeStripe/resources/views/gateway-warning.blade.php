<x-filament::section role="alert" icon="heroicon-o-exclamation-triangle" icon-color="warning">
    <x-slot name="heading">AE Stripe is installed but off.</x-slot>
    <p>Customers cannot pay or save cards with AE Stripe while the bundled Stripe gateway is installed, even when it is disabled: Paymenter still runs it, and both would handle the same Stripe payments.</p>
    @foreach ($gateways as $gateway)
        <div class="mt-2">
            <p>Bundled Stripe gateway #{{ $gateway['id'] }}</p>
            @if ($gateway['hasReferences'])
                <p>It has saved cards or Stripe subscriptions, so deleting it now would leave them on a deleted gateway. Follow docs/migrating-from-bundled.md: back up and pause checkout, collection and webhook delivery, review the dry run below, apply its plan, optionally redisplay cards, then delete this gateway under Gateways.</p>
                <code>php artisan ae-stripe:adopt-bundled --confirm-paused --source-gateway={{ $gateway['id'] }}</code>
            @else
                <p>It has no saved cards or Stripe subscriptions. Delete it under Gateways to turn on AE Stripe.</p>
            @endif
        </div>
    @endforeach
</x-filament::section>
