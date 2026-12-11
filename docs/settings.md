# Settings and behavior

- **Stripe restricted API key**: encrypted server key. Grant the resource permissions
  below and confirm access in a test account. This fork pins `2026-11-18.endive`.
- **Stripe publishable key**: same account and test/live mode as the server key.
- **Send address and phone to Stripe**: off by default. Includes optional address,
  phone and company details for Stripe Tax and addresses on Stripe receipts. Customer creation failures stop checkout rather than
  falling back to an anonymous PaymentIntent.
- **Request 3D Secure for domain purchases**: on by default. When the customer pays an invoice
  for a domain registration or transfer, the PaymentIntent sets
  `payment_method_options[card][request_three_d_secure]=any`. Renewals and automatic charges never do,
  since no customer is there to answer.
- **Request 3D Secure for payments over**: 200 by default; clearing the field turns it off. A card payment the
  customer makes now for more than this amount asks for 3D Secure the same way. The amount is compared in the
  invoice's own currency, with no conversion. A saved-card payment that asks, by either setting, confirms with
  the customer present, so a bank step finishes on the invoice's card form.
- **Stripe webhook signing secret**: encrypted endpoint signing secret; never expose it
  in browser markup. CustomerSession and intent client secrets are user-scoped
  capabilities supplied only to the invoice owner.
- **Revoke previous signing secrets**: off, and cleared after each save. If a secret leaked, save its replacement
  with this checked to stop accepting every earlier secret at once instead of after the
  [overlap](verification.md#webhook-continuity).
- The gateway editor never sends a saved API key or signing secret to the page. Both fields
  are masked and show only the last four characters of the saved value. Leave a field blank
  to keep its saved value; type a new value to replace it.

## Stripe API permissions

All paths start with `/v1`. Read uses `GET`; write uses `POST` unless marked `DELETE`.
`{id}` is the resource ID. Migration account reads use both gateways' keys.

| Resource | Read | Write |
| --- | --- | --- |
| Accounts | `/account` (checked on every save) | None |
| Balance transactions | Expanded on `/payment_intents/{id}` | None |
| Charges | `/charges/{id}` | None |
| Customer Sessions | None | `/customer_sessions` |
| Customers | `/customers/{id}` | `/customers`, `/customers/{id}` |
| Invoice Payments | `/invoice_payments` | None |
| Invoices | `/invoices/{id}` | `/invoices/{id}`, `/invoices/{id}/finalize`, `/invoices/{id}/pay` |
| PaymentIntents | `/payment_intents/{id}` | `/payment_intents`, `/payment_intents/{id}` |
| Payment methods | `/payment_methods/{id}` | `/payment_methods/{id}`, `/payment_methods/{id}/detach` |
| Refunds | `/refunds` | `/refunds` |
| Products | `/products/search` | `/products` |
| SetupIntents | `/setup_intents/{id}` | `/setup_intents`, `/setup_intents/{id}`, `/setup_intents/{id}/cancel` |
| Subscription items | None | `/subscription_items/{id}` |
| Subscription schedules | `/subscription_schedules/{id}` | `/subscription_schedules`, `/subscription_schedules/{id}`, `/subscription_schedules/{id}/release` |
| Subscriptions | `/subscriptions/{id}` | `/subscriptions/{id}`, `DELETE /subscriptions/{id}` |
| Webhook endpoints | `/webhook_endpoints` | `/webhook_endpoints`, `DELETE /webhook_endpoints/{id}` |

The Payment Element and account setup offer only a new card and Link, the methods saved payments
and Auto Pay can charge later. Link must stay on in the Stripe Dashboard (it is on by default).
With **Link at checkout** set to the small button, Link shows only its mark, so the main button stays
the obvious action. On the invoice it sits below Pay. Account setup offers two choices under one
consent line: the Link wallet first, then "or add a card" and the card fields with Save card.
Stripe's card terms are hidden because the form's own consent line covers saving. An unfinished
account SetupIntent from an earlier release that offers other methods is cancelled and replaced when
the form opens. The Payment Element does not list saved methods again: Paymenter's invoice page lists them beside it.
It and the Link button name the business from Paymenter's **Company Name** setting; when that
is empty, Stripe uses the Stripe account's name.
The **Save this card for next time** checkbox (it also covers Link) starts unchecked; checking it sets
`setup_future_usage=off_session` only after the owner submits consent. Unchecked
submission clears it. The save control is available only when the Element
reports a card or Link selection; changing to another method clears the opt-in. Stripe's own saving control is disabled to keep this one
consent path. Successful opted-in card/Link payments create/update one native
agreement per user, gateway and payment-method ID, serialized by user-row lock.
The agreement is saved when the payment confirms or returns from the bank; the
`payment_intent.succeeded` webhook saves it again if that step failed.
Choosing Link or Save card in account setup records `off_session_v3` agreement to saving and redisplay before confirming the SetupIntent. Saving a card,
in account setup or at checkout, does not by itself link it to services or turn on Auto Pay. Only the
customer's separate [Auto Pay](auto-pay.md) consent does that.

Checkout redisplay is off. Where a method is redisplayed, only methods Stripe permits appear. This fork sets
`allow_redisplay=always` after explicit checkout consent or account setup. Legacy
methods with unspecified consent may remain hidden: customers should reauthorize
in **Account > Payment methods**. The optional [migration redisplay step](migrating-from-bundled.md)
covers only adopted bundled methods with attested explicit setup consent; it does
not infer consent for other legacy imports.
Removal in the Payment Element is disabled because native agreements may still
reference a method. Remove methods through Paymenter's account interface.

Link labels use Stripe's Link email, then its billing email, and otherwise
`Link`; no account-email substitution or invented card digits. Cards retain the
upstream brand, last four and expiry labels.

A disabled or missing fork validates the signature, then answers 503 with a constant
log message, without parsing payloads or calling Stripe; Stripe retries the event. Enabled webhooks require
raw-body HMAC validation and timestamps within five minutes. Keep server time
synchronized. Successful transactions cannot be downgraded by delayed events.
