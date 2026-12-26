# Contributing

## From a fresh clone

Use a Linux Git checkout with Bash, Python 3.10+, tar, gzip, sha256sum and PHP 8.3+ CLI with
bcmath, curl, dom, fileinfo, gd, intl, mbstring, pdo_mysql, pdo_sqlite, sqlite3, tokenizer and zip.
The browser tests need Node.js 24, npm and the system libraries for headless Chromium.
Use a local Docker daemon for MariaDB. Run these commands from the repository root.

```sh
python3 tools/suite.py prepare
python3 tools/suite.py test
python3 tools/build_release.py
```

Preparation downloads the official [pinned Paymenter release](paymenter.version) including its dependencies,
checks the archive and Composer lock hashes, and installs the pinned Playwright and Chromium headless shell.
It reuses or pulls the pinned MariaDB image. Rerun after a pin changes. Keep the application under
`.test/` pristine, without `.env` or cached configuration. No Stripe account or other extension is needed.

The test command runs the offline tests, lint, native SQLite cases, browser checks, MariaDB locks and both
coverage checks in [CI order](tools/ci-jobs.json). It starts a disposable database on a random loopback
port and removes it on exit. The lock tests recreate their database. Never point them at an existing store.
Each phase runs through `tools/ci.sh`. The hosted jobs install the same locked dependencies from verified
Paymenter source with Composer.

The build needs only Git and Python. It writes `dist/AeStripe.zip` and its checksum. Before release, run
`python3 tools/build_release.py --output dist/second.zip` and `cmp dist/AeStripe.zip dist/second.zip`.
Follow [install and upgrade](docs/install.md) and record offline checks separately from sandbox checks.

## Focused checks

After preparation, set the paths for individual commands in this shell.

```sh
. ./paymenter.version
export PAYMENTER_TEST_APP="$PWD/.test/$PAYMENTER_COMMIT"
export PLAYWRIGHT_MODULE="$PWD/.test/browser/node_modules/playwright"
php -n tests/run.php
tools/ci.sh lint
PAY_NATIVE_SUITE=settlement-regressions php tests/run.php
PAY_PENDING_MATRIX=1 php tests/run.php
PAY_PENDING_MATRIX=browser php tests/run.php
PAY_MARIADB_CASE=same-payment-duplicate python3 tools/suite.py mariadb
```

The offline tests load Paymenter's Brick Math and collections with local fakes. Pick one native suite
from `tests/native-suites.php`. The `--receipt-returns` shortcut runs `receipt-return-guards` and
`receipt-return-recovery` in separate processes. The native matrix also runs the standalone files,
notice poll and command registration. The browser matrix runs both payment forms and the teleported
setup modal with local Stripe.js and Livewire fixtures. `LIVEWIRE_SCRIPT` defaults to the release's copy.

The optional **Domains renewal contract** workflow runs the same charge
cases with the interface from the commit in `tests/fixtures/domains.pin`. To run it locally with that commit
in a paymenter-domains checkout, use

```sh
mkdir -p dist
git -C /path/to/paymenter-domains show "$(cat tests/fixtures/domains.pin):Domains/Contracts/RenewalAuthority.php" > dist/RenewalAuthority.php
PAY_DOMAINS_CONTRACT="$PWD/dist/RenewalAuthority.php" tools/ci.sh domains
```

## Changes and coverage

For checkout, webhook, consent or agreement changes, read [verification](docs/verification.md)
and add regression coverage for failure paths and customer isolation. Read
[migration](docs/migrating-from-bundled.md) before changing gateway lifecycle.
Keep Paymenter application files, native schema and Composer dependencies upstream.
Use synthetic fixtures and placeholder credentials; keep operational data private.

Use Conventional Commits and preserve contributor attribution; no generated-by trailers.
Describe changed behavior, validation and remaining limits in each pull request.
Contributions use the project's [MIT license](LICENSE).

Every test file must run in CI. `tools/ci.sh` sets `PAY_TEST_ENTERED` for each phase, and every PHP process
(`tests/entered.php`) and Node check (`tests/entered.mjs`) appends the test files it loaded.
A final job runs `php -n tests/ci-coverage.php DIRECTORY` on the four lists and fails on any
`tests/*.php` or `tests/*.mjs` file no job loaded. Naming a file in source, a comment or an
unused branch does not count. Support files that load, launch or record suites are listed in
`tests/ci-coverage.php`; they must be loaded too, and loading one never counts for its suites.
Start a new PHP child with `-d auto_prepend_file=tests/entered.php` and import
`./entered.mjs` in a new Node check.
Native fixtures create their temporary trees with `tests/temporary-root.php`, which removes
only that tree, without following links, when the process exits. A child whose output the
caller does not read inherits the descriptors (`proc_open` with an empty list), so a file log
keeps every line.
