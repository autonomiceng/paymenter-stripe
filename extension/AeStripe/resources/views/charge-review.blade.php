<div data-ae-stripe-review>
    @php($open = $invoice->status === 'pending')
    <x-filament::section compact>
        <x-slot name="heading">{{ $open ? $paused : 'Card payment needs review' }}</x-slot>
        <x-slot name="description">
            @if ($money('received'))<strong>{{ $money('received') }} received</strong> of @endif{{ $amount }} attempted
            @if ($money('refunded'))<br>{{ $money('refunded') }} refunded @endif
            @if ($money('credit'))<br>{{ $money('credit') }} credited to the customer’s shop account @endif
            @if ($money('lost'))<br>{{ $money('lost') }} lost to a dispute @endif
            <br>{{ $date }} UTC
            @if ($id)
                <br><x-filament::link :href="$url" target="_blank" rel="noopener noreferrer">View in Stripe</x-filament::link>
            @else
                <br>No Stripe payment ID
            @endif
        </x-slot>
        @if ($result !== 'cancel')
            <x-slot name="afterHeader">
                <x-filament::button wire:click="checkStripe" wire:loading.attr="disabled" style="margin-block: .5rem" :color="$result ? 'gray' : 'primary'">
                    {{ $result ? 'Check again' : 'Check Stripe' }}
                </x-filament::button>
            </x-slot>
        @endif

        @if ($errors->has('review') || $result)
            <form wire:submit="confirm" class="fi-sc fi-grid fi-sc-has-gap fi-sc-dense">
                @php($decision = $result === 'manual' ? $answer : $result)
                <div role="status">
                    @error('review')
                        {{ $message }}
                    @else
                        @switch($result)
                            @case('paid')
                                <strong>Paid.</strong> Recording this payment won’t charge the card again.
                                @if ($money('excess'))
                                    @if ($invoice->status === 'cancelled') This invoice was canceled.
                                    @elseif ($invoice->status === 'paid') This invoice is already paid. @endif
                                    The shop will request a refund of {{ $money('excess') }} for the amount above the balance due.
                                @endif
                                @break
                            @case('unpaid')
                                <strong>Not paid.</strong> Stripe canceled this payment.
                                @break
                            @case('cancel')
                                <strong>{{ $checked['declined'] ? 'Card declined.' : 'No money received yet.' }}</strong>
                                This cancels the open payment in Stripe so it can no longer go through.
                                @break
                            @case('accounted')
                                @if ($money('credit'))
                                    The customer can use the account credit on future invoices.
                                @else
                                    All the money was returned. Closing this review won’t issue another refund.
                                @endif
                                @break
                            @case('canceling')
                                Cancellation requested. Check the result in Stripe before accepting another payment.
                                @break
                            @case('processing')
                                Stripe is processing this payment. Wait for the result before accepting another payment.
                                @break
                            @case('waiting')
                                @if ($checked['disputed'] ?? false)
                                    Stripe reports a dispute. Check its status in Stripe before accepting another payment.
                                @else
                                    Check the payment status and any refund in Stripe. Keep payments paused until you can verify where the money went.
                                @endif
                                @break
                            @case('manual')
                                <strong>No match.</strong> An empty search doesn’t prove the customer owes money.
                                In the original Stripe account, open
                                <x-filament::link href="https://dashboard.stripe.com/workbench/logs" target="_blank" rel="noopener noreferrer">Workbench → Logs</x-filament::link>
                                and find
                                <code>POST /v1/payment_intents</code> at the time above. Match its idempotency key below.
                                @break
                        @endswitch
                    @enderror
                </div>
                @if ($result === 'manual')
                    <div x-data="{ copied: false }">
                        <x-filament::input.wrapper>
                            <x-filament::input aria-label="Idempotency key" x-ref="key" readonly :value="$key" x-on:click="$el.select()" />
                            <x-slot name="suffix">
                                <x-filament::link tag="button" type="button"
                                    x-on:click="$refs.key.select(); navigator.clipboard.writeText($refs.key.value).then(() => copied = true)">
                                    <span x-text="copied ? 'Copied' : 'Copy'">Copy</span>
                                </x-filament::link>
                            </x-slot>
                        </x-filament::input.wrapper>
                    </div>
                    <p>If the result is unclear, give Stripe support this key. Ask whether the request took money or could still go through.
                        @if ($checked['recent']) Keep card payments paused for the first 23 hours unless Stripe verifies payment. @endif
                    </p>
                    <div class="fi-fo-radio fi-grid" role="radiogroup" aria-label="What did Stripe confirm?">
                        @foreach (['wait' => ['Keep card payments paused', 'Use this if Stripe can’t confirm the result.'],
                            'paid' => ['Paid', 'Check the payment ID before recording it. This won’t retry the card.'],
                            'unpaid' => ['Not paid', 'Stripe confirmed the request took no money and can no longer go through.']] as $value => [$label, $effect])
                            @continue($value === 'unpaid' && $checked['recent'])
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
                @if ($result === 'manual' && $answer !== 'wait')
                    <label>Request or support case ID and what Stripe confirmed
                        <x-filament::input.wrapper><x-filament::input wire:model="proof" required minlength="12" maxlength="500" /></x-filament::input.wrapper>
                    </label>
                    @foreach (['answer', 'paymentId', 'proof'] as $field)
                        @error($field)<p role="alert">{{ $message }}</p>@enderror
                    @endforeach
                @endif
                @if ($result === 'paid' && !$money('excess'))
                    <p>If this pays the invoice in full, the shop sends its usual payment confirmation.</p>
                @elseif (in_array($decision, ['unpaid', 'cancel', 'accounted'], true))
                    <p>The shop won’t retry the card.
                        @if ($open) If money is due, the customer gets a payment link on their dashboard. This notice sends no email.
                        @else The customer won’t be asked to pay again. @endif</p>
                @endif
                @if (in_array($decision, ['paid', 'unpaid', 'cancel', 'accounted'], true))
                    <div>
                        <x-filament::button type="submit" wire:loading.attr="disabled">
                            {{ match ($decision) {
                                'paid' => $result === 'manual' ? 'Verify payment' : ($money('excess') ? 'Record and refund ' . $money('excess') : 'Record payment'),
                                'cancel' => $open ? 'Cancel payment and allow a new one' : 'Cancel payment',
                                'accounted' => $open ? 'Close review and allow payment' : 'Close review',
                                default => $open ? 'Allow payment' : 'Close review',
                            } }}
                        </x-filament::button>
                    </div>
                @endif
            </form>
        @endif
    </x-filament::section>
</div>
