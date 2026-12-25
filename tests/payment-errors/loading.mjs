// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Payment errors: a Payment Element or Stripe.js that fails to load, and its Try again. Run by tests/payment-errors.mjs.
import assert from 'node:assert/strict';

export default async function ({page, until, openFixture, tick, forms, browser, render, installStripe}) {
    // A Payment Element load error keeps its Try again through edits; the retry starts without the old Link state
    // and ignores late events from the released Elements.
    for (const name of forms) {
        await openFixture();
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
        assert.equal(await row.isVisible(), true, `${name}: Link reports available first`);
        if (name === 'pay') assert.equal(await page.locator('#save-card').isEnabled(), true, 'Available Link enables Save this card');
        await page.evaluate(() => { window.oldHandlers = {...elementHandlers}; oldHandlers.payment.loaderror({error: {message: 'Element failed'}}); });
        const loadError = await alert.textContent();
        assert.ok(loadError, `${name}: the Payment Element load error is shown`);
        assert.equal(await page.locator('#submit').isDisabled(), true, `${name}: submission stays off`);
        if (name === 'pay') await tick('#save-card', true);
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
    }
    // Stripe.js that fails or never loads shows the error with Try again; a Stripe.js tag already on the page is reused.
    if (forms.includes('pay')) for (const scenario of ['timeout', 'error', 'existing']) {
        await openFixture();
        const requests = [];
        let requested = null;
        await page.route('https://js.stripe.com/**', route => { requests.push(route); requested?.(); });
        const nextRequest = async count => {
            while (requests.length < count) await new Promise(resolve => { requested = resolve; });
            return requests[count - 1];
        };
        const load = route => route.fulfill({contentType: 'text/javascript', body: 'window.Stripe = window.stripeFixture;'});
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
            assert.ok(await alert.textContent(), `${scenario}: the customer sees why`);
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
    }
}
