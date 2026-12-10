<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Configuration coverage: a passing offline job alone must not hide missing native CI.
$workflow = file_get_contents(__DIR__ . '/../.github/workflows/ci.yml');
// Read the literal job/step layout used here. Unsupported YAML forms fail the contract explicitly.
$nativeJobValid = static function (string $workflow): bool {
    // The only job condition allowed is the selection gate; tools/select_tests.py turns it on for every push.
    if (!preg_match('/^  native-pending:\n(.*?)(?=^  [a-z][a-z-]*:|\z)/ms', $workflow, $job)
        || preg_match('/^    continue-on-error:/m', $job[1])
        || preg_match_all('/^    if:/m', $job[1]) !== preg_match_all("/^    needs: select\n    if: needs\.select\.outputs\.native == 'true'\n/m", $job[1])) return false;
    $field = static function (string $step, string $key): ?string {
        if (preg_match_all('/^        ' . preg_quote($key, '/') . ': ([^\n]*)$/m', $step, $matches) !== 1) return null;
        if ($matches[1][0] !== '|') return trim($matches[1][0], "'\"");
        preg_match('/^        ' . preg_quote($key, '/') . ': \|\n((?:          [^\n]*\n|\n)*)/m', $step, $body);
        return trim(preg_replace('/^          /m', '', $body[1] ?? ''));
    };
    $ready = static fn (string $step): bool => !preg_match('/^        (?:if|continue-on-error|env):/m', $step);
    $setup = $provision = false;
    foreach (preg_split('/(?=^      - )/m', $job[1]) as $step) {
        if (preg_match('/^      - uses: shivammathur\/setup-php@44454db4f0199b8b9685a5d763dc37cbf79108e1(?: #.*)?$/m', $step)) {
            $setup = $ready($step) && preg_match("/^          php-version: '8\\.4\\.27'$/m", $step)
                && preg_match('/^          tools: composer:v2$/m', $step)
                && preg_match('/^          extensions: ([^\n]+)$/m', $step, $extensions)
                && !array_diff(['bcmath', 'curl', 'dom', 'fileinfo', 'gd', 'intl', 'mbstring', 'pdo_mysql', 'pdo_sqlite', 'sqlite3', 'zip'], explode(', ', $extensions[1]));
        }
        $run = $field($step, 'run');
        if ($run !== null && str_contains($run, 'composer install')) {
            $provision = $setup && $ready($step) && $field($step, 'shell') === 'bash'
                && str_contains($run, "\ncomposer install --working-dir=\"\$RUNNER_TEMP/paymenter\" --no-interaction --prefer-dist --no-progress --no-scripts");
        }
        if ($run !== 'php -d memory_limit=256M tests/run.php') continue;
        if (!$provision || preg_match('/^        (?:if|continue-on-error):/m', $step)
            || !preg_match('/^        env:\n((?:          [^\n]+\n)+)/m', $step, $environment)) return false;
        $values = [];
        foreach (explode("\n", trim($environment[1])) as $line) {
            if (!preg_match('/^\s*([A-Z_]+): (.+)$/', $line, $entry) || isset($values[$entry[1]])) return false;
            $values[$entry[1]] = trim($entry[2], "'\"");
        }
        return ($values['PAY_PENDING_MATRIX'] ?? null) === '1'
            && ($values['PAYMENTER_TEST_APP'] ?? null) === '${{ runner.temp }}/paymenter'
            && ($values['TMPDIR'] ?? null) === '${{ runner.temp }}';
    }
    return false;
};
check($nativeJobValid($workflow), 'CI provisions and selects the native pending integration matrix');
preg_match('/^  native-pending:\n(.*?)(?=^  [a-z][a-z-]*:|\z)/ms', $workflow, $nativeJob);
$nativeBlock = $nativeJob[0];
preg_match('/^        env:\n(?:          [^\n]+\n)+/m', $nativeBlock, $nativeEnvironment);
$nativeCommand = '        run: php -d memory_limit=256M tests/run.php';
$invalidNative = [
    'wrong command' => str_replace($nativeCommand, '        run: php tests/not-the-matrix.php', $nativeBlock),
    'missing selector' => str_replace("          PAY_PENDING_MATRIX: '1'\n", '', $nativeBlock),
    'wrong selector' => str_replace("PAY_PENDING_MATRIX: '1'", 'PAY_PENDING_MATRIX: browser', $nativeBlock),
    'missing app' => str_replace('          PAYMENTER_TEST_APP: ${{ runner.temp }}/paymenter' . "\n", '', $nativeBlock),
    'missing dependencies' => preg_replace('/^          composer install[^\n]+\n/m', '', $nativeBlock),
    'wrong PHP' => str_replace("php-version: '8.4.27'", "php-version: '8.3'", $nativeBlock),
    'missing setup' => str_replace('uses: shivammathur/setup-php@', 'uses: missing/setup-php@', $nativeBlock),
    'conditional provision' => str_replace('        shell: bash', "        if: false\n        shell: bash", $nativeBlock),
    'missing SQLite' => str_replace(', pdo_sqlite', '', $nativeBlock),
    'conditional run' => str_replace($nativeCommand, "        if: false\n" . $nativeCommand, $nativeBlock),
    'ignored failure' => str_replace($nativeCommand, "        continue-on-error: true\n" . $nativeCommand, $nativeBlock),
];
$withoutEnvironment = str_replace($nativeEnvironment[0], '', $nativeBlock);
$invalidNative['environment on another step'] = str_replace('      - name: Keep the loaded test file list for the coverage job',
    "      - name: Unrelated command\n" . $nativeEnvironment[0] . "        run: echo unrelated\n      - name: Keep the loaded test file list for the coverage job", $withoutEnvironment);
