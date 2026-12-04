# Verification

What the gateway guarantees and how each guarantee is checked. Topic details live in
[Auto Pay](auto-pay.md), [saved cards](saved-cards.md), [receipt returns](receipt-returns.md)
and [migrating from bundled Stripe](migrating-from-bundled.md).

Subscription cancellation, invoice finalization and webhook settings updates share provider-operation
locks. All workers must use the same database, Redis, Memcached or DynamoDB cache store and namespace,
as saved payment methods require. The lock spans provider calls and local finalization; database
transactions remain short. Cancellation runs after commit and retries every five minutes from the
service's cancelled status or cancellation request, subscription ID and marker. Unconfirmed deletion
keeps both fields; only Stripe-confirmed cancellation of that ID clears them. Pending cancellation
blocks finalization and payment, including end-of-period requests on active services. File and array
cache allow deletion only; invoice finalization and settings writes still require a shared store.
Keep Paymenter's scheduler running so interrupted or failed cancellation attempts recover.

## Offline checks

Offline, with PHP 8.3+ and Python 3:

```sh
php -n tests/run.php
find extension tests -name '*.php' ! -name '*.blade.php' -exec php -n -l {} \;
python3 tools/build_release.py --output dist/AeStripe.zip
(cd dist && sha256sum -c AeStripe.zip.sha256)
```

Upgrade through the native admin upload over an installed copy; root PHP files must declare only classes for Paymenter 1.5.9 `getExtensionType()`.

The CI native matrix (`PAY_PENDING_MATRIX=1`, see [contributing](../CONTRIBUTING.md)) runs the native
suites against a pristine Paymenter release's dependencies. A final CI job fails if any test file was
not loaded by the offline, native or browser job. `tests/native-transaction-method.php`
verifies migration, upgrade, unique key, foreign key and rollback on SQLite.
`tests/native-receipt-returns.php` covers independent allocation rows beyond the old aggregate
TEXT limit, due-work indexing, native closed-invoice event suppression and cash/credit
classification. The matrix also runs every suite in `tests/native-suites.php`; the receipt
return, reversal and review suite uses real Paymenter models, listeners and invoice transactions.
Run it alone with `PAYMENTER_TEST_APP=/path/to/pristine-release php tests/run.php --receipt-returns`.
These tests use disposable in-memory SQLite, never the installed application database.

`tests/native-auto-pay-consent.php` verifies that the minimal `{"enabled":false}` request clears
the account default with the gateway enabled or paused. This exercises the real Laravel request
validator and native property deletion; the ordinary offline Request fake skips validation.

Native pending integration is provisioned in public CI from Paymenter 1.5.9 commit
`ee729f7d99ac18942625b79f3f93d8d8b21255e8` with its locked Composer dependencies, PHP 8.4.27
and SQLite. Run `PAYMENTER_TEST_APP=/path/to/release PAY_PENDING_MATRIX=1 php tests/run.php`
to select the same isolated cases locally. `PAYMENTER_TEST_PHP` can select a local PHP wrapper.
Missing dependencies or an explicitly selected missing theme fail. The public job uses only the
public default theme, synthetic credentials and fake HTTP with stray requests forbidden. An
authorized private integration run can additionally set `PAY_NOTICE_THEME` to its pinned theme;
private theme source and credentials never enter the public workflow.

## Consent

Account setup shows one consent line above both choices: “By saving with Link or a
card, you agree to save it for future charges, including renewals.” The configured Terms link stays beside it.
It explains that Auto Pay can charge when the customer is away and saving does
not enable it. The authenticated CSRF-protected setup-consent endpoint checks the
SetupIntent's user, customer, purpose and unfinished status, then records
`off_session_v2`, authenticated user ID and server acceptance time in Stripe metadata.
Legacy forms without a version retain `off_session_v1`; a v1 authentication resume
keeps its original metadata. Both versions save only a payment method. Neither can
enroll services through a webhook or redirect. Existing agreements stay unchanged.
The line appears before the Stripe controls, so the customer reads it before
choosing. Choosing Link or Save card is the agreement: the form records consent
before it confirms, and no choice waits on a box or fails for a missing tick. The separate account switch requires fresh `auto_pay_account_v1` consent;
see [Auto Pay integration](auto-pay.md) for the theme calls and dates.

