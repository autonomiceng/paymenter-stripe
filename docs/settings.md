# Settings and behavior

- **Restricted key**: encrypted server key. Grant the resource permissions
  below and confirm access in a test account. This fork pins `2026-12-16.endive`.
- **Publishable key**: same account and test/live mode as the server key.
- **Send address, phone and company name to Stripe**: off by default. Sent only when AE Stripe creates the
  customer in Stripe; the company name becomes the customer's description. Stripe Tax can use the address. Customer creation failures stop checkout
  rather than falling back to an anonymous PaymentIntent.
- **Charge saved cards** sets when Auto Pay charges. The default is **When the invoice is issued**. **On the invoice
  due date** schedules new renewals for 9 a.m. in the host calendar's customer zone or shop time. Install a compatible Domains
  issuer before enabling it for domain renewals. See [timing and cutoffs](auto-pay.md#renewal-timing).
- **Days between tries** sets the wait after a temporary Auto Pay refusal for new hosting renewals and
  for domain renewals collected on their due date. Choose 1 to 7 whole days. The default is 2. Auto Pay tries up to
  three more times before the [cutoff](auto-pay.md#renewal-timing). Existing schedules keep their interval. Domain
  renewals collected at issue keep 48 hours.
- **3D Secure**: which payments a customer makes set
  `payment_method_options[card][request_three_d_secure]=any` on the PaymentIntent. Automatic charges and staff payments
  never do, since no customer is there to answer.
  - *Domains or large payments*, the default: an invoice for a domain registration or transfer, or any payment
    for more than the **Large payments are over** amount (200 by default, at least 1). The amount is compared in the
    invoice's own currency, with no conversion, and shows only with this choice.
  - *Every customer payment*: any amount.
  - *Let Stripe and the bank decide*: AE Stripe never asks; the bank, Stripe or your Radar rules still can.

  A saved-card payment that asks confirms with
  the customer present, so a bank step opens in the page where they paid, with its messages under that card rather
  than in notices. Their Pay of the same payment (same card, the balance still due, the same Auto Pay choice) opens an
  unfinished step again, or finishes one that passed; any other Pay of theirs cancels it first, and one quoting a balance
  no longer due is refused. A staff payment waits until it ends.
- **Lost dispute fee**: blank by default. Blank or 0 adds nothing. When a dispute is lost and Stripe
  charged a fee for it, the new invoice that bills the loss gets a second line, Dispute fee, for this amount in the
  invoice's own currency, with no conversion. See
  [refund and dispute observations](receipt-returns.md#refund-and-dispute-observations) for when none is added.
- **Webhook secret**: the endpoint's signing secret in Stripe, stored encrypted. Leave it blank for a new endpoint, which is
  created when you save. If this shop's webhook already exists in Stripe, copy its secret from there. Never expose it in
  browser markup. CustomerSession and intent client secrets are user-scoped
  capabilities supplied only to the invoice owner.
- **Stop accepting old secrets on save**: off, and cleared after each save. If a secret leaked, save its replacement
  with this checked to stop accepting every earlier secret at once instead of 72 hours
  after the new one is first used: the first delivery verified with it starts the [overlap](verification.md#webhook-continuity).
  From then on the line under the checkbox names the time they stop. A secret that already has an end time keeps it when you
  replace the secret again.
- The gateway editor never sends a saved API key or signing secret to the page. Both fields
  are masked and show only the last four characters of the saved value. Leave a field blank
  to keep its saved value; type a new value to replace it.

## Stripe API permissions

[Create a restricted key](stripe-setup.md#keys) with these permissions. **Write** includes **Read**.

| Permission in Stripe | Set to | API paths |
| --- | --- | --- |
| Accounts under Connect (not Accounts v2) | Read | `/account` |
| Balance (not Balance Transaction Sources) | Read | `/payment_intents/{id}` with `balance_transaction` expanded for Stripe's fee |
| Charges and Refunds | Write | `/charges/{id}`, `/refunds`, `/refunds/{id}` |
| Customer Sessions | Write | `/customer_sessions` |
| Customers | Write | `/customers`, `/customers/{id}` |
| Payment Disputes | Read | `/disputes`, `/disputes/{id}` |
| Payment Intents | Write | `/payment_intents`, `/payment_intents/{id}`, `/payment_intents/{id}/confirm`, `/payment_intents/{id}/cancel` |
| Payment Methods | Write | `/payment_methods/{id}`, `/payment_methods/{id}/detach` |
| Setup Intents | Write | `/setup_intents`, `/setup_intents/{id}` |
| Webhook Endpoints, Event Destinations | Write | `/webhook_endpoints`, `/webhook_endpoints/{id}` |

All paths start with `/v1`. Reads use `GET` and writes use `POST`. `{id}` is the resource ID.

The gateway needs webhook access to create and update its webhook. Stripe warns that this permission also allows the key to
read event data.

[Credential checks on save](verification.md#webhook-continuity) use `/account` to verify the Stripe account. Move checks each
installed Stripe Gateway key against AE Stripe's saved account.

The Payment Element and account setup offer only a new card and Link, the methods saved payments
and Auto Pay can charge later. Link must stay on in the Stripe Dashboard (it is on by default).
Link shows as a small button with only its mark, so the main button stays the obvious action. On the
invoice it always sits below Pay. **Link wallet** decides where it sits in account setup. By default
that form offers two choices: the Link wallet first, then "or add a card" and the card fields with Save card. The
other choices put Link inside the card fields, with or without the customer's email filled in.
Stripe's card terms are hidden because the form's own consent line covers saving.
The Payment Element does not list saved methods again: Paymenter's invoice page lists them beside it.
It and the Link button name the business from Paymenter's **Company Name** setting; when that
is empty, Stripe uses the Stripe account's name.
The **Save this card for next time** checkbox (it also covers Link) starts unchecked; checking it sets
`setup_future_usage=off_session` only after the owner submits consent. Unchecked
submission clears it. The save control is available only when the Element
reports a card or Link selection; changing to another method clears the opt-in. Stripe's own saving control is disabled to keep this one
consent path. Successful opted-in card/Link payments create/update one native
agreement per user, gateway and payment-method ID.
The agreement is saved when the payment confirms or returns from the bank; the
`payment_intent.succeeded` webhook saves it again if that step failed.
Choosing Link or Save card in account setup records `off_session_v3` agreement to saving and redisplay before confirming the SetupIntent. Saving a card,
in account setup or at checkout, does not by itself link it to services or turn on Auto Pay. Only the
customer's separate [Auto Pay](auto-pay.md) consent does that.

Checkout redisplay is off. Where a method is redisplayed, only methods Stripe permits appear. This fork sets
`allow_redisplay=always` after explicit checkout consent or account setup. Legacy
methods with unspecified consent may remain hidden: customers should reauthorize
in **Account > Payment methods**.
Removal in the Payment Element is disabled because native agreements may still
reference a method. Remove methods through Paymenter's account interface.

Link labels use Stripe's Link email, then its billing email, and otherwise
`Link`; no account-email substitution or invented card digits. Cards retain the
upstream brand, last four and expiry labels.

All webhooks require raw-body HMAC validation and timestamps within five minutes. Keep server time synchronized.
Successful transactions cannot be downgraded by delayed events.

## Disabling the gateway

Switching off AE Stripe stops new payments and charges, including saved-card Confirm replays. Refunds already
owed to customers still go out, both immediately and on schedule. The worker checks payments already sent,
records their results, [recovers pending fees](verification.md#fees) and retires interrupted sends.

Signed events for a recorded payment still update its status, fees, disputes, fraud warnings and refunds.
If a refund later fails, the gateway replaces its own return with account credit or corrects the recorded
outside refund and tells staff.

While disabled, AE Stripe returns 503 for unrelated events. When a signed refund, dispute or fraud warning
names only a charge, AE Stripe reads the charge to identify the payment. A failed request during this ownership
check also returns 503 so Stripe can retry. This response covers only that initial lookup. Deleting the gateway
removes its webhook address from Paymenter.
