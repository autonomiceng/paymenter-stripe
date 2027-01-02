# Settings

Read this to fill in the gateway form, or before you change a setting. `Stripe/Settings.php` owns the fields and their
defaults. [Conventions](conventions.md#small-changes) says what a new field needs and which tests to run.

| Setting | What it does |
| --- | --- |
| Restricted key | The server key, stored encrypted, with the [permissions below](#stripe-api-permissions). |
| Publishable key | From the same account and mode as the restricted key. |
| Webhook secret | The endpoint's signing secret, stored encrypted. Leave it blank for a new endpoint, which is created when you save. If this shop's webhook is already in Stripe, copy its secret from there. |
| Stop accepting old secrets on save | For a leaked secret: save its replacement with this checked, and every earlier one stops at once. Otherwise they stop 72 hours after the new one is [first used](verification.md#webhook-continuity). Off again after each save. |
| Send address, phone and company name to Stripe | Off by default. Sent only when the Stripe customer is created. The company name becomes its description. If creating the customer fails, checkout stops. |
| Charge saved cards | When Auto Pay charges: when the invoice is issued (default), or at 9 a.m. on its due date. For domains, install a compatible Domains release first. See [timing](auto-pay.md#renewal-timing). |
| Days between tries | The wait after a temporary refusal, 1 to 7 days, default 2. Running schedules keep theirs, and domain renewals charged at issue keep 48 hours. |
| 3D Secure | [Which payments](#3d-secure) ask the customer's bank. |
| Lost dispute fee | Blank or 0 adds nothing. Otherwise a [lost dispute's bill](disputes.md#the-bill-for-a-loss) gets a second line for this amount, in the invoice's currency without conversion. |
| Link wallet | Where Link stands on the Add card form: first, above "or add a card" (default), or inside the card fields, with or without the customer's email. On an invoice it is always below Pay. |

The form never sends a saved key or secret to the page. It shows the last four characters. Blank keeps the saved value.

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

All paths start with `/v1`. Reads use `GET` and writes use `POST`. `{id}` is the resource ID. The gateway creates and
updates its own webhook. Stripe warns that this right also lets the key read event data. A save, and Move, use
`/account` to check that a key belongs to the same Stripe account.

## 3D Secure

- **Domains or large payments** (default): an invoice for a domain registration or transfer, or any payment over **Large
  payments are over** (200 by default, at least 1). The amount is compared in the invoice's currency, without
  conversion.
- **Every customer payment**: any amount.
- **Let Stripe and the bank decide**: AE Stripe never asks. The bank, Stripe or your Radar rules still can.

Automatic charges and staff payments never ask, because no customer is there to answer. With a saved card, the bank's
step opens in the page where the customer paid. Paying again with the same card, balance and Auto Pay choice goes on
with that step. Any other Pay of theirs cancels it first, and one for a balance that is no longer due is refused. A
staff payment waits until it ends.

## Saving a card and consent

- The payment form offers cards and Link, because those can be charged later. Keep Link on in the Stripe Dashboard.
  Paymenter's invoice page lists the saved methods beside it, so the form doesn't repeat them.
- **Save this card for next time** starts unchecked and covers Link too. Only a submitted, checked box sets
  `setup_future_usage=off_session`. Choosing another method clears it. Stripe's own saving control is off, so there is
  one consent.
- Adding a card under **Account > Payment methods** records `off_session_v3` consent before the setup is confirmed.
- Neither links the card to a service or turns on Auto Pay. Only [Auto Pay consent](auto-pay.md) does.
- The card is saved when the payment confirms or the customer returns from the bank, and again by the
  `payment_intent.succeeded` webhook if that failed. There is one agreement per user, gateway and Stripe method.
- Cards saved with consent get `allow_redisplay=always`. Older methods without it may stay hidden: the customer adds the
  card again. Customers remove cards through Paymenter, never in Stripe's form, because a service may use them.
- Link shows Stripe's Link email, then its billing email, otherwise `Link`. It never shows the account's email or
  made-up card digits. Stripe's form names the shop from Paymenter's **Company Name**.
- Client secrets go only to the invoice's owner.

## Disabling the gateway

Switching it off stops new payments and charges, and confirmations of saved cards. Refunds already owed still go out.
The worker still checks payments already sent, records their results and [fees](verification.md#fees), and retires
interrupted ones. Signed events for a recorded payment still update its status, fees, refunds, disputes and fraud
warnings. If our own refund fails later, the customer gets account credit, unless a dispute or an outside refund on the
payment [needs staff first](receipt-returns.md#how-a-return-runs). An outside one is corrected and staff are told.

Other events get 503. When an event names only a charge, AE Stripe reads it to find the payment, and a failed read also
answers 503 so Stripe retries. Deleting the gateway removes its webhook address.
