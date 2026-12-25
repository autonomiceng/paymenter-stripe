<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Configuration coverage: a passing offline job alone must not hide missing native CI.
$workflow = file_get_contents(__DIR__ . '/../.github/workflows/ci.yml');
$ciList = json_decode(file_get_contents(__DIR__ . '/../tools/ci-jobs.json'), true, 512, JSON_THROW_ON_ERROR)['jobs'];
// Read the literal job/step layout used here. Unsupported YAML forms fail the contract explicitly.
$field = static function (string $step, string $key): ?string {
    if (preg_match_all('/^        ' . preg_quote($key, '/') . ': ([^\n]*)$/m', $step, $matches) !== 1) return null;
    if ($matches[1][0] !== '|') return trim($matches[1][0], "'\"");
    preg_match('/^        ' . preg_quote($key, '/') . ': \|\n((?:          [^\n]*\n|\n)*)/m', $step, $body);
    return trim(preg_replace('/^          /m', '', $body[1] ?? ''));
};
// Every test command runs through tools/ci.sh, and each job's setup provides what tools/ci-jobs.json lists for it.
$ciProblems = static function (string $workflow, array $list) use ($field): array {
    $problems = $jobs = [];
    foreach (preg_split('/^(?=  [a-z][a-z-]*:\n)/m', explode("\njobs:\n", $workflow, 2)[1] ?? '') as $block) {
        if (preg_match('/^  ([a-z][a-z-]*):\n/', $block, $name)) $jobs[$name[1]] = $block;
    }
    $ready = static fn (string $step): bool => !preg_match('/^        (?:if|continue-on-error):/m', $step);
    foreach ($jobs as $job => $block) {
        $want = $list[$job] ?? [];
        $phases = [];
        $php = $provisioned = null;
        if (preg_match('/^    continue-on-error:/m', $block)) $problems[] = "$job ignores failures";
        foreach (preg_split('/(?=^      - )/m', $block) as $step) {
            if (preg_match('/^      - uses: shivammathur\/setup-php@eb7c497e18156a6bbabfef1d3a82760b9eda3962(?: #.*)?$/m', $step)) {
                $php = $ready($step) && !str_contains($step, '        env:') && preg_match("/^          php-version: '([^']+)'$/m", $step, $version) ? $version[1] : null;
                if (isset($want['paymenter']) && !(preg_match('/^          tools: composer:v2$/m', $step) && preg_match('/^          extensions: ([^\n]+)$/m', $step, $extensions)
                    && !array_diff(['bcmath', 'curl', 'dom', 'fileinfo', 'gd', 'intl', 'mbstring', 'pdo_mysql', 'pdo_sqlite', 'sqlite3', 'zip'], explode(', ', $extensions[1])))) {
                    $problems[] = "$job sets up PHP without Composer or the Paymenter extensions";
                }
            }
            // A key on the step's first line ("- run:") reads like the others.
            $step = preg_replace('/^      - (?!uses:)/', '        ', $step);
            if (preg_match('/^(?:      - |        )uses: \.\/\.github\/actions\/paymenter$/m', $step)) $provisioned = $php !== null && $ready($step);
            $run = $field($step, 'run');
            if ($run === null) continue;
            if (preg_match('/^tools\/ci\.sh ([a-z]+)$/', $run, $call)) {
                $phases[] = $call[1];
                preg_match('/^        env:\n((?:          [^\n]+\n)+)/m', $step, $environment);
                preg_match_all('/^          ([A-Z_]+): /m', $environment[1] ?? '', $names);
                if (!$ready($step)) $problems[] = "$job runs tools/ci.sh $call[1] conditionally or ignores its failure";
                if ($missing = array_diff($want['phases'][$call[1]] ?? [], $names[1])) $problems[] = "$job does not pass " . implode(', ', $missing) . " to tools/ci.sh $call[1]";
                if ($php !== ($want['php'] ?? null)) $problems[] = "$job runs tools/ci.sh $call[1] without setup-php " . ($want['php'] ?? '(unlisted job)');
                if (isset($want['paymenter']) && !$provisioned) $problems[] = "$job runs tools/ci.sh $call[1] before it provisions the pinned Paymenter release";
            } elseif (preg_match('#tests/(?!fixtures/)|\bphp\s|--evidence#', $run)) {
                $problems[] = "$job runs a test command outside tools/ci.sh: " . strtok($run, "\n");
            }
        }
        if (array_keys($want['phases'] ?? []) !== $phases) $problems[] = "$job runs tools/ci.sh phases [" . implode(', ', $phases) . '], not the listed [' . implode(', ', array_keys($want['phases'] ?? [])) . ']';
        if (isset($want['mariadb']) && !str_contains($block, 'docker run --detach --name mariadb --publish 127.0.0.1:3306:3306')) $problems[] = "$job does not start the MariaDB container";
        if (isset($want['mariadb']) && !str_contains($block, ' ' . $want['mariadb'] . "\n")) $problems[] = "$job does not start " . $want['mariadb'];
        if (isset($want['playwright']) && !str_contains($block, 'playwright@' . $want['playwright'] . "\n")) $problems[] = "$job does not install Playwright " . $want['playwright'];
    }
    foreach (array_diff_key($list, $jobs) as $job => $_) $problems[] = "ci.yml has no $job job";
    return $problems;
};
check($ciProblems($workflow, $ciList) === [], 'CI runs every test command through tools/ci.sh with the setup tools/ci-jobs.json lists: ' . implode('; ', $ciProblems($workflow, $ciList)));
preg_match('/^  native-pending:\n(.*?)(?=^  [a-z][a-z-]*:|\z)/ms', $workflow, $nativeJob);
$nativeBlock = $nativeJob[0];
preg_match('/^        env:\n(?:          [^\n]+\n)+/m', $nativeBlock, $nativeEnvironment);
$nativeCommand = '        run: tools/ci.sh native';
$invalidNative = [
    'wrong command' => str_replace($nativeCommand, '        run: php tests/not-the-matrix.php', $nativeBlock),
    'wrong phase' => str_replace($nativeCommand, '        run: tools/ci.sh browser', $nativeBlock),
    'missing app' => str_replace('          PAYMENTER_TEST_APP: ${{ runner.temp }}/paymenter' . "\n", '', $nativeBlock),
    'missing provision' => preg_replace('/^      - name: Provision [^\n]+\n        uses: [^\n]+\n/m', '', $nativeBlock),
    'another provision action' => str_replace('uses: ./.github/actions/paymenter', 'uses: ./.github/actions/other', $nativeBlock),
    'wrong PHP' => str_replace("php-version: '8.4.29'", "php-version: '8.3'", $nativeBlock),
    'missing setup' => str_replace('uses: shivammathur/setup-php@', 'uses: missing/setup-php@', $nativeBlock),
    'conditional provision' => str_replace('        uses: ./.github/actions/paymenter', "        if: false\n        uses: ./.github/actions/paymenter", $nativeBlock),
    'missing SQLite' => str_replace(', pdo_sqlite', '', $nativeBlock),
    'conditional run' => str_replace($nativeCommand, "        if: false\n" . $nativeCommand, $nativeBlock),
    'ignored failure' => str_replace($nativeCommand, "        continue-on-error: true\n" . $nativeCommand, $nativeBlock),
    'test command beside the script' => str_replace($nativeCommand, $nativeCommand . "\n      - run: php -n tests/extra.php", $nativeBlock),
];
$withoutEnvironment = str_replace($nativeEnvironment[0], '', $nativeBlock);
$invalidNative['environment on another step'] = str_replace('      - name: Keep the loaded test file list for the coverage job',
    "      - name: Unrelated command\n" . $nativeEnvironment[0] . "        run: echo unrelated\n      - name: Keep the loaded test file list for the coverage job", $withoutEnvironment);
