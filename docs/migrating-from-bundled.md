# Move from Stripe Gateway

AE Stripe replaces Paymenter's bundled **Stripe Gateway** on the same Stripe account. Saved cards already live on
the Stripe customer both gateways share (the `stripe_id` user property), so no card changes in Stripe: the move hands
Paymenter's saved cards to AE Stripe, removes Stripe Gateway and turns off its Stripe webhook.

Two Stripe gateways cannot share an account in Paymenter 1.6: it runs every installed gateway, even a disabled one,
and both would handle the same Stripe payments. So AE Stripe takes no payments and saves no cards while Stripe Gateway
is installed, and a banner on every admin page says so until you move.

## Before you move

1. Install AE Stripe, enter keys of the same Stripe account and mode as Stripe Gateway, and enable it.
2. Check the [AE Stripe webhook](stripe-setup.md#webhook) in the Stripe Dashboard. Saving keys leaves a paused
   webhook off. Enable it when you are ready to move. In test mode only, you can use Stripe CLI forwarding instead.
3. If Stripe Gateway has taken payments, keep its webhook on while you confirm a successful signed delivery to
   **AE Stripe** in Workbench. Check the exact endpoint and the response. An enabled endpoint can still reject
   events if you pasted another endpoint's signing secret. Correct any failures and verify delivery before Move.
4. AE Stripe does not run Stripe subscriptions. On each service that renews through one, press **Cancel Subscription**
   to cancel it in Stripe and choose a saved card under **Billing Agreement**.

## Move

Staff whose role has **Update Gateways** press **Move to AE Stripe** on the banner, read the summary and press
**Move now**. From the Paymenter root, `php artisan ae-stripe:move` does the same after asking (`--yes` skips the question).
Move takes from every Stripe Gateway row that is installed, and from any removed with **Delete** that still holds
saved cards: their services cannot renew until the cards move, so the banner offers Move for them too.

- First it checks, and changes nothing if any check fails: AE Stripe is enabled, no service renews through a Stripe
  subscription, no Stripe card reference is saved twice, no payment on an installed Stripe Gateway row is still
  processing, and the API key of each installed Stripe Gateway row is in AE Stripe's mode and on its Stripe account.
  Move also checks the saved AE Stripe webhook against the account, mode, address, API version and required events.
  A disabled or unverified webhook stops the move. Removed rows take no payments and are not checked.
  No saved card is read. After correcting the problem, press **Move to AE Stripe** or run the command again.
- Then, in one transaction, every saved card of those rows (removed cards too) moves to AE Stripe and each installed
  row is removed as its **Delete** button does. Payments stay as history. Services and Auto Pay keep the same card.
  Cards saved on AE Stripe's Stripe account keep renewing. A card saved on another account could not be charged
  before the move either: at its next renewal, its customer is asked to choose another card.
- Last, it turns off the Stripe webhook at Stripe Gateway's address (`/extensions/stripe/webhook`) and checks Stripe
  for successful payments started in the 3 days before the move that this store has not recorded. Nothing ties such a
  payment to an invoice here, so AE Stripe never records one, then or when Stripe sends it later: each gets one review
  on the invoice it names, saying what to check in Stripe and, if it is real, to record it on the invoice with no
  gateway and its Stripe payment ID as its Transaction ID. In stock Paymenter that is **New invoice transaction** under
  **Transactions**, with **Gateway** left empty. If either step fails, the move stands: the banner shows **Move
  again**. It rechecks the AE Stripe webhook before turning off Stripe Gateway's webhook. If the check fails,
  the cards stay on AE Stripe. Correct the webhook and retry with **Move again** or `php artisan ae-stripe:move`.

With no Stripe Gateway rows or saved cards, skip Move. Verify signed delivery in test mode and refund one test
payment in the Stripe Dashboard. Check that the invoice shows the refund exactly once. Before taking live payments,
check the live endpoint in Workbench. If there is no payment history, verify delivery on the first real payment.

After the move, send refunds for earlier payments in the Stripe Dashboard. AE Stripe records them on the invoice, so do
not also record them by hand, with two exceptions: a payment you recorded yourself with Gateway left empty, whose refund
you record on the invoice once Stripe shows it completed; and a "Stripe refund not recorded" notice, whose steps you
follow.

If AE Stripe cannot match a dispute to a payment, it alerts staff without adjusting the invoice. If the bank later
rules against you, staff receive a separate loss notice. Check the payment and any earlier refunds in Stripe before
reconciling the invoice.

Keep Stripe Gateway's files installed so Undo can bring its row back.

## Undo

Press **Undo the move** on the banner, or run `php artisan ae-stripe:move --undo`. Each saved card goes back to the
Stripe Gateway it came from; a row the move removed comes back, while a row removed before the move stays removed.
Payments stay as they are. When a row comes back and Stripe has a webhook at Stripe Gateway's address, Undo first
turns it back on: until Stripe confirms that, nothing is undone and you can press Undo again. If a row comes back and
Stripe has no webhook there, Undo goes ahead and says how to add one. Undo is not available while AE Stripe has a payment or renewal in progress,
and not at all once AE Stripe has recorded a payment or saved a card. Then keep AE Stripe active and keep the current
database: restoring an earlier backup would lose later records while Stripe keeps the charges.

## Retiring a Stripe Gateway

Move refuses while an installed Stripe Gateway row's key is on another Stripe account or mode, or Stripe refuses it.
First check which Stripe account and mode the store takes payments on. If that row is still in use, leave its keys
alone: changing them breaks its renewals. Add AE Stripe again with keys from the row's account instead. If the row is
retired, first settle its outstanding payments and refunds and turn off its webhook in that account's Stripe
Dashboard, then delete the row under **Gateways**. Press **Move to AE Stripe** again: the row's saved cards still move.

## Imported stores

Paymenter saves each Stripe card reference once. An import or a manual edit can save one twice, and Move refuses
until they are merged: for each reference keep the oldest row a service uses, point the other services at it, remove
the rest, and restore the unique index on `billing_agreements.external_reference`.
