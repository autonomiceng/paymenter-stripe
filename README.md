# Paymenter AE Stripe

Independent MIT gateway fork of Paymenter 1.5.9. Install beside the bundled
Stripe gateway using the distinct `AeStripe` class, `gateways.ae-stripe`
views, and `/extensions/ae-stripe/webhook` endpoint.

The `stripe_id` user property stays shared so existing Stripe customers and
attached payment methods remain accessible. Existing Stripe metadata keys
(`invoice_id`, `user_id`, `is_billing_agreement`, `billing_agreement_id`)
retain their upstream meaning.
Use the same Stripe account and mode during migration. Native agreement rows
still belong to a gateway ID; sharing a customer does not migrate those rows.

Upstream provenance and file hashes are in [UPSTREAM.md](UPSTREAM.md).
Paymenter copyright and MIT terms are preserved in [LICENSE](LICENSE).
Modifications copyright (c) 2026 Autonomic Engineering.

Paymenter's invoice page lists saved methods beside Stripe's Payment Element, which offers only a new
method. An opt-in checkbox, unchecked by default, lets customers save a card during invoice payment.
Saving alone never turns on Auto Pay; Auto Pay has its own consent.
AE Stripe does not run Stripe subscriptions: renewals are charged to saved cards.
**Status: pre-release.** Not yet validated against Stripe; the Paymenter/Stripe
sandbox checks are pending. Complete them before accepting live payments.

- [Installation](docs/install.md) and reproducible native ZIP packaging.
- [Settings and consent](docs/settings.md), including legacy redisplay limits.
- [Move from Stripe Gateway](docs/migrating-from-bundled.md): one action hands the bundled gateway's saved cards
  to AE Stripe, removes it and turns off its webhook, with Undo while AE Stripe holds no payment and no card of its own.
- [Verification](docs/verification.md): hosting needs, upgrade and release checks.

Follow [Contributing](CONTRIBUTING.md) for prerequisites. Run `python3 tools/suite.py prepare` once,
then `python3 tools/suite.py test`. Build the native ZIP with `python3 tools/build_release.py`.

Requires Paymenter 1.6.0 and PHP 8.3+ with `ext-curl`. Build the native ZIP above, then upload it
through Paymenter's extension uploader; follow [installation](docs/install.md)
before configuring or enabling the gateway.

While AE Stripe boots, including when its gateway is disabled, Paymenter's native Refund
action can record verified refunds of other gateways locally but cannot send
refunds through any gateway. Native actions cannot create, edit, delete or
refund AE Stripe payments. Record manual payments without AE Stripe. If assigning
AE Stripe was refused, check Transactions for a payment already saved before trying again.

If a card payment needs review, open the invoice and choose **Check Stripe**.
[Resolve a held payment](docs/verification.md#resolve-a-held-card-payment) before taking another payment.

For an AE Stripe payment, use **Refund** on the payment if your panel offers the
[staff refund action](docs/receipt-returns.md#staff-refunds). Otherwise, ask billing
staff to review the payment. Check Transactions, account credit and the invoice
Audit Log before moving money. A Stripe Dashboard refund can overlap a pending or
automatic refund. Once AE Stripe records a Dashboard refund it blocks further
refunds on that payment, even if the Dashboard refund fails. A refund leaves the
invoice paid. Once Stripe confirms it, or the money goes to account credit instead,
AE Stripe adds one credit note for that amount, unless an existing credit note or an
overpayment already covers it
([details](docs/receipt-returns.md#shared-receipt-returns)).

Keep invoices with AE Stripe payments, their customers and their currencies for
payment history and refunds. Keep the original owner and currency on the invoice:
to correct a bill, waive it with a credit note and issue a new invoice. Use a different currency for new invoices rather than deleting a retained
currency. Deleting the AE Stripe gateway is not supported.

See [CONTRIBUTING.md](CONTRIBUTING.md) for development and [SECURITY.md](SECURITY.md)
for private vulnerability reporting.
