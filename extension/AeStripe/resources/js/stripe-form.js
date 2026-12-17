// The Stripe.js loader, alert, loading state, Elements and theme that Pay and Add card share; each view keeps its own
// confirmation flow. Each view prints this file inside its Livewire script, so these functions stay local to that
// script, and passes its Blade values to them as arguments.

// The load state lives on window, so every form and every reopen on the page shares one request.
function loadStripe() {
    if (window.Stripe) return Promise.resolve();
    const state = window.aeStripeLoader ??= {pending: null, timedOut: new WeakSet()};
    if (!state.pending) {
        state.pending = new Promise((resolve, reject) => {
            let existingScript = document.querySelector('script[src^="https://js.stripe.com/v3"]');
            if (existingScript && state.timedOut.has(existingScript)) existingScript = null;
            const script = existingScript || document.createElement('script');
            const cleanup = () => {
                clearTimeout(timeout);
                script.removeEventListener('load', loaded);
                script.removeEventListener('error', failed);
                if (!existingScript) {
                    script.onload = null;
                    script.onerror = null;
                }
            };
            const loaded = () => {
                if (window.Stripe) {
                    cleanup();
                    return resolve();
                }
                failed();
            };
            const failed = () => {
                cleanup();
                state.pending = null;
                if (existingScript && !window.Stripe) state.timedOut.add(existingScript);
                if (!existingScript) script.remove();
                reject(new Error('Could not load Stripe.js.'));
            };
            // An existing tag may have finished before these listeners were added.
            // Give fresh requests more time, but allow retry if neither event fires.
            const timeout = setTimeout(() => {
                failed();
            }, existingScript ? 5000 : 30000);
            if (existingScript) {
                script.addEventListener('load', loaded, {once: true});
                script.addEventListener('error', failed, {once: true});
            } else {
                script.src = 'https://js.stripe.com/v3/';
                script.async = true;
                script.onload = loaded;
                script.onerror = () => { failed(); };
                document.body.appendChild(script);
            }
        });
    }
    return state.pending;
}
// Pay and Save card stay off until the Payment Element is ready, and lock while one confirms.
// The alert stays mounted so screen readers announce new text; an error stays until the
// customer edits the form or submits again. A load error stays until Try again, because
// editing cannot fix it. Options cover what only one form needs:
// locked keeps the form and its error in place after a decline that needs a refresh,
// inertUntilReady keeps the fields closed until Stripe is ready, and onRetry runs Try again.
function stripeFormControls(form, {onRetry, onLoading = () => {}, locked = () => false, isDisposed = () => false,
    inertUntilReady = false, scrollToMessage = false, busyLabel = 'Processing...'} = {}) {
    const submit = form.querySelector('#submit');
    const submitLabel = submit?.textContent;
    const express = form.querySelector('#express-checkout');
    const alert = form.querySelector('#error-message');
    const fields = ['#payment-element', '#express-checkout'].map(selector => form.querySelector(selector)).filter(Boolean);
    const controls = {ready: false, loading: false};
    controls.showMessage = (text, retry = null) => {
        if (isDisposed() || !alert) return;
        const message = document.createElement('p');
        message.className = 'mb-2';
        message.textContent = text;
        alert.replaceChildren(message);
        if (retry) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'mb-2 underline';
            button.textContent = 'Try again';
            button.addEventListener('click', () => {
                alert.replaceChildren();
                retry();
            }, {once: true});
            alert.append(button);
        }
        if (scrollToMessage) alert.scrollIntoView({block: 'nearest', behavior: 'instant'});
    };
    controls.clearMessage = () => {
        if (isDisposed() || locked() || !controls.ready) return;
        alert?.replaceChildren();
    };
    controls.setLoading = (isLoading) => {
        controls.loading = isLoading;
        if (isDisposed()) return;
        const closed = isLoading || locked() || (inertUntilReady && !controls.ready);
        for (const field of fields) field.inert = closed;
        // While one confirms, the button stays in place and says so, Link is dimmed, and the page can lock its own
        // close button from the ae-stripe:busy event.
        if (submit) {
            submit.disabled = isLoading || locked() || !controls.ready;
            // A form can change its label (Pay and turn on Auto Pay) through data-label.
            submit.textContent = isLoading ? busyLabel : (submit.dataset.label || submitLabel);
            submit.setAttribute('aria-busy', isLoading ? 'true' : 'false');
        }
        if (express) express.style.opacity = isLoading ? '0.5' : '';
        form.dispatchEvent(new CustomEvent('ae-stripe:busy', {bubbles: true, detail: {busy: isLoading}}));
        onLoading(isLoading);
    };
    // Stripe.js or the Payment Element failed to load. The form stays off and Try again loads it again.
    controls.initializationError = () => {
        controls.ready = false;
        controls.setLoading(false);
        controls.showMessage('Could not load the payment form. Check your connection and try again.', onRetry);
    };
    return controls;
}
// Each load of the card form is one attempt, and Try again or closing the form releases it. An attempt owns its
// Elements and theme listener. open(attempt) creates its Elements and adds the form's own handlers: they take
// attempt.signal, and wrap Stripe events in attempt.current, so a released attempt's late events cannot change the
// next one. onRelease resets what belonged to the attempt.
function stripeAttempts(form, controls, {open, onRelease = () => {}, isDisposed = () => false}) {
    let release = () => {};
    async function start() {
        release();
        const controller = new AbortController();
        const signal = controller.signal;
        const current = handler => (...args) => { if (!signal.aborted) return handler(...args); };
        let created = null;
        let stopThemeSync = () => {};
        release = () => {
            controller.abort();
            stopThemeSync();
            created?.paymentElement.destroy();
            created?.expressCheckout?.destroy();
            created = null;
            stopThemeSync = () => {};
            onRelease();
        };
        try {
            await loadStripe();
            if (isDisposed() || signal.aborted || !form.isConnected) return;
            created = open({signal, current});
            stopThemeSync = syncStripeTheme(form, created.elements);
            created.paymentElement.on('ready', current(() => { controls.ready = true; controls.setLoading(false); }));
            created.paymentElement.on('loaderror', current(controls.initializationError));
            created.paymentElement.mount(form.querySelector('#payment-element'));
            created.mountExpress(form.querySelector('#express-checkout-element'));
        } catch (error) {
            release();
            controls.initializationError();
        }
    }
    return {start, release: () => release()};
}

