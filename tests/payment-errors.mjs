// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Exercise the production submit handlers with offline browser/Stripe boundaries.
import './entered.mjs';
import assert from 'node:assert/strict';
import { readFileSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { pageSignal } from './Support/page-signal.mjs';
import saving from './payment-errors/saving.mjs';
import loading from './payment-errors/loading.mjs';
import bankCheck from './payment-errors/bank-check.mjs';
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const views = new URL('../extension/AeStripe/resources/views/', import.meta.url);
// The views print the shipped form script; the fixture prints the same file.
const formScript = readFileSync(new URL('../js/stripe-form.js', views), 'utf8');
function render(name, linkDisplay = 'above_card', businessName = 'Fixture Hosting', amount = 2000, destination = 'https://example.com/return',
    {autoPay = false, notice = ''} = {}) {
    let source = readFileSync(new URL(`${name}.blade.php`, views), 'utf8')
        .replace(/\{\{--[\s\S]*?--\}\}/g, '')
        .replace(/@if\(\$notice\)([\s\S]*?)@endif/, notice ? '$1' : '')
        .replace('{{ __($notice) }}', notice)
        // The Auto Pay box is drawn only while Auto Pay is off for the account.
        .replace(/@if\(\$autoPay\)([\s\S]*?)@endif/g, (_, box) => box.split('@else')[autoPay ? 0 : 1] ?? '')
        .replace('@js($replaces)', autoPay ? '19' : 'null')
        .replace(/ @unless\(\$saveOffered \?\? true\) hidden @endunless/, '')
        .replace(/@include\('gateways\.ae-stripe::auto-pay-line'[^\n]*\)/, '<span id="auto-pay-terms">Fixture line</span>')
        .replace('@js($saveConsentVersion)', "'off_session_v3'")
        .replace("@js($autoPay['version'] ?? null)", "'auto_pay_account_v4'")
        .replace('{!! file_get_contents(\\Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe::FORM_SCRIPT) !!}', () => formScript)
        .replace(/@if\(config\('settings.tos'\)\)[\s\S]*?@endif/g, '')
        .replace(/@js\(route\('([^']+)'\)\)/g, (_, route) => JSON.stringify('/' + route))
        .replace("@js(route('invoices.show', $invoice))", JSON.stringify(destination))
        .replace('@js(csrf_token())', "'fixture-csrf'")
        .replaceAll('@js($stripePublishableKey)', "'fixture-key'")
        .replace('@js($intent)', "'fixture-intent'").replace('@js($currency)', "'usd'")
        .replace('@js($invoice->id)', '12')
        .replace('@js($customerSessionSecret)', 'null')
        .replace('@js($linkDisplay)', JSON.stringify(linkDisplay))
        .replace('@js($businessName)', JSON.stringify(businessName))
        .replaceAll('@js($quote->amount)', JSON.stringify(amount)).replaceAll("@js($quote->currency)", "'usd'")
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
            if (failure === 'server-decline') return { ok: false, async json() { return {message: 'fixture-server-refusal', intent: 'fixture-intent', declined: true}; } };
            return { ok: failure !== 'consent', async json() { return {message: 'fixture-consent-refusal', status: 'requires_action', client_secret: 'fixture-secret'}; } };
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
                    (typeof selector === 'string' ? document.querySelector(selector) : selector).textContent =
                        type === 'payment' ? 'Card form' : 'Pay with Link';
                    const ready = () => handlers.ready?.({availablePaymentMethods: {link: true}});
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
                if (failure === 'decline') return {error: {type: 'card_error', message: 'fixture-card-refusal'}};
                return {confirmationToken: {id: 'ctoken_fixture'}};
            },
            async handleNextAction(options) { if (window.onAction) await window.onAction(options); return confirm(); },
        });
        function confirm() {
            confirms++;
            if (failure === 'confirmation') throw new TypeError('NetworkError when attempting to fetch resource.');
            if (failure === 'action-success') return {};
            return { error: { type: 'card_error', message: 'fixture-card-refusal' } };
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
const mobile = {width: 390, height: 844};
const desktop = {width: 1280, height: 720};
let activePage;
try {
    const page = activePage = await browser.newPage({viewport: mobile});
    page.setDefaultTimeout(5000);
    let captures;
    await page.exposeFunction('capture', (event, ...args) => captures[event](...args));
    const until = await pageSignal(page);
    const formReady = () => until(() => shown('#submit')?.disabled === false);
    const alertShown = () => until(() => shown('[role=alert]')?.textContent.length > 0);

    // Navigation resets fixture globals, event listeners and form state on the shared page.
    async function openFixture({viewport = mobile, url = 'https://example.com/checkout', body = '', capture = {}} = {}) {
        await page.unrouteAll({behavior: 'wait'});
        captures = capture;
        const current = page.viewportSize();
        if (current.width !== viewport.width || current.height !== viewport.height) await page.setViewportSize(viewport);
        await page.route('**/*', route => route.fulfill({contentType: 'text/javascript', body: ''}));
        await page.route(url, route => route.fulfill({contentType: 'text/html', body}), {times: 1});
        await page.goto(url);
    }

    // Press controls directly except where the check needs pointer scrolling.
    const submitButton = page.locator('#submit');
    const submitForm = () => page.evaluate(() => press('#submit'));
    const tick = (box, on) => page.evaluate(async ([box, on]) => {
        await until(() => shown(box)?.disabled === false);
        if (shown(box).checked !== on) await press(box);
        if (document.querySelector(box).checked !== on) throw new Error(`${box} did not change`);
    }, [box, on]);
    const forms = process.argv.slice(2).length ? process.argv.slice(2) : ['pay', 'billing-agreement'];
    // Each form once with every failure, and once with Link Express failing to load, which must leave the card form.
    const cases = forms.flatMap(name => [[name, 'above_card', 'create'], [name, 'above_card', false]]);
    for (const [name, linkDisplay, expressThrows, businessName = 'Fixture Hosting'] of cases) {
        await openFixture();
        await installStripe(page, expressThrows);
        await page.setContent(render(name, linkDisplay, businessName));
        if (name === 'pay') {
            await formReady();
            const options = await page.evaluate(() => elementOptions);
            assert.equal(options.mode, 'payment');
            assert.equal(options.amount, 2000);
            assert.equal(options.currency, 'usd');
            assert.equal(options.clientSecret, undefined);
            assert.deepEqual(options.paymentMethodTypes, ['card', 'link'], 'The pay form offers only card and Link');
            const calls = await page.evaluate(() => elementCalls);
            assert.equal(calls.find(call => call.type === 'payment').options.terms, undefined, 'The pay form keeps Stripe card terms');
            assert.deepEqual(calls.filter(call => call.type === 'expressCheckout').map(call => call.options.paymentMethods),
                [{link: 'auto', applePay: 'never', googlePay: 'never', amazonPay: 'never', paypal: 'never', klarna: 'never'}],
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
            assert.deepEqual(calls.find(call => call.type === 'payment').options.terms, {card: 'never'}, 'Setup shows its own consent only');
            assert.deepEqual(calls.filter(call => call.type === 'expressCheckout').map(call => call.options.paymentMethods),
                linkDisplay === 'above_card' ? [{link: 'auto', applePay: 'never', googlePay: 'never', amazonPay: 'never', paypal: 'never', klarna: 'never'}] : []);
        }
        if (expressThrows) {
            assert.equal(await page.locator('#payment-element').textContent(), 'Card form', `${name}: card form mounts when Express fails`);
            assert.equal(await page.locator('#express-checkout').isVisible(), false, `${name}: failed Express row stays hidden`);
            assert.equal(await page.locator('#submit').isEnabled(), true, `${name}: card submission remains available`);
        }
        assert.deepEqual(await page.evaluate(() => paymentElementOptions.wallets),
            linkDisplay === 'above_card' ? {link: 'never'} : undefined,
            `${name}: ${linkDisplay} keeps Link only in Express Checkout while other modes keep Stripe's defaults`);
        if (linkDisplay === 'above_card') {
            assert.equal(await page.locator('#payment-element').textContent(), 'Card form', `${name}: above-card always mounts the card form`);
        }
        if (name === 'pay') {
            // A tall Stripe form puts the alert above the viewport when Pay is clicked on mobile.
            await page.locator('#payment-element').evaluate(element => { element.style.minHeight = '900px'; });
        }
        let unknownOutcome;
        // These fail before the payment is sent, so the message must not send the customer to check its status.
        const unsent = name === 'pay' ? ['updates', 'confirmation'] : [];
        // How a submit fails does not depend on where Link sits, so one layout runs every failure and the others one decline.
        const main = linkDisplay === 'above_card' && !expressThrows && businessName;
        for (const failure of main ? ['network', 'confirmation', ...(name === 'pay' ? ['updates', 'server-decline'] : []), 'consent', 'decline'] : ['decline']) {
            const forwarded = {decline: 'fixture-card-refusal', 'server-decline': 'fixture-server-refusal', consent: 'fixture-consent-refusal'};
            // A pointer click starts from the real scroll position, which the alert must then come into view from.
            const pointer = failure === 'server-decline';
            const outcome = page.evaluate(async ({failure, pointer}) => {
                window.failure = failure;
                const before = {confirms, clears};
                if (pointer) await new Promise(submitted => document.addEventListener('submit', submitted, {once: true}));
                else await press('#submit');
                // Retry stays available after every failure.
                await until(() => shown('[role=alert]')?.textContent.length > 0 && shown('#submit')?.disabled === false);
                await window.clearChange;
                return {shown: document.querySelector('[role=alert]').textContent, confirmed: confirms - before.confirms, cleared: clears - before.clears};
            }, {failure, pointer});
            if (pointer) await submitButton.click();
            const {shown, confirmed, cleared} = await outcome;
            if (failure === 'network') unknownOutcome = shown;
            if (unsent.includes(failure)) assert(shown !== unknownOutcome && !/tokenize/.test(shown), `${name}: ${failure} distinguishes an unsent payment`);
            if (forwarded[failure]) assert.equal(shown, forwarded[failure], `${name}: ${failure}`);
            // Errors retain the entered details so the customer can correct and resubmit them.
            assert.equal(cleared, 0, `${name}: ${failure} retains the card form for retry`);
            if (failure === 'server-decline') {
                const alert = await page.locator('[role=alert]').boundingBox();
                assert(alert && alert.y >= 0 && alert.y + alert.height <= 844,
                    'The decline stays in view at 390px after submission');
                await page.evaluate(() => elementHandlers.payment.change({empty: true, complete: false, value: {type: 'card'}}));
                assert.equal(await page.locator('[role=alert]').textContent(), shown,
                    'Further empty form updates keep the decline visible');
                await page.evaluate(() => elementHandlers.payment.change({empty: false, complete: false, value: {type: 'card'}}));
                assert.equal(await page.locator('[role=alert]').textContent(), '',
                    'Entering another card clears the decline');
            }
            if (['network', 'consent', ...unsent].includes(failure)) assert.equal(confirmed, 0, 'Failed preparation cannot confirm');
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
            assert.equal(await page.locator('[role=alert]').textContent(), 'fixture-card-refusal');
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
                await alertShown();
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
            await submitForm();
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
                        return {ok: false, async json() { return {message: 'fixture-balance-refusal'}; }};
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
                    await tick('#save-card', save);
                    await page.evaluate(async () => {
                        await elementHandlers.expressCheckout.confirm({expressPaymentType: 'link', paymentFailed: value => linkFailures.push(value)});
                    });
                    assert.equal(await page.locator('[role=alert]').textContent(), 'fixture-balance-refusal');
                    assert.equal(await page.locator('#submit').isEnabled(), true, 'A refused Link payment permits retry');
                }
                await submitForm();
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
            captures = {request: body => requests.push(body), action: options => actions.push(options)};
            await page.route('https://example.com/return**', route => route.fulfill({contentType: 'text/html', body: 'Returned'}));
            await page.evaluate(() => {
                window.failure = 'action-success';
                window.onAction = options => capture('action', options);
                let calls = 0;
                window.fetch = async (_, options) => {
                    await capture('request', JSON.parse(options.body));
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
                await submitForm();
            }
            await page.waitForURL(url => url.origin === 'https://example.com' && url.pathname === '/return');
            assert.equal(page.url(), 'https://example.com/return?saved_notice=' + 'a'.repeat(32),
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
            await submitForm();
            await sent;
            assert.equal(await page.locator('[role=alert]').textContent(), '', 'Card setup confirms after Express creation fails');
            assert.deepEqual([...returns], savedReturn);
        }
    }
    // A new card's failed or cancelled bank check reads as a decline from the server, never as an unknown outcome.
    // While it runs, Pay stays in place reading Processing... An unfinished card shows field errors with no request.
    // A card that passes the check and is then declined shows the server's decline reason instead.
    const bankDeclined = 'fixture-bank-decline';
    for (const nextError of [
        {type: 'invalid_request_error', code: 'payment_intent_authentication_failure', message: 'Raw'},
        {type: 'card_error', code: 'card_declined', decline_code: 'generic_decline', message: 'Raw'},
    ]) {
        await openFixture({viewport: desktop, url: 'https://example.com/bank'});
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
        await formReady();
        await page.evaluate(() => { submitError = {type: 'validation_error', message: 'Your card number is incomplete.'}; });
        await submitForm();
        await formReady();
        assert.equal(await page.evaluate(() => requests.length), 0, 'An unfinished card makes no server request');
        assert.equal(await page.locator('[role=alert]').textContent(), '', 'Field errors are not repeated under the form');
        await page.evaluate(() => { submitError = null; handlers.change({empty: false, complete: true, value: {type: 'card'}}); });
        await submitForm();
        await alertShown();
        const reason = await page.locator('[role=alert]').textContent();
        assert.notEqual(reason, nextError.message);
        assert.equal(reason === bankDeclined, nextError.code === 'card_declined', 'Only a decline after the check shows the server decline');
        assert.deepEqual(await page.evaluate(() => [requests.length, actions, clears, failedEvents]), [2, 1, 0, 1],
            'The server reads the refusal once, retains the card and the page can show the failed row');
        assert.deepEqual(await page.evaluate(() => labels), ['Processing...:disabled', 'Processing...:disabled'], 'Pay stays in place reading Processing...');
        assert.equal((await page.locator('#submit').textContent()).trim(), "'Fixture'", 'Pay reads its amount again');
        assert.equal(await page.locator('#submit').isEnabled(), true, 'The form is ready for another card');
    }
    // How the last payment stands stays beside every message of the form, until a new payment is sent and becomes the last one.
    await openFixture();
    await page.evaluate(() => { window.requests = 0; });
    await installStripe(page, false);
    await page.setContent(render('pay', 'above_card', 'Fixture Hosting', 2000, 'https://example.com/return', {notice: 'Fixture notice'}));
    await formReady();
    const noticeShown = () => page.getByText('Fixture notice').isVisible();
    await page.evaluate(() => elementHandlers.payment.change({empty: false, complete: true, value: {type: 'card'}}));
    assert(await noticeShown(), 'Entering a card keeps the notice');
    await page.evaluate(() => { failure = 'updates'; });
    await submitForm();
    await alertShown();
    assert(await noticeShown(), 'A Pay that sent nothing keeps the notice beside its error');
    await page.evaluate(() => elementHandlers.payment.loaderror());
    await until(() => shown('[role=alert]')?.textContent.includes('Try again'));
    assert(await noticeShown(), 'A form that could not load keeps the notice');
    await page.getByRole('button', {name: 'Try again'}).click();
    await formReady();
    assert(await noticeShown(), 'Loading the form again keeps the notice');
    await page.evaluate(() => {
        failure = 'server-decline';
        elementHandlers.payment.change({empty: false, complete: true, value: {type: 'card'}});
        const answer = window.fetch;
        window.fetch = async (...request) => { await new Promise(resolve => { window.release = resolve; }); return answer(...request); };
    });
    await submitForm();
    await until(() => window.release);
    assert(!await noticeShown(), 'The notice goes while the new payment is being sent');
    await page.evaluate(() => release());
    await alertShown();
    assert(!await noticeShown(), 'Once a new payment is sent, only its own answer shows');
    // Refresh after a decline reloads checkout, even though Pay can also retry in place.
    await page.route('https://example.com/bank', route => route.fulfill({contentType: 'text/html', body: ''}));
    await Promise.all([page.waitForEvent('load'), page.locator('#refresh-payment').click()]);
    await saving({page, formReady, alertShown, openFixture, submitForm, tick, render, paymentFields, installStripe, recordReturns, savedReturn, setupBody, desktop});
    await page.clock.install();
    // Exercise every failed update on the same form. Each failure must leave it ready to try again.
    await openFixture({viewport: desktop});
    await installStripe(page, false);
    await page.evaluate(() => {
        window.failure = 'action-success';
        window.fetch = async () => {requests++; return {ok: false, async json() {return {message: 'Try again.'};}};};
        const makeStripe = window.Stripe;
        window.Stripe = () => {
            const stripe = makeStripe(); const makeElements = stripe.elements;
            stripe.elements = options => {
                const elements = makeElements(options);
                let updateEnd;
                elements.on = (name, handler) => {if (name === 'update-end') updateEnd = handler;};
                elements.update = () => {
                    updates++;
                    // Stripe.js reports a failed update on the result, not as a rejection.
                    const failed = {error: {type: 'invalid_request_error', message: 'Update failed'}};
                    if (updateFailure === 'event-error') return void updateEnd(failed);
                    if (updateFailure === 'result-error') return Promise.resolve(failed);
                    if (updateFailure === 'throw') throw new Error('Update failed');
                    if (updateFailure === 'reject') return Promise.reject(new Error('Update failed'));
                };
                elements.submit = async () => {submits++; return {};};
                return elements;
            };
            stripe.createConfirmationToken = async () => {tokens++; return {confirmationToken: {id: 'ctoken_fixture'}};};
            return stripe;
        };
    });
    await page.setContent(render('pay'));
    await page.waitForFunction(() => document.querySelector('#submit')?.disabled === false);
    for (const choice of ['card', 'Link']) for (const updateFailure of ['missing-event', 'throw', 'reject', 'event-error', 'result-error']) {
        await page.evaluate(value => {
            window.updateFailure = value;
            window.updates = 0; window.submits = 0; window.tokens = 0; window.requests = 0; window.linkFailures = [];
            elementHandlers.payment.change({empty: false, complete: true, value: {type: 'card'}});
        }, updateFailure);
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
        const message = await page.locator('[role=alert]').textContent();
        assert(message && !/status|Update failed/.test(message), `${choice}: ${updateFailure} asks for a retry, not a status check`);
        await page.clock.fastForward(30000);
        assert.equal(await page.locator('[role=alert]').textContent(), message, 'The timeout error stays visible until another customer action');
        assert.deepEqual(await page.evaluate(() => [submits, tokens, requests]), [0, 0, 0], `${choice}: unresolved options cannot reach payment`);
        if (choice === 'Link') assert.deepEqual(await page.evaluate(() => linkFailures), Array.from({length: updateFailure === 'missing-event' ? 2 : 1}, () => ({reason: 'fail'})), 'Overlapping Link and unresolved options each dismiss their own payment UI');
    }
    for (const destination of ['https://example.com/invoices/fixture', 'https://example.com/account/billing/invoices/fixture?tab=history']) {
        await openFixture();
        await installStripe(page, false);
        await page.evaluate(() => {
            window.fetch = async () => ({ok: true, async json() { return {status: 'succeeded', saved_notice: 'b'.repeat(32)}; }});
        });
        await page.setContent(render('pay', 'above_card', 'Fixture', 2000, destination));
        await page.waitForFunction(() => !document.querySelector('#submit').disabled);
        await submitForm();
        const expected = new URL(destination);
        expected.searchParams.set('saved_notice', 'b'.repeat(32));
        await page.waitForURL(expected.toString());
    }
    await loading({page, until, openFixture, tick, forms, browser, render, installStripe});
    await bankCheck({page, openFixture, tick, views, formScript, bankDeclined});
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