foreach ($invalidNative as $reason => $invalid) {
    check($invalid !== $nativeBlock && $ciProblems(str_replace($nativeBlock, $invalid, $workflow), $ciList) !== [], 'Native job rejects ' . $reason . ' even when another job has valid settings');
}
check($ciProblems($workflow, array_replace_recursive($ciList, ['native-pending' => ['phases' => ['native' => [2 => 'PAY_NEW_INPUT']]]])) !== []
    && $ciProblems($workflow, array_diff_key($ciList, ['browser' => true])) !== [] && $ciProblems($workflow, $ciList + ['extra' => ['phases' => ['lint' => []]]]) !== []
    && $ciProblems(str_replace("PAY_MARIADB_PASSWORD: locks\n", '', $workflow), $ciList) !== [] && $ciProblems(str_replace('playwright@1.66.1', 'playwright@1.59.0', $workflow), $ciList) !== [],
    'CI fails a listed input no step receives, a job the list leaves out or adds, and a changed Playwright pin');
check(!str_contains($workflow, 'PAY_NOTICE_THEME:') && !str_contains($workflow, 'secrets.'), 'Public integration never provisions private themes or credentials');
check(str_contains($workflow, 'install --only-shell chromium'), 'CI installs only the Playwright headless shell');
check(str_contains($workflow, 'needs: [select, php, native-pending, browser, mariadb-locks]') && preg_match_all('/^          path: \$\{\{ runner\.temp \}\}\/entered\/(offline|native|browser|mariadb)\.txt$/m', $workflow) === 4,
    'Each CI job keeps its loaded test file list for the coverage job, which waits for every job');
