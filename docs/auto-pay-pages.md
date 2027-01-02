# Auto Pay on pages

Read this when a theme or panel shows the Auto Pay switch, offers payment with a saved card or tells a customer when a
card is charged. The rules are in [Auto Pay](auto-pay.md). Get the gateway with
`ExtensionHelper::getExtension('gateway', 'AeStripe')`, and check ownership and holds before every charge.

## Show the state

| Read | Use |
| --- | --- |
| `autoPayDefault($user)` | Null is Off. Otherwise `agreement_id` is the account's card. Don't derive consent from anything else. |
| `autoPayCard($user)` | The chosen card, also while Off. It is a preference, not a permission. |
| `autoPayConsent($cardLabel)` | The words and Terms link to show, and the `version` to send back. Leave the label out for a new card. |
| `autoPayOffered($user)` | Whether Turn on may stand beside a payment. False when `turnOnAutoPayAndPay()` would refuse. |
| `autoPayCoversInvoice($invoice)` | Whether Auto Pay will pay this invoice. Null while Off, false for a new order, ended retries, a held payment, a pause, or a renewal whose authority is gone. An answer Domains could not give leaves it true. |
| `autoPayFirstCharge($invoice)` | The card, day, zone and first moment of a due-date renewal, or null. |
| `autoPayRetryAt($invoice)` | When the next try is planned (epoch seconds), or null. Show the day in the customer's zone. It is a plan, not a promise: a hold can stop it and a late worker can still run it. |
| `autoPayTryDays($firstDay, $cutoff)` | The days a due-date renewal would be tried with today's setting, as `Y-m-d` in the zone of `$firstDay`. No invoice needed. |

For `autoPayTryDays`, pass the due day and a cutoff in epoch seconds: Domains' `cutoff`, or for a native service the
start of its planned suspension day in the shop zone. One day means no time for another try. An empty list means the
cutoff comes first. Don't use it for renewals charged at issue.

With one saved card, use it. With several, keep the customer's choice. With no choice yet, use the oldest, so a new card
can't silently replace the one shown. Show On while any service is linked, name the card of the newest link, and say so
when links use different cards.

## Switch it

POST JSON to `route('extensions.gateways.ae-stripe.auto-pay-default')` with the session, `Accept: application/json` and
`X-CSRF-TOKEN`:

```json
{"enabled":true,"agreement_id":123,"consent":true,"version":"auto_pay_account_v4"}
```

- Send the `version` that came with the words the customer saw. Any other is refused. Every On needs fresh consent, also
  for a card already saved. `agreement_id` is Paymenter's numeric ID.
- Off is `{"enabled":false}`. `{"agreement_id":123}` alone saves the card choice and no consent. While Auto Pay is On
  that is refused with 409: changing the card needs the full On request.
- A 200 has `ok`, and for a switch `enabled` and `services`, the number linked. A 409 has a `message` for the customer.
  Keep the control as it was on an error.
- Staff set a card with `staffSetAutoPayCard($user, $agreement, $staffId, $customerAgreed)`. Without the customer's
  agreement it can't turn Auto Pay on.

### Replacing the Auto Pay card

Offer Replace only on the account's card, and only when the gateway defines `AeStripe::REPLACE_CARD`. Use its numeric
ID, also when the theme groups copies of a card.

- **New card or Link:** call `createBillingAgreement($user, $replaces)`. The form shows consent and the removal notice.
  Keep both visible with the buttons. Without the second argument it is a plain Add card.
- **Another saved card:** show `autoPayConsent($cardLabel)` and "We'll remove your old card." Send the On request with
  the new `agreement_id` and the old ID in `replaces`. Then show the `message` and reload. A 503 means Stripe could not
  check the card and nothing changed.

Replace never pays an invoice. It ends planned retries and moves recurring services to the new card. If the customer
changes Auto Pay during the bank check, the card is saved and the later choice stands. Entering the same card only
refreshes it and keeps a renewal retry that is waiting. See [removal after
replacement](saved-cards.md#removal-after-replacement).

## Pay with a saved card

Pass the amount the customer saw. A different balance is refused under the payment lock, also after an interrupted send
or when a newer payment replaced the first.

| Call | For |
| --- | --- |
| `payAccepted($invoice, $amount, $agreement)` | One payment whose result the page shows, as `id` and `status`. |
| `chargeAccepted($invoice, $amount, $agreement)` | The same charge as a yes or no, which throws on refusal. |
| `chargeAutoPayAccepted($invoice, $amount, $agreement)` | Open invoices of an account that has Auto Pay on. Checks the Auto Pay card too. |
| `turnOnAutoPayAndPay($user, $agreement, [[$invoice, $amount], ...], $version)` | Turn on and pay in one dialog. |
| `charge()` | Renewals and recovery, which have no accepted amount. |

| `status` | Meaning | Page |
| --- | --- | --- |
| `paid` | The invoice is paid. Only a charge confirmed here has `charged`. | Claim no amount without `charged`. |
| `cancelled`, `pending` | It did not settle as paid. | Reload the invoice. |
| `processing` | The payment is on its way. | Offer no payment. |
| `failed` | No money moved. `message` says why. | Offer another payment. |
| `bank_check` | The bank asks the customer to confirm. | [Open it](#bank-checks). |
| `checking`, or any other or lost answer | The outcome is unknown. | Offer no payment. |

A second call for the same invoice never charges it twice.

### Turn on and pay

Call it once with the invoices oldest first. Only offer it when the gateway has the method.

1. It charges the first invoice. If that fails, Auto Pay stays off. Keep the dialog open and show `message`.
2. The consent is stored on that payment. Recording its success turns Auto Pay on. An earlier payment made without the
   consent doesn't.
3. Then it pays the rest. While the first payment is processing, the others wait for the customer.

It returns `enabled`, `invoices` and `message`. Each entry has the invoice's `id` and `status`. Unlike in the table
above, a bank check or a refusal leaves `status` at the invoice's own, such as `pending`, so look at these first:

- `bank_check` on an entry: the bank asks the customer to confirm.
- `message` on the result: why the first payment failed, or why Auto Pay is not on yet.
- `message` on a later entry: why that invoice was not paid. The result's own `message` is then null.

### Bank checks

Open `bank_check` with Stripe.js: `handleNextAction({clientSecret: bank_check.secret})` under `bank_check.key`. Only the
invoice's customer gets one, and a newer Pay replaces a check left open. Whether or not the check passed:

- **First invoice of Turn on and pay:** send the same request again with `intent` set to `bank_check.body.intent`. It
  acts on that payment only and never starts one. It confirms, returns `bank_check` while still open, or gives the
  refusal. After a later Off the payment stands and Auto Pay stays off. A new try needs a new Turn on.
- **Any other invoice:** POST `bank_check.body` as JSON to `bank_check.url` with the page's `X-CSRF-TOKEN`. `succeeded`
  includes `invoice_status`, `processing` is on its way and `requires_action` still needs the customer. Offer another
  Pay only after a confirmed decline. Open several checks one after the other.

## Stripe Link

Both payment forms leave Link on, so customers can pay with or save a Link wallet. Stripe's own sign-up box, "Save my
information for faster checkout", is ticked by default
([Stripe](https://docs.stripe.com/payments/link/payment-element-link#enable-accelerated-sign-up)). It signs the customer
up with Stripe and is not our saving consent. Browser tests that type into Stripe's form untick
`input[name="linkOptIn"]` inside the Stripe frame, so they need no phone number.
