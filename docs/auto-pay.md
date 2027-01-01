# Auto Pay integration

Auto Pay covers all recurring services on the account, including new ones. Saving a card
or paying an invoice alone leaves Auto Pay unchanged. Customers and staff see the same
consent terms.

## Account switch (theme integration)

Resolve AE Stripe through `ExtensionHelper::getExtension('gateway', 'AeStripe')`.
Read `autoPayDefault($user)`: null means Off; otherwise `agreement_id` identifies the
account card, a native BillingAgreement. Read `autoPayCard($user)` for the chosen numeric
agreement ID while Off as well as On. This preference grants no charging consent.
Do not derive consent from boolean properties or old Stripe metadata.

Show an Off switch for Auto Pay. When asking for consent, render the text and Terms link
from `autoPayConsent($cardLabel)`. For a new card, leave out the label. Use the only saved card
when there is just one. With several cards, retain the customer’s choice. With no choice yet, use the oldest saved method so
adding a new card or Link cannot silently replace the displayed card. Open invoices are not
charged by turning it on; offer Pay now for those.

To pay an open invoice the customer accepted with a saved method, call
`chargeAccepted($invoice, $amount, $agreement)` with the amount they saw. It is the
saved-method charge with an accepted amount stored in the payment reservation before
Stripe requests. Confirmation refuses a different balance under the payment lock
("The amount due changed."), including after interrupted creation or replacement.
A page that shows each payment's result calls `payAccepted($invoice, $amount, $agreement)` instead. It makes the same
charge and returns `id` and `status`:

| `status` | Meaning | Page |
| --- | --- | --- |
| `paid` | The invoice is paid | Only a new charge confirmed here has `charged`, in invoice currency units. Count other paid invoices without claiming an amount. |
| `cancelled`, `pending` | The invoice did not settle as paid | Reload the invoice |
| `processing` | The payment is on its way | Offer no payment |
| `failed` | No money moved; `message` says why | Offer another payment |
| `bank_check` | The bank asks the customer to confirm | Open `bank_check` as for a later invoice below |
| `checking` | The outcome is not known yet | Offer no payment |

Treat any other answer, such as a lost response, as `checking`. A second call for the same invoice never charges it
twice. Check ownership and holds first, as for every charge.

For the account Auto Pay open-invoice offer, use
`chargeAutoPayAccepted($invoice, $amount, $agreement)`. It also checks the account
Auto Pay card while reserving and confirming the payment. Both transactions lock
the user first, as does changing or disabling Auto Pay.
`charge()` keeps confirming today's balance for renewals and recovery instructions
that have no accepted amount.

When the Turn on dialog also pays open invoices, call
`turnOnAutoPayAndPay($user, $agreement, [[$invoice, $amount], ...], $version)` once, with
the invoices oldest first, after checking they are the customer's own at the amounts
shown. It charges the first invoice with `chargeAccepted()` before anything turns on, so a
card that declines leaves Auto Pay off. The consent goes on that payment, and recording
its success turns Auto Pay on with the card; then it pays the rest with
`chargeAutoPayAccepted()`. Auto Pay turns on with the consent recorded on the first
payment's attempt, which a later request can reuse, once that payment goes through. An
earlier payment of the first invoice made without that consent, such as a one-time payment still processing, does
not turn it on. While the first payment is processing, the other open invoices wait for the customer to pay them. It returns `enabled`, each invoice's `id` and `status`, and a
customer `message` when the first payment or the switch failed; keep the dialog open and
show that message. Later invoice results have an optional `message` when a payment
fails. A `processing` result means the payment is pending and may have no message;
A `checking` result means the outcome is unknown. Offer no further payment in either case. When the customer's bank asks them to confirm the
first payment, that invoice's result also has `bank_check`: open it with Stripe.js
`handleNextAction({clientSecret: bank_check.secret})` under `bank_check.key`. Whether or
not the check passes, send the same request again with `intent` set to
`bank_check.body.intent`. That request acts on that payment only: it sends the Confirm a
passed check allows, returns `bank_check` again while the check is still open, and gives the
refusal `message` when the check failed or the payment was replaced. It never starts a
payment, so a new attempt needs a new Turn on. Auto Pay turns on only with that payment's own
consent: after a later Off the payment stands, Auto Pay stays off and the `message` says so.
Once Auto Pay is on with that card, it pays the other invoices. A later invoice's result can have its own
`bank_check`. Open each in turn the same way, then POST `bank_check.body` as JSON to `bank_check.url` with the page's
X-CSRF-TOKEN, whether or not the check passed. That confirms the one payment and returns its `status`: `succeeded` reports the updated
`invoice_status`, `processing` is on its way and `requires_action` still needs the customer to confirm that payment.
Only a confirmed decline offers another Pay. It never charges
another invoice and carries no Auto Pay consent. Only the invoice's customer
gets `bank_check`. A newer Pay
of theirs replaces any check they left pending. Themes must require `turnOnAutoPayAndPay()`
before offering to pay open invoices from the Turn on dialog.