Checkout's opt-in covers card and Link only. New-card token collection and confirmation
use matching card and Link `setup_future_usage`: `off_session` when checked, `none` otherwise.
Token collection waits for Stripe.js v3's `update-end` before submitting the updated Elements.
The consent endpoint sets method-specific values to `none` when unchecked; confirmation clears top-level
future usage left by earlier versions. Saving requires
consent metadata and `off_session` for the actual method type. Bank debits are not saved by this checkout opt-in.
Offline regressions cover $10.99 with saving on/off and a bank decline with a visible, clickable
Refresh payment form action. Both method-specific options still need a live check on the pinned Stripe API version.

Pending Auto Pay setup for new services is in
[Auto Pay](auto-pay.md#pending-setup-for-new-services).

## Checkout and Stripe.js

Both payment forms stay disabled until Stripe.js, Payment Element and submit handler are
ready; initialization and confirmation errors remain in the alert for retry.
Both forms load Stripe.js through `stripe-form.blade.php`, which shares one request per page.
When Stripe.js or the Payment Element fails to load, the alert shows "Could not load the payment form.
Check your connection and try again." with a Try again button that loads the form again.
Editing the form keeps that error and Try again until the Payment Element is ready.
Try again hides the earlier Link row and clears the pay form's saving choice; events from the
released Elements cannot change the new form.
Browser-check both pay and setup views inside the theme's teleported modal (default theme `x-teleport="body"`).
Offline browser coverage in `tests/setup-modal.mjs` (CI browser matrix) checks repeated setup opens,
declines, consent failures and closing during Stripe.js loading; `tests/payment-errors.mjs`
checks the pay form's load timeout, load error, Try again and reuse of an existing tag, and both
forms' Payment Element load error, retry and late events, including a late Link confirmation.
Fresh Stripe.js loads have a 30-second bound; timed-out owned tags are removed for retry.
Reused tags keep a five-second wait and preserve the owner's tag.
After a timeout, error event or load without the library, retry skips the foreign tag and loads its own.
Each form releases
its Element and theme listeners when Alpine removes it. An unfinished account
SetupIntent is reused across opens; only a confirmed `succeeded` or `canceled`
intent permits a new attempt. A lost creation response retries the persisted key.
An unresolved creation older than 23 hours requires reconciliation of the native
`ae_stripe_setup` user property against Stripe before trying again. Do not clear an
unfinished attempt to retry. SetupIntents created before this update have no stored
retry key and cannot be recovered by the new property.
A stored intent that cannot be retrieved, including a 404 after changing API keys,
also needs reconciliation in its original Stripe account. Lookup failures never
start a replacement intent.

Saved-card Pay, checkout and cron share `ae_stripe_checkout_<invoice-id>` in native
user properties. New records have `version: 2`. Creation reserves a key and immutable
parameters before HTTP and never confirms or supplies a card. Elements attempts use default
automatic confirmation; native saved-method and bank-debit attempts use manual confirmation.
The rendered checkout never includes the PaymentIntent client secret. Only a locked confirm
result requiring authentication returns it. Opening checkout only prepares the form. Elements uses deferred `mode: payment` with the intent's integer amount and lowercase currency,
plus manual payment-method creation. It offers only card and Link (`paymentMethodTypes`),
and new Elements intents request the same types with `allowed_payment_method_types`.
Opening checkout retires an older mismatched form only after confirmed cancellation without funds;
an already open mismatched form cannot confirm a token. Processing and partial payments stay protected.

Payment Elements keep Link and its default-on sign-up box (see [Auto Pay](auto-pay.md#stripe-link));
automated card tests untick `linkOptIn` in the Stripe frame.
Submission sends a ConfirmationToken to the authenticated,
CSRF-protected confirm endpoint. Under user then invoice locks, the server retrieves
the intent, rechecks the balance, customer and active saved agreement, updates the amount,
and confirms. Locks remain held through confirmation to keep the balance and card checks valid.
Every Stripe request has a five-second timeout and a two-second connection timeout;
the four-call confirmation section is bounded by those individual request limits.
A Stripe timeout stays pending. After a saved instruction commits, statement errors and raw PDO commit errors also stay pending for automatic recovery, without a failed-payment email. A first-lock failure before reservation surfaces as a failure because nothing was saved to retry. Paused saved charges are reserved without HTTP and resume when the gateway is enabled. A changed checkout
amount or currency requires a refresh because the customer has not agreed to the new total.
Accepted saved-method quotes retain both minor units and currency through interrupted creation
and recovery. The Pay button shows the exact intent amount and currency, including resumed payments.
Elements 3DS uses `handleNextAction` and completes without another server confirmation.
The first confirm rechecks the balance; if the invoice changes after authentication starts,
the original amount can complete and any excess is automatically returned through the receipt ledger.
Failed Elements authentication is canceled on the next page load, return or failure webhook,
after retrieving the current status; a fresh attempt then permits another payment.
Native manual authentication and bank verification still reconfirm under the server checks.
After a resumed payment declines, the form requires a refresh before accepting another card;
the refreshed checkout retires the unfunded old payment before preparing a replacement. Card/Link saving consent remains explicit and method-specific.
The GET payment return compares Stripe's redirect secret before any write. Missing or wrong secrets show read-only status with an invoice link; the webhook, recovery or authenticated payment form can still finish it.

Customer creation commits its immutable payload and retry key before HTTP. An old-key
POST may start only while the claim is younger than `CUSTOMER_POST_CUTOFF_SECONDS`
(23 hours). The claim counts as expired for listing, binding or replacement only at
`CUSTOMER_RECOVERY_AFTER_SECONDS` (25 hours). Stripe can keep processing after our
client timeout: the two-hour gap allows that delayed creation to finish. Residual:
only a Stripe processing delay above two hours could still duplicate a customer.
Between 23 and 25 hours, Pay and Add payment method retain the claim and return the
existing retry message without any provider call, including previous-customer lookup.
At 25 hours, recovery resumes so abandoned claims do not block forever.
Pay and Add payment method enumerate all customer-list pages outside database locks,
matching owner metadata and the new claim's `ae_stripe_customer_claim` marker. A unique
match is bound; a complete listing with no match permits a fresh claim. An empty search
result is never used. Legacy claims without a marker match the unique owner-metadata
customer other than the previous binding. Claim and binding ownership are rechecked
under the same user scope before replacement or finalization. Lookup failures preserve
the claim for retry. Multiple matches require reconciliation of that property's customer
binding: the system cannot infer which of several legacy customers owns the lost response.

Customer setup failures stop checkout with a plain retry message. A rejected Customer
Session request logs only the invoice ID and HTTP status; checkout still accepts a
new payment method without saved-method redisplay. Permanent saved-method customer
mismatches are logged and acknowledged after settlement. Transient request and local
persistence failures remain retryable; retries preserve one payment and one agreement.
Verify Customer Session failure and recovery in the sandbox as well as normal redisplay.

Checkout references (read for the deferred integration):
- https://docs.stripe.com/payments/finalize-payments-on-the-server?platform=web&type=payment
- https://docs.stripe.com/js/elements_object/create_without_intent
- https://docs.stripe.com/payments/payment-element/migration-ct
- https://docs.stripe.com/api/payment_intents/confirm
- https://docs.stripe.com/api/payment_intents/update
- https://docs.stripe.com/api/payment_intents/cancel

Offline Elements checks use local Stripe.js and HTTP fixtures. They do not prove Stripe accepts the new automatic token flow, CustomerSession tokens, saving options, 3DS completion or redirects. A fixture rejects the manual/Elements pairing using the observed live error; it is not provider acceptance evidence. Validate those combinations in test mode on the pinned API version before release.

## Settlement and locking

Tests execute the gateway with PHP-only model, lock and HTTP fakes; unexpected
HTTP requests fail. No Stripe or application server is contacted. They verify
customer binding, consent, intent updates, agreement retry keys/locking, labels,
signatures, disabled handling and monotonic successful payments. Amounts use
integer minor units with half-up rounding and Stripe zero-decimal currencies
(including the UGX/ISK whole-unit, two-decimal API compatibility representation);
subscription price updates preserve service quantity. Setup subscriptions skip services
already linked to Stripe, repair an interrupted listener marker write, and persist immutable schedule payloads and SetupIntent/service
retry keys before remote creation. Completed schedule IDs survive local write failures;
unresolved attempts older than 23 hours require reconciliation, not another schedule.
Subscription invoice creation binds a single pending related invoice in Stripe metadata
before finalizing/paying, recovering the current immutable binding on retries; ambiguous creation and unbound success events require manual
reconciliation. Success requires that exact related invoice, the same owner and matching
currency. A bound paid invoice retains a late successful payment; a bound closed
invoice returns the whole receipt automatically. Unbound and mismatched receipts
retain staff review. Split payments require manual reconciliation.
Both delivery paths serialize settlement on the customer and use locking current
reads to skip a successful transaction globally, so one PaymentIntent cannot settle two local invoices. A resumed
3DS attempt shows and preserves its existing consent without changing payment preferences.

Successful transactions and review records use the PaymentIntent's `amount_received`,
in its original currency. Subscription settlement retrieves the PaymentIntent before
recording it; lookup failures leave the webhook retryable. Processing and failed
transactions retain the intended `amount`. The extension does not request manual
capture. Verify differing intended and received amounts in the sandbox as well.

Unresolved subscription successes retain one `ae_stripe_subscription_review`
entry per Stripe invoice in System > Audits. This covers
missing services or bindings and incomplete or split payments. Review the Stripe
invoice before applying money. Refund events for owned receipt allocations are handled; other refund and dispute reconciliation remains outside this flow.
Offline concurrency tests interleave deliveries before lock acquisition; validate
real database exclusion, migration upgrades, scheduler discovery and staff inbox
delivery in the Paymenter sandbox before release.

Overpayments and payments on closed invoices are returned automatically; see
[receipt returns](receipt-returns.md#automatic-overpayment-returns).

## Charge recovery

A lost confirm response is recovered by intent ID, beyond key expiry. An unconfirmed
creation can be abandoned after 23 hours because it cannot have taken money. No frozen
confirmation is replayed. Native bank verification that finishes later is polled and reconfirmed without replaying a consumed token. Automatic Elements payments are read after authentication, not reconfirmed.
Definite results clear the saved agreement instruction. New confirmations retain the preceding charge ID so an earlier failed row or error cannot cancel a later unknown confirmation. Older confirmations without that baseline honor a known failure and do not retry that debit. Recovery never repeats a failed
card or bank debit. A new Pay, or the bounded native renewal retry policy in
[Auto Pay integration](auto-pay.md), can reserve a new debit after definite refusal. Authentication resumes keep
the agreement in the separate confirmation record. Recovery records definite declines
for native failed-payment notices and adds one plain customer notice with the invoice link.
Processing bank debits show pending and block another payment,
including pre-upgrade Processing transactions with no attempt property. Recorded successes
with an unpaid remainder finish their attempt so the rest can be paid. Fully settled
attempt properties are removed. Sent review-alert markers remain for durable deduplication.
Core cron treats every exception as a failed-payment email; the extension returns its required
boolean for pending/uncertain console calls and shows a pending message for customer calls.
This also means core's successful-charge counter includes pending console outcomes.

The five-minute recovery task reads unresolved payments and retries interrupted operations
using the current balance and active agreement. It stops its batch on a Stripe outage and
rotates checked records so one outage does not hold the whole queue. Keep Paymenter's
scheduler running. Notification failures are retried separately after settlement commits.
Known, unfunded automatic Elements payments awaiting authentication are checked hourly because only the customer can authenticate. Resume evidence and recovery stay enabled so a missed webhook still settles later. Manual bank verification, new unknown confirmations and money-bearing outcomes keep normal recovery.
A definite create refusal clears a no-ID creation and tells the customer how to pay. A 401/403 retains the unsent instruction; recovery resumes after access is fixed. Refused reads also retain recovery. A repeated refusal stops the batch and alerts staff once per configured key across invoices, after commit; only staff can restore Stripe access. Lookup errors never prove a charge failed.
Currency and card refusals explain the reason and permit another method or a repaired setup.
Cancellation requests have no persistent failure-cache key; replacement still needs a
Stripe-confirmed cancellation with no received funds.

Charge-attempt recovery needs no schema migration. Receipt returns have their own extension migration. Existing known IDs are retrieved. Existing unfinished
automatic intents without the new durable `elements` marker are canceled before replacement, invalidating old tabs. Unconfirmed manual checkout intents are canceled before changing to Elements; existing native authentication stays manual. Switching to native Pay cancels an unfinished Elements intent before creating a manual replacement. Concurrent callers follow the current reservation after a proven replacement. Processing
intents remain protected until Stripe settles or fails them. Old no-ID records with
nonconfirming parameters can replay creation safely; digest-only records do so only when
an exact AE Stripe or converted StripeSaved checkout payload can be reconstructed.
R3 version-2 creations with no ID and the invalid automatic/manual parameter pair are replaced automatically: their creation could not charge. The pending saved instruction survives replacement. Known IDs are unchanged.
Old `confirm=true` payloads are never replayed. A matching attempt metadata key or webhook
request idempotency key can supply their identity; an invoice metadata search alone cannot.
Older unresolved records and saved instructions stranded without retry:true are included in automatic recovery without a manual property edit. A failed result still clears the old saved instruction. Only an eligible bounded
native renewal retry can reserve a later debit; ordinary recovery never replays it.

An unresolved legacy identity, missing known intent or partially received payment keeps
its attempt and sends one staff alert linked to the invoice, after commit. Stripe cannot
safely replace it because the earlier funds have not been accounted for. Staff can run:

```sh
php artisan ae-stripe:resolve-charge INVOICE_ID --intent=pi_VERIFIED
php artisan ae-stripe:resolve-charge INVOICE_ID --no-charge-proof="Stripe request log or support evidence"
php artisan ae-stripe:resolve-charge INVOICE_ID --no-charge-proof="Original account request log confirms this key never reached Stripe" --checked-confirm-key=confirm_VERIFIED
php artisan ae-stripe:resolve-charge INVOICE_ID --accounted-proof="Verified refund or credit reference"
```

The first action validates invoice and customer ownership and resumes automatic checks.
It cannot swap out a different held intent; account for that payment first.
The second requires proof from the original Stripe account. With a known ID it also
requires a fresh 404 and refuses observed funds, processing debits or recorded payments.
A sent or unknown confirmation also refuses free-text proof alone. Staff must open the named payment in the original account's Workbench Inspector > Logs and compare the confirm key in request details. Logs must cover the attempt date onward; missing or aged-out logs prove nothing. If they cannot establish that the request never reached Stripe, obtain Stripe support proof covering that account, payment, key and dates. Only then name the key with `--checked-confirm-key`. The review Audit Log and refusal show the key; resolution audits that key, the original ID and the evidence. Known funds remain blocked even with that key.
No-charge release ends the saved instruction and sends the customer an invoice pay link; it never automatically re-debits on a person's evidence. Requires-action resume records keep the sent confirm key.
A 404 or an empty search cannot establish that a confirm never arrived. The extension cannot read an inaccessible original account's request log, so staff must verify that evidence. `--accounted-proof`
requires a known succeeded or canceled intent and records staff evidence that its funds
were refunded or credited; late deliveries then cannot apply those funds again. Processing
intents cannot be released this way. Stripe cannot choose how to account for these funds,
so staff must verify that legacy reconciliation step. Known IDs keep retrying after access to the original
Stripe account is restored. New, validated excess receipts use the
[automatic return flow](receipt-returns.md#automatic-overpayment-returns).
Reconcile `ae_stripe_subscription_<service-id>` separately before removing an unresolved
schedule attempt; subscription behavior is unchanged by charge-attempt recovery.

## Retire open payment forms before credit

`AeStripe::cancelInvoicePayments($invoice): bool` cancels the invoice's still-payable
PaymentIntent. It returns `false` when money is processing, needs capture, or just
settled; leave credit unapplied and refresh the invoice after settlement. Exceptions
also mean do not apply credit. No processing payment is cancelled. Successes use the
existing settlement/late-money handler.

For an explicit credit action, retire payments before starting the core credit
transaction. The gateway takes its own user scope, invoice and user locks. Holding
core user or invoice locks before calling it can deadlock with Pay on another invoice
of the same customer. Apply credit only on `true`:

```php
if (ExtensionHelper::call($gateway, 'cancelInvoicePayments', [$invoice]) !== true) {
    // Tell the customer payment is being checked and refresh; do not spend credit.
    return false;
}
// Continue into the native credit transaction, retaining its locked credit balance
// recheck and current remaining invoice balance. Never spend a pre-retirement quote.
```

`$gateway` is the native `App\Models\Gateway` row for `AeStripe`. This is a server
integration call, not a customer route. Landing owns integrating it into Apply credit.
Domains needs no Stripe dependency: normal Eloquent invoice status updates dispatch
Paymenter 1.5.9's `App\Events\Invoice\Updated`, and the gateway retires forms after
commit. Invoice closure is not gated on Stripe access: an outage can leave an old
3DS tab able to complete before cancellation recovery. A late success must leave the
invoice closed and reach the late-money handler. The integrated receipt-return
ledger must return those funds automatically once, without activating the order.
Bulk SQL updates do not dispatch that event. The five-minute recovery job
also scans checkout-only attempts, including `retry=false`, and retries cancellation
when Stripe returns. Partial-credit changes retire checkout forms too. Call before
credit rather than relying on that later sweep to protect an already open tab.
For a refused renewal awaiting a bounded retry, successful retirement keeps only its
waiting schedule and count while the invoice has a positive pending balance. The old
intent remains cancelled. Repeated calls are safe; the due retry rechecks current
consent and the remaining balance. Full credit/payment or cancellation ends collection;
explicit customer Pay takes over immediately.

## Webhook continuity

Before the first credential rotation after upgrade, save the existing working keys
and signing secret once. That first save, credential changes and explicit secret
revocation verify `GET /v1/account` and the paginated webhook list. Other setting
changes make no Stripe requests or credential changes, except while webhook events show
retry: then every save runs the same check. Keep the same Stripe account
and test/live mode; API-key replacement is allowed on that account. The restricted key needs account-read and endpoint-read
permissions plus endpoint-write when creating or updating setup. Use the account's
matching publishable key; Stripe's account read does not prove a publishable key's
account identity.

The gateway stores its checked account, endpoint, API credentials and saved signing
secrets in one native encrypted setting, omitted from the configuration form. A
failed account/endpoint check restores the previous accepted credentials. Runtime requests refresh
that setting so an in-flight handler can use a replacement API key. Keep API keys
valid until their in-flight HTTP requests finish.

Roll a signing secret in Stripe, then save the replacement on the gateway. The old
secret stays accepted **without expiry until a delivery validates with the saved
replacement**. That delivery starts its **72-hour overlap**; later saves and deliveries
do not extend the deadline. A typo or stale admin form therefore cannot time out the
secret Stripe is still using. Signature timestamps retain the five-minute replay check. This covers
Stripe's [three-day automatic delivery retry window](https://docs.stripe.com/webhooks#automatic-retries).
Do not log, copy into reports, or screenshot signing secrets or API keys.

In test mode, a saved signing secret with no matching endpoint records Stripe CLI
forwarding and shows that status beside the webhook setting. Live mode still refuses
a missing endpoint. Account, mode, key-pairing and secret-rotation checks still apply.

Existing endpoints are reused, including the legacy StripeSaved route. Webhook deliveries
must use `2026-11-18.endive`, and a credential save refuses to reuse an endpoint explicitly
configured for another API version. A credential
save after a URL change updates the same endpoint; pending deliveries, API version,
enabled/disabled status and existing event subscriptions remain. The [endpoint update API](https://docs.stripe.com/api/webhook_endpoints/update)
supports URL and event edits. New endpoints are created with API version `2026-11-18.endive`.
An existing endpoint with a missing local secret is preserved and asks for its secret
from Stripe, since Stripe's list API cannot recover it. No endpoint is deleted.
Cutover still follows the paused-writer and missed-event reconciliation steps in
[migration](migrating-from-bundled.md); this does not redirect the bundled core route
or enable a disabled endpoint.

## Saved methods

Agreement saves use a locking current read by the globally unique payment method
reference, including soft-deleted rows. Retries reuse only the same user's agreement
on the same gateway, including after an insert race. Removed methods stay removed
to preserve the deletion and service payment preferences. The setup return shows a
clear refusal notification; webhooks log and acknowledge permanent ownership or
deletion conflicts. Request and database failures remain retryable. Offline tests
cover stale snapshots and insert conflicts with fakes; real MariaDB concurrency
still needs the sandbox checks below.

An existing Stripe customer is replaced only when Stripe returns `deleted: true`
or HTTP 404 with `resource_missing`. Other lookup failures stop the operation and
preserve `stripe_id`. Before confirmation, consent updates also clear legacy
top-level `setup_future_usage` with an empty form value. During authentication,
consent changes still return 409 and resuming performs no update. Include an
unfinished intent from the earlier release in the sandbox consent checks.

Confirmed and processing payments retain a display label in the extension-owned
`ae_stripe_transaction_methods` table, keyed by native invoice transaction ID.
The install and upgrade hooks run its migration. Expanded latest-charge details
need no lookup; an unexpanded charge needs one retrieve. Missing details or a
failed lookup leave the label blank without changing settlement. A failed attempt clears its
label so a later retry can record its own method. First successful settlement
replaces any processing label with its own charge, even if the prior failure
webhook has not arrived. The first successful label
survives replayed success and late failure events. Link labels mask the email local
part. No card numbers, fingerprints or complete provider objects are stored.
Rendering never contacts Stripe. Earlier transactions are not backfilled.

Optional transaction-method charge retrieval runs before settlement locks. Subscription PaymentIntent reads expand `latest_charge` before acquiring those locks. The locked handler rechecks customer, currency, invoice state and settled-payment replay before storing the label.

Matching copies, removal, cleanup and checkout save notices are in
[saved cards](saved-cards.md#copies-removal-and-cleanup).

## Fees

Fee recovery requires read access to Charges, PaymentIntents, Invoices, Invoice
Payments and Balance Transactions. Check the full [Stripe API permissions](settings.md#stripe-api-permissions)
with the configured restricted key in the sandbox.

Fee recovery uses the `ae_stripe_payment_fees` extension table, created on install
or upgrade, with a fallback on the first fee operation. Keep Paymenter's scheduler running every minute. The hourly
recovery task checks pending fees in batches of 100, ordered by attempt count.
A missing balance transaction, missing fee data or invalid conversion rate stays pending.
Pending funds already have a final fee. No rate is estimated.
Stripe lookups finish before user and invoice locks serialize webhook and task writes. Completed records remain
as replay guards. After 24 attempts or 72 hours, the record moves to `review`.
Staff receive one native inbox notice per recipient. The invoice Audit Log and
System > Audits retain a `ae_stripe_fee_review` entry with the identifiers and error.
Deleted payments also move to review without blocking the next fee.
Resolve these records manually against Stripe; do not delete completed records.
Existing webhook endpoints may keep `charge.updated`; new endpoints also include
`charge.succeeded`. A charge belonging to this gateway and awaiting native settlement returns 409 for retry.
Foreign charges, refused payments and subscriptions held for review are acknowledged.
Only paid, successful charges create fee records. Fees skipped before this upgrade
have no recovery record and require manual reconciliation.

## Manual sandbox checks

Fakes do not prove real database isolation, native uploader/route behavior or
Stripe.js/API compatibility. Validate these in a separate Paymenter/Stripe test-mode sandbox:

- Install beside bundled Stripe; ensure unique routes/views/config and no
  duplicate subscription listeners even when bundled Stripe is disabled.
- Check CustomerSession feature names on the pinned Stripe API version, restricted-key access,
  `customerSessionClientSecret`, saved-card selection and Link email display.
- Verify setup cannot save without recorded consent, the consent POST completes before `confirmSetup`, and its `off_session_v2` terms, authenticated user ID and acceptance time survive
  redirect and webhook retries. Refused consent must prevent both Link and card confirmation at phone and desktop widths and permit retry.
- Verify own-customer isolation, legacy unspecified-redisplay exclusions and
  account setup redisplay. Test card, wallet and Link with saving checked/clear.
- First verify ConfirmationTokens with deferred Elements (`mode`, amount, currency), Customer Sessions and automatic confirmation
  on the pinned Stripe API version, including card, Link, SEPA/ACH mandates, declines, 3DS and bank redirects.
  Check that the pay form and account setup offer only card and Link before release.
  Check the bank/3DS error page and its invoice link. Check method-specific `setup_future_usage=none` when unchecked and preservation of consent after authentication.
- Run concurrent success deliveries/setup redirects against the real database;
  assert one agreement/transaction, preserved success after late failed/processing
  events, no automatic service assignment from saving a method, and unchanged existing Auto Pay.
- With fresh account-default consent, create a recurring service and verify it inherits
  the chosen card. Turning it off must unlink every service, including ones linked before
  the account switch, and stop any waiting renewal retry.
- Reject bad/stale signatures; disable the fork and confirm 503/no effects.
  Rehearse migration and legacy subscription billing/cancellation end to end.

## Checks run

Dated Stripe test-mode and live results:

- Ilya checked creation in Stripe test mode on 2026-10-30 at 12:00 PM PT (2025-07-30.basil): manual confirmation alone returned 200; adding automatic_payment_methods returned 400.
- The live pass on 2026-10-30 then proved Elements tokens are rejected on manual intents.
- Elements now uses the documented automatic flow; its real Stripe acceptance must be checked again.