foreach ($invalidNative as $reason => $invalid) {
    check(!$nativeJobValid(str_replace($nativeBlock, $invalid, $workflow)), 'Native job rejects ' . $reason . ' even when another job has valid settings');
}

check(str_contains($workflow, 'php -n tests/run.php') && !str_contains($workflow, 'PAY_NOTICE_THEME:') && !str_contains($workflow, 'secrets.'), 'Public integration keeps stripped offline CI and never provisions private themes or credentials');
check(str_contains($workflow, 'PAY_PENDING_MATRIX: browser') && str_contains($workflow, 'PLAYWRIGHT_MODULE:') && str_contains($workflow, 'playwright@1.58.2') && str_contains($workflow, 'install --only-shell chromium'), 'CI provisions Playwright and selects the browser matrix');
// A matrix child that reaches the offline suite would start these checks again; stop it at one level.
if (getenv('PAY_CI_SELECTION_PARENT')) throw new RuntimeException('A matrix child fell through to the offline suite');
// Every test file runs in CI: each job records the files its processes load, and the coverage job fails on any
// file no job loaded (tests/ci-coverage.php). Naming a file in source, a comment or an unused branch does not count.
check(substr_count($workflow, 'PAY_TEST_ENTERED: ${{ runner.temp }}/entered/') === 4 && str_contains($workflow, 'needs: [select, php, native-pending, browser, mariadb-locks]')
    && str_contains($workflow, 'php -n tests/ci-coverage.php "$RUNNER_TEMP/entered"'), 'Each CI job records its loaded test files and the coverage job fails on a file no job loaded');
// The MariaDB lock tests run against a real database container in CI, and fail rather than skip without one.
check(str_contains($workflow, 'docker run --detach --name mariadb') && preg_match('#mariadb:11\.4\.5@sha256:[0-9a-f]{64}#', $workflow) && str_contains($workflow, 'tests/mariadb-locks.php') && str_contains($workflow, 'PAY_MARIADB_PORT:'),
    'CI runs the MariaDB lock tests against a pinned MariaDB container');
