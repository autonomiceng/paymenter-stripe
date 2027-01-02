# Receipt returns

Read this before changing refunds or returns, or calling them from another extension. Two pages go with it:
[receipt reads](receipt-reads.md) lists every read and its fields, and [disputes](disputes.md) covers refunds and
disputes that start at Stripe.

`Receipts/Ledger.php` owns the stored receipt and its budget, `Receipts/Returns.php` each return, and
`Receipts/ReturnNotices.php` its words. Only `Payments/Settlement.php` writes native payments, credit and notes. Run
`PAY_NATIVE_SUITE=receipt-return-guards php tests/run.php` and the same with `receipt-return-recovery`.

## Caller contract

Call the configured AE Stripe gateway, which implements `Contracts\ReceiptOwner`. These are server methods, not customer
endpoints. All but `receiptReturnStatus` belong to that interface. `receiptReturnStatus` is on the gateway class alone.
The caller decides what a customer is owed. AE Stripe owns the refund request, its retries, the native refund records,
loss rows and the credit that replaces a failed refund.

| Method | Contract |
| --- | --- |
| `withReceiptScope($ownerId, $work)` | Start the caller's money transaction with the customer's gateway scope held. |
| `allocateReceiptReturn($invoice, $paymentIntentId, $allocationKey, $amountMinor)` | Reserve this exact return. It is sent after commit. Outside a transaction, it reserves and sends. |
| `receiptReturnStatus($invoice, $paymentIntentId, $allocationKey)` | The return as it is now, or null. |
| `cancelInvoicePayments($invoice)` | Retire open payments before closing or replacing an invoice. False means it is not proved: [stop](held-payments.md#retire-open-payment-forms-before-credit). |
| `invoicePaymentOpen($invoice)` | Whether a payment is unfinished. Ask inside `withReceiptScope` before a close decision. Elsewhere it is only a read. |
| `chargeDomainsRenewal($invoice)` | Start collection of a retained domain renewal after its invoice commits. Returns whether payment work remains. See [Auto Pay](auto-pay.md#retained-domains-renewals). |

- Amounts are positive integers in Stripe's minor units of the receipt's currency.
- Choose one stable allocation key for each proved share, at most 180 bytes, such as `domains:failed:123:receipt`.
  Commit it with your plan and retry with the same key and amount. Another amount is refused. A new entitlement gets a
  new key.
- The keys `excess`, `stripe:…` and `staff:…` are reserved. The `key` in a result is AE Stripe's own send key, not
  yours.
- Read the state by allocation key. Don't keep a second copy of it.

Before you allocate, prove which invoice line failed and what it is owed, subtract refunds and credits made outside this
ledger, and correct the failed line. All returns of a receipt share one budget, `received_minor`, which counts reserved
and pending returns but not `void` ones. AE Stripe does not work out who owns a line and never refunds another
gateway's payment. Never add credit or a negative transaction for a return handled here, except after `void`.

The refund email says the order was cancelled when the refund is the whole invoice, or exactly the active credit note
`Waived domain line #<invoice item id>`, which Domains posts before the return. Otherwise it stays general.

### States

Each result has `state`, `amount_minor`, `key`, `sent_at`, `refund_id` (null until known) and, when credited,
`credit_id`.

| State | Caller action |
| --- | --- |
| `reserved` | Wait. It is sent after the caller's transaction commits. |
| `pending` | Wait. Don't credit or send another refund. |
| `refunded` | The money went back to the original payment method. Record it. |
| `credited` | The refund failed or was canceled, and the customer has account credit instead. |
| `void` | Nothing was sent, because a recorded refund or dispute blocked it. Its budget is free again. You may credit what is still owed after all reversals and earlier returns. |
| `review` | Read `reason` and settle it in Stripe. This does not prove that no refund exists. |

A `void` proves only that AE Stripe did not send this return. Later reversals are the caller's to recover.

### Payment lock order

1. With no transaction open, take the customer's scope through `withReceiptScope`.
2. Lock the owner's `users` row first. Then lock used credit, invoices, items and notes, orders, services and dependent
   rows, several rows of one kind in key order.
3. Lock AE Stripe's receipt rows last.

Never call Stripe inside a caller's transaction: prepare proof first, reserve inside, and read the status after commit.
A rollback drops the reservation. An invoice-only writer puts off work that needs the scope or owner until after commit.
AE Stripe's own payment transaction may hold the owner lock over one Stripe request of at most five seconds. That is not
permission for a caller to do the same. A 409 never permits separate credit.

### Staff refunds

Stock Paymenter has no refund action for AE Stripe payments. A panel can offer one with
`refundPayment(Invoice $invoice, int $transactionId, string $key, int $minor, string $reason): array`. Older releases
lack it, so check `method_exists` first.

- The signed-in staff member needs the rights to view and update invoices and to update payments. The invoice is Paid.
- Pass the local ID of the succeeded payment, a positive amount in minor units and a one-line reason of 5 to 500
  characters. The reason stays in the invoice audit event `ae_stripe_staff_refund`.
- The caller authorizes the invoice, proves which lines qualify, handles services and orders, and accounts for
  adjustments made elsewhere.
- Make a lowercase `staff:<UUID>` on the server for each decision, and bind it to the staff member, invoice, payment and
  amount. Keep it across resubmissions. The same key and amount return the existing refund without sending again.
- Inside a transaction the new refund is `reserved`. Read its status again after commit. A refused refund can become
  account credit: don't pay the customer twice.
- The limit is `refundable_minor` in the [posting facts](receipt-reads.md#posting-facts). If Stripe still flags the
  charge as disputed, staff can refund only when a dispute is recorded and every recorded one is won or cleared.
  Automatic refunds stay blocked by the flag.

For the form, `refundCurrencyDecimals()` gives the decimals allowed, `refundFromMinorUnits()` the amount to prefill,
`refundToMinorUnits()` the typed amount in minor units (check its precision first, because it rounds), and
`displayRefundAmount()` the text to show.

## How a return runs

1. The reservation commits. After that, one step per return reads the payment, its charge and the complete refund list
   at Stripe. It reads at most 1,000 refunds, and an incomplete list stops it.
2. Every refund made elsewhere is recorded before any decision.
3. Under the payment lock it checks customer, currency, amount, refunds and disputes. It commits `sent_at`, then decides
   again and sends one refund with a key made from the payment, allocation key and amount. A lock conflict after
   the request started never sends it again.
4. The reply, the refund's webhook and the five-minute worker all run the same step. A refund found by its metadata
   recovers a lost reply.

The rules that protect money:

- **An unknown send is never repeated after 23 hours**, because Stripe may forget a send key after 24. It goes to
  review. If Stripe shows no such refund, finance needs Stripe's request log or support evidence before acting. Never
  clear a reservation to retry.
- While Stripe can't answer or refuses the API key, the return stays due and nobody is told about it for 23 hours. Then
  staff get one notice. A refused key raises its own staff notice at once. The worker stops its batch, which reads at
  most 100 due returns.
- **A refund made outside this ledger bars our send, even after it fails.** A return that was never sent becomes `void`.
  An `excess` return never does, and a charge that Stripe flags as disputed needs a recorded dispute first. Until then
  the return stays in review and is retried.
- A return can instead finish as `refunded` by that outside refund, without sending, only when it covers the whole
  receipt, the ledger and Stripe's list both show that one succeeded refund for the whole charge and no other outside
  refund, our own refund is absent or failed, and every recorded dispute is won or closed. A charge that Stripe flags as
  disputed needs a recorded dispute. If that refund fails later, the return goes back to review, and nothing is sent or
  credited for it.
- A refund can fail after it succeeded. The cash refund is then withdrawn and replaced by account credit once. One with
  a dispute or an outside refund on the payment waits for staff and is not credited.
- An older successful read applied late changes nothing. A refund made in the Dashboard is not coordinated with this
  flow and can overlap ours.

## What lands on the invoice

- The original payment keeps its full amount. Each confirmed refund ID raises its native `refunded_amount` once. Credit
  adds one keyed negative credit transaction (`is_credit_transaction = true`) in the same commit as the ledger.
- A confirmed refund of a paid invoice adds one credit note, in the commit that raises the refunded amount, so a replay
  posts nothing. It covers only what the invoice would otherwise owe: an existing credit note or an overpayment absorbs
  the refund first. Account credit gets the same note once.
- Customers can read a note. It says `Refund for transaction #<payment id>, to the payment method` or `…, as account
  credit`. The comma keeps it apart from core's `Refund for transaction #<id> (<reference>)`.
- Returns of an overpayment, and returns on open or cancelled invoices, add no note. A refund that fails later keeps its
  note: account credit replaces our own, and staff settle an outside one in Stripe. Until then the invoice shows that
  amount as overpaid.
- AE Stripe writes both rows itself. Core's helper saves the payment through model events, which other extensions that
  guard the invoice refuse.
- When a return or reversal frees funds, the invoice becomes Paid in its own transaction afterwards. If that fails
  before Paid commits, the invoice stays pending with its payment history, and staff can set Paid once the recorded
  payments cover it. If Paymenter fails after Paid commits, leave it Paid and finish what is missing on each item: renew
  the service, complete the upgrade or add the credit. In neither case record another payment.

Keep completed receipt rows for good. Each Stripe payment has exactly one.

## Automatic overpayment returns

A successful payment on an invoice that is already paid is recorded in full. The excess is reserved in the same
transaction and goes back to the original payment method. A payment on a closed invoice is recorded without transaction
events and returned whole, and the invoice stays closed. Only a pending invoice may settle on an AE Stripe write, and a
change to a fee alone never settles one. Nobody else may use or refund money reserved this way. An old excess is never
inferred from today's balance.

Customers and the audit log see progress, completion or a problem. Notices commit with the outcome and are retried.
After eight failed attempts at a customer's email, staff who can view Email logs get one notice that opens the failed
entry. Check whether the email arrived before writing to the customer: a failure can come after the mail server accepted
it.

## At each Paymenter upgrade

Compare core's refund recorder (`ExtensionHelper::refundLocally`) and credit note model with what we write. Then run
`php tests/run.php --receipt-returns`, and Domains' paid-refund test with its AE Stripe pin set to this version. Its
harness loads only the pinned revision. A confirmed refund and its replay must leave one credit note and a zero balance.

Stripe's pages: [refunds](https://docs.stripe.com/api/refunds/create),
[listing](https://docs.stripe.com/api/refunds/list), [late failures](https://docs.stripe.com/refunds#failed-refunds),
[send keys](https://docs.stripe.com/api/idempotent_requests).
