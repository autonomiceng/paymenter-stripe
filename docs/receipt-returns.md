# Shared receipt returns

## Caller contract

Use the configured AE Stripe gateway instance implementing
`Paymenter\Extensions\Gateways\AeStripe\Contracts\ReceiptOwner`.
These are internal service methods,
not customer HTTP endpoints. Domains calls them through its gateway adapter;
native invoice and line entitlement decisions remain with the caller.

`Paymenter\Extensions\Gateways\AeStripe\ReceiptPresence` is independent of
gateway configuration. `hasForInvoice(Invoice $invoice, bool $locked = false)`
reads the writer and returns true for any retained receipt on that invoice,
even without a gateway or a matching native payment. A configured or enabled
gateway alone does not establish presence. Locked reads require the caller's
open transaction and keep the receipt row lock until that transaction ends.
An unreadable or missing ledger raises an error, not a false result.

`settlementGuardActive()` checks whether the native settlement listener resolves
to the AE guard and the actual AE invoice updating hook is registered. It does
not depend on receipt presence or configuration. A retained gateway row or
receipt after deletion does not establish that the guard is active.

The stable install-history identities are the native gateway extension
`AeStripe` (`ReceiptPresence::GATEWAY_EXTENSION`) and the first AE migration
`2026_10_22_000001_create_ae_stripe_payment_fees`
(`ReceiptPresence::INSTALL_MIGRATION`). Installation runs the native migrator.
If source is unavailable, consumers can still read these identities in native
gateway history (including soft-deleted rows) and migration history. Only a
successful, complete history read showing neither identity establishes never
installed. Retained history with missing source, an unreadable history or
unprovable absence is unavailable, not an empty receipt ledger. Native gateway
discovery and the independent receipt presence read remain separate checks.

