# Refunds and disputes that start at Stripe

Read this before changing how a Dashboard refund, a dispute or a bank inquiry is recorded, what it does to hosting and
bills, or how staff review it. [Receipt returns](receipt-returns.md) covers refunds we send, and
[receipt reads](receipt-reads.md) the fields pages show.

`Receipts/Observations.php` records what Stripe reports. `Receipts/Disputes.php` owns holds and bills.
`Receipts/Reversals.php` owns review. Run `PAY_NATIVE_SUITE=receipt-reversals php tests/run.php`, and `dispute-hosting`
for holds and bills.

## Recording

Each refund and dispute is one row of the receipt ledger, `stripe:refund:<id>` or `stripe:dispute:<id>`. These rows use
no return budget and are never sent. The [webhook events](stripe-setup.md#webhook) are listed with the setup.

- Each signed delivery reads the object at Stripe again and records it under the customer and invoice locks. It must
  match our payment, its owner, Stripe customer, currency and amount. Payments of other gateways are ignored.
- An event that comes before its payment, a failed read and a failed write answer with an error, so Stripe sends it
  again.
- A repeat changes nothing and alerts nobody. A late open or inquiry event can't reopen a won, lost or cleared dispute.
- An outside refund emails the customer once when it succeeds, as ours does, and posts
  [the same credit note](receipt-returns.md#what-lands-on-the-invoice).
- When a payment first succeeds, its charge, refunds and disputes are read before the invoice is locked, and recorded
  with it. A full refund or a dispute that took money holds back delivery and stops a waiting renewal retry. A partial
  refund and an inquiry don't. If Stripe says there are more refunds than it sent, the whole list is read, even when the
  refunded total is zero. If a read fails or the amounts disagree, the payment waits for the next check. Nothing is
  sent.
- A partial refund that succeeds while a dispute holds the invoice open gets no credit note, and stays due after a win.
- A card payment for a domain has the statement suffix `DOMAIN`. So does one whose lines name no service, such as a
  staff invoice. A wrong yes only keeps a payment out of automatic refunds. A wrong no would refund a paid registration.

Missed events are not backfilled, apart from the one check for [open disputes](install.md#open-disputes).

## What a dispute does

The hold belongs to the customer's account, not to one dispute.

| State | Hosting and bill |
| --- | --- |
| Inquiry | No cash is taken and nothing is suspended. It needs a reply and blocks automatic returns. |
| Open | The active hosting this payment bought is suspended, if the customer still owns it. Domains are left alone. Auto Pay goes off and the customer gets one email. Held services have no expiry, so Paymenter can't terminate them. A loss we never saw open does the same. |
| Lost | One negative cash transaction for what Stripe kept, and a new bill for it. Once no dispute is open, held services expire on the earliest unpaid bill's due date, so the overdue settings apply. |
| Won, cleared | Once no dispute is open and every bill is paid or cancelled, services resume with the paid time they had left. Auto Pay stays off. |

- When staff unsuspend a held service, its hold ends at once.
- **Everything paid went back.** When no dispute is open and the whole payment on the service's newest paid invoice was
  refunded or credited, the hold ends and the service stays suspended with its paid-through date. Only its own new
  invoice restarts it. Money a dispute took doesn't count as returned, and a partial refund changes nothing. A refund
  recorded after the service resumed doesn't suspend it again.
- **Dispute prevention** refunds the cardholder. The services stay suspended the same way, and Auto Pay goes off.
- The audit names the services that resumed in `unsuspended`, those the host kept off in `not_resumed`, and those that
  stay off in `kept_suspended` with `kept_because`.

### The bill for a loss

What Stripe kept is what the dispute's balance transactions took less what they gave back, without fees. It can exceed
the payment or repeat a refund. If Stripe kept nothing, there is no bill. Without a usable balance transaction the event
answers 409, so Stripe retries, and the log says why.

With a [lost dispute fee](settings.md) set, a new bill gets one Dispute fee line when Stripe charged a fee. It gets none
when Stripe kept nothing, or when the disputed invoice is an unpaid bill itself, because a late win could not cancel it
there. The audit names our fee `dispute_fee` and Stripe's `stripe_fee`. Hosting resumes when the whole bill is paid.

If Stripe gives money back after the loss, the ledger and its cash transaction fall to what it still keeps, and staff
get one notice. The issued bill doesn't change by itself. A lost credit top-up is billed like any payment, and its
unused credit stays on the account.

### A win after a loss

- The loss is reversed on the original invoice. What is still owed there stays due.
- An unpaid replacement bill is cancelled, its fee included, and account credit used on it comes back.
- If the customer paid the bill, staff check what was paid. Look in Transactions and Stripe for returns already made,
  then refund what is owed with the panel's [refund action](receipt-returns.md#staff-refunds). On stock Paymenter, or
  for a partial card payment on a cancelled bill, refund in the Stripe Dashboard. Keep the invoice closed and check the
  result in Transactions. Record a return handled elsewhere on the original dispute with **Mark resolved**, if the panel
  has it.
- Several wins on one invoice share one review of its overpayment, and each keeps its own audit entry.
- A win on a cancelled invoice stays cancelled and starts no return. The notice says what remained on the payment, and
  asks staff whether the customer got the service.
- A win recorded before this existed: check for manual adjustments, then send the dispute event again from Stripe. It
  settles that bill once.

## Staff review

Whether staff must look is kept apart from Stripe's status and never changes a refund, debit, invoice or hold.
`invoiceReversalReviews($invoice)` returns, by `refund:<id>` or `dispute:<id>`, `needs_review`, `review_status`
(`cleared`, `resolved`, `needs_review`) and `review_key`.

These clear by themselves: a completed refund whose records agree, a closed inquiry, a loss that is billed or cost
nothing, and a win on an invoice that isn't cancelled and has nothing to give back. These don't: credit given for the
same payment, even once spent, other credit transactions on the invoice, an unsettled return, an unresolved dispute, an
amount that doesn't match, or too much returned. A failed refund after a voided return needs its own review.

Staff who can view and update invoices settle one with `resolveReceiptReversal($invoice, $paymentId, $stripeId, $kind,
$reviewKey, $note)`. The note is required, at most 1,000 bytes, and goes to the audit log as
`ae_stripe_reversal_resolved`. Repeating it changes nothing. An old key answers 409: reload and look at what changed.
New evidence about the receipt, a return, a dispute or credit can reopen it. A retry or a notice time can't. Check a
failed refund on its own, also after you resolve its dispute.

For finance, the invoice audit event `ae_stripe_receipt_reversal` has the amount, customer, credit given and balance. An
alert can be old: read the current state before acting. Open disputes need evidence in Stripe before the deadline.
Losses and uncertain refunds need Stripe compared with the invoice and its credit.
