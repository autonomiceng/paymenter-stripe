// The bank check a saved-card Pay owes, opened in the page that sent the Pay. Payments/Checkout.php prints this file
// after stripe-form.js in that Livewire response and calls finishBankCheck with the payment, its card and the page's
// current choice. Finished or not, the check goes to the confirm route, which sends the Confirm it allows or records the
// refusal in the payment history, as it does for the card form. The page then opens the paid invoice or says why not
// beside the card.
async function finishBankCheck(check, chosen) {
    const note = bankCheckNote(check.card, chosen);
    // A Pay sent again while its payment's check runs gets that same payment, so one check is enough. Another payment's
    // check waits for the next Pay, and its card says so.
    if (window.aeStripeBankCheck) {
        if (window.aeStripeBankCheck !== check.body.intent) note('Could not open the check from your bank. Select Pay to retry.');
        return;
    }
    window.aeStripeBankCheck = check.body.intent;
    try {
        try {
            await loadStripe();
            await Stripe(check.key).handleNextAction({clientSecret: check.secret});
        } catch (error) {
            note('Could not open the check from your bank. Select Pay to retry.');
            return;
        }
        try {
            const response = await fetch(check.url, {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': check.csrf},
                body: JSON.stringify(check.body),
            });
            const result = await response.json();
            if (response.ok && ['succeeded', 'processing', 'requires_capture'].includes(result.status)) {
                window.location.assign(check.paid);
                return;
            }
            // A refusal, such as the bank's decline, gives its reason. A check closed before the bank answered leaves the
            // payment waiting, and Pay opens it again.
            note(response.ok ? 'Your bank did not confirm this payment. You were not charged. Try again or use a different card.'
                : result.message || 'Payment status unknown. Refresh the invoice.');
        } catch (error) {
            note('Payment status unknown. Refresh the invoice.');
        }
    } finally {
        window.aeStripeBankCheck = null;
    }
}

// The one way a bank check speaks: a line under the card that paid, never a toast over the Pay dialog. A new check
// clears it, as the bank's own prompt is the message while it is open, and so does picking another way to pay, which
// the page listens for from the first check on. A message for a card that is no longer the choice is dropped, so no line
// sits under a card the customer left. The card is its radio's label (a host theme's Pay dialog) or the row that selects
// it (core's theme, whose choice is the page's selectedMethod). Both themes build these utilities for their own views,
// so the line takes the theme's error colour.
function bankCheckNote(card, chosen) {
    const clear = () => document.querySelectorAll('[data-ae-stripe-bank-check]').forEach(line => line.remove());
    clear();
    if (!window.aeStripeBankCheckClears) {
        window.aeStripeBankCheckClears = true;
        document.addEventListener('change', event => { if (event.target.type === 'radio') clear(); });
    }
    return message => {
        const radio = [...document.querySelectorAll('input[type="radio"]')].find(input => input.value === card);
        if (radio ? !radio.checked : chosen() !== card) return;
        const line = document.createElement('span');
        line.dataset.aeStripeBankCheck = '';
        line.className = 'ae-stripe-bank-check block text-sm text-error';
        line.setAttribute('role', 'alert');
        line.textContent = message;
        if (radio) (radio.nextElementSibling ?? radio.parentElement).append(line);
        else [...document.querySelectorAll('[wire\\:click]')].find(row => row.getAttribute('wire:click').includes(`'${card}'`))?.after(line);
    };
}
