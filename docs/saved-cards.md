# Saved cards

Read this before changing how cards and Link accounts are saved, matched, removed or shared with other extensions.
Consent to charge one later is [Auto Pay](auto-pay.md).

| To change | Start in |
| --- | --- |
| Verified copies, availability, survivors of cleanup | `Cards/Index.php` |
| Saving and its receipt | `Cards/Saving.php`, `Cards/Saves.php` |
| Removing | `Cards/Removal.php` |
| The duplicates command | `Cards/Duplicates.php` |
| The result of saving at checkout | `Cards/SavedNotices.php`, `Cards/AfterPayment.php` |

`python3 tools/select_tests.py --base main` prints the tests. The native agreement is the method a customer selects.
Each save keeps a receipt with its consent terms, time and the staff member who acted for the customer. Receipts survive
removal and user deletion. Saves, removal, cleanup, the Auto Pay switch and service or invoice defaults share one lock,
which needs the [shared cache](verification.md#hosting).

## Saving a card that is already saved

- A card matches by Stripe's fingerprint, for the same user, Stripe customer and gateway. Link matches by its full
  account email, ignoring case. A billing email or masked label never identifies an account. Without a fingerprint, or
  for another method type, nothing matches.
- A match reuses the newest local agreement that isn't being removed, and refreshes expiry and consent on every verified
  copy. Service links and Auto Pay stay as they are. The customer reads "This card is already saved. We updated its
  expiry to MM/YYYY."
- The incoming copy is then detached at Stripe with a frozen send key. Older copies stay, because subscriptions or Auto
  Pay may use them. If the detach is lost, removal does it later.
- A finished save answers a retry from its receipt. A repeated return waits up to five seconds, then shows a retry
  notice. An older unfinished save can't undo a newer one.
- An imported agreement can be shown and used before it has a verified copy. It can't be marked missing until a save
  verifies it.

## Removal

Removing a card finds every matching copy, marks it in progress, and detaches each at Stripe outside the owner lock, the
clicked one last. Each confirmed detach commits on its own: its links are cleared, its entry removed, and its receipts
marked so that a late webhook can't bring it back.

- If Stripe fails, the removal stays pending and a retry finishes it. Confirmed copies stay removed.
- A copy Stripe says is missing is skipped. If the clicked card itself is missing, its verified identity finds the
  others. Without one, only that entry goes, with a warning that other copies could not be checked.
- The same card can be added again while a removal is pending. Retrying Remove then removes that copy too.
- Using a card that is being removed or reserved returns a retry message before anything changes. Auto Pay off always
  works.

### Removal after replacement

[Replace](auto-pay-pages.md#replacing-the-auto-pay-card) has its own setup, tied to the old card. The new card, its
consent, the service links and the old card's `replaced_by` mark commit together. The old card stays listed until it is
gone. The gateway tries at once, then every five minutes.

Before it detaches, the new card must still be saved and no Auto Pay choice or active service may use the old one.
Otherwise the old card stays. Once detaching starts it is finished, even if the new card is removed too. An unanswered
detach is checked at Stripe first. If staff chose the old card for a service meanwhile, the removal ends.

## Clean up existing duplicates

Run it in a Stripe sandbox first. From the Paymenter root:

```sh
php artisan ae-stripe:deduplicate-cards
php artisan ae-stripe:deduplicate-cards --apply
```

The first only reads Stripe and lists agreement IDs whose fingerprint and expiry both match. `--apply` detaches
duplicates that no service or account Auto Pay uses. Before a detach it reserves the copy that stays in
`ae_stripe_card_reservations`, and checks that copy again afterwards.

- A run that was interrupted after a detach goes on: it moves the remaining links to the copy that stays, then removes
  the entry. Consent and other settings are kept.
- If that copy was removed but the original is still attached, `--apply` cancels the reservation and detaches nothing.
- Failures are listed while the rest continue. Anything skipped makes the command exit nonzero, also in a read-only run.
  Busy locks and changed plans say to run it again. Ownership or identity conflicts, and a detached card without a copy
  that stays, need manual review.

## Contract for other extensions

Read saved-card state through the configured gateway, which implements `Contracts\SavedCardOwner`. The tables are
private. These two don't call Stripe.

- `savedCards(User $user, iterable $agreements): array` answers for the user's own, undeleted agreements of this
  gateway, by agreement ID: `['identity' => ?string, 'usable' => bool, 'version' => string]`. Copies of one card share
  an `identity`, which is null when none was verified. `usable` is false while the card is being removed, after that,
  and when it is marked missing. Pass `version` back unchanged.
- `markSavedCardMissing(User $user, string $reference, string $version): bool` records that Stripe lost the card with
  this `external_reference` or gave it to another customer. It returns false and changes nothing if the version moved on
  or the card is not usable. The next verified save makes the card usable again.

### Paying with one copy of a card

Stripe can lose one of two copies. `checkSavedCard(User $user, BillingAgreement $agreement)` reads one at Stripe, unless
our records already rule it out, and returns a `Cards\SavedCardCheck`:

| Answer | Meaning | What the caller may do |
| --- | --- | --- |
| `Usable` | It belongs to the user's Stripe customer. | Charge it. The charge checks again. |
| `Gone` | Stripe has no such card, or it belongs to another customer or none. | Mark it with `markSavedCardMissing` and try another copy. |
| `Unknown` | No proof: no answer, a refused key, or not this user's card. | Stop and let the customer try again. **Never try another card.** |

`charge` throws `SavedCardDetachedException` when its own read says `Gone`. Nothing was charged, so another copy may be
tried. After any other exception stop: a `PaymentPendingException` may still take the money. Compare the type, not the
message.

### Payment labels and failed payments

- `TransactionMethods::recorded($transaction)` gives the label, such as `Visa **** 4242`, and why a payment failed.
  `recordedFor($transactions)` answers for a list in one read. Older payments have none and get none later. Only the
  label is kept, never a card number or fingerprint. Don't read the table.
- `AeStripe::startedByCustomer($transaction)`, asked inside the payment's created or updated event, says whether the
  invoice's owner started it on a page. It is always false later, for automatic and staff charges, and after a declined
  saved card. It doesn't say that they saw the result. To email about a failure, wait a while and check that the invoice
  is still unpaid. A bank payment can fail days later.

## Save notices at checkout

The invoice tab shows the result once. If saving takes longer, the tab says so and checks once a minute, and the webhook
or the scheduled recovery can finish it. A save that belongs to a [held
payment](held-payments.md#resolve-a-held-card-payment) has no tab to tell.

- After 30 days a pending checkout can no longer save a card or turn on Auto Pay, and unseen notices expire. Receipts
  stay.
- Removing a card cancels both choices. Changing Auto Pay keeps the choice to save.
- Recovery stops after 20 attempts. Only a missing, mismatched or unsuccessful payment uses one. Outages, refused access
  and rate limits only wait longer. A later successful webhook can still finish it. Each pass reads at most 200.
