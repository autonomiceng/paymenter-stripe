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
check(!str_contains($workflow, 'PAY_NOTICE_THEME:') && !str_contains($workflow, 'secrets.'), 'Public integration never provisions private themes or credentials');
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
$source = $fixture . '/source';
mkdir($source);
file_put_contents($source . '/composer.lock', 'locked public dependencies');
[$status, $printed] = $launch(['tar', '-cf', $fixture . '/source.tar', '-C', $source, 'composer.lock'], $inherited);
check($status === 0, 'Create the source archive fixture: ' . $printed);
$tar = file_get_contents($fixture . '/source.tar');
[$status, $compressed] = $launch(['gzip', '-c', $fixture . '/source.tar'], $inherited);
check($status === 0, 'Compress the source fixture');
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
check($verify($compressed, hash('sha256', $tar)) === 0, 'Provision accepts the pinned source');
file_put_contents($fixture . '/altered.tar', str_replace('locked public dependencies', 'edited public dependencies', $tar));
[$status, $altered] = $launch(['gzip', '-c', $fixture . '/altered.tar'], $inherited);
check($status === 0 && $verify($altered, hash('sha256', $tar)) !== 0, 'Provision rejects changed source content');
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
check($coverage(['offline' => $jobs['offline']], ['offline', 'native'])[0] === ['The native job recorded no loaded test files'], 'A selected job without evidence fails coverage');
$environment = $inherited;
$environment['PAYMENTER_TEST_APP'] = __DIR__ . '/missing-native-app';
$process = proc_open([PHP_BINARY, '-n', __DIR__ . '/native-pending-matrix.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
fclose($pipes[0]); $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
check(proc_close($process) !== 0 && str_contains($output, 'Native CI requires provisioned Paymenter dependencies'), 'Missing native dependencies fail explicitly rather than silently skipping');
file_put_contents($fixture . '/child', '#!/bin/sh' . "\n" . 'printf \'%s\' "$PAY_NATIVE_PINNED_APP" > "$PAY_NATIVE_SELECTION_OUTPUT"' . "\nexit 1\n");
chmod($fixture . '/child', 0700);
// A failing child fails the matrix, and every child uses the validated application, whatever it inherits.
$environment = array_replace($inherited, ['PAYMENTER_TEST_APP' => $fixture . '/app', 'PAY_NATIVE_PINNED_APP' => $fixture . '/other',
    'PAYMENTER_TEST_PHP' => $fixture . '/child', 'PAY_NATIVE_SELECTION_OUTPUT' => $fixture . '/selected']);
$process = proc_open([PHP_BINARY, '-n', __DIR__ . '/native-pending-matrix.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
fclose($pipes[0]); $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
check(proc_close($process) !== 0 && str_contains($output, 'Native integration failed: ' . (require __DIR__ . '/native-suites.php')[0]) && is_file($fixture . '/selected')
    && file_get_contents($fixture . '/selected') === $fixture . '/app', 'A failing native child fails the matrix, and children use the validated application');
