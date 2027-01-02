# Receipt reads

Read this when a panel, a theme or another extension shows or decides on AE Stripe payments, refunds or disputes, or
when you change a field here. All of these read our own tables and never call Stripe. `resolveReview` is the one that
writes. None proves that Stripe has no other refund or dispute. Authorize the invoice before you show anything, and keep
internal keys and IDs off customer pages.

Each name ending in `For` answers many invoices at once, by invoice ID in the order given, with a fixed number of
queries. It equals the single call. Use it on lists.

`Contracts\ReceiptOwner` guarantees only these: `autoPayDefault`, `autoPayGeneration`, `receiptPostingFacts`,
`receiptLedger`, `receiptLedgerProjection`, `receiptReversalProjection`, `lostDisputes`, `accountDisputes` and
`invoiceReversalSummary`. The others are on the gateway class. An older release may lack them: check `method_exists`
before you use one. None of these reads, in the interface or not, permits a refund or a charge.

To change a field, start in `Receipts/Reversals.php` (history, summary, reviews), `Receipts/Disputes.php` or
`Receipts/Ledger.php` (money), and run `PAY_NATIVE_SUITE=receipt-reversals php tests/run.php`. Totals also have
`receipt-storage`. `tests/receipt-reversals-lists.php` covers the staff list.

## Which read to use