// A form with its own saving consent passes ownTerms, so Stripe's card terms do not repeat it.
// linkInCard: false keeps Link out of the card fields, where Stripe adds its own save box, and offers it as the
// separate Link button instead.
function createStripeElements(stripe, options, {linkDisplay, name, email, businessName, allowExpress = true, ownTerms = false, linkInCard = true, onLinkAvailability}) {
    // Without a name, Stripe shows the Stripe account's name to the customer.
    const business = businessName ? {business: {name: businessName}} : {};
    // With card as the only tab, Stripe shows the card fields alone, without a tab or panel around them.
    const paymentOptions = {
        layout: 'tabs',
        defaultValues: {billingDetails: {name}},
        ...business,
    };
    if (ownTerms) paymentOptions.terms = {card: 'never'};
    const expressLink = allowExpress && (linkDisplay === 'above_card' || !linkInCard);
    // Keep returning Link users in the separate Link button, leaving the card fields visible.
    if (expressLink || !linkInCard) paymentOptions.wallets = {link: 'never'};
    if (linkDisplay === 'stripe_default' && linkInCard) paymentOptions.defaultValues.billingDetails.email = email;
    const elements = stripe.elements(options);
    const paymentElement = elements.create('payment', paymentOptions);
    let expressCheckout = null;
    if (expressLink) {
        try {
            expressCheckout = elements.create('expressCheckout', {
                paymentMethods: {link: 'auto', applePay: 'never', googlePay: 'never',
                    amazonPay: 'never', paypal: 'never', klarna: 'never'},
                // The smallest height; a narrow container shows the Link mark alone, so it stays quieter than the form's button.
                buttonHeight: 40,
                ...business,
            });
        } catch (error) {
            // Let the caller initialize its form state before notifying it.
            queueMicrotask(() => onLinkAvailability(false));
        }
    }
    function updateAvailability(methods) {
        // ready uses booleans; availablepaymentmethodschange uses {available: boolean}.
        onLinkAvailability(methods?.link === true || methods?.link?.available === true);
    }
    expressCheckout?.on('ready', ({availablePaymentMethods}) => updateAvailability(availablePaymentMethods));
    expressCheckout?.on('availablepaymentmethodschange', ({paymentMethods}) => updateAvailability(paymentMethods));
    expressCheckout?.on('loaderror', () => onLinkAvailability(false));
    // Mount the card form first. A failed Link mount only hides its row.
    function mountExpress(target) {
        if (!expressCheckout) return;
        try {
            expressCheckout.mount(target);
        } catch (error) {
            queueMicrotask(() => onLinkAvailability(false));
        }
    }
    return {elements, paymentElement, expressCheckout, mountExpress};
}

