// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Payment errors: the bank check a saved-card Pay runs, and a host theme's Pay dialog around it. Run by tests/payment-errors.mjs.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

export default async function ({page, openFixture, tick, views, formScript, bankDeclined}) {
    // A saved-card Pay that needs the bank: Payments/Checkout.php sends this expression in the Livewire response, and
    // Livewire runs it with the component's $wire in scope, as below (the fixture page's $wire is window.wire).
    const bankScript = readFileSync(new URL('../js/bank-check.js', views), 'utf8');
    const check = {key: 'pk_fixture', secret: 'fixture-secret', url: '/confirm', csrf: 'fixture-csrf', paid: 'https://example.com/invoices/12', card: '01CARD',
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
    // moved: the customer picks 4242 while the server reads a declined payment; moved-core: the same in core's theme.
    const calls = [];
    // It starts at the address the open Pay dialog has, so a paid check has to leave it.
    await openFixture({url: 'https://example.com/invoices/12?pay=true', capture: {record: (...call) => calls.push(call)}});
    // Draw the same dialog again between outcomes. Run the successful check last because it leaves for the invoice.
    for (const outcome of ['cancelled', 'unavailable', 'actionable', 'unchecked', 'moved', 'moved-core', 'paid']) {
        const core = ['unchecked', 'moved-core'].includes(outcome), moved = outcome.startsWith('moved');
        calls.length = 0;
        await page.evaluate(([outcome, reason, markup]) => {
            document.body.innerHTML = markup;
            window.notices = []; window.wire = {selectedMethod: '01CARD'};
            // Paymenter's toasts take Livewire's notify events; a bank check sends none.
            window.Livewire = {dispatch: (name, params) => notices.push([name, ...params])};
            window.Stripe = key => ({async handleNextAction(options) {
                await capture('record', 'action', key, options.clientSecret, document.querySelectorAll('[data-ae-stripe-bank-check]').length);
                if (outcome === 'unavailable') throw new TypeError('Failed to load Stripe.js');
                return outcome === 'cancelled' ? {error: {type: 'card_error', code: 'payment_intent_authentication_failure'}} : {};
            }});
            window.fetch = async (url, options) => {
                await capture('record', 'fetch', url, options.headers['X-CSRF-TOKEN'], JSON.parse(options.body));
                if (outcome === 'moved') document.querySelector('input[value="01OTHER"]').click();
                if (outcome === 'moved-core') wire.selectedMethod = '01OTHER';
                if (outcome === 'unchecked') throw new TypeError('Failed to fetch');
                return outcome === 'paid' ? {ok: true, async json() { return {status: 'succeeded'}; }}
                    : outcome === 'actionable' ? {ok: true, async json() { return {status: 'requires_action'}; }}
                    : {ok: false, async json() { return {message: reason, declined: true}; }};
            };
        }, [outcome, bankDeclined, core ? coreRows : dialog]);
        const run = runBankCheck(page, check);
        // A paid check leaves for the invoice, which ends this evaluation.
        if (outcome === 'paid') await Promise.all([run.catch(() => {}), page.waitForURL(check.paid)]);
        else await run;
        assert.deepEqual(calls[0], ['action', 'pk_fixture', 'fixture-secret', 0],
            `${outcome}: the bank check opens on the saved card's own payment, and its prompt is the only message`);
        if (outcome !== 'unavailable') {
            assert.deepEqual(calls[1], ['fetch', '/confirm', 'fixture-csrf', check.body], `${outcome}: the server reads the payment after the check`);
        }
        if (outcome === 'paid') continue;
        const [notices, open, lines] = await page.evaluate(() => [notices, window.aeStripeBankCheck,
            [...document.querySelectorAll('[data-ae-stripe-bank-check]')].map(line => [line.textContent, line.getAttribute('role'),
                document.getElementById('card').contains(line) || document.getElementById('card').nextElementSibling === line])]);
        assert.deepEqual(notices, [], `${outcome}: no toast covers the Pay dialog`);
        assert.ok(!open, `${outcome}: the next Pay can open the check again`);
        if (moved) assert.deepEqual(lines, [], `${outcome}: a reason that arrives after another choice sits under no card`);
        else {
            const reason = lines[0]?.[0];
            assert.ok(reason && (reason === bankDeclined) === (outcome === 'cancelled'));
            assert.deepEqual(lines, [[reason, 'alert', true]], `${outcome}: the reason shows beside the card that paid`);
        }
        if (outcome === 'unavailable') assert.equal(calls.length, 1, 'A check that cannot open sends nothing');
        // Picking another way to pay clears it; core's theme draws its rows again instead.
        if (!core && !moved) {
            await tick(`input[value="${outcome === 'actionable' ? '01OTHER' : 'gateway-1'}"]`, true);
            assert.equal(await page.locator('[data-ae-stripe-bank-check]').count(), 0, `${outcome}: another choice clears the reason`);
        }
    }
    // One check at a time. A Pay sent again for the open check is that check; a Pay for another payment says so under its
    // card, and its next Pay opens that payment's check once the first ends.
    {
        await openFixture({url: 'https://example.com/invoices/12', body: dialog});
        await page.evaluate(() => {
            window.wire = {selectedMethod: '01CARD'}; window.prompts = [];
            window.Stripe = () => ({handleNextAction: options => new Promise(resolve => { prompts.push(options.clientSecret); window.closePrompt = () => resolve({}); })});
            window.fetch = async () => ({ok: true, async json() { return {status: 'requires_action'}; }});
        });
        const other = {...check, secret: 'other-secret', card: '01OTHER', body: {...check.body, intent: 'other-intent'}};
        const state = () => page.evaluate(() => [prompts, [...document.querySelectorAll('[data-ae-stripe-bank-check]')]
            .map(line => [Boolean(line.textContent), line.closest('label').querySelector('input').value])]);
        // Left running while the test acts; a failed assertion closes the page under it.
        const first = runBankCheck(page, check); first.catch(() => {});
        await page.waitForFunction(() => prompts.length === 1);
        await runBankCheck(page, check);
        await tick('input[value="01OTHER"]', true);
        await runBankCheck(page, other);
        const waiting = [['fixture-secret'], [[true, '01OTHER']]];
        assert.deepEqual(await state(), waiting, 'The same payment opens one check, and another payment says under its card that it waits');
        await page.evaluate(() => closePrompt());
        await first;
        assert.deepEqual(await state(), waiting, 'The first check ends without a message under the card the customer left');
        const second = runBankCheck(page, other); second.catch(() => {});
        await page.waitForFunction(() => prompts.length === 2);
        assert.deepEqual(await state(), [['fixture-secret', 'other-secret'], []], 'The next Pay opens the other payment\'s check');
        await page.evaluate(() => closePrompt());
        await second;
    }
}
