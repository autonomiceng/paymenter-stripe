# Paymenter AE Stripe

Independent MIT gateway fork of Paymenter 1.5.9. Install beside the bundled
Stripe gateway using the distinct `AeStripe` class, `gateways.ae-stripe`
views, and `/extensions/ae-stripe/webhook` endpoint.

The `stripe_id` user property stays shared so existing Stripe customers and
attached payment methods remain accessible. Existing Stripe metadata keys
(`invoice_id`, `user_id`, `is_billing_agreement`, `service_id`,
`billing_agreement_id`, `product_id`) retain their upstream meaning.
Use the same Stripe account and mode during migration. Native agreement rows
still belong to a gateway ID; sharing a customer does not migrate those rows.

Upstream provenance and file hashes are in [UPSTREAM.md](UPSTREAM.md).
Paymenter copyright and MIT terms are preserved in [LICENSE](LICENSE).
Modifications copyright (c) 2026 Autonomic Engineering.

Paymenter's invoice page lists saved methods beside Stripe's Payment Element, which offers only a new
method. An opt-in checkbox, unchecked by default, lets customers save a card during invoice payment.
Saving alone never turns on Auto Pay; Auto Pay has its own consent.
**Status: pre-release.** Not yet validated against Stripe; the Paymenter/Stripe
sandbox checks are pending. Complete them before accepting live payments.

- [Installation](docs/install.md) and reproducible native ZIP packaging.
  Update the Stripe webhook URL before resuming delivery.
  The command recommends updating the existing endpoint to `/extensions/ae-stripe/webhook`.
- [Settings and consent](docs/settings.md), including legacy redisplay limits.
- [Migration from bundled Stripe](docs/migrating-from-bundled.md): preserve the
  old extension row, adopt agreements with a reviewed dry-run command, and move
  webhook delivery safely.
- [Offline tests and sandbox verification](docs/verification.md).

Run `DOMAINS_SRC=/path/to/paymenter-domains php -n tests/run.php`; the checkout must contain the commit in
`tests/fixtures/domains.pin`, whose published renewal contract the tests load. No other downloads or network are required. Build with
`python3 tools/build_release.py --output dist/AeStripe.zip`.

Requires Paymenter 1.6.0 and PHP 8.3+. Build the native ZIP above, then upload it
through Paymenter's extension uploader; follow [installation](docs/install.md)
before configuring or enabling the gateway.

An installation from an earlier version upgrades in place: one migration brings each table an
earlier version created to the current shape and fills each receipt's native currency code from
the currency it stored. A fee row now means a pending fee, so completed and staff review fee rows
are removed. One case stays held: returns, refunds and disputes recorded before 7 December 2026
stay as recorded, because those records do not say whether the refund money settled. AE Stripe
refuses another return on such an invoice with "Payment records on this invoice do not agree",
or, for a payment made before 4 December 2026, "This payment has no AE Stripe record". The old
`ae_stripe_receipt_returns` and `ae_stripe_settlements` tables are left as they are.

While AE Stripe boots, including when its gateway is disabled, Paymenter's native Refund
action can record verified refunds of other gateways locally but cannot send
refunds through any gateway. Send those refunds in the provider's dashboard,
then record them locally. AE Stripe payment records cannot be created, edited,
deleted or refunded through native actions. Record manual payments without AE Stripe;
if assigning AE Stripe was refused, check Transactions for a payment already saved
before trying again. Staff cannot refund AE Stripe payments in the panel yet. If a refund is made in
the Stripe dashboard, AE Stripe stops further automatic refunds on that payment once it records the dashboard refund. A dashboard refund can overlap an automatic return sent before AE Stripe records it. Use native adjustment notes to correct or waive a bill; a cash refund does not itself waive it.

Keep invoices with AE Stripe payments, their customers and their currencies for
payment history and refunds. Keep the original owner and currency on the invoice:
to correct a bill, waive it with a credit note and issue a new invoice. Use a different currency for new invoices rather than deleting a retained
currency. Deleting the AE Stripe gateway is not supported.

See [CONTRIBUTING.md](CONTRIBUTING.md) for development and [SECURITY.md](SECURITY.md)
for private vulnerability reporting.