$process = proc_open([PHP_BINARY, '-n', __DIR__ . '/mariadb-locks.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null,
    array_diff_key(getenv(), ['PAY_MARIADB_PORT' => true, 'PAY_TEST_ENTERED' => true]));
fclose($pipes[0]); $printed = stream_get_contents($pipes[1]); fclose($pipes[1]);
check(proc_close($process) !== 0 && str_contains($printed, 'The MariaDB lock tests need a database') && !str_contains($printed, 'PASS:'), 'The MariaDB lock tests fail without a database');
// Fixture children never add to this job's evidence.
$inherited = array_diff_key(getenv(), ['PAY_TEST_ENTERED' => true, 'PAY_PENDING_MATRIX' => true]);
$launch = function (array $command, array $environment) {
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $environment);
    fclose($pipes[0]); $output = stream_get_contents($pipes[1]); fclose($pipes[1]);
    return [proc_close($process), $output];
};
require_once __DIR__ . '/temporary-root.php';
$fixture = TemporaryRoot::create('ae-stripe-matrix-');
mkdir($fixture . '/app/vendor', 0700, true); mkdir($fixture . '/other/vendor', 0700, true);
file_put_contents($fixture . '/app/vendor/autoload.php', '<?php'); file_put_contents($fixture . '/other/vendor/autoload.php', '<?php');
// Execute each job's real verification commands with local tar fixtures, without downloads or Composer.
$source = $fixture . '/source';
mkdir($source);
file_put_contents($source . '/composer.lock', 'locked public dependencies');
[$status, $printed] = $launch(['tar', '-cf', $fixture . '/source.tar', '-C', $source, 'composer.lock'], $inherited);
check($status === 0, 'Create the source archive fixture: ' . $printed);
$tar = file_get_contents($fixture . '/source.tar');
$archives = [];
foreach (['-1', '-9'] as $level) {
    [$status, $compressed] = $launch(['gzip', $level, '-c', $fixture . '/source.tar'], $inherited);
    check($status === 0, 'Compress the same source with ' . $level);
    $archives[$level] = $compressed;
}
check($archives['-1'] !== $archives['-9'], 'Source fixtures have different gzip bytes');
foreach (['native-pending', 'browser'] as $job) {
    preg_match('/^  ' . $job . ':\n(.*?)(?=^  [a-z][a-z-]*:|\z)/ms', $workflow, $jobMatch);
    preg_match('/^          curl [^\n]+\n(.*?)^          mkdir /ms', $jobMatch[1] ?? '', $verification);
    $command = preg_replace('/^          /m', '', $verification[1] ?? '');
    check($command !== '' && preg_match('/[a-f0-9]{64}/', $command, $digest), $job . ' has an explicit source digest before extraction');
    check($digest[0] === '6b57464a641af8d2f023065ec4c06ab4af061100f4d2f0b4022b793bbbd9b1e6'
        && str_contains($jobMatch[1], 'https://codeload.github.com/Paymenter/Paymenter/tar.gz/252cafa9d7fb10e5bf9b7185ad0718ed9a16c4d2')
        && str_contains($jobMatch[1], 'tar -xf "$RUNNER_TEMP/paymenter.tar" --strip-components=1 -C "$RUNNER_TEMP/paymenter"'), $job . ' keeps the exact public source pin and extracts the verified tar');
    // Only substitute the trusted digest and archive location; execute the workflow's verification unchanged.
    $command = str_replace($digest[0], hash('sha256', $tar), $command);
    $directory = $fixture . '/' . $job;
    mkdir($directory);
    $verify = function (string $bytes, string $script) use ($directory, $inherited, $launch): int {
        file_put_contents($directory . '/paymenter.tar.gz', $bytes);
        return $launch(['bash', '-euo', 'pipefail', '-c', $script], array_replace($inherited, ['RUNNER_TEMP' => $directory]))[0];
    };
    foreach ($archives as $level => $compressed) check($verify($compressed, $command) === 0, $job . ' accepts identical source under gzip ' . $level);
    file_put_contents($fixture . '/altered.tar', str_replace('locked public dependencies', 'edited public dependencies', $tar));
    [$status, $altered] = $launch(['gzip', '-c', $fixture . '/altered.tar'], $inherited);
    check($status === 0 && $verify($altered, $command) !== 0, $job . ' rejects changed source content');
    check($verify($archives['-1'], str_replace(hash('sha256', $tar), str_repeat('0', 64), $command)) !== 0, $job . ' rejects a bad source digest');
    check($verify(substr($archives['-1'], 0, -8), $command) !== 0, $job . ' rejects truncated gzip even when decompressed bytes match');
}
$evidence = $fixture . '/evidence/offline.txt';
for ($run = 1; $run <= 2; ++$run) {
    [$status] = $launch([PHP_BINARY, '-n', '-d', 'auto_prepend_file=' . __DIR__ . '/entered.php', __DIR__ . '/native-suites.php'], array_replace($inherited, ['PAY_TEST_ENTERED' => $evidence]));
    $recorded = is_file($evidence) ? file($evidence, FILE_IGNORE_NEW_LINES) : [];
    sort($recorded);
    check($status === 0 && $recorded === [...array_fill(0, $run, 'entered.php'), ...array_fill(0, $run, 'native-suites.php')],
        'Each process appends the test files it loaded, not the native-app.php its comment names');
}
$ciCoverage = require __DIR__ . '/ci-coverage.php';
$tests = array_map('basename', array_merge(glob(__DIR__ . '/*.php'), glob(__DIR__ . '/*.mjs')));
$jobs = ['offline' => array_values(array_diff($tests, ['receipt-returns.php', 'receipt-reversals.php', 'native-suite.php', 'setup-modal.mjs', 'entered.mjs'])),
    'native' => ['run.php', 'native-pending-matrix.php', 'native-suites.php', 'native-suite.php', 'receipt-returns.php', 'receipt-reversals.php'], 'browser' => ['setup-modal.mjs', 'entered.mjs'],
    'mariadb' => ['entered.php', 'mariadb-locks.php', 'mariadb-app.php', 'temporary-root.php']];
