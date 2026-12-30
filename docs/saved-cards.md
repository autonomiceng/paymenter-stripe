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
Run it in a sandbox first.

Invoice payment labels such as `Visa **** 4242` are kept by the extension, never card numbers or fingerprints, and
earlier payments are not backfilled. Native Paymenter has no transaction attribute for them, so a theme that wants to show the label or a failed payment's reason calls
`Paymenter\Extensions\Gateways\AeStripe\TransactionMethods::recorded($transaction)` rather than reading the table.
A list of payments calls `recordedFor($transactions)`, which answers by payment ID from one read.

A theme that emails customers about failed payments can ask `AeStripe::startedByCustomer($transaction)` inside the
payment's created or updated event. It is true for a payment the invoice's owner started on a page, and false for an
automatic charge and for one staff made. Ask during the event: once the payment succeeded or was canceled it is always
false. After a declined card form it stays true while the customer can try that payment again; a declined saved card
ends its payment, so it is false. It doesn't tell that they saw the result: an answer can get lost, and a webhook can
report a failed bank check after they left. So wait a while, then email if the invoice is still unpaid. A bank payment
that was processing can also fail days later: check whether the payment's status changed.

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
before the confirmation gives the answer `Gone`. Nothing was charged, so the caller may mark the card and
try another copy. On any other exception, stop and never try another copy: a `PaymentPendingException` may still take the
money. Compare the type, never the message.

## Removal after replacement

[Replace](auto-pay.md#replacing-the-auto-pay-card) creates a setup for the old agreement ID. Only another
Replace for that card can reuse it. Add card has a separate setup. Confirmation records versioned consent
without changing the setup's purpose. The bank return and webhook share the same save receipt. The new card, consent,
service links and old card's `replaced_by` mark commit together. The old card stays listed until removal
succeeds. The gateway tries immediately after commit and retries every five minutes. Before detaching it
checks that the new card is still saved and that no Auto Pay choice or service still uses the old card.
A cancelled service does not block removal.
If either check fails, the old card stays. Once detaching starts, the gateway finishes that removal even if
the new card is removed too. A copy of the old card saved after that stays. If staff chose the old card for a
service since, the removal ends and the card stays saved and usable.
An unanswered detach is checked at Stripe before another try.

## Copies, removal and cleanup

The native agreement is the selectable payment method. A bundled Stripe import can be listed and bound
before it has a verified copy. The gateway cannot mark it missing until a save verifies it.

Each save keeps a receipt of its consent terms and time, and of the staff member who agreed while acting as the
customer (`consent_staff_id`); receipts survive removal and user deletion.

Saving a card reuses the newest local agreement with the same Stripe fingerprint, for the same Paymenter user,
Stripe customer and AE Stripe gateway, skipping one that is being removed; a card without a fingerprint matches nothing. Link saves match the full
Stripe Link account email, ignoring case; billing email and masked labels never identify an account. Other
method types never match. In Add card, a match leaves service bindings and Auto Pay as they are. Existing
duplicates and attached Stripe methods remain intact for provider references and Auto Pay. Every verified copy
receives the expiry and consent refresh, including verified receipt-only incoming copies that provider
subscriptions may still charge. Once a save binds to an older agreement, its own incoming copy, which no local
agreement names, is detached with a send key frozen by its receipt; older copies are not. A finished save
answers retries from its receipt before any method read. A lost detach leaves the copy attached, and removal
detaches it. Card matching uses the provider fingerprint for every brand. Each copy has
its own newer-consent check. Saves, removal and duplicate cleanup share one cache lock, which needs the
[shared cache store](verification.md#hosting). The theme groups verified identities for display and keeps the
original selected agreement IDs.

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

Each confirmed detach commits on its own, the clicked copy last; a Stripe failure keeps the removal pending for a
retry, which unlinks and removes only agreements the user and gateway still own.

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

At ordinary checkout, the original invoice tab shows the same success notice as Add card, once.
If the save takes longer, the tab explains the delay and checks once a minute. A webhook or scheduled
recovery can finish the save. A refused save shows no success notice.

When a [held payment](verification.md#resolve-a-held-card-payment) settles, the same card save and
scheduled recovery apply, but there is no invoice tab to notify.

A pending checkout can no longer save a card or turn on Auto Pay after 30 days. Removing a card cancels
both pending choices. Changing Auto Pay leaves the choice to save a card in place.
Notices nobody saw expire after 30 days; save receipts keep the history. A confirmation that cannot be recovered
stops after 20 attempts, and the page stops polling. A later successful webhook can still finish it, and the page
shows that after a refresh. Only a missing, mismatched or
unsuccessful payment uses an attempt: access errors, rate limits, outages and local failures only back off, and
access warnings reach the log at most once an hour per key and reason. Each recovery pass reads up to 200 due notices.