// Stripe cannot inherit page styles: use 'night' or 'stripe' to match the page.
// An explicit data-theme or .dark/.light class wins; class-based themes drop .dark
// for light mode, so then the painted background decides, then the OS preference.
function stripeTheme(form, pixel) {
    const marked = form.closest('[data-theme="dark"], [data-theme="light"], .dark, .light');
    if (marked) return marked.matches('[data-theme="dark"], .dark') ? 'night' : 'stripe';
    for (let node = form; node; node = node.parentElement) {
        pixel.clearRect(0, 0, 1, 1);
        pixel.fillStyle = 'transparent';
        pixel.fillStyle = getComputedStyle(node).backgroundColor;
        pixel.fillRect(0, 0, 1, 1);
        const [r, g, b, a] = pixel.getImageData(0, 0, 1, 1).data;
        if (a === 255) return 0.299 * r + 0.587 * g + 0.114 * b < 128 ? 'night' : 'stripe';
    }
    return matchMedia('(prefers-color-scheme: dark)').matches ? 'night' : 'stripe';
}

// A theme can match the card fields to its own controls with these properties on or above the form:
// --ae-stripe-primary, -text, -muted, -input (field background), -border, -danger and -radius.
// Each one left unset keeps Stripe's own value.
// A theme selects the form's parts by their ae-stripe-* classes, never by id: the ids belong to these scripts.
function stripeAppearance(form) {
    const pixel = document.createElement('canvas').getContext('2d', {willReadFrequently: true});
    const style = getComputedStyle(form);
    const read = name => style.getPropertyValue('--ae-stripe-' + name).trim();
    // Stripe takes plain colours, so the canvas resolves any CSS colour; an invalid value is skipped.
    const color = name => {
        const value = read(name);
        if (!value) return null;
        pixel.fillStyle = 'rgb(1, 2, 3)';
        const unset = pixel.fillStyle;
        pixel.fillStyle = value;
        return pixel.fillStyle === unset ? null : pixel.fillStyle;
    };
    const primary = color('primary'), text = color('text'), muted = color('muted'), input = color('input');
    const border = color('border'), danger = color('danger'), radius = read('radius');
    const variables = Object.fromEntries(Object.entries({
        colorPrimary: primary, colorText: text, colorTextSecondary: muted, colorTextPlaceholder: muted,
        colorBackground: input, colorDanger: danger, borderRadius: radius || null,
    }).filter(([, value]) => value));
    const rules = {};
    if (border) rules['.Input'] = {border: '1px solid ' + border, boxShadow: 'none'};
    if (border && primary) rules['.Input:focus'] = {borderColor: primary, boxShadow: '0 0 0 1px ' + primary};
    const appearance = {theme: stripeTheme(form, pixel)};
    if (Object.keys(variables).length) appearance.variables = variables;
    if (Object.keys(rules).length) appearance.rules = rules;
    return appearance;
}

// Follow later page theme changes; returns a cleanup for when the element is destroyed.
function syncStripeTheme(form, elements) {
    let current = JSON.stringify(stripeAppearance(form));
    const update = () => {
        const appearance = stripeAppearance(form);
        if (JSON.stringify(appearance) === current) return;
        current = JSON.stringify(appearance);
        elements.update({appearance});
    };
    const observer = new MutationObserver(update);
    const scheme = matchMedia('(prefers-color-scheme: dark)');
    for (let node = form; node; node = node.parentElement) {
        observer.observe(node, {attributes: true, attributeFilter: ['class', 'data-theme', 'style']});
    }
    scheme.addEventListener('change', update);
    return () => {
        observer.disconnect();
        scheme.removeEventListener('change', update);
    };
}