$coverage = function (array $jobs, array ...$selected) use ($fixture, $ciCoverage) {
    $directory = $fixture . '/coverage-' . bin2hex(random_bytes(4));
    mkdir($directory);
    foreach ($jobs as $job => $files) file_put_contents($directory . '/' . $job . '.txt', implode("\n", $files) . "\n");
    return $ciCoverage($directory, ...$selected);
};
[$problems, $suites, $support] = $coverage($jobs);
check($problems === [] && $support === 11 && $suites + $support === count($tests), 'Coverage passes when CI jobs together loaded every test file');
$without = fn ($job, $file) => array_replace($jobs, [$job => array_values(array_diff($jobs[$job], [$file]))]);
check($coverage($without('native', 'receipt-returns.php'))[0] === ['No CI job loaded these suites: receipt-returns.php'], 'A suite the native registry names but no job loaded fails coverage');
check($coverage($without('browser', 'setup-modal.mjs'))[0] === ['No CI job loaded these suites: setup-modal.mjs'], 'A browser check the matrix names but no job loaded fails coverage');
check($coverage($without('browser', 'entered.mjs'))[0] === ['No CI job loaded these support files: entered.mjs'], 'Missing browser recorder evidence fails coverage');
check($coverage($without('native', 'native-suite.php'))[0] === ['No CI job loaded these support files: native-suite.php'], 'A support file no job loaded fails coverage');
check($coverage(array_replace($jobs, ['browser' => []]))[0] === ['The browser job recorded no loaded test files', 'No CI job loaded these suites: setup-modal.mjs', 'No CI job loaded these support files: entered.mjs'],
    'A job without evidence fails coverage');
