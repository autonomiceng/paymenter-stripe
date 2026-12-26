# Contributing

Use PHP 8.3+ and a pristine copy of the Paymenter release pinned in [`paymenter.version`](paymenter.version)
with its Composer dependencies installed. Set `PAYMENTER_TEST_APP` to that copy. The offline tests load its
Brick Math and collections alongside local fakes, including a two-method Domains renewal interface.
They run without network access. The optional **Domains renewal contract** workflow runs the same charge
cases with the interface from the commit in `tests/fixtures/domains.pin`. To run it locally with that commit
in a paymenter-domains checkout, use

```sh
mkdir -p dist
git -C /path/to/paymenter-domains show "$(cat tests/fixtures/domains.pin):Domains/Contracts/RenewalAuthority.php" > dist/RenewalAuthority.php
PAY_DOMAINS_CONTRACT="$PWD/dist/RenewalAuthority.php" tools/ci.sh domains
```


Suites listed in `tests/native-suites.php` use the same Paymenter release with in-memory SQLite.
Run one by name, for example
`PAYMENTER_TEST_APP=/path/to/pristine-release PAY_NATIVE_SUITE=settlement-regressions php tests/run.php`
The `--receipt-returns` shortcut runs `receipt-return-guards` and `receipt-return-recovery` (which also runs the
return notices) in separate processes.

```sh
php -n tests/run.php
tools/ci.sh lint
```

CI runs every test command through `tools/ci.sh PHASE`; `tools/ci-jobs.json` lists each CI job's
phases, the inputs each phase reads and the pins its setup provides.

For checkout, webhook, consent or agreement changes, read [verification](docs/verification.md)
and add regression coverage for failure paths and customer isolation. Read
[migration](docs/migrating-from-bundled.md) before changing gateway lifecycle.
Keep Paymenter application files, native schema and Composer dependencies upstream.
Use synthetic fixtures and placeholder credentials; keep operational data private.

Build native archives with `python3 tools/build_release.py --output dist/first.zip`.
Build again as `dist/second.zip` and compare with `cmp dist/first.zip dist/second.zip`.
Record offline checks separately from the pending Paymenter/Stripe sandbox checks.

Use Conventional Commits and preserve contributor attribution; no generated-by trailers.
Describe changed behavior, validation and remaining limits in each pull request.
Contributions use the project's [MIT license](LICENSE).

CI also runs two matrices against the pinned public Paymenter release (see
[`paymenter.version`](paymenter.version); a pristine release with `vendor` installed and no `.env`). Run them locally the same way:

```sh
PAYMENTER_TEST_APP=/path/to/paymenter PAY_PENDING_MATRIX=1 php tests/run.php
PAYMENTER_TEST_APP=/path/to/paymenter PAY_PENDING_MATRIX=browser PLAYWRIGHT_MODULE=/path/to/playwright php tests/run.php
```

The native matrix boots each case in its own process on in-memory SQLite. It also runs
the standalone native files and the command-registration check, which never boots the
application or connects to its database. The browser matrix runs `tests/payment-errors.mjs`
(both production forms with offline Stripe and network failures), `tests/setup-modal.mjs`
(the setup view inside a teleported Livewire modal) and the native notice poll. Stripe.js,
consent requests and Livewire responses are local fixtures; no server or Stripe account is
needed. `LIVEWIRE_SCRIPT` defaults to the release's Livewire script. `PAY_PENDING_MATRIX`
accepts only `1` and `browser`; any other nonempty value stops before a child starts.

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
