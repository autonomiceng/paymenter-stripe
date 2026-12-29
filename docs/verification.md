# Verification

What to check before a release and at each Paymenter upgrade, and what the hosting must provide. Topic pages:
[Auto Pay](auto-pay.md), [saved cards](saved-cards.md), [receipt returns](receipt-returns.md) and
[moving from bundled Stripe](migrating-from-bundled.md).

## Hosting

- Keep Paymenter's scheduler running every minute. AE Stripe schedules Auto Pay setup for new services and fee
  recovery every minute, and payment recovery, renewal retries and receipt returns every five minutes. Each step that
  asks Stripe starts work for up to 20 seconds and stops at the first request Stripe leaves unanswered. The next run
  goes on with the rows behind it.
- Every worker must use the same cache store and namespace: database, Redis, Memcached or DynamoDB. Saved-card changes
  and webhook settings take a shared lock there and are refused on any other store. A database store needs its lock
  table too (`cache_locks` by default).
- Paymenter's `getExtensionType()` loads the extension's root PHP files during discovery, so keep those files to class
  declarations. Check [upload compatibility](install.md#upload-compatibility) before using the native uploader.

## Offline checks

Run the offline tests, lint and the reproducible build as [Contributing](../CONTRIBUTING.md) describes, then check the
archive:

```sh
python3 tools/build_release.py --output dist/AeStripe.zip
(cd dist && sha256sum -c AeStripe.zip.sha256)
```

Offline fakes do not prove real database exclusion, the native uploader and routes, or that Stripe accepts the
requests. The sandbox checks below do.

## Native invoice bindings

`NativeMoneyGuard::boot()` binds two Paymenter classes. Both affect native invoices across gateways, because a zero
native balance can still include money reserved for a return or held by a dispute.

- `App\Listeners\InvoiceSettlementListener` handles created and updated invoice transactions and adjustment notes. The
  guard locks the invoice, items, notes and transactions before calling the native listener. It skips paid or
  cancelled invoices and requires the invoice to be funded. On a pending invoice, a negative AE Stripe transaction
  schedules a funding recheck after commit.
- `App\Http\Controllers\Api\Admin\InvoiceController::update()` runs in a transaction that locks and reloads the
  invoice and answers a stale status with HTTP 409. The `Invoice::updating` hook blocks an unfunded change to Paid and
  reopening a cancelled invoice that owes nothing. Filament's Edit invoice page uses the same hook.

On each Paymenter upgrade, review both classes and run both suites with the
[native test dependencies](../CONTRIBUTING.md):

```sh
PAY_NATIVE_SUITE=receipt-return-guards php tests/run.php
PAY_NATIVE_SUITE=settlement-regressions php tests/run.php
```

`ReceiptPresence::settlementGuardActive()` detects a replaced listener, a missing event registration or a missing
invoice hook; it does not cover the controller. Retire a binding when the pinned release or a supported hook gives
the same locking and funding checks on that path, including stale status protection for API updates. Verify the same
cases without the binding. When replacing the listener, update the presence check to verify the replacement.

## Webhook continuity

The first credential save, a credential change, revoking a secret and the first save after the event list changes
read `GET /v1/account` and the webhook list. Other setting changes make no Stripe request. After the first save, keep
the same Stripe account and test or live mode; replacing the API key on that account is allowed. The restricted key
needs the [API permissions](settings.md#stripe-api-permissions). Use the account's matching publishable key: Stripe's
account read does not prove which account a publishable key belongs to.

The checked account, endpoint, API keys and signing secrets live in one encrypted native setting, left out of the
configuration form. A failed check restores the saved credentials. Keep a replaced API key valid until its requests
in flight finish.

To rotate the signing secret, roll it in Stripe and save it on the gateway. The old secret stays accepted until a
delivery validates with the new one; that delivery starts a 72-hour overlap, which later saves do not extend. This
covers Stripe's [three-day retry window](https://docs.stripe.com/webhooks#automatic-retries), and a typo cannot time
out the secret Stripe still uses. `oldWebhookSecretWorks(Extension $gateway)` tells a host whether an old secret
still works. Signatures keep Stripe's five-minute timestamp check. Never log, copy or screenshot
signing secrets or API keys.

In test mode, a saved signing secret with no matching endpoint is treated as Stripe CLI forwarding and says so beside
the setting. Live mode refuses a missing endpoint.

Deliveries may use any API version of the pinned release name (`endive`): Stripe
[keeps a release compatible](https://docs.stripe.com/webhooks/versioning), so a monthly version needs no new endpoint.
Another release is answered with 503, and a credential save refuses its endpoint. To move to a new release, create the
replacement endpoint at the gateway URL with the version `StripeRequest::API_VERSION` names, delete the old endpoint,
then save the new signing secret. A save after a URL change updates the same endpoint and keeps its deliveries. To bind
an existing endpoint whose secret is missing locally, paste its signing secret. A disabled endpoint is refused: enable
it in Stripe and save again. Saving credentials never redirects the bundled gateway's route; use
[Move from Stripe Gateway](migrating-from-bundled.md).

## Charge recovery

The five-minute recovery reads unresolved payments, settles an authentication or reply the webhook missed, and stops
its batch while Stripe is unreachable. Lookup errors never prove a charge failed. A refused API key alerts staff once
per key; only staff can restore access.

The invoice page does the same read for its customer. While a sent payment has no answer, its money is on the way or its
bank check started less than ten minutes ago, `Payments/PaymentCheck.php` draws the page as core's own wait: Pay is
hidden and `checkPaymentStatus` polls. Each poll reads our own record first, then the payment at Stripe while its answer
can still change. It sends no charge; recording a succeeded one can return an excess, as anywhere. The stored key says
which payment the page waits for: when another tab replaces it, the page drops what it read about the old one and treats
the new one as a fresh load does. One that keeps Pay away gets its own 20 minutes; one that was not sent leaves Pay
open. A cancel Stripe verified with no funds ends the stored payment at once, there and when Pay opens, because until it
is gone it keeps Pay away. A sent payment on hold shows that we are reviewing it. One held before it was sent refuses
only the card, so account credit can still pay. Any other wait stops asking after 20 minutes. Core's `checkPayment` flag
and address belong to core and other gateways: we never write them, and our own returns open the plain invoice address.
At a Paymenter upgrade, check that `Invoices\Show` still has `checkPaymentStatus` and `showPayModal`, and that its view
still hides Pay on `$checkPayment`.

A creation with no reply can be replayed with its stored request for 23 hours: Stripe may forget an idempotency key
after 24. A customer creation counts as abandoned only after 25 hours, because Stripe can finish a request after our
client timeout. Only a Stripe delay of more than two hours could still create a second customer.

A user's Stripe customer is replaced only when Stripe answers `deleted: true` or 404 `resource_missing`; any other
lookup failure stops the work and keeps the stored customer.

## Resolve a held card payment

Open the invoice from the staff alert. Only staff who can open and update invoices and update invoice transactions
see this review. A sent payment pauses Pay for the invoice. Before a send, only card payments pause.
**Check Stripe** reads the original payment. If the creation reply had no ID, it searches by the attempt reference
and reads the matching payment by ID.

- **Record payment** posts the verified payment through normal settlement. It never sends another charge.
  If the invoice is already paid or closed, or only part is due, check the refund amount on the button.
  Confirming starts that return. The shop checks the balance again before recording anything.
- **Allow payment** ends the pause. The shop does not retry the card. If a balance remains, the customer gets a
  dashboard notice with a pay link. The notice sends no email. A declined or unfinished payment can still take
  money, so the cancellation button asks Stripe to cancel it and checks for zero received before allowing payment.
- For a processing payment or an outage, wait and check again. If Stripe cannot find a known ID, ask the gateway
  administrator to restore the original Stripe connection, then check again.
- If cancellation was requested, check again for the result. The shop sends a staff cancellation once.
  If the payment remains open, verify its status with Stripe before canceling it in the original account.
- If Stripe received money, the shop reads the [charge](https://docs.stripe.com/api/charges/object),
  [refunds](https://docs.stripe.com/api/refunds/list) and [disputes](https://docs.stripe.com/api/disputes/list)
  before posting a held payment, including a late success webhook. An open or lost dispute, an incomplete
  return or missing evidence keeps the payment paused. **Close review** requires the full amount returned
  by confirmed refunds or credit entries tied to this receipt. Check again after resolving any difference.
  A staff note or an unrelated account balance cannot establish a return.

While a payment is paused for review, the minute worker keeps its original request key even after 23 hours.
It never recreates or confirms the payment. An event about the held payment triggers a fresh read at Stripe.
A failure event cannot authorize an Auto Pay retry. A verified cancellation ends the paused renewal without a retry.

### If the search found nothing

[Search can lag](https://docs.stripe.com/api/payment_intents/search). Keep card payments paused until you have proof.
In the original Stripe account and mode, open [Workbench → Logs](https://docs.stripe.com/workbench/overview#view-api-request-logs).
Filter by date and `POST /v1/payment_intents`. Compare the request's idempotency key with the one on the invoice.
The Dashboard shows [15 months of logs](https://support.stripe.com/questions/stripe-request-log-retention-period?locale=en-GB).
If you find the payment, check its current status. **Paid** requires a payment ID the shop verifies against the attempt.

Choose **Not paid** only if Stripe confirms this request took no money and can never complete. For example,
Stripe support can confirm that no payment was created for this key and no request remains in progress.
A missing log entry, an error or elapsed time alone proves none of that. Record the request or support case ID
and what Stripe confirmed, without card details. Only a creation with no ID, no claimed send and no evidence of
funds qualifies, and only after the shop's 23-hour creation replay window. Never replay the request to test it.
[Stripe can remove a key after 24 hours](https://docs.stripe.com/api/idempotent_requests), making reuse a new request.

### Audit and console

The invoice audit records who linked a payment, requested cancellation or confirmed a result, the time,
the Stripe evidence and any staff statement. Cancellation is recorded before sending the request. Confirmation
checks Stripe again and stops if another staff member or a webhook has already finished the payment.
The console records the authenticated user or the operating system account when available. It uses the same rules.

```sh
php artisan ae-stripe:resolve-charge INVOICE_ID --intent=pi_VERIFIED
php artisan ae-stripe:resolve-charge INVOICE_ID --no-charge-proof="Stripe request log or support evidence"
php artisan ae-stripe:resolve-charge INVOICE_ID --accounted-proof="Verified refund or credit reference"
```

- `--intent` records a verified success. An open form with a lost creation ID is linked and stays paused for
  cancellation. Neither operation can replace a different held payment or restart a charge.
- If recording requires a refund, confirm the exact amount with `--refund-minor` in the invoice currency's
  minor units. For example, use `--refund-minor=500` for a verified USD 5.00 excess.
- `--no-charge-proof` follows the same steps above for a missing creation ID. With a known ID, it can ask Stripe to
  [cancel the payment](https://docs.stripe.com/api/payment_intents/cancel) first. Release needs `canceled` and a zero
  `amount_received`. A 404 or local evidence of funds keeps it paused.
- `--accounted-proof` adds a note when closing a verified return. A processing payment cannot be released this way.
- `--checked-confirm-key` adds a confirm key to the audit.

## Retire open payment forms before credit

`cancelInvoicePayments($invoice)` cancels the invoice's open PaymentIntent with the same check as staff release.
Once a Confirm is claimed, every caller waits for its answer, including the Confirm after a bank check. An open
bank prompt or a decline allows cancellation. After ten minutes without a reply, recovery or a caller can check
and cancel an interrupted send. Elapsed time never releases a payment. A saved-card replay uses the original key
and body, gets its own ten minutes and stops once the command is 23 hours old. A form token is never replayed.
A bank debit can take days. While Stripe reports processing or capture pending, only a read is allowed.

The call returns false when cancellation is unproved or money is processing, needs capture or just settled. Apply
credit only on `true`, before starting the native credit transaction, and follow the
[lock order](receipt-returns.md#payment-lock-order):

```php
if (ExtensionHelper::call($gateway, 'cancelInvoicePayments', [$invoice]) !== true) {
    // Tell the customer the payment is being checked; do not spend credit.
    return false;
}
// Continue into the native credit transaction with its own locked balance check. Never spend an earlier quote.
```

Before cancelling an invoice, retire its form outside the transaction. A browser can finish a bank check
without another Confirm. Stop on false or an error. Lock the invoice, verify it is pending and check
`$stripe->awaitingPaymentInvoices()->where('invoice_id', $invoice->id)->lockForUpdate()->first()`.
Any row means a new attempt needs attention before closing the invoice. This query checks only payment attempt
rows and takes no owner lock. A processing transaction or renewal schedule alone does not appear here.

Daily expiry can omit any invoice in `awaitingPaymentInvoices()` at selection without contacting Stripe.
A new Pay after selection can lose to expiry, in which case the full late payment is returned.
After six hours from the last Confirm, recovery checks abandoned prompts with Stripe and retires them
only with proof of cancellation without funds. Processing payments never expire by age.

`$gateway` is the native `Gateway` row of `AeStripe`; this is a server call, not a customer route. An Eloquent invoice
status change also retires forms after commit, and the five-minute recovery retries cancellation later, but bulk SQL
updates dispatch no event. A late success on a closed invoice leaves it closed and is
[returned automatically](receipt-returns.md#automatic-overpayment-returns). For a refused renewal waiting on a
retry, retirement keeps the schedule while a balance remains.

## Fees

The worker reads each payment's latest charge and balance transaction from its PaymentIntent, even while
the gateway is disabled. It never estimates an exchange rate. A fee on the native transaction is final,
zero included.

The worker checks due fees in order, oldest due first. If Stripe answers without a usable fee, the worker
checks hourly. If the request fails, it logs one warning for that payment and waits five minutes. Each
consecutive failure doubles the wait up to 24 hours. A successful read resets the wait. Clearing the cache
resets the failure history but leaves the next check scheduled.

At the first check after 72 hours without a fee, the worker tells staff once and records the next step in the
invoice Audit Log. If Stripe refused access, check the API key and its permissions. Checks continue until
the fee arrives.

## Sandbox checks before release

In a separate Paymenter and Stripe test-mode install, and record which checks ran:

- Install beside bundled Stripe; routes, views and settings stay separate even with bundled Stripe disabled.
- Deferred Elements with ConfirmationTokens, Customer Sessions and automatic confirmation on the pinned API version:
  card, Link, declines, 3D Secure and bank redirects, saving checked and clear, and the 3D Secure error page. Stripe
  answers 400 to a manual-confirmation intent that also sets `automatic_payment_methods`, and refuses Elements tokens
  on manual intents; this is why Elements uses the automatic flow.
- Customer Session feature names, restricted-key access, saved-card selection and the Link email shown.
- Setup cannot save without recorded consent, and the consent version, user and time survive redirects and webhook
  retries. A refused consent stops both Link and card at phone and desktop widths and allows a retry.
- Concurrent success deliveries and setup redirects against the real database leave one agreement and one
  transaction, keep a success after late failure events, and never assign a service from saving a card.
- With fresh Auto Pay consent, a new recurring service inherits the card; Off unlinks every service and stops a
  waiting retry.
- Bad or stale signatures are refused; a disabled gateway still settles known payments and defers unrelated events.
  Deliver a late refund failure twice. A gateway return becomes one credit. An outside refund clears its refunded amount
  and tells staff once. Check fees, dispute changes and fraud warnings on recorded payments.
- Rehearse the [move from bundled Stripe](migrating-from-bundled.md) end to end.