check($coverage(array_replace($jobs, ['mariadb' => []]))[0] === ['The mariadb job recorded no loaded test files'], 'A MariaDB job without evidence fails coverage');
check($coverage(array_intersect_key($jobs, ['offline' => 1, 'native' => 1]), ['offline', 'native'])[0] === [], 'A pull request passes on the evidence of the jobs it selected');
check($coverage(['offline' => $jobs['offline']], ['offline', 'native'])[0] === ['The native job recorded no loaded test files'], 'A selected job without evidence fails coverage');
// Successful children record their command and selections, in both modes, with stale selectors inherited.
$output = $fixture . '/selected';
foreach (['php', 'node'] as $stub) {
    file_put_contents($fixture . '/' . $stub, '#!/bin/sh' . "\n" . 'printf \'%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n\' "${0##*/}" "${PAY_CHECKOUT_NATIVE-}" "${PAY_CLEANUP_CASE-}" "${PAY_BINDING_CASE-}" "${PAY_NATIVE_SUITE-}" '
        . '"${PAY_PENDING_MATRIX-}" "${PAY_NATIVE_PINNED_APP-}" "${LIVEWIRE_SCRIPT-}" "$*" >> "$PAY_NATIVE_SELECTION_OUTPUT"' . "\n");
    chmod($fixture . '/' . $stub, 0700);
}
$stubbed = array_replace(array_diff_key($inherited, ['LIVEWIRE_SCRIPT' => true]), ['PAYMENTER_TEST_APP' => $fixture . '/app', 'PAY_NATIVE_PINNED_APP' => $fixture . '/other',
    'PAYMENTER_TEST_PHP' => $fixture . '/php', 'PAYMENTER_TEST_NODE' => $fixture . '/node', 'PAY_NATIVE_SELECTION_OUTPUT' => $output,
    'PAY_CHECKOUT_NATIVE' => 'stale', 'PAY_CLEANUP_CASE' => 'stale', 'PAY_BINDING_CASE' => 'stale', 'PAY_NATIVE_SUITE' => 'stale', 'PAY_CI_SELECTION_PARENT' => '1']);
$prepend = '-d auto_prepend_file=' . __DIR__ . '/entered.php';
$row = fn ($stub, $selections, $arguments, $livewire = '') => implode("\t", [$stub, $selections[0] ?? '', $selections[1] ?? '', $selections[2] ?? '', $selections[3] ?? '', '', $fixture . '/app', $livewire, $arguments]);
$suiteRuns = array_map(fn ($suite) => $row('php', [3 => $suite], $prepend . ' -d memory_limit=512M ' . __DIR__ . '/native-suite.php'), require __DIR__ . '/native-suites.php');
$early = [...$suiteRuns,
    ...array_map(fn ($file) => $row('php', [], $prepend . ' -d memory_limit=256M ' . __DIR__ . '/' . $file), ['native-transaction-method.php', 'native-receipt-returns.php', 'native-auto-pay-consent.php']),
    $row('php', [1 => 'notice-native'], $prepend . ' -d memory_limit=256M ' . __DIR__ . '/run.php'), $row('php', [2 => 'native'], $prepend . ' -d memory_limit=256M ' . __DIR__ . '/run.php')];
$livewire = $fixture . '/app/vendor/livewire/livewire/dist/livewire.js';
$browser = [$row('php', ['final-browser'], $prepend . ' -d memory_limit=256M ' . __DIR__ . '/run.php', $livewire),
    $row('node', [], __DIR__ . '/payment-errors.mjs', $livewire), $row('node', [], __DIR__ . '/setup-modal.mjs', $livewire)];