| Read | Answers |
| --- | --- |
| `receiptPostingFacts($invoice, locked: true)` | [Facts for a money decision](#posting-facts), under the caller's invoice lock. Without the flag it is advisory, also inside a transaction. |
| `receiptPostingFactsFor($invoices)` | The advisory facts for a list. There is no locked list: a money decision reads its own invoice. |
| `receiptLedger($invoice)` | The ledger rows under the caller's invoice lock. |
| `receiptLedgerProjection($invoice)`, `receiptLedgerProjectionFor($invoices)` | The same rows for display. |
| `invoiceReversalHistory($invoice)`, `…For($invoices)` | [Refunds and disputes](#history) to show on an invoice. |
| `invoiceReversalSummary($invoice)`, `…For($invoices)` | The history with [totals](#summary). |
| `receiptReversalProjection($invoice, $paymentIntentId)` | The same for one payment, with [what staff must do](#one-payment). |
| `invoiceReversalReviews($invoice)` | Which refunds and disputes [staff must review](disputes.md#staff-review). |
| `cardPaymentBlocks($invoices)` | [Why an invoice can't take a card payment now](#card-payments). |
| `accountDisputes($user)`, `accountDisputesFor($users)` | Every dispute that took or holds money, oldest invoice first: `open`, `won`, `lost`, or `closed` once its bill is settled or deleted. Safe in the caller's transaction. |
| `lostDisputes($afterAt, $afterKey, $limit)` | Recorded losses in pages, outside a transaction. Start with `(0, '')` and continue from the last row's `updated_at` and `payment_intent_id . ':' . allocation_key`. Rows newer than five minutes come later. |
| `paymentReturned($service)` | Whether everything paid for the service's current term went back. Then only its own new invoice restarts it. |
| `heldServiceIds($user)` | The services a dispute keeps suspended. |
| `openDisputes()`, `lostDisputeInvoices()`, `pendingRefundInvoices()`, `refundReviews()` | Invoice IDs for lists: an open dispute or inquiry, a lost one, a refund on its way, a refund to review. |
| `evidenceDue()` | Invoice ID to the earliest date a dispute reply is due. |
| `needsStaff()` | [Everything that waits for staff now](#what-needs-staff). |
| `openReviews($invoice)`, `resolveReview($invoice, $key, $note)` | [What staff settle by hand](#settled-by-hand). |
| `autoPayDefault($user)`, `autoPayGeneration($user)` | The account's Auto Pay consent, and how often its choice changed. Neither permits charging an invoice. See [who reads it, and when](auto-pay.md#retained-domains-renewals). |

### Whether AE Stripe holds a receipt

`ReceiptPresence::hasForInvoice($invoice, $locked = false)` works without a configured gateway. A missing or unreadable
ledger raises an error, never false. A locked read needs the caller's open transaction. `settlementGuardActive()` says
whether our [invoice guard](verification.md#native-invoice-bindings) is running. A leftover gateway row or receipt does
not prove that.

To prove that AE Stripe was never installed, read the whole gateway history, soft-deleted rows included, for `AeStripe`
and the `migrations` table for `2026_10_22_000001_create_ae_stripe_payment_fees`. These two names never change. They are
`ReceiptPresence::GATEWAY_EXTENSION` and `INSTALL_MIGRATION`, but write them out: our files may be gone. Only a complete
read that shows neither proves it. Anything less, such as history without our files, means unavailable, not empty.

## Posting facts

The result has `authoritative` (true only for the locked read), `invalid`, `hold` and `receipts`, keyed by Stripe
payment ID. One invalid receipt makes the whole result invalid and sets `hold` too, with a reason and a zero refund
limit: use none of its amounts, and wait for staff. A hold means money is still undecided, not that the invoice lacks
funds. A receipt that is missing from the result does not prove that nothing is at risk.

| Field | Meaning |
| --- | --- |
| `receipt_id`, `gross` | The primary key of the payment in `invoice_transactions`, null when its binding can't be proved, and its original amount in minor units. |
| `refundable_minor`, `refund_refusal` | What staff can refund, and why when that is zero. |
| `final` | The refusal can never lift: a lost dispute or a fully returned payment. Hide Refund. Otherwise show it muted with the refusal. |
| `refunded`, `credit`, `loss` | Posted refunds, credit and dispute losses. |
| `open_disputes`, `net_received`, `pending_returns` | Cash that open disputes hold, cash left after refunds and disputes, and money reserved for returns. |
| `actual`, `worst`, `reservation` | What was deducted, what could be deducted at worst, and the difference. A dispute on a refunded payment can take the first two above `gross`. |
| `cash_notes_minor` | The active credit notes these refunds made. |
| `movements` | Native transaction key to `[signed_minor, is_credit_transaction]`. Null expects no succeeded movement. Zero allows none or a zero row. |
| `confirmed_refunds` | Confirmed refunds by `refund:<id>`. The native payment has only their total, so don't add these up as separate postings. |
| `credit_allocations` | Credited returns by allocation key: `key`, `credit_id`, `amount_minor`. |
| `dispute_losses` | By `stripe:dispute:<id>`: `key` and what Stripe kept. |
| `invalid`, `hold`, `reason` | Mismatch, undecided money, and what to check. |

Amounts are minor units. The refund limit is `gross` less `worst`. It is zero with an unresolved return, any outside
refund, a dispute other than won or cleared, or invalid evidence. The worker still checks the charge at Stripe before it
sends. Entitlement, other gateways' adjustments and spent credit need the caller's own evidence.

## Card payments

`cardPaymentBlocks($invoices)` returns four maps by invoice ID. `cardRefusals($invoices)` is its `refused` alone.

- `waiting`: `checking` (a confirmation without an answer) or `processing` (money on its way). Accept no second payment,
  not even a manual one.
- `cancel`: a bank check or declined form that may still be open in a browser. The customer can go on with it. Verify
  its cancellation before you replace it or record another payment.
- `refused`: the sentence Pay shows, for a payment held for staff or receipts that don't add up. It is about cards.
  Other ways to pay are the caller's decision. Pay reads Stripe first when it has a payment ID, so it can end a hold
  listed here.
- `protected`: `review`, `processing` or `checking`. A caller that retires several forms checks this before the first.

A native Processing payment without a card attempt and a pause of all payments are not listed.

## History

Each row has `kind`, `id`, `status`, `payment_intent_id`, `received_minor`, `amount_minor`, `amount` (major units),
`currency`, `cash_confirmed`, `provider_created_at` and `recorded_at` (epoch seconds). It works while the gateway is
off.

- Show `provider_created_at`. If it is null, show `recorded_at` as "Recorded": it is when we last saw the row.
- `cash_confirmed` marks a confirmed refund even while its return is in review. For accounting use `refunded_amount`.
- `note_id` is the credit note the refund made. `review` is true while our own return is in review.
- `entry_key` and `return_key` tie a row to our ledger. A return without a refund ID yet has `entry_key` `return:<return
  key>` and a null `id`, and the refund replaces it. A credited return has `return_key`, which matches its native credit
  transfer.
- Disputes also have `fee_minor` (Stripe's fee less what it gave back, null until known), `dispute_reason` (Stripe's own
  word), `evidence_due` (null once sent, decided or not given) and `reply_sent_at` (when we first saw it sent). An
  answered inquiry that becomes a dispute needs a new reply.

## Summary

`invoiceReversalSummary` returns the history as `rows` and, for display only:

- `totals` in major units: `refunded`, `open_disputes`, `lost_disputes` and `net_received`, before Stripe's fees. Net
  can be negative. Inquiries, won or cleared disputes and unconfirmed refunds deduct nothing.
- `overlap`: a refund and an undecided or lost dispute on one payment. Show "Refund and dispute on the same payment.
  Check the balance in Stripe."
- `dispute_fees`: fees on the disputes' own balance transactions, won ones included. A fee that Stripe charges apart
  from them, such as for countering a dispute, is missing.
- `evidence_due` and `evidence_case`: the earliest reply due and the dispute it belongs to. Link that one.

## One payment

`receiptReversalProjection` returns an empty list when nothing was seen. Match rows on receipt, kind and ID.

| Field | Meaning |
| --- | --- |
| `status` | Refund: `open`, `refunded`, `failed`. Dispute: `open`, `won`, `lost`, `cleared` (a closed inquiry), `inquiry` (the bank asks, no money taken). |
| `needs_review`, `review_status`, `review_key` | See [staff review](disputes.md#staff-review). |
| `invoice_id`, `user_id`, `customer`, `payment_intent_id`, `currency` | The verified payment. |
| `amount_minor` | The refund's or dispute's amount, not an amount to charge. |
| `bill_paid_minor` | On a late win, what the customer paid again. Missing when zero. |
| `credited_minor`, `credit_balance_minor` | Credit given for this payment, and the customer's whole balance now. Nobody can tell which credit was spent, so neither is a debt. |
| `next_step` | One line for staff. |

Combine these with your own records and send a proven repair to staff. Don't issue another credit or guess a debit.

## What needs staff

`needsStaff()` may run every minute. Each row has `code`, `key`, `invoice_id`, `amount`, `due` (epoch seconds) and
`url`. A row is there while its problem is, under the same key. `Notices/NeedsStaff.php` owns the codes.

| Code | Until |
| --- | --- |
| `dispute_reply_due` | The reply is sent. With `at_stripe` true, the payment has no receipt here, and only `url` takes the reply. |
| `dispute_won_review` | Staff mark it resolved. Won after its invoice was cancelled or its loss paid again. With `paid_again`, `amount` is what the customer paid again. |
| `access_refused` | Stripe accepts the key. `requests` lists what a restricted key may not do. Empty means the whole key is refused. |
| `charge_unknown` | The payment has an outcome, or a week after its invoice was deleted. |
| `fraud_warning` | A full refund, a dispute or seven days. |
| `renewal_missed`, `renewal_stopped` | The invoice is paid, closed or owes nothing, and not while a payment is on its way. The first automatic payment never happened, or a later look ended the tries. `since` is when staff were told, or null. |
| `open_reviews` | Every item is settled. One row per invoice with `count` and `kind` (`payment`, `refund`, `dispute`, or null when mixed). The key changes when the newest items do. |
| `new_cards_paused` | `until`. Too many cards failed, so customers who never paid can't use a new one. |

Refunds to review are in `refundReviews()`.

## Settled by hand

`openReviews($invoice)` lists what we could not record: a payment at Stripe that is missing here or doesn't match, a
refund or lost dispute, and money that came back from a lost dispute. Rows have `key`, `words`, `url` and `since`.

`resolveReview($invoice, $key, $note)` ends one with a note in the audit log. It needs the right to view and edit
invoices and moves no money. It also stops the gateway from recording that payment by itself later. A payment's row ends
on its own once staff record it. A refund that changes state later, or more money from the same dispute, is a new row.
