# AE Stripe

A Paymenter gateway for Stripe: checkout, saved cards, Auto Pay, refunds, disputes and webhooks. It moves real money.
Prepare once with `python3 tools/suite.py prepare` ([CONTRIBUTING.md](CONTRIBUTING.md)).

## What must stay true

- One send key per charge or refund. If Stripe's answer is unknown, find out what happened before sending again.
- An invoice belongs to its customer, a saved card has recorded consent, and a settled payment stays settled. A change
  to any of these needs a regression test.
- Each decision has one owner. The conventions name the file to copy, and `tests/architecture.php` checks many of them.
- Leave Paymenter's files, tables and Composer packages as shipped. We may add indexes and keys to its tables, but never
  change or drop its columns or data. `NativeMoneyGuard::boot()` guards two of its classes: check both at every
  Paymenter upgrade.
- Only `extension/AeStripe/DomainsRenewal.php` knows about the Domains extension.
- Use made-up data and placeholder keys. Never log a Stripe payment, customer or card ID.

## Where code goes, under `extension/AeStripe/`

| Folder | Owns |
|---|---|
| `Stripe/` | API calls, settings, reading Stripe objects |
| `Payments/` | Checkout, charges, attempts. Only `Settlement` writes payments, fees and credit |
| `Receipts/` | The ledger, refunds, disputes, what staff review |
| `Cards/` | Saved cards and Link accounts, consent, removal |
| `AutoPay/` | Charging a saved card without the customer, renewals |
| `Notices/` | Who is told, and the outbox that sends it |
| `Move/` | Moving from the bundled Stripe gateway, and undo |
| `Contracts/` | Interfaces for other extensions |

`AeStripe.php` wires them together. Classes in the root are loaded by name from other extensions, so don't move them.

## Test

[Export the test paths](CONTRIBUTING.md#focused-checks) first. `python3 tools/select_tests.py --base main --run` runs
what your change needs. `php -n tests/run.php` runs all offline tests in seconds. Extend an existing case that reaches
the failure. Test behaviour, not wording. Keep the only test of a money, ownership, permission, consent or locking rule.

## Read before you change

| Page | For |
|---|---|
| [conventions](docs/conventions.md) | any code: refusals, locks, clocks, logging, notices, and where small changes go |
| [verification](docs/verification.md) | the webhook, hosting, fees, Paymenter upgrades, releases |
| [payments without an answer](docs/held-payments.md) | recovery, cancellation, a payment under review |
| [receipt returns](docs/receipt-returns.md), [receipt reads](docs/receipt-reads.md) | refunds we send, and what other extensions read |
| [disputes](docs/disputes.md) | disputes, Dashboard refunds, staff review |
| [Auto Pay](docs/auto-pay.md), [on pages](docs/auto-pay-pages.md) | consent and renewals, and the switch a theme shows |
| [saved cards](docs/saved-cards.md) | saving, removing, duplicates |
| [settings](docs/settings.md), [Stripe setup](docs/stripe-setup.md), [install](docs/install.md) | a setting, an event, packaging |
| [moving from bundled Stripe](docs/migrating-from-bundled.md) | the move |

Pass the offline tests and lint on PHP 8.3 or later before a commit. Use Conventional Commits without generated-by
trailers.
