<form id="payment-form" class="ae-stripe-form mt-2">
    <div id="error-message" role="alert" class="ae-stripe-error text-red-600 dark:text-red-400"></div>
    <div id="payment-element" class="ae-stripe-element">

    </div>
    {{-- One box always, so the form's script has one path. A one-time-only account gets it hidden and unticked. --}}
    <label class="mt-4 flex items-center gap-2" @unless($saveOffered ?? true) hidden @endunless>
        <input type="checkbox" id="save-card" class="ae-stripe-save-card" @checked($resuming && ($intent->metadata->ae_stripe_consent ?? null) === '1') disabled />
        {{ __('Save this card') }}
    </label>
    {{-- Offered only while Auto Pay is off. Its line is the consent, so it shows before the tick and never moves. --}}
    @if($autoPay)
    <div id="auto-pay-choice" class="ae-stripe-auto-pay-choice mt-2">
        <label class="flex items-center gap-2">
            <input type="checkbox" id="auto-pay" class="ae-stripe-auto-pay" aria-describedby="auto-pay-terms" @checked($resuming && ($intent->metadata->ae_stripe_auto_pay ?? '') !== '') disabled />
            {{ $autoPay['label'] }}
        </label>
        {{-- An inline indent lines the line up under the label in themes built without a padding class for it. --}}
        @include('gateways.ae-stripe::auto-pay-line', ['consent' => $autoPay, 'id' => 'auto-pay-terms', 'class' => 'ae-stripe-auto-pay-terms mt-1 block text-sm', 'style' => 'padding-inline-start: 1.5rem'])
    </div>
    @endif
    {{-- The button names the commitment: with Auto Pay ticked it says so. --}}
    <button id="submit" disabled
        data-pay-label="{{ __('Pay :amount', ['amount' => $paymentAmount]) }}"
        data-auto-pay-label="{{ __('Pay :amount and turn on Auto Pay', ['amount' => $paymentAmount]) }}"
        class="ae-stripe-submit mt-4 bg-secondary-500 text-white hover:bg-secondary py-2 px-4 rounded-md w-full bg-gradient-to-tr from-secondary via-50% via-20% via-secondary to-[#5573FD80] duration-300">
        {{ __('Pay :amount', ['amount' => $paymentAmount]) }}
    </button>
    <button id="refresh-payment" type="button" hidden class="mt-4 underline w-full">
        {{ __('Refresh payment form') }}
    </button>
    {{-- Link is offered below Pay, small enough that Pay stays the main button. --}}
    <div id="express-checkout" class="ae-stripe-express" hidden>
        <div class="mt-4 flex items-center justify-between gap-3">
            <span class="text-sm">Or pay with Link</span>
            {{-- An inline width: a theme built before this release has no w-40 class. At 160px Stripe shows the Link mark alone. --}}
            <div id="express-checkout-element" class="shrink-0" style="width: 160px"></div>
        </div>
    </div>
</form>
@script
<script>
    @include('gateways.ae-stripe::stripe-theme')
    @include('gateways.ae-stripe::stripe-elements')
    @include('gateways.ae-stripe::stripe-form')
async function initializePaymentForm() {
    // Livewire effects run before Alpine teleports the modal into body.
    const paymentForm = await new Promise((resolve) => {
        const deadline = performance.now() + 5000;
        function findForm() {
            const form = document.getElementById('payment-form');
            if (form) return resolve(form);
            if (performance.now() >= deadline) return resolve(null);
            requestAnimationFrame(findForm);
        }
        findForm();
    });
    if (!paymentForm) {
        console.error('AeStripe: payment form did not appear within 5 seconds.');
        return;
    }
    const form = paymentForm;
    form.addEventListener('submit', (event) => event.preventDefault());
    const resuming = @js($resuming);
    const savedConsent = @js(($intent->metadata->ae_stripe_consent ?? null) === '1');
    const savedAutoPay = @js(($intent->metadata->ae_stripe_auto_pay ?? '') !== '');
    let intentId = @js($intent?->id);
    const savedNoticeToken = Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
    let canSave = resuming && savedConsent;
    let linkAvailable = false;
    let refreshRequired = false;
    let complete = false;
    // A declined resumed payment keeps the form and its error until the customer refreshes.
    const controls = stripeFormControls(form, {
        scrollToMessage: true, locked: () => refreshRequired, onLoading: updateSaveCard, onRetry: start,
    });
    const {showMessage, clearMessage, setLoading, initializationError} = controls;
    const refreshPayment = document.getElementById('refresh-payment');
    refreshPayment.addEventListener('click', () => window.location.reload());
    const saveCard = document.getElementById('save-card');
    // Present only while the account has Auto Pay off.
    const autoPay = form.querySelector('#auto-pay');
    const submitButton = form.querySelector('#submit');
    // A reference, so releasing after the modal closes still works.
    const expressRow = form.querySelector('#express-checkout');
    function updateSubmitLabel() {
        submitButton.dataset.label = autoPay?.checked ? submitButton.dataset.autoPayLabel : submitButton.dataset.payLabel;
        if (!controls.loading) submitButton.textContent = submitButton.dataset.label;
    }
    function updateSaveCard() {
        const closed = resuming || controls.loading || !(canSave || linkAvailable);
        saveCard.disabled = closed;
        if (autoPay) autoPay.disabled = closed;
        if (!(canSave || linkAvailable)) {
            saveCard.checked = false;
            if (autoPay) autoPay.checked = false;
        }
        updateSubmitLabel();
    }
    function updateLinkAvailability(available) {
        linkAvailable = available;
        expressRow.hidden = !linkAvailable;
        updateSaveCard();
    }
    // Auto Pay charges a saved card, so ticking it ticks Save, and unticking Save unticks it. Neither box locks the other.
    saveCard.addEventListener('change', () => {
        if (!saveCard.checked && autoPay) autoPay.checked = false;
        updateSubmitLabel();
        clearMessage();
    });
    autoPay?.addEventListener('change', () => {
        if (autoPay.checked) saveCard.checked = true;
        updateSubmitLabel();
        clearMessage();
    });
    let release = () => {};
    $wire.on('invoice.payment.cancelled', () => release());

    // Try again releases the failed attempt and starts a new one.
    async function start() {
        release();
        const attempt = new AbortController();
        let paymentElement = null;
        let expressCheckout = null;
        let stopThemeSync = () => {};
        release = () => {
            attempt.abort();
            stopThemeSync();
            paymentElement?.destroy();
            expressCheckout?.destroy();
            paymentElement = null;
            expressCheckout = null;
            stopThemeSync = () => {};
            // Link and the card choice belong to this attempt; the next one starts without them.
            canSave = resuming && savedConsent;
            updateLinkAvailability(false);
        };
        const current = forAttempt(attempt.signal);
        try {
            await loadStripe();
            if (attempt.signal.aborted || !form.isConnected) return;

            var stripe = Stripe(
                @js($stripePublishableKey)
            );

            const options = {
                mode: 'payment',
                amount: @js($quote->amount),
                currency: @js($quote->currency),
                // Card and Link only: the methods Auto Pay and saved payments can charge later.
                paymentMethodTypes: ['card', 'link'],
                paymentMethodCreation: 'manual',
                appearance: stripeAppearance(form),
            };

            const customerSessionSecret = @js($customerSessionSecret);
            if (customerSessionSecret) options.customerSessionClientSecret = customerSessionSecret;

            // The server still checks the invoice balance before confirming.
            const created = createStripeElements(stripe, options, {
                linkDisplay: @js($linkDisplay),
                // Saving is this form's own box, so Link's own save box stays out of the card fields.
                linkInCard: false,
                name: {{ \Illuminate\Support\Js::from(auth()->user()->name) }},
                email: {{ \Illuminate\Support\Js::from(auth()->user()->email) }},
                businessName: @js($businessName),
                allowExpress: !resuming,
                onLinkAvailability: current(updateLinkAvailability),
            });
            const {elements, mountExpress} = created;
            paymentElement = created.paymentElement;
            expressCheckout = created.expressCheckout;
            let finishOptionsUpdate = null;
            elements.on('update-end', () => finishOptionsUpdate?.());
            function handleDeclinedPayment() {
                // Keep the entered card in Elements; the next submit creates a fresh confirmation token.
                // The theme can show the new failed row without reloading the open dialog.
                form.dispatchEvent(new CustomEvent('ae-stripe:payment-failed', {bubbles: true}));
                refreshPayment.hidden = false;
                if (resuming) {
                    paymentElement.clear();
                    complete = false;
                    refreshRequired = true;
                }
            }
            // https://docs.stripe.com/js/element/events/on_change?type=paymentElement
            paymentElement.on('change', current((event) => {
                // Clearing a declined resumed payment also reports an empty form.
                if (!controls.loading && event.empty !== true) clearMessage();
                complete = event.complete === true;
                canSave = resuming ? savedConsent : ['card', 'link'].includes(event.value?.type);
                updateSaveCard();
            }));

            stopThemeSync = syncStripeTheme(form, elements);

            form.addEventListener('submit', (event) => {
                event.preventDefault();
                confirmPayment();
            }, {signal: attempt.signal});
            expressCheckout?.on('confirm', (event) => confirmPayment(event));

            async function confirmPayment(expressEvent = null) {
                if (attempt.signal.aborted || !controls.ready || controls.loading || refreshRequired) {
                    expressEvent?.paymentFailed({reason: 'fail'});
                    return;
                }
                // Link uses the same explicit opt-in, even when another method is selected below it.
                const save = resuming ? savedConsent : (expressEvent !== null || canSave) && saveCard.checked;
                // Auto Pay turns on only after this payment succeeds, with the card it saves.
                const turnOnAutoPay = resuming ? savedAutoPay : save && autoPay?.checked === true;
                function failPayment(message) {
                    showMessage(message);
                    expressEvent?.paymentFailed({reason: 'fail'});
                }
                clearMessage();
                setLoading(true);

                try {
                    // An unfinished card shows its field errors from Stripe.js, with no server request and no second
                    // copy of the first error under the form.
                    if (!resuming && !expressEvent && !complete) {
                        const checked = await elements.submit();
                        if (checked.error?.type === 'validation_error') return;
                        if (checked.error) throw checked.error;
                    }
                    let token = null;
                    let authFailed = false;
                    if (!resuming) {
                        // Deferred Elements and confirmation must agree on the customer's saving choice.
                        // Current releases return a Promise; older releases signal update-end.
                        await new Promise((resolve, reject) => {
                            const finish = (error = null) => {
                                if (finishOptionsUpdate !== finish) return;
                                finishOptionsUpdate = null;
                                clearTimeout(timer);
                                error ? reject(error) : resolve();
                            };
                            const timer = setTimeout(() => finish(new Error('Payment options did not update.')), 5000);
                            finishOptionsUpdate = finish;
                            try {
                                const updating = elements.update({paymentMethodOptions: {
                                    card: {setup_future_usage: save ? 'off_session' : 'none'},
                                    link: {setup_future_usage: save ? 'off_session' : 'none'},
                                }});
                                if (typeof updating?.then === 'function') {
                                    updating.then(() => finish(), error => finish(error || new Error('Payment options did not update.')));
                                }
                            } catch (error) { finish(error); }
                        });
                        const submitted = await elements.submit();
                        if (submitted.error) throw submitted.error;
                        const created = await stripe.createConfirmationToken({elements});
                        if (created.error) throw created.error;
                        token = created.confirmationToken.id;
                    }
                    // The first confirmation checks the balance. Automatic 3DS completes at that amount;
                    // the next server call reads its result. Native manual payments may need reconfirmation.
                    for (let step = 0; step < 3; step++) {
                        const response = await fetch(@js(route('extensions.gateways.ae-stripe.confirm')), {
                            method: 'POST',
                            headers: {'Content-Type': 'application/json', 'Accept': 'application/json',
                                'X-CSRF-TOKEN': @js(csrf_token())},
                            body: JSON.stringify({invoice: @js($invoice->id), ...(token
                                ? {confirmation_token: token, currency: @js($quote->currency)} : {intent: intentId}),
                                amount: @js($quote->amount), save, auto_pay: turnOnAutoPay, saved_notice: savedNoticeToken,
                                ...(turnOnAutoPay ? {auto_pay_version: @js($autoPay['version'] ?? null)} : {})}),
                        });
                        const result = await response.json();
                        if (result.intent) intentId = result.intent;
                        if (!response.ok) {
                            // A resumed payment needs a fresh checkout before it can accept a new card.
                            // After a failed bank check the reason is that check, even when Stripe no longer reports it.
                            if (result.declined) handleDeclinedPayment();
                            failPayment(refreshRequired ? 'This payment was declined. Refresh the payment form to try another card.'
                                : authFailed && result.declined ? 'Your bank did not confirm this payment. You were not charged. Try again or use a different card.'
                                : result.message || 'Could not confirm your payment. Refresh the invoice for its status.');
                            return;
                        }
                        if (result.status === 'requires_action') {
                            // A bank check that failed or was cancelled still asks the server, which records the
                            // refusal and answers with the reason. One that did not finish is not opened again.
                            if (authFailed) {
                                failPayment('Your bank did not confirm this payment. You were not charged. Try again or use a different card.');
                                return;
                            }
                            const next = await stripe.handleNextAction({clientSecret: result.client_secret});
                            authFailed = Boolean(next.error);
                            token = null;
                            continue;
                        }
                        if (['succeeded', 'processing', 'requires_capture'].includes(result.status)) {
                            const destination = new URL(@js(route('invoices.show', $invoice)), window.location.href);
                            destination.searchParams.set('checkPayment', 'true');
                            if (result.saved_notice) destination.searchParams.set('saved_notice', result.saved_notice);
                            window.location.assign(destination.toString());
                            return;
                        }
                        handleDeclinedPayment();
                        failPayment(refreshRequired ? 'This payment was declined. Refresh the payment form to try another card.'
                            : 'This payment was declined. Try a different card or payment method.');
                        return;
                    }
                    failPayment('Payment still needs authentication. Refresh the invoice to continue.');
                } catch (error) {
                    if (resuming && error?.type === 'card_error') handleDeclinedPayment();
                    // Stripe.js already shows a validation error beside its field.
                    if (error?.type === 'validation_error') {
                        expressEvent?.paymentFailed({reason: 'fail'});
                        return;
                    }
                    failPayment(refreshRequired ? 'This payment was declined. Refresh the payment form to try another card.'
                        : ['card_error', 'validation_error'].includes(error?.type) && error.message
                        ? error.message : 'Could not check the payment. Refresh the invoice for its status.');
                } finally {
                    setLoading(false);
                }
            }

            paymentElement.on('ready', current(() => { controls.ready = true; setLoading(false); }));
            paymentElement.on('loaderror', current(initializationError));
            paymentElement.mount('#payment-element');
            mountExpress('#express-checkout-element');
        } catch (error) {
            release();
            initializationError();
        }
    }
    return start();
}
initializePaymentForm();
</script>
@endscript
