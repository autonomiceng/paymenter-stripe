# Verification

What the gateway guarantees and how each guarantee is checked. Topic details live in
[Auto Pay](auto-pay.md), [saved cards](saved-cards.md), [receipt returns](receipt-returns.md)
and [migrating from bundled Stripe](migrating-from-bundled.md).

Webhook settings updates hold a provider-operation lock. All workers must use the same database, Redis,
Memcached or DynamoDB cache store and namespace, as saved payment methods require. The lock spans provider
calls and local finalization; database transactions remain short. File and array cache refuse settings writes.

## Offline checks

Offline, with PHP 8.3+, Python 3 and the [test dependencies](../CONTRIBUTING.md):

```sh
php -n tests/run.php
find extension tests -name '*.php' ! -name '*.blade.php' -exec php -n -l {} \;
python3 tools/build_release.py --output dist/AeStripe.zip
(cd dist && sha256sum -c AeStripe.zip.sha256)
```

Before using the native admin uploader, check [upload compatibility](install.md#upload-compatibility).
Paymenter's `getExtensionType()` loads root PHP files during discovery. Keep those files limited
to class declarations.

The CI native matrix (`PAY_PENDING_MATRIX=1`, see [contributing](../CONTRIBUTING.md)) runs the native
suites against a pristine Paymenter release's dependencies. A final CI job fails if any test file was
not loaded by the offline, native or browser job. `tests/native-transaction-method.php`
calls `installed()` and then `upgraded()` on the schema it just created. It checks the migration
count, keys and rollback on SQLite. It does not exercise the uploader or convert an older schema.
`tests/native-receipt-returns.php` covers independent allocation rows beyond the old aggregate
TEXT limit, due-work indexing, native closed-invoice event suppression and cash/credit
classification. The matrix also runs every suite in `tests/native-suites.php`; the receipt return and reversal suites use real Paymenter models, listeners and invoice transactions.
Run the receipt return suites with `PAYMENTER_TEST_APP=/path/to/pristine-release php tests/run.php --receipt-returns`,
or select one with `PAY_NATIVE_SUITE`: `receipt-return-guards`, `receipt-return-recovery` or `receipt-return-notices`.
Run `PAY_NATIVE_SUITE=receipt-reversals` and `PAY_NATIVE_SUITE=dispute-hosting` against the same release.
These tests use disposable in-memory SQLite, never the installed application database.

`tests/native-auto-pay-consent.php` verifies that the minimal `{"enabled":false}` request clears
the account default with the gateway enabled or paused. This exercises the real Laravel request
validator and native property deletion; the ordinary offline Request fake skips validation.

Native pending integration is provisioned in public CI by `.github/actions/paymenter` from the Paymenter
commit that [`paymenter.version`](../paymenter.version) pins, with its locked Composer dependencies, PHP 8.4.29
and SQLite. Run `PAYMENTER_TEST_APP=/path/to/release PAY_PENDING_MATRIX=1 php tests/run.php`
to select the same isolated cases locally. `PAYMENTER_TEST_PHP` can select a local PHP wrapper.
Missing dependencies or an explicitly selected missing theme fail. The public job uses only the
public default theme, synthetic credentials and fake HTTP with stray requests forbidden. An
authorized private integration run can additionally set `PAY_NOTICE_THEME` to its pinned theme;
private theme source and credentials never enter the public workflow.

## Native invoice bindings

[`NativeMoneyGuard::boot()`](../extension/AeStripe/NativeMoneyGuard.php) binds two Paymenter
classes in Laravel. Both affect native invoices across gateways. A zero native balance can
still include money reserved for a return or subject to a dispute.

- `App\Listeners\InvoiceSettlementListener` handles creation and updates of invoice transactions
  and adjustment notes. The guard locks the invoice, items, notes and transactions before calling
  the native listener. It skips paid or cancelled invoices and requires `Settlement::funded()`.
  For pending invoices, negative AE Stripe transactions schedule a funding recheck after commit.
  They record returns or reversals.
- `App\Http\Controllers\Api\Admin\InvoiceController` wraps `update()` in a transaction, locks
  and reloads the invoice and rejects a conflicting stale status with HTTP 409. The native update
  then runs against the locked invoice. The `Invoice::updating` hook blocks an unfunded change to
  Paid and prevents reopening a cancelled invoice that owes nothing. Filament's Edit invoice
  page uses the same hook inside a transaction.

With the [native test dependencies](../CONTRIBUTING.md), run both suites on each Paymenter upgrade.

```sh
PAY_NATIVE_SUITE=receipt-return-guards php tests/run.php
PAY_NATIVE_SUITE=settlement-regressions php tests/run.php
```

[`receipt-return-guards.php`](../tests/receipt-return-guards.php) checks payment and note events,
staff edits and the admin API. A held payment or note stays recorded, a refused API update
returns 409 and a funded invoice activates once. [`settlement-regressions.php`](../tests/settlement-regressions.php)
checks closed invoices and verifies that `ReceiptPresence::settlementGuardActive()` detects a
replaced listener, a missing event registration or a missing invoice hook. That check does
not cover the controller.

Retire each binding when the pinned Paymenter release or a supported hook provides equivalent
locking and funding checks on that path, including stale status protection for API updates.
Verify the same cases without the binding. When replacing the listener, update the presence
check and its tests to verify the replacement.

## Consent

Account setup shows one consent line above both choices: “By saving with Link or a
card, you agree to save it for future charges, including renewals.” The configured Terms link stays beside it.
It explains that Auto Pay can charge when the customer is away and saving does
not enable it. The authenticated CSRF-protected setup-confirm endpoint checks the
SetupIntent's user, customer, purpose and unfinished status, records
`off_session_v3`, authenticated user ID and server acceptance time in Stripe metadata,
then confirms the setup with the page's confirmation token. The page never holds the
setup's client secret; the endpoint returns it only for a bank check.
A form without that version is refused. The consent saves only a payment method. It cannot
enroll services through a webhook or redirect. Existing agreements stay unchanged.
The line appears before the Stripe controls, so the customer reads it before
choosing. Choosing Link or Save card is the agreement: the form records consent
before it confirms, and no choice waits on a box or fails for a missing tick. The separate account switch requires fresh `auto_pay_account_v3` consent;
see [Auto Pay integration](auto-pay.md) for the theme calls.

Checkout's opt-in covers card and Link only. New-card token collection and confirmation
use matching card and Link `setup_future_usage`: `off_session` when checked, `none` otherwise.
Token collection waits for Stripe.js v3's `update-end` before submitting the updated Elements.
Saving requires
consent metadata and `off_session` for the actual method type. Bank debits are not saved by this checkout opt-in.
Offline regressions cover $10.99 with saving on/off and a bank decline with a visible, clickable
Refresh payment form action. Both method-specific options still need a live check on the pinned Stripe API version.

Pending Auto Pay setup for new services is in
[Auto Pay](auto-pay.md#pending-setup-for-new-services).

## Checkout and Stripe.js

Both payment forms stay disabled until Stripe.js, Payment Element and submit handler are
ready; initialization and confirmation errors remain in the alert for retry.
Both forms load Stripe.js through `resources/js/stripe-form.js`, which shares one request per page.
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
The user's `ae_stripe_setup_claims` row stores the retry key, creation time,
request digest and any returned intent. An unresolved creation can replay only the
same request. After 23 hours the next open starts a new setup: the lost one has no
consent and cannot save a card, and its late reply is refused.
Keep an unfinished attempt even if the user's Stripe customer changes.
A stored intent that cannot be retrieved, including a 404 after changing API keys,
also needs reconciliation in its original Stripe account. Lookup failures never
start a replacement intent.

Saved-card Pay, Elements and scheduled collection share one live command per invoice: the debit
stored in `ae_stripe_attempts`. Each command owns one PaymentIntent.
An automatic renewal's schedule (state, retry count, next retry, cutoff and frozen authority) is
stored in `ae_stripe_renewals`. It outlives each command while the invoice is owed.
The reservation freezes the Create inputs under the user and invoice locks. Create runs
outside the locks with the command key and leaves the intent unconfirmed.
Elements opens with a quote and a Customer Session when available. It creates an automatic
intent at submit after checking the invoice, amount and currency shown in that tab.
Saving consent goes on Create. The ConfirmationToken goes in the first Confirm
with the method-specific saving choice. Confirm runs outside the locks after rechecking
the balance and claiming the send. Opening a new form leaves an earlier bank check open.
Submitting the form uses the new card and its own saving choice. Stripe must confirm
cancellation of an earlier unfunded check, idle form or declined payment before replacement.
Processing and partial payments keep the invoice slot until their funds are accounted for.

Elements uses deferred `mode: payment` with integer minor units, lowercase currency
and manual payment-method creation. It offers only card and Link and requests the same
methods on Create. The rendered checkout never includes the PaymentIntent client secret.
Elements 3DS uses `handleNextAction` and completes without another server confirmation.
The first confirm rechecks the balance. If the invoice changes after authentication starts,
the original amount can complete and any excess is automatically returned through the receipt ledger.
The GET payment return compares Stripe's redirect secret before any write. Missing or wrong secrets show read-only status with an invoice link; the webhook, recovery or authenticated payment form can still finish it.

Customer creation commits its immutable payload, previous binding, creation time and retry key
to the user's `ae_stripe_customer_claims` row before HTTP. An old-key
POST may start only while the claim is younger than 23 hours (`Claim::WINDOW_SECONDS`). The claim counts as expired for listing, binding or replacement only at
`CUSTOMER_RECOVERY_AFTER_SECONDS` (25 hours). Stripe can keep processing after our
client timeout: the two-hour gap allows that delayed creation to finish. Residual:
only a Stripe processing delay above two hours could still duplicate a customer.
Between 23 and 25 hours, Pay and Add payment method retain the claim and return the
existing retry message without any provider call, including previous-customer lookup.
At 25 hours, recovery resumes so abandoned claims do not block forever.
Pay and Add payment method enumerate all customer-list pages outside database locks,
matching owner metadata and the new claim's `ae_stripe_customer_claim` marker. A unique
match is bound; a complete listing with no match permits a fresh claim. An empty search
result is never used. Claim and binding ownership are rechecked
under the same user scope before replacement or finalization. Lookup failures preserve
the claim for retry. Multiple matches require staff to reconcile the claim against the user's
Stripe customer binding. Only binding or a definite validation refusal clears the matching claim.

Customer setup failures stop checkout with a plain retry message. A rejected Customer
Session request logs only the invoice ID and HTTP status; checkout still accepts a
new payment method. Permanent saved-method customer
mismatches are logged and acknowledged after settlement. Transient request and local
persistence failures remain retryable; retries preserve one payment and one agreement.
Verify Customer Session failure and recovery in the sandbox.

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
customer binding, consent, agreement retry keys/locking, labels,
signatures, disabled handling and monotonic successful payments. Amounts use
integer minor units with half-up rounding and Stripe zero-decimal currencies
(including the UGX/ISK whole-unit, two-decimal API compatibility representation).
Settlement serializes on the customer and uses locking current
reads to skip a successful transaction globally, so one PaymentIntent cannot settle two local invoices.
A bank check in the same form keeps the consent given on that payment.

Successful transactions and review records use the PaymentIntent's `amount_received`,
in its original currency. Processing and failed
transactions retain the intended `amount`. The extension does not request manual
capture. Verify differing intended and received amounts in the sandbox as well.

Owned returns and observed outside refunds and disputes update the native receipt record; see [receipt returns](receipt-returns.md).
Offline concurrency tests interleave deliveries before lock acquisition; validate
real database exclusion, migrations, scheduler discovery and staff inbox
delivery in the Paymenter sandbox before release.

Overpayments and payments on closed invoices are returned automatically; see
[receipt returns](receipt-returns.md#automatic-overpayment-returns).

## Charge recovery

For a lost Confirm response, recovery reads the command's intent. A native send can
replay its frozen Confirm under the same key while its balance and authority still match.
Only the observed native return claims the second Confirm after authentication. An
unanswered Elements send that still has no funds retires through verified cancellation
once it is ten minutes old. Each recovery scan reads an open authentication and
settles the result if the webhook or return was missed. Failed rows use the intent ID.
A new payment or an eligible [renewal retry](auto-pay.md) reserves its own command.
Processing bank debits show pending and block another payment,
including Processing transactions with no attempt row. Recorded successes
with an unpaid remainder finish their attempt so the rest can be paid. A fully settled
attempt's row is removed. A payment review queues its staff alert once, with its audit.
Core cron treats every exception as a failed-payment email; the extension returns its required
boolean for pending/uncertain console calls and shows a pending message for customer calls.
This also means core's successful-charge counter includes pending console outcomes.

The five-minute recovery task reads unresolved payments and retries interrupted operations
using the current balance and active agreement. Each run checks stored debits oldest first,
those waiting for the customer or staff last, then renewal schedules, those waiting for a retry first by retry time, and stops its batch on
a Stripe outage. Keep Paymenter's
scheduler running. Notification failures are retried separately after settlement commits.
A definite create refusal clears a no-ID creation and tells the customer how to pay. A 401/403 retains the unsent instruction; recovery resumes after access is fixed. Refused reads also retain recovery. A repeated refusal stops the batch and alerts staff once per configured key across invoices, after commit; only staff can restore Stripe access. Lookup errors never prove a charge failed.
Currency and card refusals explain the reason and permit another method or a repaired setup.
Cancellation requests have no persistent failure-cache key; replacement still needs a
Stripe-confirmed cancellation with no received funds.

Existing known IDs are retrieved.
A current attempt with no ID can replay its unconfirmed creation for 23 hours using its stored payload and key.
A matching attempt metadata key or webhook request idempotency key can supply the identity after a lost creation response.
A failed result clears the saved instruction. Only an eligible bounded
native renewal retry can reserve a later debit; ordinary recovery never replays it.

An intent missing from Stripe or a partially received payment keeps
its attempt and sends one staff alert linked to the invoice, after commit. Stripe cannot
safely replace it because the earlier funds have not been accounted for. Staff can run:

```sh
php artisan ae-stripe:resolve-charge INVOICE_ID --intent=pi_VERIFIED
php artisan ae-stripe:resolve-charge INVOICE_ID --no-charge-proof="Stripe request log or support evidence"
php artisan ae-stripe:resolve-charge INVOICE_ID --accounted-proof="Verified refund or credit reference"
```

The first action validates invoice and customer ownership and resumes automatic checks.
It cannot swap out a different held intent; account for that payment first.
The second requires proof from the original Stripe account. For a known intent,
the command can request cancellation after retrieving it. Release requires Stripe
to report `canceled` and an explicit zero `amount_received` for the bound intent,
invoice, customer and currency. A 404 keeps the payment held. Local evidence of
funds also keeps it held. The resolution audit records the intent ID and staff
evidence, and accepts an optional `--checked-confirm-key` for the audit.
No-charge release ends the saved instruction and sends the customer an invoice pay link.
`--accounted-proof`
requires a known succeeded or canceled intent and records staff evidence that its funds
were refunded or credited; late deliveries then cannot apply those funds again. Processing
intents cannot be released this way. Stripe cannot choose how to account for these funds,
so staff must verify that legacy reconciliation step. Known IDs keep retrying after access to the original
Stripe account is restored. New, validated excess receipts use the
[automatic return flow](receipt-returns.md#automatic-overpayment-returns).

## Retire open payment forms before credit

`AeStripe::cancelInvoicePayments($invoice): bool` cancels the invoice's still-payable
PaymentIntent. It uses the same cancellation check as staff release. It returns
`false` when cancellation is unverified or money is processing, needs capture, or just
settled; leave credit unapplied and refresh the invoice after settlement. Exceptions
also mean do not apply credit. No processing payment is cancelled. Successes use the
existing settlement/late-money handler.

For an explicit credit action, retire payments before starting the core credit
transaction. Follow the [caller contract](receipt-returns.md#caller-contract) for the payment lock order. Apply credit only on `true`:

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
Paymenter's `App\Events\Invoice\Updated`, and the gateway retires forms after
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

The first credential save, credential changes, explicit secret revocation and the
first save after an update changes the event list verify `GET /v1/account` and the
paginated webhook list. Other setting changes make no Stripe requests or credential
changes. After the first successful
save, keep the same Stripe account and test/live mode. API-key replacement is allowed
on that account. The restricted key needs account-read and endpoint-read
permissions plus endpoint-write when creating or updating setup. Use the account's
matching publishable key; Stripe's account read does not prove a publishable key's
account identity.

The gateway stores its checked account, endpoint, API credentials and saved signing
secrets in one native encrypted setting, omitted from the configuration form. A
failed account/endpoint check restores credentials from that record when it exists.
Runtime requests refresh that setting so an in-flight handler can use a replacement
API key. Keep API keys valid until their in-flight HTTP requests finish.

To rotate a bound endpoint's signing secret, roll it in Stripe and save it on the gateway. The old
secret stays accepted **without expiry until a delivery validates with the saved
replacement**. That delivery starts its **72-hour overlap**; later saves and deliveries
do not extend the deadline. A typo or stale admin form therefore cannot time out the
secret Stripe is still using. Signature timestamps retain the five-minute replay check. This covers
Stripe's [three-day automatic delivery retry window](https://docs.stripe.com/webhooks#automatic-retries).
Do not log, copy into reports, or screenshot signing secrets or API keys.

In test mode, a saved signing secret with no matching endpoint records Stripe CLI
forwarding and shows that status beside the webhook setting. Live mode still refuses
a missing endpoint. Account, mode, key-pairing and secret-rotation checks still apply.

Existing AE Stripe endpoints are reused. Webhook deliveries may use any API version with the
pinned release name (`endive`): Stripe [keeps these compatible](https://docs.stripe.com/webhooks/versioning),
so a monthly version bump needs no new endpoint. Another release is refused with a 503, and a credential
save refuses its endpoint. In Stripe, create the replacement at the gateway
URL using `2026-12-16.endive`, delete the old endpoint, then save with the new endpoint's
signing secret. Changing endpoints clears the outgoing signing secrets.
A credential save after a URL change updates the same endpoint; pending deliveries, API version
and existing event subscriptions remain. The [endpoint update API](https://docs.stripe.com/api/webhook_endpoints/update)
supports URL and event edits. New endpoints are created with API version `2026-12-16.endive`.
To bind an existing endpoint when its local secret is missing, paste its signing secret
from Stripe. The gateway preserves the endpoint and its existing deliveries.
A credential save refuses a disabled endpoint and leaves it off: enable it in Stripe, then save again.
Saving credentials does not redirect the bundled core route.
Use [Move from Stripe Gateway](migrating-from-bundled.md) to switch gateways.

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
preserve `stripe_id`. During authentication, consent changes still return 409.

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

Optional transaction-method charge retrieval runs before settlement locks. The locked handler rechecks customer, currency, invoice state and settled-payment replay before storing the label.

Matching copies, removal, cleanup and checkout save notices are in
[saved cards](saved-cards.md#copies-removal-and-cleanup).

## Fees

Fee recovery requires read access to Charges, PaymentIntents and Balance Transactions. Check the full [Stripe API permissions](settings.md#stripe-api-permissions)
with the configured restricted key in the sandbox.

Fee recovery uses the `ae_stripe_payment_fees` extension table, created on install.
Keep Paymenter's scheduler running every minute. A row is a fee not yet
on the native transaction: it holds only the PaymentIntent and when the fee was first
seen. A fee on the native transaction, zero included, is final and ends the row.
The hourly recovery task checks the newest 100 pending fees. Each check reads the
PaymentIntent once, with its latest charge and balance transaction expanded.
A missing balance transaction, missing fee data or invalid conversion rate stays pending; errors go to the application log.
Any Stripe request refused for the API key raises the gateway's staff notice, once per key.
Pending funds already have a final fee. No rate is estimated.
Stripe lookups finish before user and invoice locks serialize webhook and task writes.
After 72 hours without a fee, staff receive one native inbox notice per recipient,
the invoice Audit Log keeps a `ae_stripe_fee_review` entry with the PaymentIntent and
a note that no action is needed. Hourly checks continue until the fee is recorded.
A payment staff delete drops its pending fee without blocking the next fee.
Existing webhook endpoints may keep `charge.updated`; new endpoints also include
`charge.succeeded`. A charge belonging to this gateway and awaiting native settlement returns 409 for retry.
Foreign charges and refused payments are acknowledged.
Only paid, successful charges create fee records.

## Manual sandbox checks

Fakes do not prove real database isolation, native uploader/route behavior or
Stripe.js/API compatibility. Validate these in a separate Paymenter/Stripe test-mode sandbox:

- Install beside bundled Stripe; ensure unique routes/views/config even when bundled Stripe is disabled.
- Check CustomerSession feature names on the pinned Stripe API version, restricted-key access,
  `customerSessionClientSecret`, saved-card selection and Link email display.
- Verify setup cannot save without recorded consent, the server records consent before it confirms the setup, and its `off_session_v3` terms, authenticated user ID and acceptance time survive
  redirect and webhook retries. Refused consent must prevent both Link and card confirmation at phone and desktop widths and permit retry.
- Verify own-customer isolation, legacy unspecified-redisplay exclusions and
  account setup redisplay. Test card, wallet and Link with saving checked/clear.
- First verify ConfirmationTokens with deferred Elements (`mode`, amount, currency), Customer Sessions and automatic confirmation
  on the pinned Stripe API version, including card, Link, declines, 3DS and bank redirects.
  Check that the pay form and account setup offer only card and Link before release.
  Check the bank/3DS error page and its invoice link. Check method-specific `setup_future_usage=none` when unchecked and preservation of consent after authentication.
- Run concurrent success deliveries/setup redirects against the real database;
  assert one agreement/transaction, preserved success after late failed/processing
  events, no automatic service assignment from saving a method, and unchanged existing Auto Pay.
- With fresh account-default consent, create a recurring service and verify it inherits
  the chosen card. Turning it off must unlink every service, including ones linked before
  the account switch, and stop any waiting renewal retry.
- Reject bad/stale signatures; disable the fork and confirm 503/no effects.
  Rehearse the [move from bundled Stripe](migrating-from-bundled.md) end to end.

## Checks run

Dated Stripe test-mode and live results:

- Ilya checked creation in Stripe test mode on 2026-10-30 at 12:00 PM PT (2025-07-30.basil): manual confirmation alone returned 200; adding automatic_payment_methods returned 400.
- The live pass on 2026-10-30 then proved Elements tokens are rejected on manual intents.
- Elements now uses the documented automatic flow; its real Stripe acceptance must be checked again.
