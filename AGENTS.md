# Development guide

Before checkout, webhook, consent or agreement changes, read
[docs/verification.md](docs/verification.md) for guarantees and sandbox checks.
Before gateway lifecycle changes, read
[docs/migrating-from-bundled.md](docs/migrating-from-bundled.md).
Use [CONTRIBUTING.md](CONTRIBUTING.md) for setup, checks and archive validation.

Keep Paymenter application files and root Composer dependencies upstream.
AE may add indexes and keys on native tables; never alter or drop native columns or data.
Preserve invoice ownership, customer binding, explicit saving consent, idempotency
and settled-payment status. Changes to those guarantees require meaningful regression tests.
Use synthetic fixtures and placeholder credentials; keep operational data private.
Keep Domains references in `extension/AeStripe/DomainsRenewal.php`; `tests/domains-boundary.php` enforces this.

## Where code goes
Each folder under `extension/AeStripe/` owns one kind of decision; put new code with its owner.
- `Stripe/`: Stripe API calls, gateway settings and reading Stripe objects. Only `IntentRead::classify` decides what a
  PaymentIntent status means.
- `Payments/`: checkout, charges and payment attempts. `Attempt::step` decides whether an invoice may take a
  confirmation; `Settlement` is the only code that adds native payments, fees, credit or `invoice_transactions` rows.
- `Receipts/`: the receipt ledger, money going back (`Returns`: sending returns and their state), the refunds and
  disputes Stripe reports (`Observations`) and the refunds and disputes staff review (`Reversals`).
- `Cards/`: saved cards and Link accounts, their consent, removal and duplicates, and the method a service pays with.
- `AutoPay/`: whether a saved card may charge off-session, Auto Pay consent and renewals.
- `Subscriptions/`: Stripe subscriptions of services and their invoices.
- `Notices/`: who gets a payment notice and the outbox that delivers it.
- `Adoption/`: whether this gateway or the bundled Stripe gateway owns payments, and the command that imports the
  bundled gateway's saved cards (`Adoption`, `AdoptionStore`).
- `Contracts/`: interfaces that other extensions implement.

A class is static only when it never calls Stripe and never reads settings; any other owner is an object built in the
`AeStripe.php` constructor. `AeStripe.php` holds that wiring, a `boot()` that registers the console schedules, page
hooks and service listeners in a fixed order and calls `register()` on the owners of the invoice and subscription
listeners, the lifecycle hooks Paymenter calls (`upgraded`, `enabled`, `updated`), the `disableCore` staff action, and
one-line public methods that Paymenter, routes, commands or other extensions call. Add no method only tests call:
tests reach owners through `tests/Support/invoke.php`. The root keeps classes other extensions load by name
(`DomainsRenewal`, `StripeRequest`, `ReceiptPresence`, `PaymentPendingException`), commands, exceptions and code that
many folders share (`ExtensionLocks`, `NativeMoneyGuard`, `Webhook`, `GatewayLifecycle`); moving them breaks callers.

## Decisions
One way for each choice that recurs; copy the file named, not the nearest example.
- Refusals: owners throw `DisplayException` or a typed child with words the customer can act on, never Stripe's text.
- HTTP edges answer a refusal with 409 and its message: JSON for fetch calls (`Payments/Checkout.php`), a redirect with
  a notification for page posts (`Cards/Setup.php`). A bare 409 is only for a broken invariant.
- Other codes: 403 ownership or permission, 422 invalid input, 503 Stripe's answer unknown; `Webhook.php` keeps its own.
- Replay: reuse one frozen send key from its owner (`Payments/Attempt.php`, `Receipts/Ledger.php`).
- Audit: history, except nine events the code reads back to decide, only through `Payments/Reviews.php`:
  `ae_stripe_attempt_review`, `_attempt_resolved`, `_payment_review`, `_subscription_review`, `_payment_refused`,
  `_access_refused`, `_receipt_return`, `_receipt_reversal` and `_reversal_resolved`.
- Attempts: an invoice's `ae_stripe_attempts` row may hold a debit, a renewal schedule or both, and a null debit `state`
  does not mean no schedule; `Attempt::find` reads the debit, `Attempt::schedule` the schedule, and only
  `Payments/Attempt.php` touches the table.
- Request claims: `Stripe/Claim.php` makes the key, stores the claim and says while Stripe keeps the key (`live`).
- Notices: queue one per event and recipient in the event's transaction (`Notices/Outbox::queuePaymentNotices`); only
  `Notices/Outbox.php` stores and delivers them, after commit. `Notices/Staff.php` picks staff recipients and links.
- Notice classes live in `Notices/`; the `AeStripe.php` autoloader keeps the old name of a moved queued job class.
- Locks: provider mutex (`ExtensionLocks.php`) before rows, in `Payments/PaymentLock.php` order; cards: `Cards/Index.php`,
  except settlement turning Auto Pay on, which binds under the user lock alone, like a charge claim.
- User lock: `ExtensionLocks::user()` takes a user's scope, `holdsUser()` checks it; user properties are plain reads.
- Clock: deadlines and ages read unqualified `time()`; calendar and model dates use `now()`.
- Settings: runtime credentials come from `Stripe/Settings.php` `config()` and `Stripe/Client.php` sends with them;
  only `Stripe/Endpoint.php` and `Adoption/AdoptionStore.php` call `StripeRequest` with other credentials.