// The MariaDB lock tests run against a real database container in CI, and fail rather than skip without one.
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
// tools/ci.sh runs each phase's commands with that phase's own selection and loaded test file list.
$stubs = $fixture . '/ci-bin';
mkdir($stubs);
foreach (['php', 'python3'] as $stub) {
    // Record each linted file, whether PHP receives one file or a batch.
    file_put_contents($stubs . '/' . $stub, '#!/bin/sh' . "\n"
        . 'if [ "$1" = -n ] && [ "$2" = -l ]; then shift 2; for source do printf \'%s\t%s\t%s\t%s\n\' "${0##*/}" "${PAY_TEST_ENTERED-}" "${PAY_PENDING_MATRIX-}" "-n -l $source" >> "$CI_CALLS"; done; exit; fi' . "\n"
        . 'printf \'%s\t%s\t%s\t%s\n\' "${0##*/}" "${PAY_TEST_ENTERED-}" "${PAY_PENDING_MATRIX-}" "$*" >> "$CI_CALLS"' . "\n");
    chmod($stubs . '/' . $stub, 0700);
}
$entered = $fixture . '/entered';
$ciCalls = function (string $phase) use ($fixture, $stubs, $entered, $inherited, $launch): array {
    $calls = $fixture . '/ci-calls-' . $phase;
    [$status] = $launch([__DIR__ . '/../tools/ci.sh', $phase], array_replace($inherited, ['PATH' => $stubs . ':' . getenv('PATH'),
        'CI_CALLS' => $calls, 'PAY_CI_ENTERED' => $entered, 'PAY_CI_JOBS' => 'offline native']));
    return [$status, is_file($calls) ? file($calls, FILE_IGNORE_NEW_LINES) : []];
};
$matrixRun = '-d memory_limit=256M tests/run.php';
foreach ([
    'offline' => ["php\t$entered/offline.txt\t\t-n tests/run.php"],
    'native' => ["php\t$entered/native.txt\t1\t$matrixRun"],
    'browser' => ["php\t$entered/browser.txt\tbrowser\t$matrixRun"],
    'mariadb' => ["php\t$entered/mariadb.txt\t\t-d memory_limit=256M -d auto_prepend_file=tests/entered.php tests/mariadb-locks.php"],
    'coverage' => ["php\t\t\t-n tests/ci-coverage.php $entered offline native"],
    'evidence' => ["python3\t\t\ttools/select_tests.py --evidence $entered"],
    'Native' => [],
] as $phase => $expected) {
    check($ciCalls($phase) === [$expected ? 0 : 2, $expected], "tools/ci.sh $phase runs only its own command, selection and loaded test file list");
}
$sources = [];
foreach (['extension', 'tests'] as $top) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $top, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && !$file->isLink() && str_ends_with($file->getFilename(), '.php')) $sources[] = "php\t\t\t-n -l " . substr($file->getPathname(), strlen(dirname(__DIR__)) + 1);
    }
}
[$status, $lint] = $ciCalls('lint');
$expectedLint = [...$sources, "python3\t\t\ttests/paymenter-pin.py"];
sort($lint); sort($expectedLint);
check($status === 0 && $sources && $lint === $expectedLint, 'tools/ci.sh lint checks every PHP file under extension and tests, and that paymenter.version is the only copy of the Paymenter pin');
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
// Execute the provision action's real verification commands with local tar fixtures, without downloads or Composer.
$action = file_get_contents(__DIR__ . '/../.github/actions/paymenter/action.yml');
preg_match('/^        curl [^\n]+\n(.*?)^        mkdir /ms', $action, $verification);
$command = preg_replace('/^        /m', '', $verification[1] ?? '');
check($command !== '' && str_contains($command, '"$PAYMENTER_SOURCE_SHA256  $RUNNER_TEMP/paymenter.tar" | sha256sum --check')
    && str_contains($action, "\n        . \"\$GITHUB_WORKSPACE/paymenter.version\"\n")
    && str_contains($action, '"https://codeload.github.com/Paymenter/Paymenter/tar.gz/$PAYMENTER_COMMIT"')
    && str_contains($action, 'tar -xf "$RUNNER_TEMP/paymenter.tar" --strip-components=1 -C "$RUNNER_TEMP/paymenter"')
    && str_contains($action, "\n        composer install --working-dir=\"\$RUNNER_TEMP/paymenter\" --no-interaction --prefer-dist --no-progress --no-scripts\n"),
    'The provision action downloads the release paymenter.version pins, verifies its source digest before extraction and installs its lock');
