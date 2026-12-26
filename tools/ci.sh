#!/usr/bin/env bash
# Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
# Run one CI test phase: tools/ci.sh PHASE. GitHub CI and local runners both call this script, so each phase's
# commands live only here. tools/ci-jobs.json lists the CI jobs, their phases and the inputs each phase reads;
# tests/native-ci-selection.php checks .github/workflows/ci.yml against that list. Inputs:
#   PAY_CI_ENTERED        directory for the loaded test file lists (all CI phases except lint)
#   PAY_DOMAINS_CONTRACT  RenewalAuthority.php from the optional Domains job
#   PAYMENTER_TEST_APP    pristine Paymenter release with vendor installed (offline, native, browser, mariadb)
#   PLAYWRIGHT_MODULE     Playwright module directory (browser)
#   PAY_MARIADB_PORT, PAY_MARIADB_PASSWORD   the MariaDB database (mariadb)
#   PAY_CI_JOBS           the jobs this run selected (coverage); empty means all four
set -euo pipefail
cd "$(dirname "$0")/.."
phase=${1:-}
case $phase in
    lint|domains) ;;
    *) : "${PAY_CI_ENTERED:?set PAY_CI_ENTERED to the directory for the loaded test file lists}" ;;
esac
# tests/entered.php and tests/entered.mjs append each process's loaded test files; tests/ci-coverage.php reads them.
case $phase in
    offline|native|browser|mariadb) export PAY_TEST_ENTERED="$PAY_CI_ENTERED/$phase.txt" ;;
esac
case $phase in
    domains)
        : "${PAY_DOMAINS_CONTRACT:?set PAY_DOMAINS_CONTRACT to the published RenewalAuthority.php}"
        PAY_OFFLINE_SUITE=charge-attempts exec php -n tests/run.php
        ;;
    offline) exec php -n tests/run.php ;;
    lint)
        # PHP 8.3+ lints multiple files in one process, with a separate result for each file.
        find extension tests -type f -name '*.php' -exec php -n -l {} +
        python3 tests/paymenter-pin.py
        ;;
    native) PAY_PENDING_MATRIX=1 exec php -d memory_limit=256M tests/run.php ;;
    browser) PAY_PENDING_MATRIX=browser exec php -d memory_limit=256M tests/run.php ;;
    mariadb)
        # The selector's PHP must run both the driver and the worker sessions it starts.
        export PAYMENTER_TEST_PHP="${PHP:-${PAYMENTER_TEST_PHP:-php}}"
        exec "$PAYMENTER_TEST_PHP" -d memory_limit=256M -d auto_prepend_file=tests/entered.php tests/mariadb-locks.php
        ;;
    # One argument per selected job.
    # shellcheck disable=SC2086
    coverage) exec php -n tests/ci-coverage.php "$PAY_CI_ENTERED" ${PAY_CI_JOBS:-} ;;
    evidence) exec python3 tools/select_tests.py --evidence "$PAY_CI_ENTERED" ;;
    *) echo "Unknown phase '$phase'; use one of: offline lint native browser mariadb coverage evidence domains" >&2; exit 2 ;;
esac
