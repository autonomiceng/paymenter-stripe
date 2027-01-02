# Verification

Read this before a release, a Paymenter upgrade or a change to the webhook, and to see what the hosting must provide. A
payment under review is in [payments without an answer](held-payments.md).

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

- Keep the server's clock in sync (NTP). Signatures older or newer than five minutes are refused.
- Pass the webhook body on unchanged. The signature covers the exact bytes, so a proxy, firewall or middleware that
  rewrites the JSON makes every event fail.

## Offline checks

Run the tests, lint and the reproducible build as [Contributing](../CONTRIBUTING.md) describes. Offline fakes do not
prove real database exclusion, the native uploader and routes, or that Stripe accepts the requests. The sandbox checks
below do.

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
