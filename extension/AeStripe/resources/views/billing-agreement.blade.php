<form id="payment-form" class="ae-stripe-form mt-2" x-data="aeStripeSetup({
    publishableKey: @js($stripePublishableKey), currency: @js($currency),
    linkDisplay: @js($linkDisplay), intent: @js($intent), consentVersion: @js($saveConsentVersion), confirmUrl: @js(route('extensions.gateways.ae-stripe.setup-confirm')),
    replaces: @js($replaces), autoPayVersion: @js($autoPay['version'] ?? null),
    returnUrl: @js(route('extensions.gateways.ae-stripe.setup-agreement')), csrf: @js(csrf_token()),
    name: {{ \Illuminate\Support\Js::from(auth()->user()->name) }},
    email: {{ \Illuminate\Support\Js::from(auth()->user()->email) }},
    businessName: @js($businessName)
})">
    {{-- Link uses what the customer saved there; the wrapper keeps it above the card fields if a theme reorders the form. --}}
    <div id="setup-link" class="ae-stripe-setup-link">
        <div id="express-checkout" class="ae-stripe-express" hidden inert wire:ignore>
            <div class="mt-4 flex items-center justify-between gap-3">
                <span>Use your Link wallet</span>
                {{-- Inline styles: a theme's Tailwind build may skip extension views. At 160px Stripe shows the Link mark alone. --}}
                <div id="express-checkout-element" class="shrink-0" style="width: 160px"></div>
            </div>
            <div class="mt-4 flex items-center gap-3 text-sm" style="opacity: 0.75" aria-hidden="true">
                <span style="flex: 1; border-top: 1px solid currentColor; opacity: 0.4"></span>or add a card<span style="flex: 1; border-top: 1px solid currentColor; opacity: 0.4"></span>
            </div>
        </div>
    </div>
    <div id="payment-element" class="ae-stripe-element mt-4" inert wire:ignore></div>
    <div id="error-message" role="alert" class="ae-stripe-error text-red-600 dark:text-red-400"></div>
    @if($autoPay)
    <div class="ae-stripe-replacement mt-4">
        @include('gateways.ae-stripe::auto-pay-line', ['consent' => $autoPay])
        <p class="mt-2 text-sm">{{ __('We’ll remove your old card.') }}</p>
    </div>
    @endif
    <button id="submit" disabled
        class="ae-stripe-submit mt-4 bg-secondary-500 text-white hover:bg-secondary py-2 px-4 rounded-md w-full bg-gradient-to-tr from-secondary via-50% via-20% via-secondary to-[#5573FD80] duration-300">
        @if($autoPay) Replace @else Save card @endif
    </button>
</form>
@script
<script>
// Livewire runs this registration once. Alpine owns each teleported form's lifetime.
{!! file_get_contents(\Paymenter\Extensions\Gateways\AeStripe\AeStripe::FORM_SCRIPT) !!}
Alpine.data('aeStripeSetup', (config) => {
    let disposed = false;
    let cleanup = () => {};
    return {
        init() {
            const form = this.$el;
            const expressContainer = form.querySelector('#express-checkout');
            const controller = new AbortController();
            // Both choices open together once Stripe is ready, and lock together while one saves.
            const controls = stripeFormControls(form, {inertUntilReady: true, isDisposed: () => disposed,
                onRetry: () => attempts.start(), scrollToMessage: true, busyLabel: 'Saving...'});
            const {showMessage, clearMessage, setLoading} = controls;
            // Block native submits even while Stripe.js is loading.
            form.addEventListener('submit', (event) => event.preventDefault(), {signal: controller.signal});
            const attempts = stripeAttempts(form, controls, {
                isDisposed: () => disposed,
                // The Link row belongs to the attempt; the next one shows it after its own Link reports.
                onRelease() { if (!disposed) expressContainer.hidden = true; },
                open({signal, current}) {
                    const stripe = Stripe(config.publishableKey);
                    // The server confirms the card (confirmSetup), so the page never holds the setup's client secret.
                    const created = createStripeElements(stripe, {mode: 'setup', currency: config.currency, setupFutureUsage: 'off_session',
                        paymentMethodTypes: ['card', 'link'], paymentMethodCreation: 'manual', appearance: stripeAppearance(form)}, {
                        linkDisplay: config.linkDisplay, name: config.name, email: config.email, businessName: config.businessName, ownTerms: true,
                        onLinkAvailability: current(available => { if (!disposed) expressContainer.hidden = !available; }),
                    });
                    const {elements, paymentElement, expressCheckout} = created;
                    paymentElement.on('change', current(() => { if (!controls.loading) clearMessage(); }));
                    form.addEventListener('submit', (event) => {
                        event.preventDefault();
                        confirmSetup();
                    }, {signal});
                    expressCheckout?.on('confirm', event => confirmSetup(event));
                    async function confirmSetup(expressEvent = null) {
                        if (disposed || signal.aborted || controls.loading || !controls.ready) {
                            expressEvent?.paymentFailed({reason: 'fail'});
                            return;
                        }
                        function failSetup(value) {
                            showMessage(value);
                            expressEvent?.paymentFailed({reason: 'fail'});
                        }
                        clearMessage();
                        setLoading(true);
                        let leaving = false;
                        try {
                            // An unfinished card shows its field errors from Stripe.js, before any agreement is recorded.
                            const submitted = await elements.submit();
                            if (submitted.error) throw submitted.error;
                            const token = await stripe.createConfirmationToken({elements});
                            if (token.error) throw token.error;
                            const response = await fetch(config.confirmUrl, {
                                method: 'POST', signal,
                                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': config.csrf},
                                // The card button and Link both accept the terms shown for this setup.
                                body: JSON.stringify({intent: config.intent, confirmation_token: token.confirmationToken.id,
                                    consent: true, version: config.consentVersion,
                                    ...(config.replaces ? {replaces: config.replaces, auto_pay_version: config.autoPayVersion} : {})}),
                            });
                            const result = await response.json().catch(() => ({}));
                            if (disposed) return;
                            if (result.redirect) {
                                leaving = true;
                                window.location.assign(result.redirect);
                                return;
                            }
                            if (!response.ok) {
                                failSetup(result.message || 'Could not save your payment method. Try again.');
                                return;
                            }
                            if (result.status === 'requires_action') {
                                const {error} = await stripe.handleNextAction({clientSecret: result.client_secret});
                                if (error) throw error;
                            }
                            // The Add card return saves the card and shows the result on the payment methods page.
                            const destination = new URL(config.returnUrl, window.location.href);
                            destination.searchParams.set('setup_intent', config.intent);
                            leaving = true;
                            window.location.assign(destination.toString());
                        } catch (error) {
                            if (disposed) return;
                            // Stripe.js already shows a validation error beside its field.
                            if (error?.type === 'validation_error') {
                                expressEvent?.paymentFailed({reason: 'fail'});
                                return;
                            }
                            failSetup(['card_error', 'validation_error'].includes(error?.type) && error.message
                                ? error.message : 'Could not save your payment method. Try again.');
                        } finally {
                            if (!leaving) setLoading(false);
                        }
                    }
                    return created;
                },
            });
            cleanup = () => {
                controller.abort();
                attempts.release();
            };
            return attempts.start();
        },
        destroy() {
            disposed = true;
            cleanup();
        },
    };
});
</script>
@endscript