Read `autoPayOffered($user)` before offering Turn on beside a payment: false when
`turnOnAutoPayAndPay()` would refuse it (Auto Pay is on, a service that isn't cancelled is
linked to a saved card, the customer pays one time only, or payments are paused).

Read `autoPayCoversInvoice($invoice)` before saying whether Auto Pay pays an open
invoice: null while Auto Pay is off, true while a renewal charge or retry is planned for
it, false otherwise (a new order's first invoice, a renewal whose retries stopped, a
payment staff must check, or payments paused for the whole gateway). A retry still to come
also needs its authority now, with the same check as `autoPayRetryAt()`: Auto-renew turned
off at Domains, a changed card or a cancelled service makes it false. An authority Domains
could not give leaves it true.

Read `autoPayRetryAt($invoice)` for the time (epoch seconds) the next try of a declined renewal invoice is scheduled.
Show its day in the customer's own time zone. It is null when the retries stopped, Auto Pay is off, the invoice was paid,
its card changed, payments are paused, or the time has passed. It covers hosting and Domains renewals, and a failed
payment mail built once the payment commits already reads the new time. It is a schedule, not a promise: an open return
can stop the try, and a delayed try can still run after its time has passed, until the renewal is due.

POST JSON to `route('extensions.gateways.ae-stripe.auto-pay-default')` with the normal
session, Accept application/json and X-CSRF-TOKEN:

```json
{"enabled":true,"agreement_id":123,"consent":true,"version":"auto_pay_account_v4"}
```

Send the `version` that `autoPayConsent()` returned with the words the customer saw. Every turn-on, here, in
`turnOnAutoPayAndPay()` and from the pay dialog (`auto_pay_version`), refuses any other with
"Auto Pay did not turn on. Refresh the page to review the current terms and try again."
`agreement_id` is the native numeric ID, not the Stripe reference or ULID. The account
scope requires fresh authenticated acceptance even for an existing saved card; the older
new-services-only `auto_pay_new_services_v2` record grants nothing new. Off: `{"enabled":false}`.
To save only the card preference, post `{"agreement_id":123}` without `enabled`.
This checks ownership and saves the choice without changing any account or service
charging consent. While Auto Pay is on for the account, its card is the choice: a pick of
another card alone is refused with 409, and the full On request above changes the card.
On always requires the full fresh consent request above.
A 200 returns `ok`; switch requests also return `enabled` and, when on,
`services` (how many were linked). A 409 carries a `message` to show the customer. Preserve the
control on errors.

### Replacing the Auto Pay card

Offer Replace only on the account default when the gateway defines `AeStripe::REPLACE_CARD`.
Use the default's numeric `agreement_id` even if the theme groups copies of the same card.

- For a new card or Link, call `createBillingAgreement($user, $replaces)` with that ID. The usual setup
  form displays the consent and removal notice above Replace. Keep both visible with the buttons.
  Choosing Link also confirms replacement. Calling the method with just the user still opens Add card.
- For a different saved card, show `autoPayConsent($cardLabel)` for the new choice and “We’ll remove
  your old card.” Send the On request above with the new `agreement_id` and the old ID in `replaces`.
  On success, show the returned `message` and reload the cards and Auto Pay state.
  A 503 with a `message` means Stripe could not check the new card. Nothing changed, so the customer can try again.