$selected = [];
foreach (['1' => [__DIR__ . '/run.php'], 'browser' => [__DIR__ . '/run.php'], '' => [__DIR__ . '/native-pending-matrix.php'], 'unset' => [__DIR__ . '/native-pending-matrix.php']] as $mode => $entry) {
    if (is_file($output)) unlink($output);
    $environment = $mode === 'unset' ? $stubbed : array_replace($stubbed, ['PAY_PENDING_MATRIX' => (string) $mode]);
    [$status, $printed] = $launch([PHP_BINARY, '-n', ...$entry], $environment);
    $selected[$mode] = is_file($output) ? file($output, FILE_IGNORE_NEW_LINES) : [];
    check($status === 0 && $printed === 'PASS: ' . count($selected[$mode]) . " isolated native runs\n", 'Matrix mode ' . $mode . ' finishes every successful child and reports the count: ' . $printed);
}
check($selected['browser'] === $browser, 'The browser matrix runs final-browser, payment-errors.mjs and setup-modal.mjs with only their own selections and the release Livewire script');
// Written out on purpose: a case dropped from or added to the matrix list must fail here.
$expectedCases = [
    'transaction', 'checkout', 'pending-retry', 'polish-staff', 'polish-staff-delayed', 'polish-staff-select', 'polish-staff-subscription',
    'polish-owner', 'polish-owner-callback', 'polish-exhausted', 'polish-poll', 'polish-poll-many', 'polish-inflight-off', 'polish-inflight-clear',
    'polish-select-service', 'polish-select-invoice', 'polish-select-account', 'polish-deferred', 'polish-deferred-first', 'polish-deferred-before',
    'polish-deferred-first-before', 'polish-deferred-recovery', 'polish-deferred-first-recovery', 'polish-deferred-connection', 'polish-token',
    'polish-legacy', 'polish-prune', 'polish-refused', 'followup-queue-missing', 'followup-queue-progress', 'followup-queue-storage',
    'followup-queue-terminal', 'followup-queue-terminal-log-failure', 'followup-queue-local-budget', 'followup-queue-save-budget',
    'followup-queue-notice-budget', 'followup-queue-save-outage', 'followup-queue-state-race', 'followup-queue-malformed', 'followup-queue-spaces',
    'followup-after-commit-gateway', 'followup-after-commit-bundled', 'followup-after-commit-state', 'followup-after-commit-log',
    'followup-retention', 'followup-contention', 'followup-stopped', 'followup-malformed', 'followup-transfer', 'followup-transfer-rollback',
    'followup-prune-failure', 'followup-poll', 'followup-staff-race', 'followup-webhook-complete', 'followup-webhook-discard',
    'followup-webhook-discard-log', 'followup-webhook-save-failure', 'polish-paused-disabled', 'polish-paused-disabled-off',
    'polish-paused-disabled-removed', 'polish-paused-disabled-subscription', 'polish-paused-disabled-owner', 'polish-paused-disabled-failure',
    'polish-paused-bundled', 'polish-paused-bundled-off', 'polish-paused-bundled-removed', 'polish-paused-bundled-subscription',
    'polish-paused-bundled-owner', 'polish-paused-bundled-failure', 'paused-create-disabled', 'paused-create-disabled-noconsent',
    'paused-create-disabled-nocard', 'paused-create-bundled', 'paused-create-bundled-noconsent', 'paused-create-bundled-nocard', 'followup-stopped-off', 'followup-stopped-removed', 'followup-stopped-cancelled',
    'followup-stopped-plan', 'followup-queue-outage-401', 'followup-queue-outage-403', 'followup-queue-outage-429', 'followup-queue-outage-503',
    'followup-queue-outage-connection', 'final-transfer-race', 'final-transfer-order', 'final-method-404', 'final-orphans', 'final-retention',
    'final-rotation', 'final-row-400', 'final-row-402', 'final-row-409', 'final-backoff', 'final-diagnostics', 'final-late-notice',
    'final-delay-notice', 'final-replacement', 'final-prune-isolation', 'final-terminal-status', 'final-diagnostics-account', 'final-method-row-400',
    'final-method-row-402', 'final-method-row-409', 'final-logging', 'final-clean-log', 'final-backoff-fresh', 'final-render-pcre',
    'final-method-401', 'final-method-403', 'final-method-429', 'final-method-503', 'final-method-connection',
    'final-residual-retry', 'final-residual-prune', 'final-residual-orphans'];
