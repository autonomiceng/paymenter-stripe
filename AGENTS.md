# Development guide

Read [CONTRIBUTING.md](CONTRIBUTING.md) for prerequisites. From a clone, run `python3 tools/suite.py prepare`,
then `python3 tools/suite.py test` for all checks including disposable MariaDB. Build with `python3 tools/build_release.py`.
For one case, [export the test paths](CONTRIBUTING.md#focused-checks) and use the table below.

## Docs
- [docs/install.md](docs/install.md): upload and first configuration. Read before packaging or install changes.
- [docs/stripe-setup.md](docs/stripe-setup.md): Dashboard keys and webhook events. Read before adding an event.
- [docs/settings.md](docs/settings.md): gateway settings and API permissions. Read before adding a setting.
- [docs/verification.md](docs/verification.md): hosting, native bindings, webhooks, charge recovery, release checks.
  Read before checkout, webhook, consent or Paymenter upgrade changes.
- [docs/receipt-returns.md](docs/receipt-returns.md): the refund, return and dispute contract. Read before receipt changes.
- [docs/auto-pay.md](docs/auto-pay.md): the Auto Pay contract for themes and Domains. Read before Auto Pay changes.
- [docs/saved-cards.md](docs/saved-cards.md): card copies, removal and their contract. Read before saved-card changes.
- [docs/migrating-from-bundled.md](docs/migrating-from-bundled.md): the move from bundled Stripe. Read before gateway
  lifecycle changes.

Keep Paymenter application files and root Composer dependencies upstream.
The two [native invoice bindings](docs/verification.md#native-invoice-bindings) in `NativeMoneyGuard::boot()`
guard `InvoiceSettlementListener` and the admin API's `InvoiceController`. Review both against each
Paymenter upgrade and follow the linked regression and retirement checks.
AE may add indexes and keys on native tables; never alter or drop native columns or data.
Preserve invoice ownership, customer binding, explicit saving consent, idempotency
and settled-payment status. Changes to those guarantees require meaningful regression tests.
Use synthetic fixtures and placeholder credentials; keep operational data private.
Keep Domains references in `extension/AeStripe/DomainsRenewal.php`; `tests/domains-boundary.php` enforces this.

## Where code goes
Each folder under `extension/AeStripe/` owns one kind of decision; put new code with its owner.
- `Stripe/`: Stripe API calls, gateway settings and reading Stripe objects. Only `IntentRead::classify` decides what a
  PaymentIntent status means.
- `Payments/`: checkout, charges and payment attempts. `AttemptState` and `RenewalState` name the stored states.
  `Attempt::step` decides whether an invoice may take a confirmation. Only `Settlement` adds native payments,
  fees, credit or `invoice_transactions` rows.
- `Receipts/`: the receipt ledger (`EntryKind`, `CashStatus`), money going back (`Returns`), what
  each return says (`ReturnNotices`), the refunds and disputes Stripe reports (`Observations`) and the refunds and
  disputes staff review (`Reversals`).
- `Cards/`: saved cards and Link accounts, their consent, removal and duplicates, notices (`CardNoticeState`)
  and the method a service pays with. Only `Cards/Saves.php` stores save receipts.
  `Cards/Index.php` owns verified copies, availability and survivor reservations.
  `Cards/Removal.php` owns removal members and their confirmed detach progress.
- `AutoPay/`: whether a saved card may charge off-session, Auto Pay consent and renewals.
- `Notices/`: who gets a payment notice and the outbox that delivers it (`OutboxState`).
- `Move/`: the one-step move from the bundled Stripe gateway, its follow-ups and undo (`Move`), what it would take (`Plan`).
- `Contracts/`: interfaces that other extensions implement.

A class is static only when it never calls Stripe and never reads settings; any other owner is an object built in the
`AeStripe.php` constructor. `AeStripe.php` holds that wiring, a `boot()` that registers the console schedules, page
hooks and service listeners in a fixed order and calls `register()` on the owner of the invoice
listeners, the lifecycle hooks Paymenter calls (`upgraded`, `enabled`, `updated`), and
one-line public methods that Paymenter, routes, commands or other extensions call. Add no method only tests call:
tests reach owners through `tests/Support/invoke.php`. The root keeps classes other extensions load by name
(`DomainsRenewal`, `StripeRequest`, `ReceiptPresence`, `PaymentPendingException`), commands, exceptions and code that
many folders share (`ExtensionLocks`, `NativeMoneyGuard`, `Webhook`, `BundledGateway`); moving them breaks callers.

## Decisions
One way for each choice that recurs; copy the file named, not the nearest example.
- Refusals: owners throw `DisplayException` or a typed child with words the customer can act on, never Stripe's text.
- HTTP edges answer a refusal with 409 and its message: JSON for fetch calls (`Payments/Checkout.php`), a redirect with
  a notification for page posts (`Cards/Setup.php`). A bare 409 is only for a broken invariant.
- Other codes: 403 ownership or permission, 422 invalid input, 503 Stripe's answer unknown; `Webhook.php` keeps its own.
- Replay: reuse one frozen send key from its owner (`Payments/Attempt.php`, `Receipts/Ledger.php`).
- Request claims: `Stripe/Claim.php` makes the key, owns customer and setup claims and checks the replay window (`live`).
- Notices: queue one per event and recipient in the event's transaction (`Notices/Outbox::queuePaymentNotices`); only
  `Notices/Outbox.php` stores and delivers them, after commit. `Notices/Staff.php` picks staff recipients and links.
- Notice classes live in `Notices/`.
- Locks: provider mutex (`ExtensionLocks.php`) before rows, in `Payments/PaymentLock.php` order; cards: `Cards/Index.php`,
  except settlement turning Auto Pay on, which binds under the user lock alone, like a charge claim.
- User lock: `ExtensionLocks::user()` takes a user's scope, `holdsUser()` checks it; user properties are plain reads.
- Clock: deadlines and ages read unqualified `time()`; calendar and model dates use `now()`.
- Stripe API version: requests and new endpoints send `StripeRequest::API_VERSION`. An event carries the version of the
  endpoint that sends it, or the account's default through `stripe listen`, so webhook and saved-endpoint checks use
  `StripeRequest::sameRelease()`, never an exact match. A handler that reads a field from a newer monthly version handles
  its absence, because older versions do not send it. Only a new release name needs a new endpoint
  ([steps](docs/verification.md#webhook-continuity)).
- Settings: runtime credentials come from `Stripe/Settings.php` `config()` and `Stripe/Client.php` sends with them;
  only `Stripe/Endpoint.php` calls `StripeRequest` with other credentials.
- `BundledGateway.php` decides whether AE Stripe can take payments, record them or handle a webhook beside bundled Stripe.
- Gateway row: find this gateway's row with `Stripe/Settings.php` `gatewayQuery()`.
- Static or object: as in "Where code goes" (`Stripe/Client.php` object, `Payments/Rules.php` static).
- Guards: enforce an invariant once, where it writes or sends; edges present it; `NativeMoneyGuard.php` covers native.
- Help: tell customers to open a ticket (`Payments/Rules.php`).
- Stripe errors: read status, code and decline code once, in `Stripe/ErrorRead.php`; `Payments/Rules.php` maps them to reasons.
  `Stripe/Client.php` tells staff once when the key is refused; callers only handle their own work.
- Amounts people see: format them in `Stripe/Money.php` with the actual currency.
- Customer: `Cards/Customers.php` `id()` reads a user's Stripe customer; `owns()` says if an object or id is theirs.
- Logging: a fixed message `'AeStripe <what happened>'` with local ids and exception classes as context, never a Stripe
  payment, customer or card id; a failed Stripe request logs `ErrorRead::context()`, never the exception. `error`: a step
  stopped and staff must act; `warning`: a refusal, mismatch or failure that retries; `info`: an expected skip;
  `report($e)`: an unexpected exception.
- Unexpected failures where a Stripe request can fail: `Stripe/ErrorRead.php` `report()` logs the request's context.
- `tests/architecture.php` refuses a money write outside `Payments/Settlement.php`, a clock without a fake in
  `tests/fakes.php` or bypassing it, `Cache::lock`, persistent notifications, `StripeRequest`, `stripe_id`, the user
  scope by name, the outbox, attempts, renewals, payment reviews, Auto Pay or service holds tables or a gateway row
  lookup outside the owners, any audit `new_values->` query, a log message without the `AeStripe ` prefix, and a log or report call given a caught
  request exception or a context key named for an intent, payment method, customer or card.

## Small changes
Each test command runs alone with `PAYMENTER_TEST_APP` (CONTRIBUTING.md). The full offline
suite, `php -n tests/run.php`, takes seconds. `python3 tools/select_tests.py --base main` prints the test commands
your change needs, uncommitted edits included; `--run` runs them. One native matrix case runs with
`PAY_PENDING_MATRIX=1 PAY_PENDING_CASE=<case>[,<case>...] php tests/run.php`. Compare values with `same($label, $expected, $actual)`,
which prints both on failure.

| Change | Where it goes | Test |
| --- | --- | --- |
| A gateway setting | `Stripe/Settings.php`: the field in `getConfig()` and a typed reader with the default for stores saved before it; `docs/settings.md` | `php -n tests/run.php` (cases in `tests/settings.php`); `PAY_NATIVE_SUITE=gateway-settings php tests/run.php` |
| A refusal's words | Search the extension for the sentence: a constant in the class that throws it, or inline where it is thrown once (shared payment refusals and Stripe declines are in `Payments/Rules.php`) | Tests check the refusal's status and reason, not its sentence; a wording change gets no new test |
| A field of the invoice reversal summary | `Receipts/Reversals.php`, with money from `Receipts/Ledger.php`; `docs/receipt-returns.md` | `PAY_NATIVE_SUITE=receipt-reversals php tests/run.php`; totals also in `PAY_NATIVE_SUITE=receipt-storage php tests/run.php` |
| A dispute fact: its bill, evidence deadline or what `accountDisputes` returns | `Receipts/Disputes.php`, which reads and writes the dispute's row in `ae_stripe_receipt_entries` (a new column needs a migration); `Receipts/Observations.php` records the row; `docs/receipt-returns.md` | `PAY_NATIVE_SUITE=receipt-reversals php tests/run.php`; its hosting and bill in `PAY_NATIVE_SUITE=dispute-hosting php tests/run.php` |
| A Stripe webhook event | A row in `Webhook::EVENTS` and its case; the event table in `docs/stripe-setup.md` | `php -n tests/run.php` (cases in `tests/handlers.php`) |
| When a renewal retry is due | `AutoPay/Renewals.php`: `RENEWAL_RETRY_DAYS`, `retryDue()` and `nextRetry()`; `docs/auto-pay.md` | `PAY_OFFLINE_SUITE=charge-attempts php -n tests/run.php` (cases in `tests/renewal-retries*.php`) |
| Saved-card notice retention or retry | `Cards/SavedNotices.php`: `RETENTION` (also the oldest payment that queues a notice, read by `Cards/AfterPayment.php`) and `deferSavedNotice()` (backoff and the 20-attempt cap); rows in `ae_stripe_card_notices`; `docs/saved-cards.md` | `PAY_PENDING_MATRIX=1 PAY_PENDING_CASE=followup-retention php tests/run.php`; retries: the same with `followup-queue-outage-503` |

## Tests
- Name the failure, then extend an existing case that reaches it. One case per decision branch, no input combinations.
- Offline: rules, Stripe replies, amounts. Native: models, SQL, requests, Livewire. Browser: page behaviour. MariaDB: locks.
- Keep the only proof of money, ownership, permission, consent or a lock; a removed case names the case that still catches it.
- Test behavior: data and who sees it, status, actions, links, money, refusal reasons, escaping, legal and consent words,
  accessible names. Do not pin other copy; words are reviewed, and a reword must not break a test.
- Keep `tests/run.php`, `tests/native-pending-matrix.php` and `tests/native-ci-selection.php` in step with every case.

A PR that changes structure quotes `tools/metrics.py --diff main`.
Before committing, pass the offline tests and lint every PHP file on PHP 8.3+.
Before release, compare two native ZIP builds and record the sandbox checks actually run.
Keep `dist/` ignored. Use Conventional Commits, preserve contributor attribution,
and use no generated-by trailers.
