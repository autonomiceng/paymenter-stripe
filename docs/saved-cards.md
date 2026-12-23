# Duplicate saved cards

Saving a card or Link account that is already saved reuses the saved agreement; [Copies, removal and
cleanup](#copies-removal-and-cleanup) says how copies are matched.

Explicit setup consent permits `allow_redisplay=always` on the retained card.
Before detach, cleanup reserves the verified survivor in `ae_stripe_card_reservations`
for that user and duplicate reference. Only the recorded customer and gateway can
resume cleanup with that survivor. Saving or removing a card leaves the reservation
intact, including on an imported agreement with no save. Each saved copy
points to its latest confirmed save, so an older unfinished save cannot undo it.
Removing the retained agreement still prevents reuse. The setup redirect returns one native notification:
“This card is already saved. We updated its expiry to MM/YYYY.” (for Link: “This Link account is already saved. We updated it.”)

From the Paymenter root, review existing duplicates with
`php artisan ae-stripe:deduplicate-cards`. It only reads Stripe and lists local
agreement IDs, matching both fingerprint and expiry.
`php artisan ae-stripe:deduplicate-cards --apply` detaches fresh duplicates only when they have no service or account Auto Pay binding.
When resuming a verified already-detached duplicate, it moves remaining owned bindings to the same-card survivor before removing the entry.
It preserves the broadest existing redisplay setting and rechecks ownership and bindings before removal.
Cleanup makes provider calls outside database transactions and rechecks exact local state before writes.
Failed agreements are reported while the remaining rows continue. Busy shared locks and changed plans
are identified as retryable; other failures retain the manual-review message.
If any agreements are skipped, the command reports the count and exits nonzero.
Cards being removed or reserved for another cleanup cannot be survivors. Unresolved bound reservations also exit nonzero.
If the survivor was removed but its original card is still attached to the same customer, apply cancels that unused reservation
without detaching the original. Already-detached cards without a verified survivor remain reported for reconciliation.
Stripe supports changing the retained card’s [expiry fields](https://docs.stripe.com/api/payment_methods/update?api-version=2026-12-16.endive&query=card).
Use a sandbox first. No cleanup has been run against a live installation.

Invoice payment labels such as `Visa **** 4242` are stored in the extension-owned
`ae_stripe_transaction_methods` table (see [verification](verification.md#saved-methods)). Native Paymenter 1.5.9
has no transaction attribute for them, so a theme that wants to show the label or a failed payment's reason calls
`Paymenter\Extensions\Gateways\AeStripe\TransactionMethods::recorded($transaction)` rather than reading the table.
A list of payments calls `recordedFor($transactions)`, which answers by payment ID from one read.

## Contract for other extensions

Other extensions and themes read saved-card state through the configured AE Stripe gateway, which implements
`Paymenter\Extensions\Gateways\AeStripe\Contracts\SavedCardOwner`. Storage is private to the gateway.
Neither of these two methods calls Stripe.

- `savedCards(User $user, iterable $agreements): array` returns one entry per agreement that belongs to the user,
  is not deleted and uses the AE Stripe gateway, keyed by agreement id: `['identity' => ?string, 'usable' => bool,
  'version' => string]`. `identity` is the card or Link account identity AE Stripe verified for this user's Stripe
  customer and gateway (64 lowercase hex characters), or null when none was verified; copies of the same card share
  it. `usable` is false while the card is being removed, after it was removed, or after it was marked missing.
  `version` is opaque; pass it back unchanged.
- `markSavedCardMissing(User $user, string $reference, string $version): bool` records that Stripe reported the
  card with this `external_reference` missing or attached to another customer. It changes nothing and returns false
  unless the card's verified record still has that `version` and is usable. A missing card keeps its identity and
  can still be bound; the next verified save of that card makes it usable again.

### Paying with one copy of a card

Two copies of one card are two agreements, and Stripe can lose one of them. To pay with a copy it still has, ask the
gateway about one copy, then charge it. These two calls reach Stripe and are not part of `SavedCardOwner`.

`checkSavedCard(User $user, BillingAgreement $agreement)` reads that card at Stripe once and changes no card. When our own
records already rule the card out, it answers without asking Stripe. A key Stripe refuses alerts staff. It returns a
`Paymenter\Extensions\Gateways\AeStripe\Cards\SavedCardCheck`:

| Answer | Meaning | What the caller may do |
| --- | --- | --- |
| `Usable` | The card belongs to the user's Stripe customer. | Charge it. The charge checks again. |
| `Gone` | Stripe answered 404 `resource_missing`, or the card belongs to another customer or to none. | Mark it with `markSavedCardMissing` and try another copy. |
| `Unknown` | No proof: Stripe did not answer, refused the key or left out part of the card, the user has no Stripe customer, or the agreement is another user's, another gateway's or removed. | Stop and let the customer try again. Never try another card. |

`charge` throws `Paymenter\Extensions\Gateways\AeStripe\SavedCardDetachedException`, a `DisplayException`, when its own read
before the confirmation shows the card is no longer the customer's. Nothing was charged, so the caller may mark the card and
try another copy. On any other exception, stop and never try another copy: a `PaymentPendingException` may still take the
money. Compare the type, never the message.

## Copies, removal and cleanup

The native agreement is the selectable payment method. A bundled Stripe import can be listed and bound
before it has a verified copy. The gateway cannot mark it missing until a save verifies it.

`ae_stripe_card_saves` holds one acceptance per user, source intent and incoming reference. It records
the terms and time before the remote refresh, then the retained reference and replay result when the
agreement commits. A pending save has no retained reference. Its incoming copy is still checked on
later saves and removal. Receipts survive removal and user deletion.

`ae_stripe_card_methods` holds the current identity, save link, availability and revision per user and
provider reference. Only the recorded customer and gateway may use that evidence. Removing an old
missing agreement after a customer change carries no identity or save link into the new scope.
A new verification or availability change replaces the revision. For saves accepted in the same
second, the later receipt id wins independently on each copy.

Saving a card reuses the newest local agreement with the same Stripe fingerprint, for the same Paymenter user,
Stripe customer and AE Stripe gateway, skipping one that is being removed; a card without a fingerprint matches nothing. Link saves match the full
Stripe Link account email, ignoring case; billing email and masked labels never identify an account. Other
method types never match. A match leaves service bindings and Auto Pay as they are. Existing
duplicates and attached Stripe methods remain intact for provider references and Auto Pay. Every verified copy
receives the expiry and consent refresh, including verified receipt-only incoming copies that provider
subscriptions may still charge. Once a save binds to an older agreement, its own incoming copy, which no local
agreement names, is detached with a send key frozen by its receipt; older copies are not. A finished save
answers retries from its receipt before any method read. A lost detach leaves the copy attached, and removal
detaches it. Card matching uses the provider fingerprint for every brand. Each copy has
its own newer-consent check. A shared native cache lock
serializes saves, removal and duplicate cleanup. Save, removal and cleanup HTTP run outside database owner
transactions. Before reserving a survivor and again after provider writes, cleanup compares the customer,
live agreement ids and details, scoped method revisions and each relevant reservation's customer, gateway
and survivor. It checks service and Auto Pay bindings before detach and reconciles owned bindings again
afterward. A stale plan is retryable. The committed reservation permits recovery after an interrupted detach. Consent source receipts
retain acceptance time and prevent a retried save from replacing a later expiry. The theme groups verified
identities for display and keeps the original selected agreement IDs. Offline fakes do not prove distributed
cache behavior or real database concurrency; check those in the test-mode sandbox before release. All workers must use the same database, Redis, Memcached
or DynamoDB cache store and lock namespace. Array, file, null, failover and other stores are refused for saved-method
changes; configure a central store (including its required lock table for database caching).

Repeated Add card returns wait up to five seconds for the saved receipt, then reuse its result. A longer wait
shows a retry notice. Removal verifies and detaches every matching local method and its receipt-linked incoming
copies outside the owner lock. A confirmed missing candidate is skipped; a confirmed missing clicked method
uses its server-verified identity index to find remaining copies. Without that identity it removes only its own
local entry and warns that other copies could not be verified. Pending and completed save receipts are marked
removed so a delayed setup or payment webhook cannot restore them. Cleanup redirects completed receipts to the
verified surviving agreement, including retries after a detach. Unrelated receipt-only methods with a verified
different identity are skipped before Stripe reads; unknown identities are still verified remotely. Other provider failures stop native local
removal so it can finish on retry. Confirmed detached copies are reconciled immediately even if a later copy fails:
their owned service/account links are cleared, their local entries retired and their receipts prevented from replaying.

Before detach, `ae_stripe_card_removals` records one member per user, clicked reference and copy,
including the clicked copy. Each member keeps its original customer, gateway and agreement id, if any.
Different clicks can share a copy. Each confirmed detach commits separately, with the clicked copy last.
A retry after a customer change can only verify uncertain outcomes by reading Stripe and reconcile confirmed
ones locally. Reconciliation unlinks and removes only original agreements still owned by the user and gateway.
It preserves reassigned and replacement rows. Provider failures keep removal pending for retry.

Checkout first saves and duplicate saves retain the same success notice shape as Add card. Each checkout tab
sends an opaque token through confirmation, bank authentication and the invoice return URL. The notice is a row of
`ae_stripe_card_notices`, one per user and token, scoped to that user and invoice. The matching native invoice
component claims it by moving the row from `ready` to `shown` under the user lock; requests with stale sessions cannot
deliver it twice. The notice can precede its save. Its user, intent and incoming reference identify
the exact receipt to mark consumed on delivery or expiry, preventing repeated confirmation from restoring it.
Requests without the token, other invoices/users and non-invoice components leave it untouched. A failed delivery transaction can retry. Notice state is independent
of cleanup snapshots and the payment-attempt recovery namespace.

Account card selection, the Auto Pay switch and the native service/invoice
recurring-default actions use the same shared per-user lock as cleanup. Binding a reserved or removing
reference returns a retry message before any preference or consent changes. Turning Auto Pay off remains
available. Cleanup verifies the survivor again after detachment, then moves remaining owned service and
account links to that same-card survivor under the owner lock, preserving consent and other settings.
Interrupted detached plans resume reconciliation even when bound; unresolved ownership, customer or
identity conflicts remain reported with a nonzero exit on every rerun, including a read-only dry run.

Removal marks a reference in progress before HTTP and permanently removed only after its detach is
confirmed. A fresh Add card save of the same physical card may create a new provider reference while a
failed removal is pending, without reusing or refreshing its uncertain references. Retrying Remove still
verifies all matching copies, including the newly saved one. Confirmed removed references remain removed.

## Checkout save notices

Checkout confirmation records include the payment intent and original tab token before saving starts.
A successful webhook or the scheduled recovery completes a deferred confirmation, and the original
invoice can receive it on a later poll. Refused saving produces no success. Reusing a token for another
intent allocates a distinct stable token. Abandoned pending, ready and shown notices expire after 30 days
(`SavedNotices::RETENTION`); existing saved method receipts preserve delivery history. Missing intents back off independently, and irrecoverable
confirmations stop scheduled recovery after 20 attempts. A later successful webhook can still finish
a retained confirmation. Access errors, rate limits, connection, unreadable responses and local failures only back off;
they never consume the confirmation attempt budget. A succeeded intent whose notice completion is
still pending also keeps its budget. Only missing, mismatched or non-succeeded intent outcomes
consume attempts. A payment-method 404 during saving is ambiguous and keeps the succeeded intent's
budget; a definite removed-method receipt still refuses replay. A true intent `resource_missing`
waits a day and uses the intent budget. Exhaustion distinguishes a missing intent from an intent
that did not succeed or match. Earlier access warnings include a sample invoice/intent and stage,
aggregated per configured key and reason to at most once an hour, without keys or response bodies.
401/403, rate limits, server and connection outages stop each recovery pass; per-row 400/402/409
and saving-stage 404 back off while allowing unrelated rows to proceed. Non-consuming failures
grow an independent bounded backoff and never create a terminal state.
Notice-only maintenance failures do not fail settlement or unrelated inheritance.
The invoice keeps a notice-specific poll until completion/refusal/expiry, including after payment polling stops. Confirmations
for intents older than the retention period are not recreated.
The original tab explains delayed saving once and reduces its notice poll to once a minute.
Failed notices stop polling but can deliver a later webhook success on an explicit refresh.
Recovery reads up to 200 pending rows whose `retry_at` is due and whose user exists, the longest due first; retention
reads up to 200 rows older than the retention period, including those of deleted users, while preserving receipts.
Recovery never reads a row whose `retry_at` is still ahead, and retention never reads a row younger than the retention period. Exact row identity and values are
rechecked under the owner lock before any change.
