# AE Stripe for Paymenter

A Stripe gateway for Paymenter: checkout, saved cards, Auto Pay, refunds, disputes and webhooks. It started as a fork of
the bundled Stripe gateway and installs beside it as `AeStripe`, with its own views and webhook address,
`/extensions/ae-stripe/webhook`. Renewals are charged to saved cards, not through Stripe subscriptions. Saving a card
never turns on Auto Pay, which has its own consent.

AE Stripe has been used by one shop to take live Stripe payments.

It needs PHP 8.3+ with `ext-curl`. It is tested on the Paymenter release in [paymenter.version](paymenter.version).
On your own site, run the [test-mode checks](docs/verification.md#sandbox-checks-before-release) before you accept live
payments.

## Install and run

1. [Install](docs/install.md), including what to check before an upgrade.
2. [Set up the Stripe Dashboard](docs/stripe-setup.md): keys, webhook, emails and 3D Secure.
3. [Settings](docs/settings.md) in Paymenter.
4. [Move from Stripe Gateway](docs/migrating-from-bundled.md), if you use the bundled one. It hands over saved cards.
   You can undo it until AE Stripe holds a payment or card of its own, but not while a payment or renewal is in
   progress.

## What staff should know

- **Refund** an AE Stripe payment with your panel's [refund action](docs/receipt-returns.md#staff-refunds), if it has
  one. Otherwise ask billing staff to review the payment. Check Transactions, account credit and the invoice Audit Log
  first: a Stripe Dashboard refund can overlap a pending or automatic one. Once AE Stripe records a Dashboard refund, it
  blocks further refunds on that payment, even if that refund fails. A refund leaves the invoice paid. It adds one
  credit note, unless an existing credit note or an overpayment [already covers the
  amount](docs/receipt-returns.md#what-lands-on-the-invoice).
- **A payment needs review:** open the invoice and choose **Check Stripe**.
  [Resolve it](docs/held-payments.md#resolve-a-held-card-payment) before taking another payment.
- **Paymenter's own actions** can't create, edit, delete or refund AE Stripe payments. While AE Stripe is installed,
  even disabled, the native Refund action only records verified refunds of other gateways: it can't send one. Record
  manual payments without choosing AE Stripe. If choosing AE Stripe was refused, look in Transactions for a payment that
  was already saved.
- **Keep** invoices with AE Stripe payments, their customer and their currency. To correct a bill, waive it with a
  credit note and issue a new one. Use another currency for new invoices rather than deleting one. Deleting the AE
  Stripe gateway is not supported.

AE Stripe keeps the bundled gateway's `stripe_id` user property and Stripe metadata keys (`invoice_id`, `user_id`,
`is_billing_agreement`, `billing_agreement_id`), so use the same Stripe account and mode.

## Develop

[CONTRIBUTING.md](CONTRIBUTING.md) has the setup and tests, and [AGENTS.md](AGENTS.md) the code map. Report
vulnerabilities through [SECURITY.md](SECURITY.md). MIT, see [LICENSE](LICENSE). The imported files and their hashes are
in [UPSTREAM.md](UPSTREAM.md). Modifications copyright (c) 2026 Autonomic Engineering.
