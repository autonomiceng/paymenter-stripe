// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
/**
 * Lets the page itself report the state a check waits for: the change ends the wait. Playwright's own waits and pointer
 * clicks look once per screen frame, which adds up over hundreds of checks on a busy host.
 * Returns until(condition): the condition is sent to the page as source, so it can only use the page's own names.
 */
export async function pageSignal(page) {
    await page.addInitScript(() => {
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
