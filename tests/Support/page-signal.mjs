// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
/**
 * Lets the page itself report the state a check waits for: the change ends the wait. Playwright's own waits and pointer
 * clicks look once per screen frame, which adds up over hundreds of checks on a busy host.
 * In the page, shown(selector) is the matching element that is there now, or null while a customer cannot see it;
 * press(selector) clicks it once it is shown and enabled. until(condition) resolves when the condition holds.
 * Returns until(condition) for the test: the condition is sent as source, so it can only use the page's own names.
 */
export async function pageSignal(page) {
    await page.addInitScript(() => {
        // The same rule as Playwright's: a box with a size, not hidden by a style.
        window.shown = selector => {
            const element = document.querySelector(selector);
            const {width, height} = element?.getBoundingClientRect() ?? {};
            return width && height && element.checkVisibility({visibilityProperty: true}) ? element : null;
        };
        window.press = async selector => {
            await until(() => shown(selector)?.disabled === false);
            shown(selector).click();
        };
        window.until = ready => new Promise((resolve, reject) => {
            if (ready()) return resolve();
            const watch = new MutationObserver(() => { if (ready()) { stop(); resolve(); } });
            const limit = setTimeout(() => { stop(); reject(new Error(`The page never reached ${ready}`)); }, 5000);
            const stop = () => { watch.disconnect(); clearTimeout(limit); };
            watch.observe(document, {subtree: true, childList: true, characterData: true, attributes: true});
        });
    });
    return condition => page.evaluate(`until(${condition})`);
}
