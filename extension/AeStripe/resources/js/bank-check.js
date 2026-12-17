// The bank check a saved-card Pay owes, opened in the page that sent the Pay. Payments/Checkout.php prints this file
// after stripe-form.js in that Livewire response and calls finishBankCheck with the payment and a page refresh.
// Finished or not, the check goes to the confirm route, which sends the Confirm it allows or records the refusal,
// as it does for the card form. The page then opens the paid invoice, shows a recorded refusal beside the card, or says
// why not.
async function finishBankCheck(check, refresh) {
    // A second Pay sent while Stripe opens the check gets the same payment, so one check is enough.
    if (window.aeStripeBankCheck) return;
    window.aeStripeBankCheck = true;
    // The page's own notice, as Paymenter's notify() sends it: its toasts take only Livewire's events.
    const notify = message => window.Livewire.dispatch('notify', [{message, type: 'error'}]);
    try {
        try {
            await loadStripe();
            await Stripe(check.key).handleNextAction({clientSecret: check.secret});
        } catch (error) {
            notify('Could not open the check from your bank. Select Pay to retry.');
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
            // The refreshed dialog shows the refusal beside the card, so it needs no notice.
            if (result.declined) {
                refresh();
                return;
            }
            // The check was closed before the bank answered: the payment still waits, and Pay opens it again.
            notify(response.ok ? 'Your bank did not confirm this payment. You were not charged. Try again or use a different card.'
                : result.message || 'Could not check the payment. Refresh the invoice for its status.');
        } catch (error) {
            notify('Could not check the payment. Refresh the invoice for its status.');
        }
    } finally {
        window.aeStripeBankCheck = false;
        // The Pay's toast asking for this check ends with it. Core and the theme keep toasts in this one store.
        const toasts = window.Alpine?.store('notifications');
        toasts?.notifications.filter(toast => toast.message === check.notice).forEach(toast => toasts.removeNotification(toast.id));
    }
}