$native = [...$early, ...array_map(fn ($case) => $row('php', [$case], $prepend . ' -d memory_limit=256M ' . __DIR__ . '/run.php'), $expectedCases)];
foreach (['1', '', 'unset'] as $mode) {
    check($selected[$mode] === $native, 'Native matrix mode ' . ($mode === '' ? 'empty' : $mode) . ' runs every registered native suite, the standalone native files, notice-native, '
        . 'binding-native, then every expected checkout case once in order, each with only its own selection');
}
// Unknown nonempty modes, including "0", stop before any child starts.
foreach (['0', 'Browser', 'native', ' 1'] as $mode) {
    if (is_file($output)) unlink($output);
    [$status, $printed] = $launch([PHP_BINARY, '-n', __DIR__ . '/run.php'], array_replace($stubbed, ['PAY_PENDING_MATRIX' => $mode]));
    check($status !== 0 && str_contains($printed, 'Unknown PAY_PENDING_MATRIX mode "' . $mode . '"') && !is_file($output), 'Matrix mode "' . $mode . '" is rejected before any child starts');
}
$environment = $inherited;
$environment['PAYMENTER_TEST_APP'] = __DIR__ . '/missing-native-app';
$process = proc_open([PHP_BINARY, '-n', __DIR__ . '/native-pending-matrix.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
fclose($pipes[0]); $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
check(proc_close($process) !== 0 && str_contains($output, 'Native CI requires provisioned Paymenter dependencies'), 'Missing native dependencies fail explicitly rather than silently skipping');
file_put_contents($fixture . '/child', '#!/bin/sh' . "\n" . 'printf \'%s\' "$PAY_NATIVE_PINNED_APP" > "$PAY_NATIVE_SELECTION_OUTPUT"' . "\nexit 1\n");
chmod($fixture . '/child', 0700);
foreach (['other', 'missing'] as $conflict) {
    $environment = array_replace($inherited, ['PAYMENTER_TEST_APP' => $fixture . '/app', 'PAY_NATIVE_PINNED_APP' => $fixture . '/' . $conflict,
        'PAYMENTER_TEST_PHP' => $fixture . '/child', 'PAY_NATIVE_SELECTION_OUTPUT' => $fixture . '/selected']);
    $process = proc_open([PHP_BINARY, '-n', __DIR__ . '/native-pending-matrix.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
    fclose($pipes[0]); $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    check(proc_close($process) !== 0 && str_contains($output, 'Native integration failed: ' . (require __DIR__ . '/native-suites.php')[0]) && is_file($fixture . '/selected')
        && file_get_contents($fixture . '/selected') === $fixture . '/app', 'Every native matrix child uses the validated application despite conflicting ' . $conflict . ' inheritance');
}
// A file log keeps every child's output; CI and local runners read the last line.
file_put_contents($fixture . '/quiet', '#!/bin/sh' . "\n" . "echo child\n");
chmod($fixture . '/quiet', 0700);
$environment = array_replace($inherited, ['PAYMENTER_TEST_APP' => $fixture . '/app', 'PAYMENTER_TEST_PHP' => $fixture . '/quiet', 'PAY_PENDING_MATRIX' => '1']);
$process = proc_open([PHP_BINARY, '-n', __DIR__ . '/native-pending-matrix.php'], [0 => ['pipe', 'r'], 1 => ['file', $fixture . '/log', 'w'], 2 => ['redirect', 1]], $pipes, null, $environment);
fclose($pipes[0]); $status = proc_close($process); $lines = file($fixture . '/log', FILE_IGNORE_NEW_LINES);
check($status === 0 && preg_match('/^PASS: ([0-9]+) isolated native runs$/', (string) end($lines), $runs) && $runs[1] > 1 && $lines === [...array_fill(0, (int) $runs[1], 'child'), $runs[0]],
    'A file log keeps every native matrix child line and ends with the summary');
$offline = file_get_contents(__DIR__ . '/run.php');
foreach (require __DIR__ . '/native-suites.php' as $suite) {
    check(is_file(__DIR__ . '/' . $suite . '.php') && !str_contains($offline, "require __DIR__ . '/" . $suite . ".php'"), 'Native suite ' . $suite . ' runs only on the native harness');
}
