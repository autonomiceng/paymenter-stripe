<x-filament::section role="alert" :icon="$plan ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-check-circle'" :icon-color="$plan ? 'warning' : 'success'">
    @if ($plan?->installed)
        <x-slot name="heading">AE Stripe is installed but off.</x-slot>
        <p>Customers cannot pay or save cards with AE Stripe while Stripe Gateway is installed, even when it is disabled: Paymenter still runs it, and both would handle the same Stripe payments.</p>
    @elseif ($plan)
        <x-slot name="heading">Saved cards are left on a removed Stripe Gateway.</x-slot>
        <p>{{ $plan->cards }} {{ \Illuminate\Support\Str::plural('saved card', $plan->cards) }} still belong to it, so the services that renew from them cannot be charged.</p>
    @endif
    @if ($plan && $canMove)
        <x-filament::modal heading="Move to AE Stripe?" width="lg">
            <x-slot name="trigger"><x-filament::button class="mt-2">Move to AE Stripe</x-filament::button></x-slot>
            @foreach ($plan->lines() as $line)
                <p>{{ $line }}</p>
            @endforeach
            <x-slot name="footer">
                <form method="POST" action="{{ route('extensions.gateways.ae-stripe.move') }}" class="fi-modal-footer-actions">
                    @csrf
                    <x-filament::button type="submit">Move now</x-filament::button>
                    <x-filament::button color="gray" x-on:click="close()">Cancel</x-filament::button>
                </form>
            </x-slot>
        </x-filament::modal>
    @elseif ($plan)
        <p class="mt-2">Staff whose role has Update Gateways can move to AE Stripe.</p>
    @else
        <x-slot name="heading">Moved to AE Stripe.</x-slot>
        <p>{{ implode(' ', $summary) }}</p>
        @if (!$finished)
            <p class="mt-2">Turning off Stripe Gateway's webhook or checking Stripe for payments it missed did not finish.{{ $canMove ? '' : ' Staff whose role has Update Gateways can retry it.' }}</p>
            @if ($canMove)
                <form method="POST" action="{{ route('extensions.gateways.ae-stripe.move') }}" class="mt-2">
                    @csrf
                    <x-filament::button type="submit">Move again</x-filament::button>
                </form>
            @endif
        @endif
        @if ($undo)
            <p class="mt-2">{{ \Paymenter\Extensions\Gateways\AeStripe\Move\Plan::UNDO }}</p>
            @if ($canMove)
                <x-filament::modal heading="Undo the move?" width="lg">
                    <x-slot name="trigger"><x-filament::button color="gray" class="mt-2">Undo the move</x-filament::button></x-slot>
                    <p>Each saved card goes back to the Stripe Gateway it came from. A Stripe Gateway the move removed comes back, which turns AE Stripe off again until you move, and Undo turns its Stripe webhook back on if Stripe still has it.</p>
                    <x-slot name="footer">
                        <form method="POST" action="{{ route('extensions.gateways.ae-stripe.move-undo') }}" class="fi-modal-footer-actions">
                            @csrf
                            <x-filament::button type="submit" color="danger">Undo the move</x-filament::button>
                            <x-filament::button color="gray" x-on:click="close()">Cancel</x-filament::button>
                        </form>
                    </x-slot>
                </x-filament::modal>
            @endif
        @endif
    @endif
</x-filament::section>
