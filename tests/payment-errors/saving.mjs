// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Payment errors: Add card's Link and card choices, and the Auto Pay consent each sends. Run by tests/payment-errors.mjs.
import assert from 'node:assert/strict';

export default async function ({page, formReady, alertShown, openFixture, submitForm, tick, render, paymentFields, installStripe, recordReturns, savedReturn, setupBody, desktop}) {
    // Add card offers two choices under one consent line: the Link wallet, or a card. Each saves at once, phone and desktop.
    for (const [width, replacing] of [[390, false], [1440, false], [390, true]]) {
        const viewport = {width, height: width === 390 ? 844 : 900};
        const submit = replacing ? 'Replace' : 'Save card';
        const body = replacing ? {...setupBody, replaces: 19, auto_pay_version: 'auto_pay_account_v4'} : setupBody;
        await openFixture({viewport});
        await installStripe(page, false);
        await page.setContent(render('billing-agreement', undefined, undefined, undefined, undefined, {autoPay: replacing}));
        await page.evaluate(async replacing => {
            window.failure = 'action-success';
            window.setupRequests = [];
            window.linkFailures = [];
            window.consentOk = false;
            window.fetch = async (url, options) => { setupRequests.push({url, body: JSON.parse(options.body)});
                return {ok: consentOk, async json() { return consentOk ? {status: 'succeeded', client_secret: null} : {}; }}; };
            window.component = setupFactory({ ...(replacing ? {replaces: 19, autoPayVersion: 'auto_pay_account_v4'} : {}), publishableKey: 'fixture-key', currency: 'usd', intent: 'fixture-intent', consentVersion: 'off_session_v3', confirmUrl: '/confirm', returnUrl: 'https://example.com/return', csrf: 'fixture-csrf', name: 'Fixture', email: 'Fixture', linkDisplay: 'above_card', businessName: 'Fixture Hosting' });
            component.$el = document.querySelector('form');
            await component.init();
        }, replacing);
        const at = `${submit} at ${width}px`;
        const returns = await recordReturns(page);
        for (const [label, locator] of [['Link choice', page.getByText('Use your Link wallet')],
            ['divider', page.getByText('or add a card')], ['card fields', page.locator('#payment-element')], [submit, page.getByRole('button', {name: submit})]]) {
            assert.equal(await locator.isVisible(), true, `${at}: ${label} shows before any choice`);
        }
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), `${at}: nothing runs off the side`);
        assert.equal(await page.locator('[role=alert]').textContent(), '', `${at}: no error before a choice`);
        for (const choice of ['Link', 'card']) {
            if (choice === 'Link') await page.evaluate(() => elementHandlers.expressCheckout.confirm({paymentFailed: value => linkFailures.push(value)}));
            else await submitForm();
            await alertShown();
            assert.equal(await page.evaluate(() => confirms), 0, `${at}: failed ${choice} consent cannot confirm setup`);
            assert.equal(await page.locator('#submit').isEnabled(), true, `${at}: failed ${choice} consent permits retry`);
        }
        assert.deepEqual(await page.evaluate(() => linkFailures), [{reason: 'fail'}], `${at}: consent failure dismisses Link`);
        assert.deepEqual(await page.evaluate(() => setupRequests), Array.from({length: 2}, () => ({url: '/confirm', body})));
        // Either choice saves at once; each viewport proves one, because a saved card leaves the page.
        const choice = viewport.width === 390 ? 'Link' : 'card';
        await page.evaluate(() => {consentOk = true; setupRequests = []; linkFailures = [];});
        const sent = returns.next();
        if (choice === 'Link') await page.evaluate(() => elementHandlers.expressCheckout.confirm({paymentFailed: value => linkFailures.push(value)}));
        else await submitForm();
        await sent;
        assert.deepEqual(await page.evaluate(() => setupRequests), [{url: '/confirm', body}],
            `${at}: choosing ${choice} records the agreement with the card in one request`);
        assert.deepEqual([...returns], savedReturn, `${at}: ${choice} saves at once`);
        assert.deepEqual(await page.evaluate(() => linkFailures), [], `${at}: ${choice} never fails for consent`);
        assert.equal(await page.locator('[role=alert]').textContent(), '', `${at}: ${choice} shows no error`);
    }
    // auto-pay-*: the dialog offers Turn on Auto Pay (Auto Pay is off). Ticking it ticks Save this card, unticking Save
    // unticks it, and the choice goes to the server, which turns Auto Pay on only once the payment succeeds. Only a ticked
    // box sends the terms version; auto-pay-unticked saves the card with the box left off.
    for (const scenario of ['decline', 'save-card', 'once-card', 'save-link', 'once-link', 'auto-pay-card', 'auto-pay-link', 'auto-pay-unticked']) {
        const sent = [], paid = [];
        await openFixture({url: 'https://example.com/new-card', capture: {request: value => sent.push(value), paid: count => paid.push(count)}});
        await page.route('https://example.com/return**', route => route.fulfill({contentType: 'text/html', body: 'Payment received'}));
        await page.evaluate(scenario => {
            window.handlers = {}; window.order = []; window.$wire = {on() {}};
            window.tokens = 0; window.cardEntered = true; window.paid = 0; window.requestCount = 0;
            window.fetch = async (_, options) => {
                const declined = scenario === 'decline' && ++requestCount === 1;
                await capture('request', {body: JSON.parse(options.body), tokenOptions, order});
                if (scenario === 'decline' && !declined) {
                    await new Promise(resolve => { window.finishRetry = resolve; });
                }
                if (!declined) await capture('paid', ++paid);
                return {ok: !declined, async json() { return declined
                    ? {declined: true, message: 'Your bank declined this card. Try a different card, or contact your bank.'}
                    : {status: 'succeeded'}; }};
            };
            window.Stripe = () => ({
                elements: options => {
                    window.currentOptions = {...options};
                    return {on(name, fn) {handlers[name] = fn;}, update(changes) {
                        // Stripe.js v3 returns void; the fixture releases the iframe event after submit starts.
                        window.applyOptions = () => {
                            delete window.applyOptions;
                            Object.assign(currentOptions, changes);
                            order.push('updated');
                            handlers['update-end']?.();
                        };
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
        await page.setContent(render('pay', 'above_card', 'Fixture Hosting', 1099, undefined, {autoPay: offered}));
        await formReady();
        // A filled card reports complete, so Pay goes straight to the saving choice and the token.
        await page.evaluate(() => handlers.payment.change({empty: false, complete: true, value: {type: 'card'}}));
        assert.equal(await page.locator('#auto-pay').count(), offered ? 1 : 0, 'The Auto Pay box is offered only while Auto Pay is off');
        if (offered) {
            assert.equal(await page.locator('#save-card').isChecked(), false, 'Save this card starts unticked');
            assert.equal(await page.locator('#auto-pay').isChecked(), false, 'Turn on Auto Pay starts unticked');
            await page.locator('#auto-pay').check(); // The customer's own opt-in stays a pointer click.
            assert.equal(await page.locator('#save-card').isChecked(), true, 'Ticking Auto Pay ticks Save this card');
            await tick('#save-card', false);
            assert.equal(await page.locator('#auto-pay').isChecked(), false, 'Unticking Save this card unticks Auto Pay');
            assert.equal(await page.locator('#auto-pay').isEnabled(), true, 'Neither box locks the other');
            if (autoPay) await page.locator('#auto-pay').check(); else await tick('#save-card', true);
        } else await tick('#save-card', scenario.startsWith('save'));
        const updateOptions = async () => {
            await page.waitForFunction(() => typeof applyOptions === 'function');
            await page.evaluate(() => applyOptions());
        };
        if (scenario.endsWith('link')) {
            await page.evaluate(() => { handlers.expressCheckout.confirm({paymentFailed() {}}); });
        } else await submitForm();
        await updateOptions();
        if (scenario === 'decline') {
            await alertShown();
            assert.equal(await page.locator('#refresh-payment').isVisible(), true,
                'A fresh-card bank decline offers Refresh payment form');
        } else await page.getByText('Payment received', {exact: true}).waitFor();
        assert.equal(sent.length, 1, 'One submit sends one confirmation');
        assert.deepEqual(sent[0].order, ['updated', 'submit', 'token'], 'Card and Link submit only after options apply');
        const save = scenario.startsWith('save') || offered;
        assert.deepEqual(paymentFields(sent[0].body), {invoice: 12, confirmation_token: 'ctoken_newcard', currency: 'usd', amount: 1099, save, auto_pay: autoPay,
            ...(autoPay ? {auto_pay_version: 'auto_pay_account_v4'} : {})});
        assert.deepEqual(sent[0].tokenOptions.paymentMethodTypes, ['card', 'link']);
        assert.deepEqual(sent[0].tokenOptions.paymentMethodOptions, {
            card: {setup_future_usage: save ? 'off_session' : 'none'},
            link: {setup_future_usage: save ? 'off_session' : 'none'},
        }, 'The token collects the same saving options the server will confirm');
        if (scenario === 'decline') {
            assert.equal(await page.evaluate(() => cardEntered), true, 'A declined card stays filled inside Elements');
            assert.deepEqual(paid, [], 'The declined attempt does not charge');
            await submitForm();
            await updateOptions();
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
    }
}