Replace never pays an invoice. It stops scheduled retries and switches recurring services to the new card.
If the customer changes Auto Pay during the bank check, the card is saved and the later choice stands.
Entering the original card again only refreshes it and keeps its renewal retry. See [removal after
replacement](saved-cards.md#removal-after-replacement).

### Consent records

A recorded consent stays valid when the words change: a new `auto_pay_account_` version applies to new consents, and the
saved one still says which words the customer saw. Words that ask for more than the old ones need the customer to agree
again: that release renames the scope on purpose. `autoPayDefault()` then returns null for an older consent and new
services no longer inherit it, but services already linked still renew, so the switch shows On for them as below.

The user's `ae_stripe_auto_pay` row records the card, and while Auto Pay is on, the consent version, server
acceptance time, the choice count it was given at and, in `consent_staff_id`, the staff member who took it by phone or
gave it while acting as the customer. On links every recurring, uncancelled service of the user to
the card, under the user lock; off clears the consent, unlinks every service and keeps the card as the choice.
The user's audit log keeps every consent and staff card move as `ae_stripe_auto_pay_consent`, also after off, a removed
card or a dispute. Its user is who acted: the staff member, or else the customer who agreed. The end of a consent is
`ae_stripe_auto_pay_off`: the consent as it was in `old_values`, a `reason` of `turned_off`, `card_removed` or `disputed`
in `new_values`, and who was signed in as its user, if anyone. Turning off an account without a consent adds nothing.
Stripe subscriptions keep their own billing either way.
Native Service Created records pending inheritance with each new recurring service
without a selected agreement or subscription. Binding runs after the order commits. If payments are paused or
the card is unavailable, [setup waits](#pending-setup-for-new-services). Turning Auto Pay off, clearing a service
selection or choosing another card cancels old pending work. Service Updated never reapplies account consent.
Linking charges nothing: native renewal charges happen when an invoice is issued, so open
invoices stay for the customer to pay. On and Off both stop a renewal retry waiting on an
open invoice, so the confirm can say open invoices are not charged. Removing the account card
deletes its consent and card choice and unlinks the services it paid for, so Auto Pay reads Off.

Services linked one at a time before the account switch keep their card and still renew
with it, with or without a record. Show the switch as On while any service is linked, naming
the card of the newest link, and say so when links use different cards. Off unlinks them too.

## One-time-only accounts (host integration)

Another extension turns Auto Pay off with `turnOffAutoPay(User $user)` on the gateway: the customer's Off, under the
user lock, with no Stripe call, safe to repeat. Remove cards separately with `cancelBillingAgreement()`.
To limit an account to one-time payments, bind `Paymenter\Extensions\Gateways\AeStripe\Contracts\AccountPolicy` in the
container; unbound, `oneTimeOnly()` is false for everyone. While it is true the pay dialog shows no Save or Auto Pay,
and Save at checkout, Add card, Auto Pay on, turn on and pay, and every new saved-card debit, whether a customer, a
renewal or a renewal retry starts it, are refused with their own words before Stripe is called.
A payment or card setup started earlier still settles and shows its result, but keeps no card and turns nothing on,
even when the account changes while Stripe checks the card: the card Stripe attached is detached, and a failed detach
is retried by the webhook or the saved-card notice retry.

## Renewal timing

The default is collection at issue. With **On the invoice due date**, only newly issued renewals
wait for 9 a.m. on the due date. The five-minute worker catches up after downtime.
An optional `Contracts/RenewalCalendar` supplies the zone and a service's due day.
Without it the shop zone and service expiry day apply. The term end stays separate.
`autoPayFirstCharge()` reports the card agreement, day, zone and first instant before
collection, and null for a [one-time-only account](#one-time-only-accounts-host-integration). A changed due day, currency, paid term or increase to the billed total or balance stops collection.
If a pause or outage outlasts the first charge window, invoice staff get one dashboard notice, and `needsStaff()` lists the invoice until it is paid, cancelled or has nothing left to pay, except while a payment is on its way.
Check for payments and contact the customer about any unpaid balance.
Partial credit reduces the debit. A past printed card date does not block an attempt.

**Days between tries** sets the wait after each temporary refusal, for native renewals in
either collection mode and for Domains renewals with due-date collection. Choose 1 to 7 whole days. The default is 2 days (48 hours).
Each schedule keeps the interval it started with. Older schedules without a saved
interval keep 48 hours.

For native renewals with due-date collection, the window starts on the due date and lasts three intervals
plus one day. It closes sooner if the service is scheduled for suspension.
The default window is seven days. With a five-day interval and a first refusal on
the due date, Auto Pay can try again on days 5, 10 and 15. The window closes as day 16 starts.

Domains supplies its own cutoff. With due-date collection it gets the same three more tries,
each only if it lands before that cutoff. A domain due 14 days before expiry with a cutoff
2 days before expiry is tried on days 0, 5 and 10 with a five-day interval, and on days
0, 2, 4 and 6 with two. Domains renewals collected at issue keep 48 hours. A due-date
Domains schedule saved without an interval keeps 48 hours and one more try. Keep the compatible worker installed until all schedules have ended.

### Show the plan beside billing settings

`autoPayTryDays(DateTimeInterface $firstDay, int $cutoff): array` lists the days Auto Pay would
try the card with the current **Days between tries**, if every try had a temporary refusal.
It is for renewals collected on the due date.
It needs no invoice and never calls Stripe. Days are `Y-m-d` in the zone of `$firstDay`
and include the first charge. `$cutoff` is in epoch seconds and no try lands at or after it.
The first charge alone means there is no time for another try. An empty list means the
cutoff comes before the first charge.

| Renewal | `$firstDay` | `$cutoff` |
| --- | --- | --- |
| Domains, on its due date | The due day | The `cutoff` Domains puts in its context |
| Native, on its due date | The due day | The start of the planned suspension day in the shop zone |

The native window of three intervals plus one day always holds all three retries, so only
suspension shortens that plan. Do not use this read for renewals collected at issue.

## Refused native renewal payments

Auto Pay tries up to three more times only after a temporary refusal that took no money.
With collection at issue, native cron's first saved-method charge starts the schedule,
and every retry must fall before the start of the original due date in the billing calendar.
A Stripe block or no-retry advice on the PaymentIntent
error or Charge rules out another automatic try. If the Charge lookup fails, the payment error
still decides. A later webhook can check that Charge again. A block or no-retry instruction
then stops only the retry waiting on that failed payment.

Paymenter's "Payment failed" mail and bell tell the customer about a decline, subject to their
notification settings. The panel names the next try with `autoPayRetryAt()`. If a later check
stops that try, AE Stripe notifies the customer and invoice staff once. Only staff get the
detailed reason. A refusal that leaves no payment gets an AE Stripe notice with an invoice link.
No old failed invoice is enrolled retrospectively. A newly issued renewal already due
today or earlier gets one debit at that billing run and no retries. All other authorization
checks still apply; a missing due date fails closed. Renewals first charged before their
due date retain their original cutoff, including after an interrupted attempt.

Before reserving and confirming each retry, current locked reads check the unpaid
balance, invoice items, service ownership, active recurring service, unchanged
expiry, cancellation and the same active owned AE Stripe agreement selected on
**each service**. Turning the account switch on or off stops a waiting retry at once,
and Off also unlinks every service, so later scans find nothing to retry. Turning it on
never authorizes an open invoice. Changing or removing the card also stops this schedule;
pay the open invoice.
A customer-initiated Pay takes over without the automatic retry policy.

Each due retry starts a new payment. An interrupted try resumes the same
payment and never uses another retry. Full payment, cancellation and an explicit customer Pay end automatic
collection. Processing, authentication and unknown outcomes go to recovery and review, never to the retry timer.
A claimed send is the point of no return: a switch change that commits while its confirmation is already sending can
lose that race, and normal refunds apply.

Keep Paymenter's scheduler running: native `app:cron-job` creates/charges renewals;
`ae-stripe:charge-attempts` is the scheduled five-minute callback that recovers
outstanding payments and starts eligible retries. It is not an Artisan command.

## Retained Domains renewals

Follow the close and replacement decision requirements and read receipt outcomes using the
[caller contract](receipt-returns.md#caller-contract).

Install the Domains release that binds `Paymenter\Extensions\Servers\Domains\Contracts\RenewalAuthority`
before this AE Stripe release; AE Stripe resolves that interface from the container. Only `chargeDomainsRenewal`
starts retained renewal collection. A missing or broken authority refuses collection and is reported as an error,
unlike a Domains denial; a waiting retry keeps its schedule until the authority is back. The old console dispatch is refused.
Native scheduled renewals and explicit invoice Pay are unchanged.

The published `renewalAutoPayContext(int $invoiceId): ?array` returns `service_id`,
`agreement_id`, `operation_id`, `operation_key`, `generation` and a Unix timestamp `cutoff`,
using integer IDs and generation, or null when collection is unavailable. AE Stripe reads context
outside the payment transaction. It calls `renewalAutoPayStillAllowed(int $invoiceId, array $expected): bool`
under the payment locks before reserving the first debit and before each confirmation.
Domains supplies the cutoff from its renewal calendar and revalidates authority using current
reads without taking a conflicting lock. Domains freezes issue-time permission using
`autoPayGeneration(User $user): int`, the account Auto Pay
choice count (zero before the first choice). It is a plain read: read it under the issuing
owner locks, and again in the final authority check. Turning Auto Pay off and back on
changes the count even on the same card; it does not authorize old retained debt.
The shared Stripe scheduler advances eligible retries.

## Pending setup for new services

A new recurring service waits for its Auto Pay card after the order commits; the minute scheduler finishes what the
after-commit callback missed. It waits while payments are paused or the card is being cleaned up or removed, and the
service and its invoice say so, with automatic retry and manual payment. Every try rechecks the account consent,
ownership, subscription, plan and card. Account Off, a cleared or changed selection, staff opt-out and an ownership
transfer cancel the waiting work at once; nothing it does can turn Auto Pay back on. Stripe subscriptions keep their
own billing method. The native staff Billing Agreement field offers Turn off Auto Pay, because an empty field cannot
tell a deliberate None from an unrelated save.

## Stripe Link

Both Payment Elements leave Link on (no `wallets` option), so customers can pay
with or save a Link wallet. Stripe's own Link sign-up box ("Save my information for
faster checkout") keeps its default: ticked. Stripe documents that default-on sign-up
in [Link in the Payment Element](https://docs.stripe.com/payments/link/payment-element-link#enable-accelerated-sign-up).
That box signs the customer up for a Stripe Link account; it is not this
extension's saving consent. Ticked, it may ask for a mobile number.
Automated card tests that type into real Stripe Elements untick the optional
`input[name="linkOptIn"]` inside the Stripe frame, so they need no phone number.
