<div data-ae-stripe-review>
    <x-filament::section compact>
        <x-slot name="heading">Card payment needs review</x-slot>
        <x-slot name="description">
            {{ $amount }} · {{ $date }} UTC
            @if ($id)
                <br><x-filament::link :href="$url" target="_blank" rel="noopener noreferrer">View in Stripe</x-filament::link>
            @else
                <br>No Stripe payment ID
            @endif
        </x-slot>
        <x-slot name="afterHeader">
            <x-filament::button wire:click="checkStripe" wire:loading.attr="disabled" :color="$result ? 'gray' : 'primary'">
                {{ $result ? 'Check again' : 'Check Stripe' }}
            </x-filament::button>
        </x-slot>

        @if ($errors->has('review') || $result)
            <form wire:submit="confirm" class="fi-sc fi-grid fi-sc-has-gap fi-sc-dense">
                <div role="status">
                    @error('review')
                        {{ $message }}
                    @else
                        @switch($result)
                            @case('paid')
                                <strong>Paid.</strong> Recording this payment won’t charge the card again.
                                @break
                            @case('unpaid')
                                <strong>Not paid.</strong> Stripe canceled this payment. The customer will be asked to pay any balance.
                                @break
                            @case('cancel')
                                <strong>{{ $checked['declined'] ? 'Payment failed.' : 'No money received yet.' }}</strong>
                                Cancel the open payment in Stripe and ask the customer to pay any balance.
                                @break
                            @case('accounted')
                                Stripe received {{ $received }} before cancellation. Release only after returning it. The customer will be asked to pay any balance.
                                @break
                            @case('processing')
                                Stripe is processing this payment. Wait for the result before accepting another payment.
                                @break
                            @case('waiting')
                                Stripe hasn’t confirmed a final result. Check the payment in Stripe before continuing.
                                @break
                            @case('manual')
                                No match in Stripe. Check the original account’s request log or contact Stripe support.
                                @break
                        @endswitch
                    @enderror
                </div>
                @if (!$id || $errors->has('review'))
                    <p>Request reference<br><code style="overflow-wrap:anywhere">{{ $key }}</code></p>
                @endif
                @if ($result === 'manual')
                    <div class="fi-fo-radio fi-grid" role="radiogroup" aria-label="What did Stripe confirm?">
                        @foreach (['paid' => ['Paid', 'Verify and record the payment without charging the card.'],
                            'unpaid' => ['Not paid', 'Release the hold and ask the customer to pay any balance.']] as $value => [$label, $effect])
                            <label class="fi-fo-radio-label">
                                <x-filament::input.radio name="answer" wire:model.live="answer" :value="$value" />
                                <span class="fi-fo-radio-label-text">{{ $label }}
                                    <span class="fi-fo-radio-label-description">{{ $effect }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                    @if ($answer === 'paid')
                        <label>Stripe payment ID
                            <x-filament::input.wrapper><x-filament::input wire:model="paymentId" placeholder="pi_" required /></x-filament::input.wrapper>
                        </label>
                    @endif
                @endif
                @if (in_array($result, ['manual', 'accounted']))
                    <label>{{ $result === 'manual' ? 'Stripe request log or support evidence' : 'Proof of refund or account credit' }}
                        <x-filament::input.wrapper><x-filament::input wire:model="proof" required minlength="12" maxlength="500" /></x-filament::input.wrapper>
                    </label>
                    @foreach (['answer', 'paymentId', 'proof'] as $field)
                        @error($field)<p role="alert">{{ $message }}</p>@enderror
                    @endforeach
                @endif
                @php($decision = $result === 'manual' ? $answer : $result)
                @if (in_array($decision, ['paid', 'unpaid', 'cancel', 'accounted'], true))
                    <div>
                        <x-filament::button type="submit" wire:loading.attr="disabled">
                            {{ match ($decision) {
                                'paid' => 'Record payment',
                                'cancel' => 'Cancel payment and release hold',
                                default => 'Release hold',
                            } }}
                        </x-filament::button>
                    </div>
                @endif
            </form>
        @endif
    </x-filament::section>
</div>
