# Notices

Derived from Paymenter's bundled Stripe gateway at v1.5.9; original copyright
(c) 2024-2026 Paymenter and MIT terms are preserved in LICENSE. Exact import
hashes are in UPSTREAM.md. Modifications copyright (c) 2026 Autonomic Engineering,
also MIT. Paymenter and Stripe are separate projects.

AE Stripe bundles [stripe-php](https://github.com/stripe/stripe-php/releases) (MIT).
Its license and CA bundle ship in `vendor/stripe-php/`. The [SDK pin](https://github.com/autonomiceng/paymenter-stripe/blob/main/tools/stripe-php.pin.json)
records the release tag, commit and source ZIP SHA-256. The offline builder checks the
pin and the generated private-namespace runtime.

Run `python3 tools/build_release.py --update-sdk vX.Y.Z` to update the SDK. The
command verifies the archive against the upstream commit, records its SHA-256,
regenerates the runtime and prints the file changes. The SDK update leaves the API
version in `StripeRequest::API_VERSION`. Run it with `--check-sdk` instead to print the
pinned and latest stable releases as JSON.