- Gateway row: find this gateway's row with `Stripe/Settings.php` `gatewayQuery()`.
- Static or object: as in "Where code goes" (`Stripe/Client.php` object, `Payments/Rules.php` static).
- Guards: enforce an invariant once, where it writes or sends; edges present it; `NativeMoneyGuard.php` covers native.
- Help: tell customers to open a ticket (`Payments/Rules.php`).
- Stripe errors: read status, code and decline code once, in `Stripe/ErrorRead.php`; `Payments/Rules.php` maps them to reasons.
- Amounts people see: format them in `Stripe/Money.php` with the actual currency.
- Customer: `Cards/Customers.php` `id()` reads a user's Stripe customer; `owns()` says if an object or id is theirs.
- Logging: a fixed message `'AeStripe <what happened>'` with local ids and exception classes as context, never a Stripe
  payment, customer or card id; a failed Stripe request logs `ErrorRead::context()`, never the exception. `error`: a step
  stopped and staff must act; `warning`: a refusal, mismatch or failure that retries; `info`: an expected skip;
  `report($e)`: an unexpected exception.
- Unexpected failures where a Stripe request can fail: `Stripe/ErrorRead.php` `report()` logs the request's context.
- `tests/architecture.php` refuses a money write outside `Payments/Settlement.php`, a clock without a fake in
  `tests/fakes.php` or bypassing it, `Cache::lock`, persistent notifications, `StripeRequest`, `stripe_id`, the user
  scope by name, the outbox or attempts table, an Auto Pay record, an audit `new_values->` query or a gateway row
  lookup outside the owners, a log message without the `AeStripe ` prefix, and a log or report call given a caught
  request exception or a context key named for an intent, payment method, customer or card.

## Small changes
Each test command runs alone; native commands also need `PAYMENTER_TEST_APP` (CONTRIBUTING.md). The full offline
suite, `php -n tests/run.php`, takes seconds. One native matrix case runs with
`PAY_PENDING_MATRIX=1 PAY_PENDING_CASE=<case> php tests/run.php`. Compare values with `same($label, $expected, $actual)`,
which prints both on failure.

| Change | Where it goes | Test |
| --- | --- | --- |
| A gateway setting | `Stripe/Settings.php`: the field in `getConfig()` and a typed reader with the default for stores saved before it; `docs/settings.md` | `php -n tests/run.php` (cases in `tests/settings.php`); `PAY_NATIVE_SUITE=gateway-settings php tests/run.php` |
| A refusal's words | Search the extension for the sentence: a constant in the class that throws it, or inline where it is thrown once (shared payment refusals and Stripe declines are in `Payments/Rules.php`) | Update the test that pins the sentence; a wording change gets no new test |
| A field of the invoice reversal summary | `Receipts/Reversals.php`, with money from `Receipts/Ledger.php`; `docs/receipt-returns.md` | `PAY_NATIVE_SUITE=receipt-reversals php tests/run.php`; totals also in `PAY_NATIVE_SUITE=receipt-storage php tests/run.php` |
| A dispute fact: its bill, evidence deadline or what `accountDisputes` returns | `Receipts/Disputes.php`, which reads and writes the dispute's row in `ae_stripe_receipt_entries` (a new column needs a migration); `Receipts/Observations.php` records the row; `docs/receipt-returns.md` | `PAY_NATIVE_SUITE=receipt-reversals php tests/run.php` |
| A Stripe webhook event | A row in `Webhook::EVENTS` and its case; the event table in `docs/stripe-setup.md` | `php -n tests/run.php` (cases in `tests/handlers.php`) |
| When a renewal retry is due | `AutoPay/Renewals.php`: `RENEWAL_RETRY_DAYS`, `retryDue()`, `retryDelayWords()` and `nextRetry()`; `docs/auto-pay.md` | `PAY_OFFLINE_SUITE=charge-attempts php -n tests/run.php` (cases in `tests/renewal-retries.php`) |
| Saved-card notice retention or retry | `Cards/SavedNotices.php`: `RETENTION` (also the oldest payment that queues a notice, read by `Cards/AfterPayment.php`) and `deferSavedNotice()` (backoff and the 20-attempt cap); rows in `ae_stripe_card_notices`; `docs/saved-cards.md` | `PAY_PENDING_MATRIX=1 PAY_PENDING_CASE=followup-retention php tests/run.php`; retries: the same with `final-backoff` and `followup-queue-terminal` |

## Tests
- Name the failure, then extend an existing case that reaches it. One case per decision branch, no input combinations.
- Offline: rules, Stripe replies, amounts. Native: models, SQL, requests, Livewire. Browser: page behaviour. MariaDB: locks.
- Keep the only proof of money, ownership, permission, consent or a lock; a removed case names the case that still catches it.
- Keep `tests/run.php`, `tests/native-pending-matrix.php` and `tests/native-ci-selection.php` in step with every case.

A PR that changes structure quotes `tools/metrics.py --diff main`.
Before committing, pass the offline tests and lint every PHP file on PHP 8.3+.
Before release, compare two native ZIP builds and record the sandbox checks actually run.
Keep `dist/` ignored. Use Conventional Commits, preserve contributor attribution,
and use no generated-by trailers.
