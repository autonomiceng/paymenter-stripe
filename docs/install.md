# Install

Requires Paymenter 1.6.0 and PHP 8.3+. Uses Paymenter's HTTP client; no Composer
or production dependency installation. Test-mode sandbox validation is required
before accepting live payments; see [verification](verification.md).

1. Build: `python3 tools/build_release.py --output dist/AeStripe.zip`.
2. Verify: `(cd dist && sha256sum -c AeStripe.zip.sha256)`.
3. An installation from before commit `90266e57` (10 December 2026) cannot be upgraded in place; see
   [README](../README.md). Before replacing a later installation, pause collection
   and back up its database and extension files. Paymenter's uploader can report success even if
   a migration failed. If that happens, keep collection paused and restore the
   previous files and database before retrying. Do not resume on a partial upgrade.
4. Upload through Paymenter's native extension uploader. The archive has one
   `AeStripe/` directory, installed at `extensions/Gateways/AeStripe/`.
5. Create the **AE Stripe** gateway, configure keys, then enable it.
   Enabling creates a Stripe webhook unless its signing secret is already set.
6. Verify `/extensions/ae-stripe/webhook` is reachable over HTTPS. Subscribe
   to the events automatically registered by the gateway; do not reuse the
   bundled endpoint's signing secret for a newly created Stripe endpoint.
7. Follow [migration](migrating-from-bundled.md) before switching existing users.
   The fork stays hidden at checkout while bundled Stripe is active. After adoption
   apply and optional redisplay, use **Delete** on bundled **Stripe** in Paymenter's
   admin gateway list (soft delete). Bundled disappears from checkout and its
   webhook route stops booting; adoption rollback restores the bundled row.

Both extensions can be installed together: class, routes, views and payment
records use distinct gateway identities. Create exactly one gateway row per extension;
Paymenter's configuration lookup selects the first matching row.
