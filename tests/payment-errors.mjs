// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Exercise the production submit handlers with offline browser/Stripe boundaries.
import './entered.mjs';
import assert from 'node:assert/strict';
import { readFileSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const views = new URL('../extension/AeStripe/resources/views/', import.meta.url);
// The views print the shipped form script; the fixture prints the same file.
const formScript = readFileSync(new URL('../js/stripe-form.js', views), 'utf8');
function render(name, linkDisplay = 'above_card', businessName = 'Fixture Hosting', resuming = false, savedConsent = false, amount = 2000, destination = 'https://example.com/return',
    {autoPay = false, savedAutoPay = false} = {}) {
    let source = readFileSync(new URL(`${name}.blade.php`, views), 'utf8')
        .replace(/\{\{--[\s\S]*?--\}\}/g, '')
        // The Auto Pay box is drawn only while Auto Pay is off for the account.
        .replace(/@if\(\$autoPay\)([\s\S]*?)@endif/, (_, box) => autoPay ? box : '')
        .replace(/ @unless\(\$saveOffered \?\? true\) hidden @endunless/, '')
        .replace(/@include\('gateways\.ae-stripe::auto-pay-line'[^\n]*\)/, '<span id="auto-pay-terms">Fixture line</span>')
        .replace(/(id="auto-pay"[^\n]*?)@checked\([^\n]+? disabled/, (_, start) => start + (resuming && savedAutoPay ? 'checked disabled' : 'disabled'))
        .replace("@js(($intent->metadata->ae_stripe_auto_pay ?? '') !== '')", JSON.stringify(savedAutoPay))
        .replace('@js($saveConsentVersion)', "'off_session_v3'")
        .replace("@js($autoPay['version'] ?? null)", "'auto_pay_account_v3'")
        .replace('{!! file_get_contents(\\Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe::FORM_SCRIPT) !!}', () => formScript)
        .replace(/@if\(config\('settings.tos'\)\)[\s\S]*?@endif/g, '')
        .replace(/@js\(route\('([^']+)'\)\)/g, (_, route) => JSON.stringify('/' + route))
        .replace("@js(route('invoices.show', $invoice) . '?checkPayment=true')", "'/return'")
        .replace("@js(route('invoices.show', $invoice))", JSON.stringify(destination))
        .replace('@js(csrf_token())', "'fixture-csrf'")
        .replaceAll('@js($stripePublishableKey)', "'fixture-key'")
        .replace('@js($intent)', "'fixture-intent'").replace('@js($currency)', "'usd'")
        .replace('@js($intent?->id)', resuming ? "'fixture-intent'" : 'null')
        .replace('@js($invoice->id)', '12')
        .replace('@js($customerSessionSecret)', 'null')
        .replace('@js($linkDisplay)', JSON.stringify(linkDisplay))
        .replace('@js($businessName)', JSON.stringify(businessName))
        .replace('@js($resuming)', JSON.stringify(resuming))
        .replaceAll('@js($quote->amount)', JSON.stringify(amount)).replaceAll("@js($quote->currency)", "'usd'")
        .replace("@js(($intent->metadata->ae_stripe_consent ?? null) === '1')", JSON.stringify(savedConsent))
        .replace(/@checked\([^\n]+? disabled/, resuming && savedConsent ? 'checked disabled' : 'disabled')
        .replace(/\{\{[^\n]+?\}\}/g, "'Fixture'")
        .replaceAll('@script', '').replaceAll('@endscript', '');
    assert(!/@js|@checked|\{\{|@include/.test(source), 'Blade expressions are rendered');
    return source;
}
function paymentFields(body) {
    assert.match(body.saved_notice, /^[a-f0-9]{32}$/, 'Each checkout sends its opaque notice token');
    const {saved_notice, ...fields} = body;
    return fields;
}
// Offline Stripe.js and fetch boundaries; each Element records its options and handlers for the checks.
async function installStripe(page, expressThrows) {
    await page.evaluate(expressThrows => {
        window.expressThrows = expressThrows;
        window.failure = 'network';
        window.confirms = 0;
        window.clears = 0;
        window.elementCalls = [];
        window.elementHandlers = {};
        window.fetch = async () => {
            if (failure === 'network') throw new TypeError('Failed to fetch');
            if (failure === 'server-decline') return { ok: false, async json() { return {message: 'Server decline wording.', intent: 'fixture-intent', declined: true}; } };
            return { ok: failure !== 'consent', async json() { return {message: 'Could not record payment preferences. Refresh the invoice.', status: 'requires_action', client_secret: 'fixture-secret'}; } };
        };
        window.$wire = { on() {} };
        window.Alpine = { data: (_, factory) => { window.setupFactory = factory; } };
        window.Stripe = () => ({
            elements: (options) => { window.elementOptions = options; let updated; return window.elementsInstance = {
                on(name, fn) { if (name === 'update-end') updated = fn; }, update() { updated?.(); }, async submit() {
                if (failure === 'updates') return { error: { type: 'api_connection_error' } };
                return {};
            }, async fetchUpdates() {
                if (failure === 'updates') return { error: { type: 'api_connection_error', message: 'Raw update detail' } };
                return {};
            }, create(type, options) {
                elementCalls.push({type, options});
                if (type === 'expressCheckout' && expressThrows === 'create') throw new Error('Express Checkout is unsupported');
                if (type === 'payment') window.paymentElementOptions = options;
                const handlers = elementHandlers[type] = {};
                return { on: (name, fn) => { handlers[name] = fn; }, mount(selector) {
                    if (type === 'expressCheckout' && expressThrows === 'mount') throw new Error('Express Checkout cannot mount');
                    (typeof selector === 'string' ? document.querySelector(selector) : selector).textContent =
                        type === 'payment' ? 'Card form' : 'Pay with Link';
                    // No available methods also models Link being disabled on the account.
                    const ready = () => handlers.ready?.({availablePaymentMethods: expressThrows === 'unavailable' ? null : {link: true}});
                    // A held Element reports ready only when the check calls heldReady[type]().
                    if (window.holdReady?.includes(type)) (window.heldReady ??= {})[type] = ready;
                    else ready();
                }, clear() {
                    if (type !== 'payment') return;
                    clears++;
                    // Stripe reports the empty form after clear() returns and submission unlocks.
                    window.clearChange = new Promise(resolve => requestAnimationFrame(() => {
                        handlers.change?.({empty: true, complete: false, value: {type: 'card'}});
                        resolve();
                    }));
                }, destroy() {} };
            } }; },
            async createConfirmationToken({elements}) {
                window.tokenCalls?.push(elements === elementsInstance ? 'current' : 'replaced');
                if (elements !== elementsInstance) throw new Error('Token must use the mounted Elements instance');
                if (failure === 'confirmation') throw new TypeError('Failed to tokenize');
                if (failure === 'decline') return {error: {type: 'card_error', message: 'Your card was declined.'}};
                return {confirmationToken: {id: 'ctoken_fixture'}};
            },
            async handleNextAction(options) { if (window.onAction) await window.onAction(options); return confirm(); },
        });
        function confirm() {
            confirms++;
            if (failure === 'confirmation') throw new TypeError('NetworkError when attempting to fetch resource.');
            if (failure === 'action-success') return {};
            return { error: { type: 'card_error', message: 'Your card was declined.' } };
        }
    }, expressThrows);
}
// A saved card sends the browser to the Add card return. Its 204 keeps the page, so a check can read where it went.
async function recordReturns(page) {
    const returns = [];
    let arrived = () => {};
    await page.route('https://example.com/return**', route => { returns.push(route.request().url()); arrived(); return route.fulfill({status: 204}); });
    returns.next = () => new Promise(resolve => { arrived = resolve; });
    return returns;
}
const savedReturn = ['https://example.com/return?setup_intent=fixture-intent'];
const setupBody = {intent: 'fixture-intent', confirmation_token: 'ctoken_fixture', consent: true, version: 'off_session_v3'};
const browser = await chromium.launch({ headless: true });
let activePage;
try {
    const forms = process.argv.slice(2).length ? process.argv.slice(2) : ['pay', 'billing-agreement'];
    const cases = forms.flatMap(name => [
        [name, 'above_card', 'create'],
        [name, 'above_card', 'mount'],
        [name, 'above_card', 'unavailable'],
        ...['above_card', 'inside_card', 'stripe_default'].map(mode => [name, mode, false]),
        [name, 'above_card', false, null],
    ]);
    for (const [name, linkDisplay, expressThrows, businessName = 'Fixture Hosting'] of cases) {
        const page = activePage = await browser.newPage({viewport: {width: 390, height: 844}});
        await page.route('**/*', route => route.fulfill({ contentType: 'text/javascript', body: '' }));
        page.setDefaultTimeout(5000);
        await page.setContent('<html><body></body></html>');
        await installStripe(page, expressThrows);
        await page.setContent(render(name, linkDisplay, businessName));
        if (name === 'pay') {
            await page.waitForFunction(() => document.querySelector('#submit')?.disabled === false);
            assert.equal(await page.locator('script[src]').count(), 0, 'Stripe.js already on the page needs no second request');
            const options = await page.evaluate(() => elementOptions);
            assert.equal(options.mode, 'payment');
            assert.equal(options.amount, 2000);
            assert.equal(options.currency, 'usd');
            assert.equal(options.clientSecret, undefined);
            assert.deepEqual(options.paymentMethodTypes, ['card', 'link'], 'The pay form offers only card and Link');
            assert.equal(options.excludedPaymentMethodTypes, undefined);
            const calls = await page.evaluate(() => elementCalls);
            const payment = calls.find(call => call.type === 'payment').options;
            assert.equal(payment.defaultValues.billingDetails.email, undefined,
                `${linkDisplay}: Link stays out of the card fields, so no email is prefilled`);
            assert.equal(payment.layout, 'tabs');
            assert.equal(payment.terms, undefined, 'The pay form keeps Stripe card terms');
            assert.deepEqual(calls.filter(call => call.type === 'expressCheckout').map(call => call.options),
                [{paymentMethods: {link: 'auto', applePay: 'never', googlePay: 'never',
                    amazonPay: 'never', paypal: 'never', klarna: 'never'}, buttonHeight: 40, ...(businessName ? {business: {name: businessName}} : {})}],
                `${linkDisplay}: the pay form offers Link as its own button, outside Stripe's card fields and their save box`);
        } else {
            await page.evaluate(async ({linkDisplay, businessName}) => {
                window.component = setupFactory({ publishableKey: 'fixture-key', currency: 'usd', intent: 'fixture-intent', consentVersion: 'off_session_v3', confirmUrl: '/confirm', returnUrl: 'https://example.com/return', csrf: 'fixture-csrf', name: 'Fixture', email: 'Fixture', linkDisplay, businessName });
                component.$el = document.querySelector('form');
                await component.init();
            }, {linkDisplay, businessName});
            assert.equal(await page.locator('#submit').isEnabled(), true, 'Save card is ready once Stripe is');
            assert.equal(await page.locator('[role=alert]').textContent(), '', 'The form opens without an error');
            assert.equal(await page.locator('#setup-consent').count(), 0, 'There is no box to tick');
            assert.equal(await page.locator('#payment-element').evaluate(element => element.inert), false, 'Card fields are live at once');
            assert.equal(await page.locator('#express-checkout').evaluate(element => element.inert), false, 'Link is live at once');
            const options = await page.evaluate(() => elementOptions);
            assert.equal(options.clientSecret, undefined, 'The Add card page holds no setup client secret');
            assert.deepEqual([options.mode, options.currency, options.setupFutureUsage, options.paymentMethodTypes],
                ['setup', 'usd', 'off_session', ['card', 'link']], 'Setup Elements match the setup the server confirms');
            const calls = await page.evaluate(() => elementCalls);
            assert.equal(calls.find(call => call.type === 'payment').options.defaultValues.billingDetails.email,
                linkDisplay === 'stripe_default' ? 'Fixture' : undefined, `${linkDisplay}: setup only prefills email for Stripe default`);
            assert.equal(calls.find(call => call.type === 'payment').options.layout, 'tabs');
            assert.deepEqual(calls.find(call => call.type === 'payment').options.terms, {card: 'never'}, 'Setup shows its own consent only');
            assert.deepEqual(calls.filter(call => call.type === 'expressCheckout').map(call => call.options),
                linkDisplay === 'above_card' ? [{paymentMethods: {link: 'auto', applePay: 'never', googlePay: 'never',
                    amazonPay: 'never', paypal: 'never', klarna: 'never'}, buttonHeight: 40, ...(businessName ? {business: {name: businessName}} : {})}] : []);
        }
        if (expressThrows) {
            assert.equal(await page.locator('#payment-element').textContent(), 'Card form', `${name}: card form mounts when Express fails`);
            assert.equal(await page.locator('#express-checkout').isVisible(), false, `${name}: failed Express row stays hidden`);
            assert.equal(await page.locator('#submit').isEnabled(), true, `${name}: card submission remains available`);
        }
        assert.deepEqual(await page.evaluate(() => paymentElementOptions.business),
            businessName ? {name: businessName} : undefined, `${name}: the Payment Element names the site, or leaves it to Stripe`);
        assert.deepEqual(await page.evaluate(() => paymentElementOptions.wallets),
            linkDisplay === 'above_card' || name === 'pay' ? {link: 'never'} : undefined,
            `${name}: ${linkDisplay} keeps Link only in Express Checkout while other modes keep Stripe's defaults`);
        if (linkDisplay === 'above_card') {
            assert.equal(await page.locator('#payment-element').textContent(), 'Card form', `${name}: above-card always mounts the card form`);
        }
        if (name === 'pay') {
            // A tall Stripe form puts the alert above the viewport when Pay is clicked on mobile.
            await page.locator('#payment-element').evaluate(element => { element.style.minHeight = '900px'; });
        }
        const fallback = name === 'pay' ? 'Could not check the payment. Refresh the invoice for its status.' : 'Could not save your payment method. Try again.';
        for (const failure of ['network', 'confirmation', ...(name === 'pay' ? ['updates', 'server-decline'] : []), 'consent', 'decline']) {
            await page.evaluate(value => { window.failure = value; }, failure);
            const before = await page.evaluate(() => confirms);
            const clearsBefore = await page.evaluate(() => clears);
            await page.locator('#submit').click();
            const expected = failure === 'decline' ? 'Your card was declined.' : failure === 'server-decline' ? 'Server decline wording.' : failure === 'consent'
                ? 'Could not record payment preferences. Refresh the invoice.' : fallback; // Both forms show the server's sentence.
            await page.waitForFunction(() => document.querySelector('[role=alert]').textContent.length > 0);
            await page.evaluate(() => window.clearChange);
            assert.equal(await page.locator('[role=alert]').textContent(), expected, `${name}: ${failure}`);
            assert.equal(await page.locator('#submit').isEnabled(), true, `${name}: retry stays available after ${failure}`);
            // Errors retain the entered details so the customer can correct and resubmit them.
            assert.equal(await page.evaluate(() => clears) - clearsBefore, 0, `${name}: ${failure} retains the card form for retry`);
            if (failure === 'server-decline') {
                const alert = await page.locator('[role=alert]').boundingBox();
                assert(alert && alert.y >= 0 && alert.y + alert.height <= 844,
                    'The decline stays in view at 390px after submission');
                await page.evaluate(() => elementHandlers.payment.change({empty: true, complete: false, value: {type: 'card'}}));
                assert.equal(await page.locator('[role=alert]').textContent(), expected,
                    'Further empty form updates keep the decline visible');
                await page.evaluate(() => elementHandlers.payment.change({empty: false, complete: false, value: {type: 'card'}}));
                assert.equal(await page.locator('[role=alert]').textContent(), '',
                    'Entering another card clears the decline');
            }
            if (['network', 'consent', 'updates'].includes(failure)) assert.equal(await page.evaluate(() => confirms), before, 'Failed preparation cannot confirm');
        }
        if (name === 'billing-agreement' && linkDisplay === 'above_card' && !expressThrows) {
            assert.equal(await page.locator('#express-checkout').isVisible(), true);
            assert.equal(await page.evaluate(() => document.querySelector('#express-checkout').compareDocumentPosition(
                document.querySelector('#payment-element')) & Node.DOCUMENT_POSITION_FOLLOWING), 4, 'Link sits above the card fields');
            const returns = await recordReturns(page);
            await page.evaluate(() => {
                window.setupRequests = [];
                window.linkFailures = [];
                window.actions = [];
                window.onAction = options => { actions.push(options); };
                // The server asks for a bank check, and the bank declines the card there.
                window.failure = 'bank-decline';
                window.fetch = async (url, options) => {
                    setupRequests.push({url, method: options.method, csrf: options.headers['X-CSRF-TOKEN'], body: JSON.parse(options.body)});
                    return {ok: true, async json() { return {status: 'requires_action', client_secret: 'fixture-secret'}; }};
                };
            });
            const confirmLink = () => page.evaluate(() => elementHandlers.expressCheckout.confirm({paymentFailed: value => linkFailures.push(value)}));
            await confirmLink();
            assert.deepEqual(await page.evaluate(() => setupRequests), [{url: '/confirm', method: 'POST', csrf: 'fixture-csrf', body: setupBody}]);
            assert.deepEqual(await page.evaluate(() => actions), [{clientSecret: 'fixture-secret'}], 'The bank check opens with the secret the server returned');
            assert.equal(await page.locator('[role=alert]').textContent(), 'Your card was declined.');
            assert.deepEqual(await page.evaluate(() => linkFailures), [{reason: 'fail'}], 'Only the decline fails Link');
            for (const failure of ['network', 'consent', 'confirmation']) {
                await page.evaluate(value => {
                    window.failure = value;
                    window.fetch = async () => {
                        if (failure === 'network') throw new TypeError('Failed to fetch');
                        return {ok: failure !== 'consent', async json() { return {}; }};
                    };
                }, failure);
                const before = await page.evaluate(() => confirms);
                await confirmLink();
                assert.equal(await page.locator('[role=alert]').textContent(), failure === 'consent'
                    ? 'Could not save your payment method. Try again.' : fallback);
                assert.equal(await page.evaluate(() => confirms), before);
                assert.equal(await page.locator('#submit').isEnabled(), true, `Setup Link retries after ${failure}`);
            }
            await page.evaluate(() => elementHandlers.expressCheckout.loaderror?.({error: {message: 'Link failed to load'}}));
            assert.equal(await page.locator('#express-checkout').isVisible(), false, 'A Link load error hides the setup Express row');
            await page.evaluate(() => elementHandlers.expressCheckout.availablepaymentmethodschange({paymentMethods: {link: {available: false}}}));
            assert.equal(await page.locator('#express-checkout').isVisible(), false);
            assert.equal(await page.locator('#submit').isEnabled(), true, 'Setup card form works without Link');
            await page.evaluate(() => {
                window.failure = 'action-success';
                window.fetch = () => new Promise(resolve => { window.releaseConfirm = () => resolve({ok: true,
                    async json() { return {status: 'requires_action', client_secret: 'fixture-secret'}; }}); });
            });
            const beforeCard = await page.evaluate(() => confirms);
            await page.locator('#submit').click();
            await page.waitForFunction(() => typeof window.releaseConfirm === 'function');
            assert.equal(await page.locator('#submit').isEnabled(), false, 'Save card waits while the card saves');
            assert.equal(await page.locator('#express-checkout').evaluate(element => element.inert), true);
            await confirmLink();
            assert.deepEqual(await page.evaluate(() => linkFailures.at(-1)), {reason: 'fail'}, 'A Link choice during the save is refused');
            const sent = returns.next();
            await page.evaluate(() => releaseConfirm());
            await sent;
            assert.equal(await page.evaluate(() => confirms), beforeCard + 1, 'Only one setup confirms during an in-flight request');
            assert.deepEqual([...returns], savedReturn, 'A saved card goes to the Add card return once');
            assert.equal(await page.locator('[role=alert]').textContent(), '', 'Card setup still confirms after a Link load error');
            assert.equal(await page.locator('#submit').isEnabled(), false, 'Save card stays busy while the return loads');
        }
        if (name === 'pay') {
            if (linkDisplay === 'above_card' && !expressThrows) {
                assert.equal(await page.evaluate(() => typeof elementHandlers.expressCheckout.confirm), 'function',
                    'Link Express Checkout has a confirm handler');
                assert.equal(await page.locator('#express-checkout').isVisible(), true, 'Available Link appears below Pay');
                assert.equal(await page.evaluate(() => document.querySelector('#submit').compareDocumentPosition(
                    document.querySelector('#express-checkout')) & Node.DOCUMENT_POSITION_FOLLOWING), 4);
                await page.evaluate(() => {
                    window.failure = 'action-success';
                    window.linkRequests = [];
                    window.linkFailures = [];
                    window.fetch = async (url, options) => {
                        linkRequests.push({url, method: options.method, csrf: options.headers['X-CSRF-TOKEN'], body: JSON.parse(options.body)});
                        return {ok: false, async json() { return {message: 'The invoice balance changed. Refresh before paying.'}; }};
                    };
                    elementHandlers.payment.change({value: {type: 'sepa_debit'}});
                });
                await page.evaluate(() => elementHandlers.expressCheckout.loaderror?.({error: {message: 'Link failed to load'}}));
                assert.equal(await page.locator('#express-checkout').isVisible(), false, 'A Link load error hides the pay Express row');
                assert.equal(await page.locator('#save-card').isEnabled(), false, 'A failed Link cannot enable saving a bank method');
                await page.evaluate(() => elementHandlers.expressCheckout.availablepaymentmethodschange({paymentMethods: {link: {available: true}}}));
                await page.evaluate(() => elementHandlers.expressCheckout.availablepaymentmethodschange({paymentMethods: {link: {available: false}}}));
                assert.equal(await page.locator('#express-checkout').isVisible(), false, 'Unavailable Link hides the Express row');
                assert.equal(await page.locator('#save-card').isEnabled(), false, 'Unavailable Link cannot enable saving a bank method');
                await page.evaluate(() => elementHandlers.expressCheckout.availablepaymentmethodschange({paymentMethods: {link: {available: true}}}));
                for (const save of [false, true]) {
                    await page.locator('#save-card').setChecked(save);
                    await page.evaluate(async () => {
                        await elementHandlers.expressCheckout.confirm({expressPaymentType: 'link', paymentFailed: value => linkFailures.push(value)});
                    });
                    assert.equal(await page.locator('[role=alert]').textContent(), 'The invoice balance changed. Refresh before paying.');
                    assert.equal(await page.locator('#submit').isEnabled(), true, 'A refused Link payment permits retry');
                }
                await page.locator('#submit').click();
                await page.waitForFunction(() => linkRequests.length === 3);
                assert.deepEqual((await page.evaluate(() => linkRequests)).map(r => ({...r, body: paymentFields(r.body)})), [false, true, false].map(save => ({
                    url: '/extensions.gateways.ae-stripe.confirm', method: 'POST', csrf: 'fixture-csrf',
                    body: {invoice: 12, confirmation_token: 'ctoken_fixture', currency: 'usd', amount: 2000, save, auto_pay: false},
                })), 'Link uses the same deferred server confirm route and amount; a bank form cannot inherit Link saving');
                assert.deepEqual(await page.evaluate(() => linkFailures), [{reason: 'fail'}, {reason: 'fail'}],
                    'Server refusal also dismisses the Express payment UI');
                await page.evaluate(() => elementHandlers.expressCheckout.availablepaymentmethodschange({paymentMethods: null}));
                assert.equal(await page.locator('#express-checkout').isVisible(), false, 'Unsupported Link leaves the card form usable');
                assert.equal(await page.locator('#save-card').isEnabled(), false, 'A bank method alone cannot opt into card saving');
            }
            const requests = [], actions = [];
            await page.exposeFunction('onRequest', body => requests.push(body));
            await page.exposeFunction('onAction', options => actions.push(options));
            await page.route('https://example.com/return**', route => route.fulfill({contentType: 'text/html', body: 'Returned'}));
            await page.evaluate(() => {
                const base = document.createElement('base'); base.href = 'https://example.com/'; document.head.append(base);
                window.failure = 'action-success';
                let calls = 0;
                window.fetch = async (_, options) => {
                    await onRequest(JSON.parse(options.body));
                    return {ok: true, async json() { return ++calls === 1
                        ? {intent: 'fixture-intent', status: 'requires_action', client_secret: 'fixture-secret'} : {status: 'succeeded', saved_notice: 'a'.repeat(32)}; }};
                };
            });
            if (linkDisplay === 'above_card' && !expressThrows) {
                await page.evaluate(() => {
                    elementHandlers.expressCheckout.availablepaymentmethodschange({paymentMethods: {link: {available: true}}});
                    elementHandlers.expressCheckout.confirm({expressPaymentType: 'link', paymentFailed() {
                        throw new Error('Successful Link must not report failure');
                    }});
                });
            } else {
                await page.locator('#submit').click();
            }
            await page.waitForURL(url => url.origin === 'https://example.com' && url.pathname === '/return');
            assert.equal(page.url(), 'https://example.com/return?checkPayment=true&saved_notice=' + 'a'.repeat(32),
                'The checkout-tab notice token reaches the invoice destination');
            assert.equal(new Set(requests.map(r => r.saved_notice)).size, 1, 'Authentication keeps the same checkout-tab token');
            assert.deepEqual(actions, [{clientSecret: 'fixture-secret'}]);
            assert.deepEqual(requests.map(paymentFields), [
                {invoice: 12, confirmation_token: 'ctoken_fixture', currency: 'usd', amount: 2000, save: false, auto_pay: false},
                {invoice: 12, intent: 'fixture-intent', amount: 2000, save: false, auto_pay: false},
            ], `${linkDisplay}: authentication reads the same payment without replaying its token before redirecting`);
        }
        if (name === 'billing-agreement' && expressThrows) {
            const returns = await recordReturns(page);
            await page.evaluate(() => { window.failure = 'action-success'; });
            const sent = returns.next();
            await page.locator('#submit').click();
            await sent;
            assert.equal(await page.locator('[role=alert]').textContent(), '', 'Card setup confirms after Express creation fails');
            assert.deepEqual([...returns], savedReturn);
        }
        await page.close();
    }
    // A resumed manual intent has no new token. After a proven decline the customer must
    // refresh into a new checkout before a different card can be submitted.
    for (const decline of ['response', 'status', 'sdk-error']) {
        const page = activePage = await browser.newPage();
        page.setDefaultTimeout(5000);
        await page.route('**/*', route => route.fulfill({contentType: 'text/javascript', body: ''}));
        await page.route('https://example.com/resume', route => route.fulfill({contentType: 'text/html', body: '<html><body></body></html>'}));
        await page.goto('https://example.com/resume');
        await page.evaluate(decline => {
            window.requests = []; window.tokens = 0; window.handlers = {}; window.actions = 0;
            window.$wire = {on() {}};
            window.fetch = async (_, options) => {
                requests.push(JSON.parse(options.body));
                if (requests.length === 1) return {ok: true, async json() {
                    return {intent: 'fixture-intent', status: 'requires_action', client_secret: 'fixture-secret'};
                }};
                return {ok: decline !== 'response', async json() { return decline === 'response'
                    ? {message: 'Your bank declined this card.', declined: true}
                    : {status: 'requires_payment_method'}; }};
            };
            window.Stripe = () => ({
                elements: () => ({on() {}, update() {}, async submit() {return {};}, create(type) {
                    if (type !== 'payment') throw new Error('A resumed payment cannot offer Express Checkout');
                    return {on(name, fn) {handlers[name] = fn;}, mount() {handlers.ready();},
                        clear() {handlers.change?.({empty: true});}, destroy() {}};
                }}),
                async handleNextAction() {actions++; return decline === 'sdk-error'
                    ? {error: {type: 'card_error', message: 'Authentication declined.'}} : {};},
                async createConfirmationToken() {tokens++; return {confirmationToken: {id: 'ctoken_new'}};},
            });
        }, decline);
        await page.setContent(render('pay', 'above_card', 'Fixture Hosting', true, true));
        await page.waitForFunction(() => document.querySelector('#submit')?.disabled === false);
        assert.equal(await page.locator('#save-card').isChecked(), true, 'Resume keeps the original save consent');
        await page.locator('#submit').click();
        await page.waitForFunction(() => requests.length >= 1 && !document.querySelector('#submit').classList.contains('hidden'));
        assert.equal(await page.locator('#submit').isDisabled(), true,
            'A declined resumed payment cannot submit another card in tokenless mode');
        assert.match(await page.locator('[role=alert]').textContent(), /[Rr]efresh/);
        assert.equal(await page.locator('#refresh-payment').isVisible(), true, 'A visible refresh action prepares a new card checkout');
        assert.equal(await page.locator('#payment-element').evaluate(element => element.inert), true);
        await page.evaluate(() => {
            handlers.change({empty: false, value: {type: 'card'}});
            document.querySelector('form').dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        });
        // A failed bank check still asks the server, which reads the refusal; it never opens the check again.
        const requestCount = 2;
        assert.equal(await page.evaluate(() => actions), 1, 'The bank check opens once');
        assert.equal(await page.evaluate(() => requests.length), requestCount, 'A second card cannot send another tokenless request');
        assert.equal(await page.evaluate(() => tokens), 0);
        assert.deepEqual((await page.evaluate(() => requests)).map(paymentFields), Array.from({length: requestCount}, () => ({
            invoice: 12, intent: 'fixture-intent', amount: 2000, save: true, auto_pay: false,
        })), 'Authentication keeps the resumed intent, amount and consent');
        await page.route('https://example.com/resume', route => route.fulfill({contentType: 'text/html', body: 'Fresh payment checkout'}));
        await page.locator('#refresh-payment').click();
        await page.getByText('Fresh payment checkout').waitFor();
        await page.close();
    }
    // A new card's failed or cancelled bank check reads as a decline from the server, never as an unknown outcome.
    // While it runs, Pay stays in place reading Processing... An unfinished card shows field errors with no request.
    // A card that passes the check and is then declined shows the server's decline reason instead.
    const bankDeclined = 'Your bank declined this card. Try a different card, or contact your bank.';
    for (const [nextError, shown] of [
        [{type: 'invalid_request_error', code: 'payment_intent_authentication_failure', message: 'Raw'},
            'Your bank did not confirm this payment. You were not charged. Try again or use a different card.'],
        [{type: 'card_error', code: 'card_declined', decline_code: 'generic_decline', message: 'Raw'}, bankDeclined],
    ]) {
        const page = activePage = await browser.newPage();
        page.setDefaultTimeout(5000);
        await page.route('**/*', route => route.fulfill({contentType: 'text/javascript', body: ''}));
        await page.route('https://example.com/bank', route => route.fulfill({contentType: 'text/html', body: '<html><body></body></html>'}));
        await page.goto('https://example.com/bank');
        await page.evaluate(([nextError, bankDeclined]) => {
            window.requests = []; window.handlers = {}; window.actions = 0; window.clears = 0; window.failedEvents = 0;
            window.submitError = null; window.labels = [];
            window.$wire = {on() {}};
            window.fetch = async (_, options) => {
                requests.push(JSON.parse(options.body));
                labels.push(document.querySelector('#submit').textContent.trim() + (document.querySelector('#submit').disabled ? ':disabled' : ''));
                if (requests.length === 1) return {ok: true, async json() {
                    return {intent: 'fixture-intent', status: 'requires_action', client_secret: 'fixture-secret'};
                }};
                // The failure webhook can retire the intent before this request, so the server reason may be generic.
                return {ok: false, async json() { return {intent: 'fixture-intent', declined: true, message: bankDeclined}; }};
            };
            window.Stripe = () => ({
                elements: () => ({on() {}, async update() {}, async submit() { return submitError ? {error: submitError} : {}; }, create(type) {
                    const own = type === 'payment' ? handlers : {};
                    return {on(name, fn) {own[name] = fn;}, mount() {own.ready?.({availablePaymentMethods: null});},
                        clear() {clears++; handlers.change?.({empty: true, complete: false});}, destroy() {}};
                }}),
                async handleNextAction() { actions++; return {error: nextError}; },
                async createConfirmationToken() { return {confirmationToken: {id: 'ctoken_new'}}; },
            });
        }, [nextError, bankDeclined]);
        await page.setContent(render('pay', 'above_card', 'Fixture Hosting'));
        // Writing the page drops earlier listeners, so this one goes on after it.
        await page.evaluate(() => window.addEventListener('ae-stripe:payment-failed', () => failedEvents++));
        await page.waitForFunction(() => document.querySelector('#submit')?.disabled === false);
        await page.evaluate(() => { submitError = {type: 'validation_error', message: 'Your card number is incomplete.'}; });
        await page.locator('#submit').click();
        await page.waitForFunction(() => document.querySelector('#submit').disabled === false);
        assert.equal(await page.evaluate(() => requests.length), 0, 'An unfinished card makes no server request');
        assert.equal(await page.locator('[role=alert]').textContent(), '', 'Field errors are not repeated under the form');
        await page.evaluate(() => { submitError = null; handlers.change({empty: false, complete: true, value: {type: 'card'}}); });
        await page.locator('#submit').click();
        await page.waitForFunction(() => document.querySelector('[role=alert]').textContent.length > 0);
        assert.equal(await page.locator('[role=alert]').textContent(), shown, `A ${nextError.code} bank check shows its reason`);
        assert.deepEqual(await page.evaluate(() => [requests.length, actions, clears, failedEvents]), [2, 1, 0, 1],
            'The server reads the refusal once, retains the card and the page can show the failed row');
        assert.deepEqual(await page.evaluate(() => labels), ['Processing...:disabled', 'Processing...:disabled'], 'Pay stays in place reading Processing...');
        assert.equal((await page.locator('#submit').textContent()).trim(), "'Fixture'", 'Pay reads its amount again');
        assert.equal(await page.locator('#submit').isEnabled(), true, 'The form is ready for another card');
        await page.close();
    }
    // Add card offers two choices under one consent line: the Link wallet, or a card. Each saves at once, phone and desktop.
    for (const viewport of [{width: 390, height: 844}, {width: 1440, height: 900}]) {
        const page = activePage = await browser.newPage({viewport});
        await page.route('**/*', route => route.fulfill({ contentType: 'text/javascript', body: '' }));
        page.setDefaultTimeout(5000);
        await page.setContent('<html><body></body></html>');
        await installStripe(page, false);
        await page.setContent(render('billing-agreement'));
        await page.evaluate(async () => {
            window.failure = 'action-success';
            window.setupRequests = [];
            window.linkFailures = [];
            window.consentOk = false;
            window.fetch = async (url, options) => { setupRequests.push({url, body: JSON.parse(options.body)});
                return {ok: consentOk, async json() { return consentOk ? {status: 'succeeded', client_secret: null} : {}; }}; };
            window.component = setupFactory({ publishableKey: 'fixture-key', currency: 'usd', intent: 'fixture-intent', consentVersion: 'off_session_v3', confirmUrl: '/confirm', returnUrl: 'https://example.com/return', csrf: 'fixture-csrf', name: 'Fixture', email: 'Fixture', linkDisplay: 'above_card', businessName: 'Fixture Hosting' });
            component.$el = document.querySelector('form');
            await component.init();
        });
        const at = `${viewport.width}px`;
        const returns = await recordReturns(page);
        for (const [label, locator] of [['Link choice', page.getByText('Use your Link wallet')],
            ['divider', page.getByText('or add a card')], ['card fields', page.locator('#payment-element')], ['Save card', page.getByRole('button', {name: 'Save card'})]]) {
            assert.equal(await locator.isVisible(), true, `${at}: ${label} shows before any choice`);
        }
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), `${at}: nothing runs off the side`);
        assert.equal(await page.locator('[role=alert]').textContent(), '', `${at}: no error before a choice`);
        for (const choice of ['Link', 'card']) {
            if (choice === 'Link') await page.evaluate(() => elementHandlers.expressCheckout.confirm({paymentFailed: value => linkFailures.push(value)}));
            else await page.getByRole('button', {name: 'Save card'}).click();
            await page.waitForFunction(() => document.querySelector('[role=alert]').textContent.length > 0);
            assert.equal(await page.evaluate(() => confirms), 0, `${at}: failed ${choice} consent cannot confirm setup`);
            assert.equal(await page.locator('#submit').isEnabled(), true, `${at}: failed ${choice} consent permits retry`);
        }
        assert.deepEqual(await page.evaluate(() => linkFailures), [{reason: 'fail'}], `${at}: consent failure dismisses Link`);
        assert.deepEqual(await page.evaluate(() => setupRequests), Array.from({length: 2}, () => ({url: '/confirm', body: setupBody})));
        // Either choice saves at once; each viewport proves one, because a saved card leaves the page.
        const choice = viewport.width === 390 ? 'Link' : 'card';
        await page.evaluate(() => {consentOk = true; setupRequests = []; linkFailures = [];});
        const sent = returns.next();
        if (choice === 'Link') await page.evaluate(() => elementHandlers.expressCheckout.confirm({paymentFailed: value => linkFailures.push(value)}));
        else await page.getByRole('button', {name: 'Save card'}).click();
        await sent;
        assert.deepEqual(await page.evaluate(() => setupRequests), [{url: '/confirm', body: setupBody}],
            `${at}: choosing ${choice} records the agreement with the card in one request`);
        assert.deepEqual([...returns], savedReturn, `${at}: ${choice} saves at once`);
        assert.deepEqual(await page.evaluate(() => linkFailures), [], `${at}: ${choice} never fails for consent`);
        assert.equal(await page.locator('[role=alert]').textContent(), '', `${at}: ${choice} shows no error`);
        await page.close();
    }
    // auto-pay-*: the dialog offers Turn on Auto Pay (Auto Pay is off). Ticking it ticks Save this card, unticking Save
    // unticks it, and the choice goes to the server, which turns Auto Pay on only once the payment succeeds. Only a ticked
    // box sends the terms version; auto-pay-unticked saves the card with the box left off.
    for (const scenario of ['decline', 'save-card', 'once-card', 'save-link', 'once-link', 'auto-pay-card', 'auto-pay-link', 'auto-pay-unticked']) {
        const page = activePage = await browser.newPage({viewport: {width: 390, height: 844}});
        const sent = [];
        page.setDefaultTimeout(5000);
        await page.exposeFunction('captureNewCard', request => sent.push(request));
        const paid = [];
        await page.exposeFunction('capturePaid', count => paid.push(count));
        await page.route('**/*', route => route.fulfill({contentType: 'text/javascript', body: ''}));
        await page.route('https://example.com/new-card', route => route.fulfill({contentType: 'text/html', body: '<html><body></body></html>'}));
        await page.route('https://example.com/return**', route => route.fulfill({contentType: 'text/html', body: 'Payment received'}));
        await page.goto('https://example.com/new-card');
        await page.evaluate(scenario => {
            window.handlers = {}; window.order = []; window.$wire = {on() {}};
            window.tokens = 0; window.cardEntered = true; window.paid = 0; window.requestCount = 0;
            window.fetch = async (_, options) => {
                const declined = scenario === 'decline' && ++requestCount === 1;
                await captureNewCard({body: JSON.parse(options.body), tokenOptions, order});
                if (scenario === 'decline' && !declined) {
                    await new Promise(resolve => { window.finishRetry = resolve; });
                }
                if (!declined) await capturePaid(++paid);
                return {ok: !declined, async json() { return declined
                    ? {declined: true, message: 'Your bank declined this card. Try a different card, or contact your bank.'}
                    : {status: 'succeeded'}; }};
            };
            window.Stripe = () => ({
                elements: options => {
                    window.currentOptions = {...options};
                    return {on(name, fn) {handlers[name] = fn;}, update(changes) {
                        // Stripe.js v3 returns void; the options reach the iframe later.
                        setTimeout(() => {Object.assign(currentOptions, changes); order.push('updated'); handlers['update-end']?.();}, 20);
                    }, async submit() {order.push('submit'); return {};},
                        create(type) {
                            const events = handlers[type] = {};
                            return {on(name, fn) {events[name] = fn;}, mount() {events.ready?.({availablePaymentMethods: {link: true}});},
                                clear() {cardEntered = false; events.change?.({empty: true, complete: false});}, destroy() {}};
                        }};
                },
                async createConfirmationToken() {
                    order.push('token');
                    window.tokenOptions = JSON.parse(JSON.stringify(currentOptions));
                    tokens++;
                    return {confirmationToken: {id: tokens === 1 ? 'ctoken_newcard' : 'ctoken_retry'}};
                },
            });
        }, scenario);
        const offered = scenario.startsWith('auto-pay');
        const autoPay = offered && scenario !== 'auto-pay-unticked';
        await page.setContent(render('pay', 'above_card', 'Fixture Hosting', false, false, 1099, undefined, {autoPay: offered}));
        await page.waitForFunction(() => document.querySelector('#submit')?.disabled === false);
        // A filled card reports complete, so Pay goes straight to the saving choice and the token.
        await page.evaluate(() => handlers.payment.change({empty: false, complete: true, value: {type: 'card'}}));
        assert.equal(await page.locator('#auto-pay').count(), offered ? 1 : 0, 'The Auto Pay box is offered only while Auto Pay is off');
        if (offered) {
            assert.equal(await page.locator('#save-card').isChecked(), false, 'Save this card starts unticked');
            assert.equal(await page.locator('#auto-pay').isChecked(), false, 'Turn on Auto Pay starts unticked');
            await page.locator('#auto-pay').check();
            assert.equal(await page.locator('#save-card').isChecked(), true, 'Ticking Auto Pay ticks Save this card');
            await page.locator('#save-card').uncheck();
            assert.equal(await page.locator('#auto-pay').isChecked(), false, 'Unticking Save this card unticks Auto Pay');
            assert.equal(await page.locator('#auto-pay').isEnabled(), true, 'Neither box locks the other');
            await page.locator(autoPay ? '#auto-pay' : '#save-card').check();
        } else await page.locator('#save-card').setChecked(scenario.startsWith('save'));
        if (scenario.endsWith('link')) {
            await page.evaluate(() => handlers.expressCheckout.confirm({paymentFailed() {}}));
        } else await page.locator('#submit').click();
        if (scenario === 'decline') {
            await page.waitForFunction(() => document.querySelector('[role=alert]').textContent.includes('Your bank declined'));
            assert.equal(await page.locator('#refresh-payment').isVisible(), true,
                'A fresh-card bank decline offers Refresh payment form');
        } else await page.getByText('Payment received', {exact: true}).waitFor();
        assert.equal(sent.length, 1, 'One submit sends one confirmation');
        assert.deepEqual(sent[0].order, ['updated', 'submit', 'token'], 'Card and Link submit only after options apply');
        const save = scenario.startsWith('save') || offered;
        assert.deepEqual(paymentFields(sent[0].body), {invoice: 12, confirmation_token: 'ctoken_newcard', currency: 'usd', amount: 1099, save, auto_pay: autoPay,
            ...(autoPay ? {auto_pay_version: 'auto_pay_account_v3'} : {})});
        assert.deepEqual(sent[0].tokenOptions.paymentMethodTypes, ['card', 'link']);
        assert.deepEqual(sent[0].tokenOptions.paymentMethodOptions, {
            card: {setup_future_usage: save ? 'off_session' : 'none'},
            link: {setup_future_usage: save ? 'off_session' : 'none'},
        }, 'The token collects the same saving options the server will confirm');
        if (scenario === 'decline') {
            assert.equal(await page.evaluate(() => cardEntered), true, 'A declined card stays filled inside Elements');
            assert.deepEqual(paid, [], 'The declined attempt does not charge');
            await page.locator('#submit').click();
            await page.waitForFunction(() => typeof finishRetry === 'function');
            // A second submit while the retry is pending cannot confirm or tokenize again.
            await page.evaluate(() => document.querySelector('form').dispatchEvent(new Event('submit', {bubbles: true, cancelable: true})));
            assert.equal(sent.length, 2, 'Only one confirmation request is sent for the retry');
            assert.deepEqual(paymentFields(sent[1].body), {...paymentFields(sent[0].body), confirmation_token: 'ctoken_retry'},
                'The unchanged card gets a fresh token with the same one-time payment choice');
            assert.equal(await page.evaluate(() => tokens), 2, 'The duplicate submit cannot create a third token');
            await page.evaluate(() => finishRetry());
            await page.getByText('Payment received', {exact: true}).waitFor();
            assert.deepEqual(paid, [1], 'The decline and retry produce only one successful payment');
        }
        await page.close();
    }
    // A missing iframe update event must release the form without creating a token or payment.
    for (const choice of ['card', 'Link']) for (const updateFailure of ['missing-event', 'throw', 'reject']) {
        const page = activePage = await browser.newPage();
        await page.route('**/*', route => route.fulfill({contentType: 'text/javascript', body: ''}));
        await page.setContent('<html><body></body></html>');
        await page.clock.install();
        await installStripe(page, false);
        await page.evaluate(updateFailure => {
            window.updates = 0; window.submits = 0; window.tokens = 0; window.requests = 0; window.linkFailures = [];
            window.failure = 'action-success';
            window.fetch = async () => {requests++; return {ok: false, async json() {return {message: 'Try again.'};}};};
            const makeStripe = window.Stripe;
            window.Stripe = () => {
                const stripe = makeStripe(); const makeElements = stripe.elements;
                stripe.elements = options => {
                    const elements = makeElements(options);
                    elements.update = () => {updates++; if (updateFailure === 'throw') throw new Error('Update failed'); if (updateFailure === 'reject') return Promise.reject(new Error('Update failed'));};
                    elements.submit = async () => {submits++; return {};};
                    return elements;
                };
                stripe.createConfirmationToken = async () => {tokens++; return {confirmationToken: {id: 'ctoken_fixture'}};};
                return stripe;
            };
        }, updateFailure);
        await page.setContent(render('pay'));
        await page.waitForFunction(() => document.querySelector('#submit')?.disabled === false);
        await page.evaluate(() => elementHandlers.payment.change({empty: false, complete: true, value: {type: 'card'}}));
        const submit = () => page.evaluate(choice => {
            if (choice === 'Link') elementHandlers.expressCheckout.confirm({paymentFailed: value => linkFailures.push(value)});
            else document.querySelector('form').dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        }, choice);
        await submit();
        if (updateFailure === 'missing-event') {
            await submit();
            assert.equal(await page.evaluate(() => updates), 1, `${choice}: overlapping submission cannot start another update`);
            await page.clock.fastForward(5001);
        }
        // Rejected updates release the form immediately, without advancing the timeout clock.
        assert.equal(await page.locator('#submit').isEnabled(), true, `${choice}: ${updateFailure} releases the form`);
        assert.equal(await page.locator('#submit').isVisible(), true, `${choice}: ${updateFailure} restores Pay`);
        assert.match(await page.locator('[role=alert]').textContent(), /Could not check the payment/);
        const message = await page.locator('[role=alert]').textContent();
        await page.clock.fastForward(30000);
        assert.equal(await page.locator('[role=alert]').textContent(), message, 'The timeout error stays visible until another customer action');
        assert.deepEqual(await page.evaluate(() => [submits, tokens, requests]), [0, 0, 0], `${choice}: unresolved options cannot reach payment`);
        if (choice === 'Link') assert.deepEqual(await page.evaluate(() => linkFailures), Array.from({length: updateFailure === 'missing-event' ? 2 : 1}, () => ({reason: 'fail'})), 'Overlapping Link and unresolved options each dismiss their own payment UI');
        await page.close();
    }
    for (const destination of ['https://example.com/invoices/fixture', 'https://example.com/account/billing/invoices/fixture?tab=history']) {
        const page = activePage = await browser.newPage({viewport: {width: 390, height: 844}});
        await page.route('**/*', route => route.fulfill({contentType: 'text/javascript', body: ''}));
        await page.goto('https://example.com/checkout');
        await installStripe(page, false);
        await page.evaluate(() => {
            window.fetch = async () => ({ok: true, async json() { return {status: 'succeeded', saved_notice: 'b'.repeat(32)}; }});
        });
        await page.setContent(render('pay', 'above_card', 'Fixture', false, false, 2000, destination));
        await page.waitForFunction(() => !document.querySelector('#submit').disabled);
        await page.locator('#submit').click();
        const expected = new URL(destination);
        expected.searchParams.set('checkPayment', 'true'); expected.searchParams.set('saved_notice', 'b'.repeat(32));
        await page.waitForURL(expected.toString());
        await page.close();
    }
    // A Payment Element load error keeps its Try again through edits; the retry starts without the old Link state
    // and ignores late events from the released Elements.
    for (const name of forms) {
        const page = activePage = await browser.newPage({viewport: {width: 390, height: 844}});
        page.setDefaultTimeout(5000);
        await page.route('**/*', route => route.fulfill({contentType: 'text/javascript', body: ''}));
        await page.setContent('<html><body></body></html>');
        await installStripe(page, false);
        await page.setContent(render(name));
        if (name === 'pay') await page.waitForFunction(() => document.querySelector('#submit')?.disabled === false);
        else await page.evaluate(async () => {
            window.component = setupFactory({ publishableKey: 'fixture-key', currency: 'usd', intent: 'fixture-intent', consentVersion: 'off_session_v3', confirmUrl: '/confirm', returnUrl: 'https://example.com/return', csrf: 'fixture-csrf', name: 'Fixture', email: 'Fixture', linkDisplay: 'above_card', businessName: 'Fixture Hosting' });
            component.$el = document.querySelector('form');
            await component.init();
        });
        const row = page.locator('#express-checkout');
        const alert = page.locator('[role=alert] p');
        const retry = page.getByRole('button', {name: 'Try again'});
        const loadError = 'Could not load the payment form. Check your connection and try again.';
        assert.equal(await row.isVisible(), true, `${name}: Link reports available first`);
        if (name === 'pay') assert.equal(await page.locator('#save-card').isEnabled(), true, 'Available Link enables Save this card');
        await page.evaluate(() => { window.oldHandlers = {...elementHandlers}; oldHandlers.payment.loaderror({error: {message: 'Element failed'}}); });
        assert.equal(await alert.textContent(), loadError, `${name}: the Payment Element load error is shown`);
        assert.equal(await page.locator('#submit').isDisabled(), true, `${name}: submission stays off`);
        if (name === 'pay') await page.locator('#save-card').setChecked(true);
        await page.evaluate(() => elementHandlers.payment.change({empty: false, complete: false, value: {type: 'card'}}));
        assert.equal(await alert.textContent(), loadError, `${name}: editing keeps the load error`);
        assert.equal(await retry.isVisible(), true, `${name}: editing keeps Try again`);
        await page.evaluate(() => { window.holdReady = ['payment', 'expressCheckout']; });
        await retry.click();
        await page.waitForFunction(() => elementCalls.filter(call => call.type === 'payment').length === 2);
        const assertWaiting = async when => {
            assert.equal(await row.isVisible(), false, `${name}: ${when}: the old Link row is hidden`);
            assert.equal(await page.locator('#submit').isDisabled(), true, `${name}: ${when}: submission waits for the new form`);
            assert.equal(await page.locator('[role=alert]').textContent(), '', `${name}: ${when}: no error`);
            if (name === 'pay') {
                assert.equal(await page.locator('#save-card').isDisabled(), true, `${when}: Save this card waits for a fresh choice`);
                assert.equal(await page.locator('#save-card').isChecked(), false, `${when}: the old saving choice is cleared`);
            }
        };
        await assertWaiting('after Try again');
        await page.evaluate(() => {
            oldHandlers.expressCheckout.availablepaymentmethodschange({paymentMethods: {link: {available: true}}});
            oldHandlers.expressCheckout.ready({availablePaymentMethods: {link: true}});
            oldHandlers.payment.change({empty: false, complete: true, value: {type: 'card'}});
            oldHandlers.payment.ready();
        });
        await assertWaiting('after late events from the old form');
        if (name === 'pay') {
            await page.evaluate(() => elementHandlers.payment.change({empty: false, complete: false, value: {type: 'card'}}));
            assert.equal(await page.locator('#save-card').isEnabled(), true, 'A fresh card selection enables Save this card');
            assert.equal(await row.isVisible(), false, 'A card selection does not report Link');
            assert.equal(await page.locator('#submit').isDisabled(), true, 'Pay still waits for the new form');
        }
        await page.evaluate(() => heldReady.expressCheckout());
        assert.equal(await row.isVisible(), true, `${name}: fresh Link availability shows the row`);
        await page.evaluate(() => heldReady.payment());
        await page.waitForFunction(() => document.querySelector('#submit').disabled === false);
        // A Link confirmation from the replaced Elements is refused before any Stripe or server call.
        const before = await page.evaluate(() => ({confirms, checked: document.querySelector('#save-card')?.checked ?? null}));
        await page.evaluate(async () => {
            window.tokenCalls = [];
            window.lateRequests = [];
            window.lateFailures = [];
            window.failure = 'action-success';
            window.fetch = async url => { lateRequests.push(url); return {ok: true, async json() { return {status: 'succeeded'}; }}; };
            await oldHandlers.expressCheckout.confirm({expressPaymentType: 'link', paymentFailed: value => lateFailures.push(value)});
            await new Promise(resolve => requestAnimationFrame(resolve));
        });
        assert.deepEqual(await page.evaluate(() => [tokenCalls, lateRequests]), [[], []], `${name}: the old Link confirmation reaches neither Stripe nor the server`);
        assert.deepEqual(await page.evaluate(() => lateFailures), [{reason: 'fail'}], `${name}: the old Link confirmation is dismissed`);
        assert.deepEqual(await page.evaluate(() => ({confirms, checked: document.querySelector('#save-card')?.checked ?? null})), before, `${name}: nothing is confirmed`);
        assert.equal(await page.locator('[role=alert]').textContent(), '', `${name}: the old Link confirmation shows no error`);
        assert.equal(await page.locator('#submit').isEnabled(), true, `${name}: the new form stays ready after the old Link confirmation`);
        assert.equal(await row.isVisible(), true, `${name}: the new Link row stays`);
        await page.evaluate(() => oldHandlers.payment.loaderror({error: {message: 'Late failure'}}));
        assert.equal(await page.locator('[role=alert]').textContent(), '', `${name}: a late load error from the old form is ignored`);
        assert.equal(await page.locator('#submit').isEnabled(), true, `${name}: the new form stays ready`);
        await page.close();
    }
    // Stripe.js that fails or never loads shows the error with Try again; a Stripe.js tag already on the page is reused.
    if (forms.includes('pay')) for (const scenario of ['timeout', 'error', 'existing']) {
        const page = activePage = await browser.newPage({viewport: {width: 390, height: 844}});
        page.setDefaultTimeout(5000);
        await page.clock.install();
        const requests = [];
        let requested = null;
        await page.route('**/*', route => route.fulfill({contentType: 'text/javascript', body: ''}));
        await page.route('https://js.stripe.com/**', route => { requests.push(route); requested?.(); });
        const nextRequest = async count => {
            while (requests.length < count) await new Promise(resolve => { requested = resolve; });
            return requests[count - 1];
        };
        const load = route => route.fulfill({contentType: 'text/javascript', body: 'window.Stripe = window.stripeFixture;'});
        await page.setContent('<html><body></body></html>');
        await installStripe(page, false);
        await page.evaluate(() => { window.stripeFixture = window.Stripe; delete window.Stripe; });
        const existing = scenario === 'existing'
            ? '<script id="existing-stripe" src="https://js.stripe.com/v3/" async onload="window.existingLoaded = true"></script>' : '';
        await page.setContent(existing + render('pay'), {waitUntil: 'domcontentloaded'});
        const first = await nextRequest(1);
        const alert = page.locator('[role=alert] p');
        const retry = page.getByRole('button', {name: 'Try again'});
        if (scenario === 'existing') {
            assert.equal(await page.locator('script[src^="https://js.stripe.com/v3"]').count(), 1, 'Pay reuses the Stripe.js tag already on the page');
            await load(first);
        } else {
            if (scenario === 'timeout') {
                await page.clock.fastForward(29000);
                assert.equal(await page.locator('[role=alert]').textContent(), '', 'A slow Stripe.js load gets the full wait');
                assert.equal(await page.locator('#submit').isDisabled(), true, 'Pay waits for Stripe.js');
                await page.clock.fastForward(1000);
            } else await first.abort('failed');
            await alert.waitFor();
            assert.equal(await alert.textContent(), 'Could not load the payment form. Check your connection and try again.', `${scenario}: the customer sees why`);
            assert.equal(await retry.isVisible(), true, `${scenario}: the customer can retry`);
            assert.equal(await page.locator('#submit').isDisabled(), true, `${scenario}: Pay stays off until Stripe.js loads`);
            assert.equal(await page.locator('script[src^="https://js.stripe.com/v3"]').count(), 0, `${scenario}: the failed tag is removed`);
            // End the held request before retry so the browser does not join the new request to it.
            if (scenario === 'timeout') await first.abort('failed');
            await retry.click();
            await load(await nextRequest(2));
        }
        await page.waitForFunction(() => document.querySelector('#submit')?.disabled === false);
        assert.equal(await page.locator('#payment-element').textContent(), 'Card form', `${scenario}: the card form mounts`);
        assert.equal(await page.locator('[role=alert]').textContent(), '', `${scenario}: no error once Stripe.js loads`);
        assert.equal(requests.length, scenario === 'existing' ? 1 : 2, `${scenario}: one Stripe.js request per attempt`);
        if (scenario === 'existing') assert.equal(await page.evaluate(() => window.existingLoaded), true, 'The existing tag keeps its own load handler');
        await page.close();
    }
    // A saved-card Pay that needs the bank: Payments/Checkout.php sends this expression in the Livewire response, and
    // Livewire runs it with the component's $wire in scope, as below (the fixture page's $wire is window.wire).
    const bankScript = readFileSync(new URL('../js/bank-check.js', views), 'utf8');
    const check = {key: 'pk_fixture', secret: 'fixture-secret', url: '/confirm', csrf: 'fixture-csrf', paid: 'https://example.com/invoices/12?checkPayment=true', card: '01CARD',
        body: {invoice: 12, intent: 'fixture-intent', amount: 25000, save: false, auto_pay: false}};
    const runBankCheck = (page, check) => page.evaluate(expression => new (Object.getPrototypeOf(async function () {}).constructor)(['scope'],
        `with (scope) { let __result = ${expression}; return __result }`)({$wire: window.wire}),
        '(async () => {\n' + formScript + bankScript + '\nawait finishBankCheck(' + JSON.stringify(check) + ', () => $wire.selectedMethod);\n})()');
    // The choices as a host theme's Pay dialog draws them: a radio per saved card and one for New card. Core's theme draws a row
    // that selects each saved card.
    const dialog = `<label><input type="radio" name="pay-with" value="01CARD" checked><span id="card">Visa 3155<span>Expires 12/2034</span>
        <span data-ae-stripe-bank-check>An earlier check's message</span></span></label>
        <label><input type="radio" name="pay-with" value="01OTHER"><span>Visa 4242</span></label>
        <label><input type="radio" name="pay-with" value="gateway-1"><span>New card</span></label>`;
    const coreRows = `<div id="card" wire:click="$set('selectedMethod', '01CARD')">Visa 3155</div><div wire:click="$set('selectedMethod', '01OTHER')">Visa 4242</div>`;
    // The server's reason for a recorded decline; the others are the script's own.
    const reasons = {cancelled: 'Your bank declined this card. Try a different card, or contact your bank.',
        unavailable: 'Could not open the check from your bank. Select Pay to retry.',
        actionable: 'Your bank did not confirm this payment. You were not charged. Try again or use a different card.',
        unchecked: 'Payment status unknown. Refresh the invoice.'};
    // moved: the customer picks 4242 while the server reads a declined payment; moved-core: the same in core's theme.
    for (const outcome of ['paid', 'cancelled', 'unavailable', 'actionable', 'unchecked', 'moved', 'moved-core']) {
        const core = ['unchecked', 'moved-core'].includes(outcome), moved = outcome.startsWith('moved');
        const page = activePage = await browser.newPage({viewport: {width: 390, height: 844}});
        const calls = [];
        await page.exposeFunction('record', (...call) => { calls.push(call); });
        await page.route('**/*', route => route.fulfill({contentType: 'text/html', body: `<html><body>${core ? coreRows : dialog}</body></html>`}));
        await page.goto('https://example.com/invoices/12');
        await page.evaluate(([outcome, reason]) => {
            window.notices = []; window.wire = {selectedMethod: '01CARD'};
            // Paymenter's toasts take Livewire's notify events; a bank check sends none.
            window.Livewire = {dispatch: (name, params) => notices.push([name, ...params])};
            window.Stripe = key => ({async handleNextAction(options) {
                await record('action', key, options.clientSecret, document.querySelectorAll('[data-ae-stripe-bank-check]').length);
                if (outcome === 'unavailable') throw new TypeError('Failed to load Stripe.js');
                return outcome === 'cancelled' ? {error: {type: 'card_error', code: 'payment_intent_authentication_failure'}} : {};
            }});
            window.fetch = async (url, options) => {
                await record('fetch', url, options.headers['X-CSRF-TOKEN'], JSON.parse(options.body));
                if (outcome === 'moved') document.querySelector('input[value="01OTHER"]').click();
                if (outcome === 'moved-core') wire.selectedMethod = '01OTHER';
                if (outcome === 'unchecked') throw new TypeError('Failed to fetch');
                return outcome === 'paid' ? {ok: true, async json() { return {status: 'succeeded'}; }}
                    : outcome === 'actionable' ? {ok: true, async json() { return {status: 'requires_action'}; }}
                    : {ok: false, async json() { return {message: reason, declined: true}; }};
            };
        }, [outcome, reasons.cancelled]);
        const run = runBankCheck(page, check);
        // A paid check leaves for the invoice, which ends this evaluation.
        if (outcome === 'paid') await Promise.all([run.catch(() => {}), page.waitForURL(check.paid)]);
        else await run;
        assert.deepEqual(calls[0], ['action', 'pk_fixture', 'fixture-secret', 0],
            `${outcome}: the bank check opens on the saved card's own payment, and its prompt is the only message`);
        if (outcome !== 'unavailable') {
            assert.deepEqual(calls[1], ['fetch', '/confirm', 'fixture-csrf', check.body], `${outcome}: the server reads the payment after the check`);
        }
        if (outcome === 'paid') {
            await page.close();
            continue;
        }
        const [notices, open, lines] = await page.evaluate(() => [notices, window.aeStripeBankCheck,
            [...document.querySelectorAll('[data-ae-stripe-bank-check]')].map(line => [line.textContent, line.getAttribute('role'),
                document.getElementById('card').contains(line) || document.getElementById('card').nextElementSibling === line])]);
        assert.deepEqual(notices, [], `${outcome}: no toast covers the Pay dialog`);
        assert.ok(!open, `${outcome}: the next Pay can open the check again`);
        if (moved) assert.deepEqual(lines, [], `${outcome}: a reason that arrives after another choice sits under no card`);
        else assert.deepEqual(lines, [[reasons[outcome], 'alert', true]], `${outcome}: the reason shows beside the card that paid`);
        if (outcome === 'unavailable') assert.equal(calls.length, 1, 'A check that cannot open sends nothing');
        // Picking another way to pay clears it; core's theme draws its rows again instead.
        if (!core && !moved) {
            await page.locator(`input[value="${outcome === 'actionable' ? '01OTHER' : 'gateway-1'}"]`).check();
            assert.equal(await page.locator('[data-ae-stripe-bank-check]').count(), 0, `${outcome}: another choice clears the reason`);
        }
        await page.close();
    }
    // One check at a time. A Pay sent again for the open check is that check; a Pay for another payment says so under its
    // card, and its next Pay opens that payment's check once the first ends.
    {
        const page = activePage = await browser.newPage({viewport: {width: 390, height: 844}});
        await page.route('**/*', route => route.fulfill({contentType: 'text/html', body: `<html><body>${dialog}</body></html>`}));
        await page.goto('https://example.com/invoices/12');
        await page.evaluate(() => {
            window.wire = {selectedMethod: '01CARD'}; window.prompts = [];
            window.Stripe = () => ({handleNextAction: options => new Promise(resolve => { prompts.push(options.clientSecret); window.closePrompt = () => resolve({}); })});
            window.fetch = async () => ({ok: true, async json() { return {status: 'requires_action'}; }});
        });
        const other = {...check, secret: 'other-secret', card: '01OTHER', body: {...check.body, intent: 'other-intent'}};
        const state = () => page.evaluate(() => [prompts, [...document.querySelectorAll('[data-ae-stripe-bank-check]')]
            .map(line => [line.textContent, line.closest('label').querySelector('input').value])]);
        // Left running while the test acts; a failed assertion closes the page under it.
        const first = runBankCheck(page, check); first.catch(() => {});
        await page.waitForFunction(() => prompts.length === 1);
        await runBankCheck(page, check);
        await page.locator('input[value="01OTHER"]').check();
        await runBankCheck(page, other);
        const waiting = [['fixture-secret'], [['Could not open the check from your bank. Select Pay to retry.', '01OTHER']]];
        assert.deepEqual(await state(), waiting, 'The same payment opens one check, and another payment says under its card that it waits');
        await page.evaluate(() => closePrompt());
        await first;
        assert.deepEqual(await state(), waiting, 'The first check ends without a message under the card the customer left');
        const second = runBankCheck(page, other); second.catch(() => {});
        await page.waitForFunction(() => prompts.length === 2);
        assert.deepEqual(await state(), [['fixture-secret', 'other-secret'], []], 'The next Pay opens the other payment\'s check');
        await page.evaluate(() => closePrompt());
        await second;
        await page.close();
    }
    console.log('Pay and setup network failures, retry and card declines passed.');
} catch (error) {
    if (process.env.AE_STRIPE_FAILURE_DIR && activePage && !activePage.isClosed()) {
        const prefix = process.env.AE_STRIPE_FAILURE_DIR + '/failure';
        writeFileSync(prefix + '.html', await activePage.content());
        writeFileSync(prefix + '.url', activePage.url());
        await activePage.screenshot({path: prefix + '.png'});
    }
    throw error;
} finally {
    await browser.close();
}
