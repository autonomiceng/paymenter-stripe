# Payments without an answer

Read this when a payment is under review or has no answer, or before you change recovery, cancellation or the staff
review. `Payments/PaymentCheck.php` owns the customer's wait, `Payments/ChargeResolution.php` and `ChargeReview.php` the
staff review, and `Payments/Cancellation.php` the retirement of open forms. Run `PAY_OFFLINE_SUITE=charge-attempts php
-n tests/run.php` and `PAY_PENDING_MATRIX=1 php tests/run.php`.

The rule behind all of it: a missing answer is never proof that no money moved. Never charge again to find out.

## Charge recovery

Every five minutes, recovery reads unresolved payments, settles what the webhook missed, and stops its batch while
Stripe is unreachable. A lookup error never proves that a charge failed. A refused API key alerts staff once per key.

- A creation without a reply can be replayed with its stored request for 23 hours, because Stripe may forget a send key
  after 24. A customer creation counts as abandoned only after 25 hours. Only a Stripe delay of more than two hours
  could still make a second customer.
- A user's Stripe customer is replaced only when Stripe answers `deleted: true` or 404 `resource_missing`. Any other
  failure stops the work and keeps the customer.

On the invoice page, a sent payment with no answer, one whose money is on the way and a bank check younger than ten
minutes show core's own wait: Pay is hidden and `checkPaymentStatus` polls our record, then Stripe. It sends no charge,
though recording a success can return an excess. When another tab replaces the payment, the page starts over with the
new one. The wait stops asking after 20 minutes. A payment held after it was sent says we are reviewing it. One held
before only refuses the card, so account credit can still pay. A verified cancellation without funds frees Pay at once.

Core's `checkPayment` flag and address belong to core and other gateways: we never write them. At a Paymenter upgrade,
check that `Invoices\Show` still has `checkPaymentStatus` and `showPayModal`, and that its view still hides Pay on
`$checkPayment`.

## Resolve a held card payment

Open the invoice from the staff alert. Only staff who can open and update invoices and update invoice transactions see
the review. A sent payment pauses Pay. Before a send, only card payments pause. **Check Stripe** reads the payment, and
if the creation had no reply, searches for it by the attempt reference.

- **Record payment** posts the verified payment and never charges again. If the invoice is paid, closed or only partly
  due, the button shows what goes back. Confirming starts that refund.
- **Allow payment** ends the pause and never retries the card. If a balance remains, the customer gets a dashboard
  notice with a pay link, but no email. A declined or unfinished payment can still take money, so the button first asks
  Stripe to cancel it and checks that nothing was received.
- **Processing, or an outage:** wait and check again. If Stripe can't find a known ID, ask the gateway administrator to
  restore the original Stripe connection first.
- **Cancellation requested:** check again for the result. It is sent once. If the payment stays open, verify its status
  with Stripe before you cancel it in the original account.
- **Stripe received money:** the shop reads the charge, refunds and disputes before it posts anything, also on a late
  webhook. An open or lost dispute, an incomplete return or missing evidence keeps the pause. **Close review** needs the
  full amount returned by confirmed refunds or credit tied to this payment. A note or an unrelated balance is no proof.

While a payment is paused, nothing recreates or confirms it, and the original send key is kept even after 23 hours. A
failure event can't start an Auto Pay retry. A verified cancellation ends the paused renewal without a retry.

### If the search found nothing

[Search can lag](https://docs.stripe.com/api/payment_intents/search). Keep card payments paused until you have proof.

1. In the original Stripe account and mode, open [Workbench >
   Logs](https://docs.stripe.com/workbench/overview#view-api-request-logs). Filter by date and `POST
   /v1/payment_intents`, and compare the idempotency key with the one on the invoice. The Dashboard keeps [15
   months](https://support.stripe.com/questions/stripe-request-log-retention-period?locale=en-GB).
2. If you find the payment, check its status now. **Paid** needs its payment ID, which the shop verifies.
3. Choose **Not paid** only if Stripe confirms that this request took no money and can never complete, for example
   Stripe support confirms that no payment was created for this key and no request is in progress. A missing log entry,
   an error or elapsed time proves none of that. Write down the request or support case ID and what Stripe confirmed,
   without card details.

**Not paid** works only for a creation with no ID, no claimed send and no evidence of funds, after the 23-hour replay
window. Never replay the request to test it: once Stripe forgets the key, that is a new charge.

### Console

The same rules apply. A webhook or another member of staff can finish the payment between your first look and your
confirmation, so the command checks again before it writes. The invoice audit records who did it, when and on what
evidence.

```sh
php artisan ae-stripe:resolve-charge INVOICE_ID --intent=pi_VERIFIED
php artisan ae-stripe:resolve-charge INVOICE_ID --no-charge-proof="Stripe request log or support evidence"
php artisan ae-stripe:resolve-charge INVOICE_ID --accounted-proof="Verified refund or credit reference"
```

- `--intent` records a verified success, or links an open form whose ID was lost and keeps it paused for cancellation.
  It can't replace a different held payment.
- `--refund-minor=500` confirms the exact refund, here USD 5.00, when recording needs one.
- `--no-charge-proof` with a known ID asks Stripe to cancel first. Release needs `canceled` and zero `amount_received`.
  A 404 or local evidence of funds keeps the pause.
- `--accounted-proof` adds a note when closing a verified return. A processing payment can't be released this way.
- `--checked-confirm-key` adds a confirm key to the audit.

## Retire open payment forms before credit

Before you spend credit on an invoice or close it, retire its open payment, because a browser can finish a bank check
without asking the shop.

```php
if (ExtensionHelper::call($gateway, 'cancelInvoicePayments', [$invoice]) !== true) {
    // Tell the customer the payment is being checked; do not spend credit.
    return false;
}
// Continue into the native credit transaction with its own locked balance check. Never spend an earlier quote.
```

`$gateway` is the native `Gateway` row of `AeStripe`. This is a server call, outside any transaction, in the
[lock order](receipt-returns.md#payment-lock-order).

- False means cancellation is not proved, or money is processing, waits for capture, came in part or just settled. Go on
  only after `true`.
- Once a confirmation is **claimed**, everybody waits for its answer, also for the one after a bank check. The claim
  comes before the send, so a claimed confirmation without an answer may have taken the money. An open bank check or a
  decline can be cancelled.
- After ten minutes without a reply, recovery or a caller can read the payment and cancel it if Stripe allows. Ten
  minutes prove nothing, and elapsed time alone never releases a payment. The check can find a late success.
- While Stripe says processing or waiting for capture, only read.
- A saved-card replay uses the original key and body, gets its own ten minutes and stops after 23 hours. A form
  token is never replayed.
- **To close an invoice,** retire outside the transaction and stop on false or an error. Then lock the invoice, check
  that it is pending, and check `$stripe->awaitingPaymentInvoices()->where('invoice_id',
  $invoice->id)->lockForUpdate()->first()`. Any row means a new attempt: don't close. This doesn't show a processing
  payment or a renewal schedule.
- Daily expiry can skip every invoice in `awaitingPaymentInvoices()` without asking Stripe. If a new Pay loses to
  expiry, the whole late payment goes back.
- Six hours after the last confirmation, recovery retires abandoned bank checks, with proof of cancellation without
  funds. A processing payment never expires by age. A bank debit can take days.
- Changing an invoice's status through Eloquent retires its forms after commit, and recovery retries. Bulk SQL doesn't.
  A late success on a closed invoice leaves it closed and [goes back](receipt-returns.md#automatic-overpayment-returns).
- For a refused renewal that waits for a retry, retirement keeps the schedule while a balance remains.
