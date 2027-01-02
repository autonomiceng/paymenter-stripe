# Install

Requires Paymenter 1.6.0 or newer and PHP 8.3+ with `ext-curl`. AE Stripe is tested on the Paymenter release in
[paymenter.version](../paymenter.version). The upload includes its own Stripe SDK and CA bundle. For a
new site, follow [Paymenter's installation guide](https://paymenter.org/docs/installation/install) to set up the
database and create an administrator account before uploading AE Stripe. Complete [test-mode
verification](verification.md) before accepting live payments.

## Upload compatibility

Before the backup, pause checkout, scheduled charges and other writers, including the bundled
Stripe gateway. Drain in-flight work and hold incoming events for reconciliation. Back up the
database, the extension files and Paymenter's encryption key (`APP_KEY`) together. Check the database history even if
the AE Stripe files have been removed. Compare the installed tables, columns and keys with
the [migrations in this build](../extension/AeStripe/database/migrations).

- **First install.** If this database has never run AE Stripe, upload the ZIP and configure the gateway.
- **Repeat upload.** Check that the schema matches this build and that the `migrations` table
  records all migration filenames without `.php`. Laravel skips recorded migrations and
  attempts any missing ones, even if the tables already exist. If either check fails, stop.
  Keep the existing gateway row and settings.
- **Upgrade from 0.1.2.** Check the two original migrations against the installed schema. The upgrade
  runs every later migration in the build. One of them adds a nullable, indexed `replaced_by` column to
  `ae_stripe_card_methods`. Existing cards and Auto Pay choices stay in place.
- **Earlier schema.** There is no upgrade from an incompatible earlier build. Keep writers
  paused. Restore a backup from before AE Stripe was installed only under the rules of
  [Going back](#going-back-to-an-older-release). Otherwise do not restore or upload.

### Going back to an older release

Once AE Stripe has taken a live payment after the backup, don't restore that backup. Keep the current database and fix
forward with a corrected or newer release. A restore can't undo a payment: it removes the record while Stripe keeps the
money. AE Stripe has no tool to put payments or refunds back, and entering them by hand can renew services, apply credit
or send mail. The same goes for any refund, dispute, saved card, order, credit or customer change since the backup.

An older release also needs its own database, so never upload one over the current database.

You can go back only if nothing changed since the backup, such as when an update failed before you reopened:

1. Pause checkout, scheduled charges, webhooks, queue workers and every other writer.
2. Keep a copy of the current database together with its files and `APP_KEY`.
3. In Stripe and in the current database, check that there is no payment, refund, dispute, saved card, order, credit or
   customer change since the backup. Also check every payment and refund that was unfinished in the backup. If anything
   changed or has no known outcome, stop: keep the current database and fix forward.
4. Restore the database together with the files and `APP_KEY` of the same backup. Check that the Stripe keys and signing
   secret are those of the same account and mode, and that the schema and the `migrations` table match that release.
5. Compare the result with Stripe, and check the webhook endpoint and its held events, before anything starts again.

Paymenter's uploader can report success even if a migration failed. Check that migrations
completed before enabling collection. If a migration failed, keep writers paused. Then follow
[Going back](#going-back-to-an-older-release). If it rules out a restore, keep writers paused, change no table by hand
and wait for a release that completes the migration. Verify held events and payment history before reopening.

## Upload and configure

1. From the root of a Git clone, run `python3 tools/build_release.py` with Python 3.10+. The build works offline.
2. Verify it with `(cd dist && sha256sum -c AeStripe.zip.sha256)`.
3. Upload through Paymenter's native extension uploader. The archive has one
   `AeStripe/` directory, installed at `extensions/Gateways/AeStripe/`. For a compatible upgrade, upload over the
   existing directory. Paymenter replaces the files and runs the upgrade hook. Keep the gateway and its settings.
   On either path, compare the filenames in that directory's `database/migrations/` with
   `SELECT migration FROM migrations WHERE migration LIKE '%ae_stripe%' ORDER BY migration;`
   and verify the tables, columns and keys before resuming work.
4. On first install, create one **AE Stripe** gateway, configure keys, then enable it.
   Paymenter reads the first matching gateway row. Follow [webhook setup](stripe-setup.md#webhook)
   to create an endpoint or use an existing one.
5. Verify `/extensions/ae-stripe/webhook` is reachable over HTTPS. Subscribe to the events
   automatically registered by the gateway. Each new endpoint needs its own signing secret.

## Open disputes

After setup, upgrade or [Move](migrating-from-bundled.md), AE Stripe checks once for open disputes and bank
inquiries created in the past 12 months. The check starts when AE Stripe can take payments and has verified
the account and mode. Every five minutes, the scheduler checks up to ten cases, starting with unfinished ones.
If Stripe is unavailable or refuses access, the check stops and resumes automatically on the next run.
If Stripe says a case no longer exists, the check skips it.

The usual [dispute rules](disputes.md) apply. A dispute on a verified
payment can suspend hosting and turn off Auto Pay. An inquiry does neither. For an unknown payment, invoice
staff get a link to the case in Stripe. Check the payment there and reply by the deadline if one is shown.

## Move from bundled Stripe

The two gateways have distinct identities and can be installed together during setup.
Paymenter still runs a disabled gateway, so AE Stripe takes no payments and saves no cards
while bundled Stripe is installed. Follow [Move from Stripe Gateway](migrating-from-bundled.md)
to check the account, mode and webhook before pressing **Move to AE Stripe**. Move transfers
saved cards and removes the bundled gateway. It does not upgrade the AE Stripe schema.