| Method | Contract |
| --- | --- |
| `autoPayDefault($user)` | Read account consent; not authority to charge a particular invoice. |
| `autoPayGeneration($user)` | The account's Auto Pay choice count, zero before the first choice. A plain read; the caller's user scope makes it current. |
| `withReceiptScope($ownerId, $work)` | Start the caller's money transaction with the gateway scope held. |
| `allocateReceiptReturn($invoice, $paymentIntentId, $allocationKey, $amountMinor)` | Reserve the exact caller allocation locally; send after commit. Outside a transaction, reserve and send itself. |
| `receiptReturnStatus($invoice, $paymentIntentId, $allocationKey)` | Current allocation or null. |
| `receiptLedger($invoice)` | Current ledger under the caller's invoice lock. |
| `receiptPostingFacts($invoice, locked: true)` | Verified native posting facts per recorded receipt under the caller's invoice lock. Omit the flag for a local advisory read. |
| `receiptLedgerProjection($invoice)`, `receiptReversalProjection($invoice, $paymentIntentId)` | Local advisory reads, not payment authorization or proof of absence. |
| `receiptPostingFactsFor($invoices)`, `receiptLedgerProjectionFor($invoices)` | The unlocked facts and ledger rows of many invoices, by invoice ID in the order given. For each invoice they equal the single call. The number of queries does not grow with the list. |
| `cardPaymentBlocks($invoices)` | One batch gives `refused` (the same map as `cardRefusals`) and `waiting` (invoice ID to `checking` for an unanswered Confirm or `processing` for funds on the way). While waiting, accept no second payment, including a manual one. A native Processing transaction without a card attempt is not listed. Read it on the invoice. A claimed Confirm waits through retirement or a hold until settlement, refusal or verified cancellation. Staff can [review a hold on the invoice](verification.md#resolve-a-held-card-payment) or use `ae-stripe:resolve-charge`. The `cancel` map identifies bank checks and declined forms that may still be open in a browser. The customer can resume the bank check or retry a declined payment. Verify cancellation before replacing either payment or recording a separate receipt. |
| `cardRefusals($invoices)` | Of many open invoices, the ones our records hold for staff, as invoice ID => the sentence Pay shows: a payment on hold for staff, or an invoice with no Stripe payment ID to continue whose receipts show an open return, refund or dispute, or do not add up. It reads stored records only. Pay reads Stripe first when it has a payment ID, and that answer can end a hold this list still names. The sentence is about cards: other ways to pay are the caller's to offer. A pause of all payments is not in the list: Pay says it. Read-only and without a lock. The number of queries does not grow with the list. |
| `lostDisputes($afterAt, $afterKey, $limit)` | Page recorded lost disputes outside a transaction. Start with `(0, '')`; rows newer than five minutes are skipped until a later poll. For the next page use the last row's `updated_at` and `payment_intent_id . ':' . allocation_key`; poll again from that saved cursor, which stays `(0, '')` until a page returns a row. |
| `accountDisputes($user)` | Each dispute on the account that took or holds money, oldest invoice first: `open`, `won`, `lost`, or `closed` once its bill is settled, with the bill's invoice id. Read-only and safe inside the caller's transaction. |
| `accountDisputesFor($users)` | The disputes of many accounts, by user ID in the order given; an account with none has an empty list. For each account they equal the single call. One query answers the whole list. |
| `needsStaff()` | What needs staff now, for a page or an alert of the host, as rows of `code`, `key`, `invoice_id`, `amount`, `due` (epoch seconds) and `url`. The codes are `dispute_reply_due` (with `at_stripe`: true when the payment has no receipt here, so only `url`, its page at Stripe, takes the reply), `access_refused` (with `requests`: what a restricted key may not do, empty when Stripe refuses the whole key), `charge_unknown` (once its invoice is deleted, `url` is its payment at Stripe, and it ends a week after the deletion), `fraud_warning` (until a full refund, a dispute or seven days), `dispute_won_review` (won after its invoice was cancelled or its loss paid again, until staff mark it resolved; with `paid_again`, `amount` is what the customer paid again, otherwise what the bank gave back), `renewal_missed` (the first automatic payment never happened), `renewal_stopped` (a later look at a failed payment ended the tries left; both until the invoice is paid, closed or has nothing left to pay, and not while a payment is on its way; `since` is when staff were first told, in epoch seconds, or null while that notice waits), `open_reviews` (one row for each invoice with `openReviews()`, `count` says how many, and `kind` is `payment`, `refund` or `dispute`, or null when they differ) and `new_cards_paused` (until `until`: too many cards failed, so customers who never paid can't use a new one). A row is there while its problem is, and its key stays the same. Only the key of `open_reviews` changes: it stands for the invoice's newest items, so a newer item or settling the newest gives a new key, and settling an older one doesn't. It reads saved records only, never Stripe, so it may run every minute. Refunds to review are in `refundReviews()`. |
| `openReviews($invoice)`, `resolveReview($invoice, $key, $note)` | What staff settle by hand on one invoice, as rows of `key`, `words`, `url` and `since`: a payment at Stripe that isn't recorded here or doesn't match, a refund or lost dispute that couldn't be recorded, and money that came back from a lost dispute. A payment's row ends once staff record it, also when it was listed as an unfinished checkout. `resolveReview` ends any of them with a note in the audit log. It needs the right to view and edit invoices, moves no money, and stops the gateway from recording that payment by itself later. An unfinished checkout that succeeds later is a payment of its own. A refund's row is about one state: if it completes or fails later, that is a new row with a new key, in place of the earlier one. Money that comes back later from a recorded lost dispute is a new row too. |
| `openDisputes()` | The invoices with a dispute or a bank inquiry still open, in one read, for lists that show many invoices. |
| `lostDisputeInvoices()` | The invoices with a lost dispute, paid again or not, for the same lists. |
| `pendingRefundInvoices()` | The invoices with a refund still on its way, ours or one started in Stripe, for the same lists. Ours in `review` counts until Stripe says how it ended. |
| `paymentReturned($service)` | Whether everything paid for the service's current term went back to the customer. If so, only its own new invoice restarts it. |
| `invoiceReversalHistory($invoice)` | The display history of one authorized invoice as a list, empty without reversals. |
| `invoiceReversalHistoryFor($invoices)` | The same lists for many authorized invoices, keyed by invoice ID in input order. One query per group of up to 50 invoices. |
| `invoiceReversalSummary($invoice)` | The invoice's reversal history as `rows`, gross `totals`, an `overlap` flag, `dispute_fees`, `evidence_due` and `evidence_case` (below). For display only. |
| `invoiceReversalSummaryFor($invoices)` | The same display summaries for authorized invoices, keyed by invoice ID in input order. At most three queries cover the history, native payments and gateways per group of up to 50 invoices. |
| `cancelInvoicePayments($invoice)` | Retire payable attempts before opening a close or replacement transaction; false means clearance is unproved. |
| `invoicePaymentOpen($invoice)` | Current attempt/processing check. Required inside the `withReceiptScope` callback before a close or replacement decision; standalone calls are reads only. |
| `chargeDomainsRenewal($invoice)` | First retained renewal debit after invoice issuance commits, requiring published Domains authority. Returns whether payment work remains open. The legacy console dispatch is refused. |

Amounts are positive integer Stripe minor units in the receipt's currency. The
caller chooses a stable allocation key for each proved receipt share, such as
`domains:failed:123:receipt`, and commits it with the return plan. Retry that key
with the same amount; a different amount is refused. A genuinely new incremental
entitlement gets a different key, at most 180 bytes. AE Stripe owns uniqueness
and the separate provider idempotency key, derived from the payment intent,
allocation key and amount. The result's `key` is this AE return key, not the caller's
allocation key. `excess` is reserved for automatic overpayment returns and
`stripe:` keys for gateway observations. AE owns return status; the caller reads it
by allocation key rather than storing a second state machine.

### Staff refunds

A panel can offer **Refund** on a paid invoice through the configured gateway's
`ReceiptOwner` contract. Call `refundPayment(Invoice $invoice, int $transactionId, string $key, int $minor, string $reason): array`.
Older versions of the contract can lack this method. Check availability before offering a refund with those versions. Stock Paymenter has no such action.
The signed-in staff member needs invoice view and update and payment update permissions.
Pass the local succeeded AE Stripe transaction ID and a positive amount in Stripe minor units.
The caller must authorize the invoice, prove which lines and amounts qualify, handle any
affected services or orders and account for earlier adjustments outside this ledger.

Issue a lowercase `staff:<UUID>` on the server for each decision and bind it to the
staff member, invoice, payment and reviewed amounts. Only this method accepts that prefix.
Keep the key across resubmissions. The same payment, key and amount return the existing
allocation without another send. A changed amount is refused. The first reservation
records the authenticated actor, local payment ID, allocation key, amount and trimmed
one-line reason (5 to 500 characters) in the invoice audit event `ae_stripe_staff_refund`.
The reason stays in that audit.

The command takes the payment lock or joins the caller's transaction under
`withReceiptScope` in the lock order below. It returns the same allocation as
`receiptReturnStatus`. Inside a caller transaction a new refund is `reserved`.
After commit read the status again with the original allocation key. A definite
failure can become account credit. Staff receive an invoice link for credit, review
or a request stopped before sending. Do not pay the customer twice. A refund leaves
the invoice paid, and its confirmation posts the credit note that changes the bill (below).

The gateway provides the currency rules for the refund form.

- `refundCurrencyDecimals(string $currency): int` gives the decimal places allowed in the input.
- `refundFromMinorUnits(int $minor, string $currency): float` converts `refundable_minor` to the
  amount to prefill. Format it to the input's decimal places.
- `refundToMinorUnits(string|int|float $amount, string $currency): int` converts the entered
  decimal string to Stripe minor units for `refundPayment`. Validate the input precision first because conversion rounds.
- `displayRefundAmount(int $minor, string $currency, ?Invoice $invoice = null): string` uses the
  invoice's price style for a matching currency with a symbol, otherwise the currency code.

### Native posting facts

Pass a current invoice with its invoice lock held inside a transaction and
`locked: true` to `receiptPostingFacts(Invoice $invoice, bool $locked = false)`.
AE Stripe's own balance checks and the native Paid gate use this same read internally.
It takes no gateway scope and makes no Stripe call. A locked
read refreshes the invoice's succeeded transactions relation. The default is an
unlocked advisory read, even inside a transaction; its result is not authority
to reserve or spend money.
For a page that lists invoices, `receiptPostingFactsFor(iterable $invoices)` gives the
same advisory result for each one by invoice ID. The unlocked single call is that list
with one invoice. There is no locked list: a money decision locks and reads its own invoice.

The result contains `authoritative` (true only for the caller-declared locked
read), `invalid`, `hold` and `receipts`, keyed by PaymentIntent ID. Any invalid
receipt invalidates the result and sets the invoice hold. A valid hold identifies
outstanding exposure, not necessarily inadequate funding. Each bound receipt has:

| Field | Meaning |
| --- | --- |
| `refundable_minor`, `refund_refusal` | Staff refund limit in Stripe minor units and an explanation when zero, otherwise null. |
| `final` | True when the refusal can never lift: nothing is pending, in review or in disagreement (a lost dispute or a fully returned payment). An outside refund with money left is not final: its refusal sends staff to Stripe for what is still owed. With `refundable_minor` and `refund_refusal` it is the one refund decision staff pages show: Refund is hidden when final, otherwise muted with the refusal. |
| `receipt_id`, `gross` | Native invoice transaction primary key and original amount in minor units. |
| `refunded`, `credit`, `loss` | Canonical posted cash refund (native receipt's refunded amount), posted credit transfers and posted dispute losses, as nonnegative minor units. |
| `open_disputes`, `net_received`, `pending_returns` | Cash held by open disputes, net cash after confirmed refunds and open and lost disputes, and money reserved for returns, all in minor units. A bank inquiry takes no cash. |
| `movements` | Map of native transaction keys to `[signed_minor, is_credit_transaction]`. Null amount expects no succeeded movement; zero permits an absent movement or a zero row. |
| `confirmed_refunds` | Confirmed, deduplicated refund evidence by `refund:<Stripe refund ID>`, before the receipt cap. Native cash refunds have only one aggregate posting on the original receipt; do not sum these as separate native postings. |
| `credit_allocations` | Credited allocations by caller allocation key, with native return `key`, `credit_id` and `amount_minor`. |
| `dispute_losses` | Attribution by `stripe:dispute:<Stripe dispute ID>`, with native loss `key` and `amount_minor` (what Stripe kept once lost, otherwise zero). |
| `actual`, `worst`, `reservation` | Total posted deduction, worst deduction including unresolved exposure, and outstanding reservation (worst less actual), in minor units. A dispute on a refunded payment can take `actual` and `worst` above `gross`. |
| `invalid`, `hold`, `reason` | Evidence mismatch, unresolved exposure or invalidity, and reconciliation advice when held or invalid. |

The staff refund limit is the positive remainder of `gross` less `worst`. An unresolved
return, any outside refund, a dispute other than won or cleared, or invalid evidence
sets the limit to zero. The command checks gateway availability separately and the
worker still verifies the live charge before sending.

If Stripe still flags the charge as disputed, a staff refund can proceed only when
AE Stripe has recorded at least one dispute on the payment and every recorded
dispute is won or cleared. The flag still blocks automatic refunds.

A receipt whose binding cannot be proved has a null `receipt_id`, set
`invalid` and `hold`, a `reason`, a zero refund limit and a refusal. Do not use amounts from an invalid result.
Do not infer zero exposure from a missing entry. Every capture records its receipt
before the native payment, so a payment without one is refused. These are local
facts, not proof of absence of further Stripe reversals. Caller entitlement,
non-AE adjustments and pooled credit spend still need caller-owned evidence.

### Payment lock order

1. At transaction level 0, take the gateway scope through `withReceiptScope`.
2. Lock the owner's `users` row first among native rows. Then lock credit used,
   invoices, items and adjustment notes, orders, services and dependent rows in the caller's native
   order, with multiple rows within each group in key order. The owner row
   serializes differences in the dependent-row order between extensions.
3. Lock AE receipt ledger rows last.

The current ledger and allocation status reads can run under the caller's
existing invoice lock. An invoice-only writer must defer any work needing the
gateway scope or owner until commit. Never run Stripe HTTP inside a caller
transaction; prepare proof beforehand and reserve locally. Missing proof or
capacity refuses reservation. The AE-owned payment transaction may hold the
owner lock over at most one Stripe request bounded to five seconds; that is not
permission for a caller to send under its transaction. Rollback discards the
reservation without refund I/O. After commit, recovery may finish before the
method returns; inspect the result. A 409 is not permission for independent
credit.

All allocations share one immutable receipt budget. Combined allocations cannot
exceed `received_minor`, including reserved and pending amounts but excluding
`void`. AE Stripe owns refund requests, retry keys, recovery, native refund records, loss rows and credit fallback.
Callers must prove the failed invoice line and its return entitlement, net prior
refunds/credits outside this ledger, allocate it across positive receipts, and
retire/correct the failed obligation first: the email about a card refund of the whole invoice, or of exactly the
share of its one cancelled domain, says that the order was cancelled. That share is the amount of the active credit note
`Waived domain line #<invoice item id>`, which Domains posts before the return; without it the email stays general. Do not independently create credit or negative
transactions for an allocation handled here except as permitted by `void`. This API
does not infer line ownership or refund another gateway's receipts. A foreign refund prevents another return.

Each result includes `state`, `amount_minor`, `key`, `sent_at` and `refund_id` (null
until known). `credit_id` identifies the fallback credit when completed. States:

| State | Caller action |
| --- | --- |
| `reserved` | Wait for the caller's transaction to commit; money I/O runs after commit. |
| `pending` | Refund is still open. Wait; do not credit or send another refund. |
| `refunded` | Original-method return completed. Record the returned allocation. |
| `credited` | Refund definitively failed or was canceled; credit and native adjustment committed together. |
| `void` | A reversal recorded in the receipt ledger blocked an unsent allocation. No money moved for this allocation; its capacity is released. The caller may credit its proved remaining entitlement, net of reversals and prior returns. |
| `review` | Read `reason` and follow the invoice Audit Log/Stripe resolution path. No proof of no refund. |

A void means AE Stripe never sent the return key and a recorded reversal blocked it.
It does not prove Stripe has no other reversal; the caller is responsible for recovery
when later reversals are recorded. For a void, a disputed charge needs any recorded dispute
on that receipt (the flag stays set after closure). Without one, the allocation stays in review
and due for retry. When a return or reversal frees funding, the native Paid transition runs in its own
locked transaction after the observation commits, including when a new signed loss or credit
row fires a native settlement event. Lock conflicts retry in that transaction.
If settlement fails before the Paid write commits, the error is reported and the invoice remains
pending with its payment history intact. A later native settlement event can retry; staff can check
the recorded payments and set Paid once the failure is corrected and available funds cover the invoice.
If Paymenter's paid-invoice processing fails after the Paid write commits, the error is reported and
the invoice stays Paid. Changing its status does not rerun that processing, so leave it Paid; staff
check each invoice item and finish what is missing (renew the service, complete the upgrade or add
the credit). In either case, do not record another payment.

A refund made outside this ledger bars our send, even after it fails. An allocation that can still be voided becomes
`void`. Otherwise it completes as `refunded` with that refund, and sends nothing, only when all of this holds:

- the allocation covers the whole receipt;
- the ledger records that refund as succeeded, for the whole receipt on the same charge and currency, and records no
  other outside refund;
- Stripe's current list shows no other outside refund, and the charge as fully refunded;
- our own refund is absent or failed;
- every recorded dispute is won or closed, and a charge Stripe still flags as disputed has a recorded one.

In every other case it stays in review with a reason listing what Stripe shows, and later Stripe evidence is matched
automatically. If the matched refund fails later, the allocation goes back to review and no longer counts as paid out.
Nothing is sent or credited for it: staff settle it in Stripe.

Each PaymentIntent has one verified receipt in the extension's own tables; keep completed rows permanently.
A confirmed card refund changes the original positive transaction's native
`refunded_amount`, once per distinct confirmed refund ID. Allocation workflow
state is independent of the last confirmed cash outcome. A failed owned refund
becomes account credit plus one keyed negative native credit transaction
(`is_credit_transaction = true`), atomically with the ledger update.

A confirmed refund of a paid invoice posts one credit note, the row Paymenter's own
refund record (`ExtensionHelper::refundLocally`) writes, in the commit that raises the
refunded amount, so a replayed webhook, list read or reply finds nothing left to post.
AE Stripe writes both rows itself: core's helper saves the payment through model events,
which other extensions guarding the invoice refuse. Customers can see note descriptions,
so a description names only the local payment and how the money went back:
`Refund for transaction #<payment id>, to the payment method` for a card refund and
`Refund for transaction #<payment id>, as account credit` for account credit. The
Stripe refund stays in the ledger. The comma keeps these apart from core's
`Refund for transaction #<id> (<reference>)`. The note covers only what the invoice would otherwise owe, counting returns still reserved as
gone: a credit note already crediting that money (a cancellation, or a caller's line
waiver written before it returns the money) or an overpayment absorbs it first. A return
settled as account credit takes the same note once, when its keyed credit transfer is
first posted.
Overpayment (`excess`) returns and returns on open or cancelled invoices post none. A
refund that fails later keeps its note: an owned return's account credit replaces the
cash, and staff resolve an outside refund in Stripe, where a retried refund reuses the
note. Until then the invoice shows that amount as overpaid. Core's native refund
restrictions stay in force.
Native transaction and receipt binding restrictions, including staff recovery,
are described in the [README](../README.md). While AE Stripe boots, transaction
restrictions also recognize its soft-deleted gateway row. Unrelated invoices and users retain native permissions.

At each Paymenter upgrade, compare core's refund recorder and credit note model with this projection, then run the
receipt return suites (`php tests/run.php --receipt-returns`) against the new release. Run Domains' paid-refund test
with its AE Stripe pin set to this candidate: its harness loads only the pinned revision, so an unpaired run checks
an older projection. In both, a confirmed refund and its replay leave one credit note and a zero invoice balance.

A successful checkout payment on a closed invoice
reserves its whole receipt as `excess` and records the original gross receipt
without transaction events before sending the refund. Completion projects the
refund or credit without reopening the invoice. Only pending invoices may enter
native settlement on an AE transaction write; fee-only changes never settle an
invoice. Domains must not use funds
reserved for this return or independently credit or refund the receipt.

Owned `refund.created`, `refund.failed` and `refund.updated` events run the sweep's step
at once: read Stripe, then record the result under the same locks. A completed return
changes when its own refund has failed, and goes to review when a different refund is
recorded on its payment; an older successful read applied late changes nothing. If Stripe cannot answer (no reply, a rate limit or a
server error) or refuses the key, the return stays as it is and due. Nobody is told about the return until 23 hours pass without an
answer, then it goes to review and staff get one notice. A refused key raises the gateway's own staff notice at once. The
webhook answers an error so Stripe sends the event again. A refund can fail after a succeeded notice: proved
failure withdraws the cash refund and becomes credit once, posting a keyed credit transfer. Disputed outcomes are held for reconciliation. A completion notice
is due until `notified` matches the current state/reason, even after a prior pending
notice. The five-minute sweep reads at most 100 indexed due allocations and stops
its batch while Stripe cannot answer or refuses the key.

Recovery reconciles refund metadata before every send, with complete pagination
(up to our 1,000-refund inspection cap). Incomplete or foreign history, disputes,
access failures and expired unknown requests cannot produce a second refund or
credit. Restore API access or resolve the original payment in Stripe; an existing
matching refund will be recovered automatically. A missing old refund requires
Stripe request-log/support evidence before finance takes any external action.
Never clear a reservation to retry.

## Automatic overpayment returns

A successful checkout payment on an already paid invoice is
recorded in full. Each validated excess reserves an entry in the settlement
transaction. After
commit, AE Stripe returns the excess to the original method through the five-minute sweep above. Refund read and
write access is required.

Each immutable allocation has a payment/allocation/amount-bound idempotency key.
Recovery verifies customer, currency, dispute status and complete refund history
before sending. A first-send marker commits before HTTP. The send then repeats the
locked decision and holds the payment lock for that one bounded refund request; a lock
conflict after the request starts never resends it. Matching refund metadata
recovers a lost response; unknown sends are not replayed after our 23-hour boundary
because Stripe may expire keys after 24 hours. Pending refunds remain reserved.
Only a proved failed/canceled refund on an undisputed receipt becomes account
credit. `refund.failed`/`refund.updated` also recover a failure after a succeeded
notice, withdrawing the confirmed cash refund and using the same return key for the credit transfer. Saving gateway settings adds
these subscriptions to an existing endpoint in place; verify this on upgrade.

Ordinary receipts retain their full positive native transaction. Cash completion
updates its refunded amount; credit fallback posts one keyed negative credit
transaction. The native record and completion commit atomically. Audit entries and
customer notices show progress, completion or a problem. The outcome commits
with its notices in the outbox, which retries failed deliveries. After eight failed
attempts at a customer email, staff who can view Email logs get one notice that opens its failed entry there,
with the address and the error. Check whether it
arrived before contacting the customer: a failure can come after the mail server accepted it.

Unmatched external refunds, disputes, incomplete history and expired unknown sends surface
an invoice-linked problem and resolution path. Access problems keep retrying;
neither unknown refunds nor a 409 allows another refund or independent credit.
Customer/currency conflicts still use payment review because ownership cannot be
proved. Historical excess is not inferred from today's balance. Refunds created in the Stripe
Dashboard are not coordinated with this flow; Dashboard actions are not serialized
with API reads.

## Refund and dispute observations

Dashboard refunds (`refund.created`, `refund.updated`, `refund.failed`) and disputes
(`charge.dispute.created`, `charge.dispute.updated`, `charge.dispute.closed`,
`charge.dispute.funds_reinstated`) are recorded in the same receipt ledger under `stripe:refund:<id>` or
`stripe:dispute:<id>`. A dispute row also keeps its Stripe ID (`dispute_id`), the bank's reason as Stripe words it
(`dispute_reason`; the row's `reason` is the next step for staff), the
date Stripe wants a reply to a dispute or inquiry until it is sent (`evidence_due_at`, epoch seconds), when that reply
was first seen sent (`sent_at`, epoch seconds),
the fee Stripe took for it (`fee_minor`, kept after a win) and, once lost, its bill (`bill_invoice_id`). These rows do not
consume allocation budget and never enter the money-return worker. Owned return refunds keep their existing reconciliation.
Foreign refund history still prevents another return, even if that refund failed.
A card payment for a domain carries the statement descriptor suffix `DOMAIN`. An invoice
whose lines name no service, such as a staff invoice or a dispute loss bill, carries it
too: a wrong yes only leaves a payment out of automatic refunds; a wrong no would refund
a paid registration.

When a payment first succeeds, the gateway reads its charge with refunds before taking the invoice lock.
A checkout recovery can include that charge in its fresh payment read. The gateway asks for a separate refund
list if Stripe reports more pages, even when the refunded total is zero, or if a reported refund lacks
a complete list. It checks disputes when the charge
says it was disputed. If a required read fails or the amounts disagree, the payment
waits for the existing recovery check or webhook retry. This check sends no money.

The payment and its reversals are recorded in one transaction. A full refund or a dispute that took money
holds back delivery and stops a waiting renewal retry on the invoice. A partial refund on a payment that
covered the bill gets its usual credit note. An inquiry leaves delivery alone. The same refund and dispute
IDs count once when their own events arrive. Held payments keep their separate review rules.

If a pending partial refund succeeds while a dispute holds the invoice open, the refund is recorded
without a credit note and that amount stays due after a win.

An unpaid order can expire during a dispute, and staff can cancel an invoice after delivery.
A win on a cancelled invoice asks staff to check whether the customer received the service.
The notice, reversal reason and audit show what remained on that payment at the win.
They start with Net received and set aside account credit and pending returns, including
any existing excess return. An inquiry takes no cash. A later dispute gets its own record,
and replaying the win leaves the original amount in place.
The win starts no automatic return and leaves the invoice cancelled.

Each signed delivery retrieves the current Stripe object, then records it under the customer
and invoice locks. It must match the succeeded native AE Stripe receipt or an existing
closed-invoice receipt, its owner, Stripe customer, currency and received amount.
Charge-only disputes resolve through their charge's PaymentIntent. Events arriving
before an expected local settlement return a retryable error. Unrelated gateway
payments are ignored. A failed read or write rolls back
and propagates a non-2xx response so Stripe can retry; the original payment stays
recorded. Staff notices are queued with the write and sent from the outbox. An outside refund also emails the
customer once when Stripe reports it succeeded, as a refund made here does. Dispute prevention's own email says what
happened to the services and Auto Pay. Duplicate state creates no repeated audit or alert; stale open events
cannot reopen a won, lost or cleared dispute, including stale inquiry events. Confirmed refunds update the original receipt and post
their credit note as above. A lost dispute posts one keyed negative cash
transaction for what Stripe kept, and its bill asks for that amount. Kept is the money
the dispute's balance transactions took less what they gave back, without fees. It can
exceed the payment, or take a refunded payment a second time, so refunds never reduce it.
A loss with no usable balance transaction returns 409 so Stripe retries, and the log says
why. If Stripe kept nothing, there is no bill. Every other dispute state records Stripe's
disputed amount, which can change.

With a [dispute fee](settings.md) set, a new bill gets a second line, Dispute fee, for that
amount when Stripe's balance transactions show a fee for the dispute: one line per dispute,
however many fees they show, added only when the bill is issued. The hosting restarts once
the whole bill is paid. No fee is added when Stripe charged none or kept nothing, or when
the disputed invoice is still unpaid and so is its own bill: a late win could not cancel the
fee there. The invoice audit names that charge `dispute_fee`, and what Stripe took
`stripe_fee`.

If Stripe gives money back after the loss, the ledger row and its cash transaction fall
to what it still keeps, and staff get one notice with the amount and, unless it was cancelled,
the bill to check.
The issued bill does not change by itself. A lost account credit top-up is billed like any
other payment: its unused credit stays on the account, and the customer can pay the bill with it.

If a loss becomes a win, AE Stripe reverses the loss on the original invoice.
Any remaining balance on that invoice stays due. Several wins on the same
original invoice share one review of the current overpayment. Each win keeps
its own audit entry. Earlier notices show the balance at the time of the win.

For a separate replacement invoice, AE Stripe cancels any unpaid balance, the dispute fee
included, and restores the account credit used on that bill. What was paid on it, the fee
included, is what staff are asked to check. Check Transactions and Stripe
for completed or pending returns before refunding any amount still owed.
For a paid replacement, use the panel’s [AE Stripe refund action](#staff-refunds)
if available. On stock Paymenter, or for a partial card payment on a cancelled
bill, have staff with Stripe access refund the payment in the Stripe Dashboard.
Keep the invoice closed. Confirm the result in Transactions. If the panel offers
**Mark resolved**, record any return handled elsewhere on the original dispute.

For a win recorded before bill reconciliation was available, redeliver the
dispute event after checking for manual adjustments. The next verified win
reconciles that bill once. Further deliveries move no money.

A dispute hold belongs to the customer's account, not to one dispute. An open
dispute, or a loss first seen with money still taken, suspends the active hosting
on its invoice that the customer still owns; domains are left alone. While any of the
customer's disputes is open, held services stay suspended with no expiry, so Paymenter
cannot terminate them. When none is open but a lost dispute's bill is unpaid, they
expire on the earliest such bill's due date, so the overdue settings apply. Once no
dispute is open and every bill is paid or cancelled, they resume with the paid time
they had left when the hold began. The audit names the services that resumed in
`unsuspended` and any the host kept off in `not_resumed`. When staff unsuspend a
held service, its hold ends at once. A prevention refund ends the hold on its
invoice's services, which stay suspended with their paid-through dates.

A full refund stops a held service for good. When no dispute is open and everything
paid on the service's newest paid invoice went back by refund or account credit, its
hold ends and it stays suspended with its paid-through date, whether the dispute was
won, lost or cleared and whatever happens to the bill. Only its own new invoice
restarts it, so the customer's dispute notice does not say the suspension lasts while
the payment is disputed. Money a dispute took does not count as returned, because its
bill covers it, and a partial refund changes nothing. Each recorded refund applies the
same rule, so refund and dispute events can arrive in either order while the service
is held. A refund recorded after the service resumed does not suspend it again. The
invoice audit names these services in `kept_suspended`, with the reason in
`kept_because`, and the staff notice for a dispute or a refund made in Stripe says so
too.

For invoice page/PDF display, use `$gateway->invoiceReversalHistory($invoice)` after
authorizing access to the invoice. This uses unlocked local SELECTs only: no Stripe
calls, schema installation, payment lock or writes. It works when the gateway is
disabled. Results are
scoped to the stored invoice, owner and currency, with `kind`, `id`, `status`,
`payment_intent_id`, `received_minor`, `amount_minor`, `amount` (major units),
`currency`, `cash_confirmed`, `provider_created_at` and `recorded_at` (epoch seconds).
`note_id` is the credit note that refund created, or null. `review` is true while our own
return for it is in review, even when Stripe still reports the refund as open.
A dispute's row also has `fee_minor`: the fees Stripe took for that dispute less any it gave back, as last recorded, in the
invoice currency's minor units. It is null until Stripe shows a fee, and 0 when the fees come to nothing.
It has `dispute_reason` too: the bank's reason in Stripe's own word (`fraudulent`, `product_not_received`, or one this
version does not know), null until an event names one. `evidence_due` is the date that dispute's or inquiry's own reply
is due, in epoch seconds: null once the reply is sent, when Stripe gave no date, and once the bank has decided.
`reply_sent_at` is when AE Stripe first read that the reply was sent, in epoch seconds, and stays after the decision;
it is null when no event arrived between the reply and the decision, and again once an answered inquiry becomes a
dispute, which needs a reply of its own. Refund rows have none of these keys.
`provider_created_at` is Stripe's creation date, stored once from its refund/dispute
response. Later status changes never move it. Same-state observations fill missing
dates without another audit/notice. Owned refund responses also supply this date.
The install or upgrade hook creates the ledger before use. Display the provider
date when present; otherwise use `recorded_at`, labelled “Recorded.” The latter is
the last ledger observation time, not Stripe's creation date.
Owned allocations with a Stripe refund ID or completed account credit are included,
deduplicated against observations. A credited allocation shows `credited`, with a refund ID
only when Stripe created one. Its `return_key` matches the native credit transfer even
when the history `entry_key` identifies a Stripe refund. Before a refund ID arrives,
a staff reservation or pending refund appears as `pending` and a review as `review`,
with null `id` and `entry_key` of `return:<derived return key>`. The identified refund
replaces that row. Keep the matching keys off customer displays.
For accounting, use native `refunded_amount`. The history field `cash_confirmed`
identifies confirmed refunds even if the allocation is under review. This history is never proof
that Stripe has no other reversal. Keep its internal IDs off customer displays.

`invoiceReversalSummary($invoice)` returns that same history as `rows`, gross cash
`totals` in major units and an `overlap` flag. It reads local succeeded, positive,
non-credit AE Stripe PaymentIntent transactions, including payments without
reversals, and uses the stored canonical `received_minor` for observed payments.
It deducts confirmed refunds, what Stripe kept of each lost dispute and the full amount of each open one, which
gives Refunded, Open disputes, Lost to disputes and Net received (before Stripe fees).
Net received is negative when a refund and a dispute together took more than was paid.
An inquiry takes no money; won/cleared disputes and nonconfirmed refunds
deduct zero. A refund plus any dispute other than won/cleared on the same payment
sets `overlap`: show “Refund and dispute on the same payment. Check the balance in
Stripe.” This is a stored gross cash summary, not a fee calculation or accounting
journal. Customer refunds and their completed-only total stay separate.
`dispute_fees` totals the fees on the disputes' own balance transactions, in any state, won ones included, in major
units. A fee Stripe charges apart from them, such as one for countering a dispute, is not in it.
`evidence_due` is the earliest date a reply to an open dispute or inquiry is due, in epoch seconds,
cleared once evidence is submitted; null when neither is open or Stripe gave none.
`evidence_case` is the Stripe ID (`du_...`) of the dispute or inquiry that date belongs to. Link that one: an invoice can
have several, and each one's row has its own `evidence_due`.

`receiptReversalProjection()` reads one local invoice/receipt for the configured gateway instance. It returns `[]` when nothing has been observed,
never proof that no reversal exists in Stripe. Each result has:

| Field | Meaning |
| --- | --- |
| `kind`, `id` | `refund`/`dispute` and its Stripe ID; deduplicate consumers on receipt/kind/ID. |
| `status` | Refund: `open`, `refunded`, `failed`. Dispute: `open`, `won`, `lost`, `cleared` (closed warning), `inquiry` (`warning_needs_response` / `warning_under_review`, no money taken). |
| `needs_review` | False for proved clean completed refunds even while the payment is disputed, failed/canceled refunds, won disputes on uncancelled invoices with no payment left to check, closed warnings and a current audited staff resolution. |
| `invoice_id`, `user_id`, `customer`, `payment_intent_id`, `currency` | Verified local and Stripe receipt identity. |
| `amount_minor` | Refund/dispute amount, not an amount to debit. |
| `bill_paid_minor` | On a late win, the remaining payment on a separate replacement or the overpayment on the original invoice. Omitted when zero. |
| `credited_minor` | Completed credit allocations for this receipt in this ledger. |
| `credit_balance_minor` | Current pooled customer credit in the invoice currency. |
| `next_step` | Staff action line from the last observed status change. |

Inquiries still need review and hold automatic returns, as they did when labelled
open; no new hold or staff action is added. A final dispute cannot regress to open
or inquiry. Inquiry status does not represent a cash deduction.

Finance work uses the invoice Audit Log (`ae_stripe_receipt_reversal`) and the
existing native staff inbox, with an invoice link and one next-step line. Open
disputes ask staff to submit evidence in Stripe before its deadline; lost disputes
and uncertain external refunds ask staff to reconcile Stripe with invoice/credit history.
The audit includes the reversal amount, customer, receipt credit and current
account balance, including zero after credit has been spent. A win posts one audit
and alert. A duplicate payment keeps `needs_review` open until refunded or
resolved. Read current status before acting on an older alert.

Pooled credit cannot identify which receipt's credit was spent. These amounts are
context, never an inferred debit or recoverable debt. Credits made outside this
ledger need the caller's own attribution. A caller must combine
these observations with its recorded credits/obligations, and route proven repair
to staff; it must not issue another credit or guess a debit. No automatic debit,
service deletion, or refund on a dispute is provided here.

Fresh installs subscribe at creation. No missed-event backfill is performed.
Keep signing secrets under the overlap rules in
[verification](verification.md#webhook-continuity).

API references: [partial refunds](https://docs.stripe.com/api/refunds/create),
[refund listing](https://docs.stripe.com/api/refunds/list),
[later refund failures](https://docs.stripe.com/refunds#failed-refunds),
[idempotency lifetime](https://docs.stripe.com/api/idempotent_requests).

## Staff review state

Review is separate from canonical Stripe status and every money-return guard.
Completed refunds clear automatically when stored receipt evidence has no credit,
unsettled return, unresolved dispute, conflicting refund amount or over-return. A lost
dispute counts as resolved once its loss is billed, or when Stripe kept nothing.
Receipt credit remains a conflict even after its pooled balance reaches zero.
Native invoice credit transactions also prevent automatic clearance. Closed
inquiries clear automatically. A failed refund after a voided return can
require its own review. A win needs review if the original invoice is cancelled
or a linked bill has an unresolved overpayment.

`invoiceReversalReviews($invoice)` is an unlocked, local-only display read, keyed by
`refund:<id>` / `dispute:<id>`. Authorize the invoice before calling it. It returns
`needs_review`, `review_status` (`cleared`, `resolved`, `needs_review`) and `review_key`.
`receiptReversalProjection` includes the same fields.

When Stripe cannot prove spent-credit attribution or an unsettled outcome, staff
with invoice view and update permissions may call
`resolveReceiptReversal($invoice, $paymentId, $stripeId, $kind, $reviewKey, $note)`.
The required note (at most 1,000 bytes), actor and complete Stripe ID are stored in
`ae_stripe_reversal_resolved` on the invoice Audit Log. Duplicate submissions are
idempotent. A stale key returns 409; reload and check the changed evidence.
New receipt, allocation, dispute or invoice credit evidence can reopen a refund
review. For a win, a change in the amount still owed can reopen review.
Check any failed refund separately, even after resolving the dispute.
Allocation retry/notification timestamps alone do not reopen an unchanged case.
The refund or dispute entry stores the resolved review key without changing its recorded
time. No refund, debit, invoice status, canonical reversal state or receipt hold changes.
A held staff request that sent nothing ends (`void`) by the rule above. That end does not reopen the review.
Existing inbox messages remain history.
