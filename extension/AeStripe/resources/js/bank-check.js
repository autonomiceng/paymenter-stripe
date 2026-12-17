// The bank check a saved-card Pay owes, opened in the page that sent the Pay. Payments/Checkout.php prints this file
// after stripe-form.js in that Livewire response and calls finishBankCheck with the payment, its card and a page refresh.
// Finished or not, the check goes to the confirm route, which sends the Confirm it allows or records the refusal,
// as it does for the card form. The page then opens the paid invoice, shows a recorded refusal beside the card, or says
// why not beside it.
async function finishBankCheck(check, refresh) {
    // A second Pay sent while Stripe opens the check gets the same payment, so one check is enough.
    if (window.aeStripeBankCheck) return;
    window.aeStripeBankCheck = true;
    const note = bankCheckNote(check.card);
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
            // The refreshed dialog shows the refusal beside the card.
            if (result.declined) {
                refresh();
                return;
            }
            // The check was closed before the bank answered: the payment still waits, and Pay opens it again.
            note(response.ok ? 'Your bank did not confirm this payment. You were not charged. Try again or use a different card.'
                : result.message || 'Could not check the payment. Refresh the invoice for its status.');
        } catch (error) {
            note('Could not check the payment. Refresh the invoice for its status.');
        }
    } finally {
        window.aeStripeBankCheck = false;
    }
}

// The one way a bank check speaks: a line under the card that paid, never a toast over the Pay dialog. A new check
// clears it, as the bank's own prompt is the message while it is open, and so does picking another way to pay. The
// card is its radio's label (Beco's Pay dialog) or the row that selects it (core's theme). Both themes build these
// utilities for their own views, so the line takes the theme's error colour.
function bankCheckNote(card) {
    document.querySelectorAll('[data-ae-stripe-bank-check]').forEach(line => line.remove());
    return message => {
        const line = document.createElement('span');
        line.dataset.aeStripeBankCheck = '';
        line.className = 'ae-stripe-bank-check block text-sm text-error';
        line.setAttribute('role', 'alert');
        line.textContent = message;
        const radio = [...document.querySelectorAll('input[type="radio"]')].find(input => input.value === card);
        if (radio) (radio.nextElementSibling ?? radio.parentElement).append(line);
        else [...document.querySelectorAll('[wire\\:click]')].find(row => row.getAttribute('wire:click').includes(`'${card}'`))?.after(line);
        document.addEventListener('change', function clear(event) {
            if (event.target.type !== 'radio') return;
            line.remove();
            document.removeEventListener('change', clear);
        });
    };
}
