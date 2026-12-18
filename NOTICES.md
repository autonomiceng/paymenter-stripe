# Notices

Derived from Paymenter's bundled Stripe gateway at v1.5.9; original copyright
(c) 2024-2026 Paymenter and MIT terms are preserved in LICENSE. Exact import
hashes are in UPSTREAM.md. Modifications copyright (c) 2026 Autonomic Engineering,
also MIT. Paymenter and Stripe are separate projects.

AE Stripe bundles [stripe-php v23.1.0](https://github.com/stripe/stripe-php/releases/tag/v23.1.0) (MIT)
at commit `6694b4d8826927896c9a1e57a26a8dbffb69f732`. Its license and CA bundle
ship in `vendor/stripe-php/`. The offline builder verifies the pinned upstream archive in
`tools/` and the private-namespace runtime. To update the runtime after replacing
the archive and its pin, run `python3 tools/build_release.py --refresh-sdk`
and remove files retired by the new version.
