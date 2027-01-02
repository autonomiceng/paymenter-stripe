# Auto Pay

Read this before changing who may be charged without being present, and when. Pages that show or switch Auto Pay use
[Auto Pay on pages](auto-pay-pages.md).

Auto Pay covers all recurring services on an account, new ones included. Saving a card or paying an invoice never turns
it on. Turning it on never charges an open invoice.

| To change | Start in | Run |
| --- | --- | --- |
| Consent, the account's card, staff changes | `AutoPay/Account.php`, `AutoPay/Enrollment.php` | `PAY_OFFLINE_SUITE=auto-pay-consent php -n tests/run.php` |
| A new service taking over Auto Pay | `AutoPay/Inheritance.php` | The same |
| When a renewal is charged or retried | `AutoPay/Renewals.php` | `PAY_OFFLINE_SUITE=charge-attempts php -n tests/run.php` |
| Turn on and pay | `AutoPay/TurnOn.php` | The same |

## Consent records

The user's `ae_stripe_auto_pay` row has the card and, while Auto Pay is on, the consent version, when the customer
accepted, the choice count at that time, and `consent_staff_id` when staff took it by phone or acted as the customer.

- On links every recurring, uncancelled service of the user to the card, under the user lock. Off clears the consent,
  unlinks every service and keeps the card as the choice. Both stop a renewal retry that waits on an open invoice.
  Removing the card deletes consent and choice and unlinks its services.
- A consent stays valid when the words change: a new `auto_pay_account_` version applies to new consents. **Words that
  ask for more need a new scope name**, so customers must agree again. Then `autoPayDefault()` is null for an older
  consent and new services don't inherit it, but linked services still renew.
- The audit log keeps every consent and staff card change as `ae_stripe_auto_pay_consent`, and each end as
  `ae_stripe_auto_pay_off` with the reason `turned_off`, `card_removed` or `disputed`. The audit's user is who acted.
- Services that were linked one at a time keep their card and still renew. The switch shows On for them.
- Stripe subscriptions keep their own billing.

## New services

A new recurring service without a chosen card or subscription waits for the account's card until its order commits. The
minute worker finishes what the callback missed. It waits while payments are paused or the card is being removed, and
the service and invoice say so. Every try checks consent, owner, subscription, plan and card again. Auto Pay off, a
cleared or changed card, staff opt-out and a new owner cancel it at once, and nothing in it can turn Auto Pay back on.
The staff Billing Agreement field offers Turn off Auto Pay, because an empty field can't tell None from an unrelated
save.

## One-time-only accounts

Another extension turns Auto Pay off with `turnOffAutoPay(User $user)`: no Stripe call, safe to repeat. It removes cards
separately with `cancelBillingAgreement()`. To limit an account to one-time payments, bind `Contracts\AccountPolicy` in
the container. Unbound, no account is limited.

For a limited account the pay dialog offers no Save or Auto Pay. Saving, Add card, Auto Pay on, turn on and pay, and
every new saved-card debit are refused before Stripe is called, renewals and retries included. A payment or setup that
had already started still settles, but keeps no card and turns nothing on. The card Stripe attached is detached, and
retried if that fails.

## Renewal timing

**Charge saved cards** decides when. At issue is the default. **On the invoice due date** makes newly issued renewals
wait for 9 a.m. on that day. The five-minute worker catches up after downtime. An optional `Contracts\RenewalCalendar`
gives the zone and a service's due day. Without it the shop's zone and the service's expiry day apply.

- A changed due day, currency or paid term, or a higher total or balance, stops the collection. Partial credit lowers
  the debit. A card's past printed date doesn't block a try.
- If an outage outlasts the first charge window, invoice staff get one dashboard notice and `needsStaff()` lists the
  invoice. Check for payments and contact the customer about what is unpaid.

Auto Pay tries up to three more times, only after a temporary refusal that took no money.

| Renewal | Days between tries | Last moment |
| --- | --- | --- |
| Native, at issue | The setting, 1 to 7 days, default 2 | Before the original due date begins. One issued on or after its due date gets one debit and no retry. |
| Native, on the due date | The setting | Three intervals and one day after the due date, or the planned suspension if sooner. With 5 days: tries on days 5, 10 and 15, closed as day 16 starts. |
| Domains, at issue | 48 hours | Domains' cutoff |
| Domains, on the due date | The setting | Domains' cutoff. Due 14 days before expiry with a cutoff 2 days before: days 0, 5 and 10 with a five-day interval. |

Each schedule keeps the interval it started with. One saved without an interval keeps 48 hours, and a due-date Domains
one keeps a single retry. Keep a compatible worker installed until such schedules have ended.

## Refused renewals

- A Stripe block or no-retry advice on the payment error or its charge ends the tries. If the charge can't be read, the
  payment error decides. A later webhook can check it again, and stops only the retry waiting on that payment.
- Paymenter's "Payment failed" mail tells the customer. If a later check ends the tries, the customer and invoice staff
  are told once. Only staff see the detailed reason. A refusal that left no payment gets a notice of ours.
- Before each retry, locked reads check the balance, items, owner, active service, unchanged expiry, cancellation and
  the same active card on **each service**. Changing or removing the card ends the schedule.
- Each retry is a new payment. An interrupted one goes on with the same payment and doesn't use up a try. It keeps the
  renewal's original cutoff. Payment,
  cancellation and a customer's own Pay end automatic collection.
- A payment that is processing, waits for the bank or has no answer goes to [recovery](held-payments.md), never to the
  retry timer.
- A sent confirmation can't be recalled: an Off that commits meanwhile can lose the race, and normal refunds apply.
- No old failed invoice is enrolled later. A missing due date fails closed.

Native `app:cron-job` creates and charges renewals. The scheduled callback `ae-stripe:charge-attempts` recovers payments
and starts retries. It is not an Artisan command.

## Retained Domains renewals

`DomainsRenewal.php` is the only class that knows Domains. Install a Domains release that binds
`Paymenter\Extensions\Servers\Domains\Contracts\RenewalAuthority` before this one. Only `chargeDomainsRenewal` starts
this collection, and returns follow the [caller contract](receipt-returns.md#caller-contract).

- `renewalAutoPayContext(int $invoiceId): ?array` returns `service_id`, `agreement_id`, `operation_id`, `operation_key`,
  `generation` and `cutoff` (Unix time), or null when collection is not allowed. It is read outside the payment
  transaction.
- `renewalAutoPayStillAllowed(int $invoiceId, array $expected): bool` is asked under the payment locks, before the first
  reservation and before each confirmation. It must use current reads and take no conflicting lock.
- A missing or broken authority refuses collection and is reported as an error. A waiting retry keeps its schedule until
  it is back. A no from Domains is not an error.
- Domains freezes `autoPayGeneration($user)` when it issues the invoice and compares it later. It is a plain read, so
  both times read it under the owner's lock. It counts Auto Pay
  choices, so Off and On again changes it even for the same card, and doesn't permit charging old debt.
- `autoPayTiming($invoice)` gives the first charge (`first_at`, `zone`, `day`) to freeze at issue, or null when charging
  at issue.
