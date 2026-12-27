@use('Paymenter\Extensions\Gateways\AeStripe\Move\Plan')
@use('Paymenter\Extensions\Gateways\AeStripe\Move\Result')
<x-filament::section compact role="alert" :icon="$finished ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle'" :icon-color="$finished ? 'success' : 'warning'">
    @if ($plan?->installed)
        <x-slot name="heading">AE Stripe is off</x-slot>
        <x-slot name="description">Customers can’t pay or save cards with AE Stripe while Stripe Gateway is installed.</x-slot>
    @elseif ($plan)
        <x-slot name="heading">Saved cards are still on a removed Stripe Gateway</x-slot>
        <x-slot name="description">Renewals can’t charge {{ Result::count($plan->cards, 'saved card') }} until you move.</x-slot>
    @elseif (!$finished)
        <x-slot name="heading">The switch didn’t finish.</x-slot>
        <x-slot name="description">{{ $cards ? Result::count($cards, 'saved card') . ' moved to AE Stripe.' : 'AE Stripe now handles payments.' }}</x-slot>
    @elseif ($cards)
        <x-slot name="heading">{{ Result::count($cards, 'saved card') }} moved to AE Stripe.</x-slot>
        <x-slot name="description">{{ Plan::RENEWING }}</x-slot>
    @else
        <x-slot name="heading">AE Stripe now handles payments.</x-slot>
    @endif

    @if (!$finished && !$canMove)
        <p>Staff with Update Gateways permission can {{ $plan ? 'move to AE Stripe' : 'retry the switch' }}.</p>
    @elseif ($plan)
        <x-filament::modal heading="Move to AE Stripe?" width="lg">
            <x-slot name="trigger"><x-filament::button>Move to AE Stripe</x-filament::button></x-slot>
            @php($lines = $plan->lines())
            <p>{{ $lines['summary'] }}</p>
            <div>
                <strong>{{ $lines['period'] }}</strong>
                <ul class="mt-2 fi-sc-unordered-list fi-size-md">
                    <li>{{ $lines['checkouts'] }}</li>
                    <li class="mt-2">{{ $lines['review'] }}</li>
                </ul>
            </div>
            <p>{{ $lines['refundInstructions'] }}</p>
            <p>{{ $lines['undo'] }}</p>
            <x-slot name="footer">
                <form method="POST" action="{{ route('extensions.gateways.ae-stripe.move') }}" class="fi-modal-footer-actions">
                    @csrf
                    <x-filament::button type="submit">Move now</x-filament::button>
                    <x-filament::button color="gray" x-on:click="close()">Cancel</x-filament::button>
                </form>
            </x-slot>
        </x-filament::modal>
    @elseif (!$finished)
        <form method="POST" action="{{ route('extensions.gateways.ae-stripe.move') }}">
            @csrf
            <x-filament::button type="submit">Retry switch</x-filament::button>
        </form>
    @endif
    @if ($undo && $canMove)
        <div @class(['flex flex-wrap items-center gap-3', 'mt-2' => !$finished])>
            <p class="text-sm">{{ Plan::UNDO }}</p>
            <x-filament::modal :heading="$restoresGateway ? 'Turn off AE Stripe?' : 'Undo the move?'" width="lg">
                <x-slot name="trigger"><x-filament::button color="gray">Undo</x-filament::button></x-slot>
                <p>{{ $restoresGateway ? 'Saved cards return to Stripe Gateway.' : 'Saved cards return to the removed Stripe Gateway.' }} Cancelled payments stay cancelled.</p>
                <x-slot name="footer">
                    <form method="POST" action="{{ route('extensions.gateways.ae-stripe.move-undo') }}" class="fi-modal-footer-actions">
                        @csrf
                        <x-filament::button type="submit" color="danger">Undo the move</x-filament::button>
                        <x-filament::button color="gray" x-on:click="close()">Cancel</x-filament::button>
                    </form>
                </x-slot>
            </x-filament::modal>
        </div>
    @endif
</x-filament::section>