$directory = $fixture . '/provision';
mkdir($directory);
$verify = function (string $bytes, string $digest) use ($directory, $command, $inherited, $launch): int {
    file_put_contents($directory . '/paymenter.tar.gz', $bytes);
    return $launch(['bash', '-euo', 'pipefail', '-c', $command], array_replace($inherited, ['RUNNER_TEMP' => $directory, 'PAYMENTER_SOURCE_SHA256' => $digest]))[0];
};
foreach ($archives as $level => $compressed) check($verify($compressed, hash('sha256', $tar)) === 0, 'Provision accepts identical source under gzip ' . $level);
file_put_contents($fixture . '/altered.tar', str_replace('locked public dependencies', 'edited public dependencies', $tar));
[$status, $altered] = $launch(['gzip', '-c', $fixture . '/altered.tar'], $inherited);
check($status === 0 && $verify($altered, hash('sha256', $tar)) !== 0, 'Provision rejects changed source content');
check($verify($archives['-1'], str_repeat('0', 64)) !== 0, 'Provision rejects a bad source digest');
check($verify(substr($archives['-1'], 0, -8), hash('sha256', $tar)) !== 0, 'Provision rejects truncated gzip even when decompressed bytes match');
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
$jobs = ['offline' => array_values(array_diff($tests, ['receipt-return-guards.php', 'receipt-return-recovery.php', 'receipt-return-notices.php', 'receipt-reversals.php', 'dispute-hosting.php', 'native-suite.php', 'setup-modal.mjs', 'entered.mjs'])),
    'native' => ['run.php', 'native-pending-matrix.php', 'native-suites.php', 'native-suite.php', 'receipt-return-guards.php', 'receipt-return-recovery.php', 'receipt-return-notices.php', 'receipt-reversals.php', 'dispute-hosting.php'], 'browser' => ['setup-modal.mjs', 'entered.mjs'],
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
check($coverage($without('native', 'receipt-return-guards.php'))[0] === ['No CI job loaded these suites: receipt-return-guards.php'], 'A suite the native registry names but no job loaded fails coverage');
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
// Each PHP child also gets the run's compile cache: a fresh ae-stripe-opcache- directory, written here as <run cache>.
$prepend = '-d auto_prepend_file=' . __DIR__ . '/entered.php -d opcache.enable_cli=1 -d opcache.file_cache=<run cache> -d opcache.file_cache_only=1';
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
    $selected[$mode] = preg_replace('~opcache\.file_cache=' . preg_quote(sys_get_temp_dir(), '~') . '/ae-stripe-opcache-[0-9a-f]{12} ~', 'opcache.file_cache=<run cache> ',
        is_file($output) ? file($output, FILE_IGNORE_NEW_LINES) : []);
    check($status === 0 && $printed === 'PASS: ' . count($selected[$mode]) . " isolated native runs\n", 'Matrix mode ' . $mode . ' finishes every successful child and reports the count: ' . $printed);
}
check($selected['browser'] === $browser, 'The browser matrix runs final-browser, payment-errors.mjs and setup-modal.mjs with only their own selections and the release Livewire script');
// Written out on purpose: a case dropped from or added to the matrix list must fail here.
$expectedCases = [
    'transaction', 'checkout', 'subscription', 'pending-removing', 'pending-reserved', 'pending-survivor', 'polish-staff', 'polish-staff-delayed', 'polish-staff-select', 'polish-staff-subscription',
    'polish-owner', 'polish-owner-callback', 'polish-generation', 'polish-storage', 'polish-poll', 'polish-poll-many', 'polish-inflight-off', 'polish-inflight-clear',
    'polish-select-service', 'polish-select-invoice', 'polish-select-account', 'polish-deferred', 'polish-deferred-first', 'polish-deferred-before',
    'polish-deferred-recovery', 'polish-token', 'polish-token-collision', 'polish-prune', 'polish-refused', 'followup-queue-missing', 'followup-queue-progress', 'followup-queue-storage',
    'followup-queue-terminal', 'followup-queue-terminal-log-failure', 'followup-queue-local-budget', 'followup-queue-save-budget',
    'followup-queue-notice-budget', 'followup-queue-save-outage', 'followup-queue-state-race', 'followup-queue-malformed',
    'followup-after-commit-gateway', 'followup-after-commit-bundled', 'followup-after-commit-state', 'followup-after-commit-log',
    'followup-retention', 'followup-contention', 'followup-ineligible', 'followup-malformed', 'followup-transfer', 'followup-transfer-rollback',
    'followup-prune-failure', 'followup-poll', 'followup-staff-race', 'followup-webhook-complete', 'followup-webhook-discard',
    'followup-webhook-discard-log', 'followup-webhook-save-failure', 'restricted-on', 'restricted-off', 'restricted-started', 'restricted-renewal', 'restricted-late', 'polish-paused-disabled', 'polish-paused-disabled-off',
    'polish-paused-disabled-removed', 'polish-paused-disabled-subscription', 'polish-paused-disabled-owner',
    'polish-paused-bundled', 'paused-create-disabled', 'paused-create-disabled-noconsent', 'paused-create-disabled-nocard', 'paused-create-bundled',
    'followup-ineligible-off', 'followup-ineligible-removed', 'followup-ineligible-cancelled',
    'followup-ineligible-plan', 'followup-queue-outage-403', 'followup-queue-outage-503',
    'followup-queue-outage-connection', 'final-transfer-race', 'final-transfer-order', 'final-method-404',
    'final-rotation', 'final-row-400', 'final-backoff', 'final-diagnostics', 'final-late-notice',
    'final-delay-notice', 'final-replacement', 'final-prune-isolation', 'final-terminal-status', 'final-diagnostics-account', 'final-method-row-400',
    'final-logging', 'final-clean-log', 'final-render-pcre', 'final-method-403', 'final-method-connection',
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
