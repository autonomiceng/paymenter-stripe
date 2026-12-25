<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Separate native processes keep observers, authentication and SQL fixtures isolated.
require_once __DIR__ . '/entered.php';
require_once __DIR__ . '/Support/case-pool.php';
// Modes: unset, empty or 1 runs the native cases; browser runs the browser checks.
$mode = getenv('PAY_PENDING_MATRIX');
if (!in_array($mode, [false, '', '1', 'browser'], true)) throw new RuntimeException('Unknown PAY_PENDING_MATRIX mode "' . $mode . '"; use 1 for native cases or browser.');
$app = getenv('PAYMENTER_TEST_APP');
if (!$app || !is_file($app . '/vendor/autoload.php')) throw new RuntimeException('Native CI requires provisioned Paymenter dependencies (PAYMENTER_TEST_APP).');
if (getenv('PAY_NOTICE_THEME') && !is_file(getenv('PAY_NOTICE_THEME') . '/views/invoices/show.blade.php')) throw new RuntimeException('The selected private integration theme is unavailable.');
putenv('PAY_NATIVE_PINNED_APP=' . $app);
// Every child builds the same schema; the first to migrate shares it with the rest (tests/Support/native-schema.php).
require_once __DIR__ . '/temporary-root.php';
putenv('PAY_NATIVE_SCHEMA=' . TemporaryRoot::create('ae-stripe-schema-') . '/schema.sql');
$cases = ['transaction', 'checkout', 'subscription', 'pending-removing', 'pending-reserved', 'pending-survivor', 'polish-staff', 'polish-staff-delayed', 'polish-staff-select', 'polish-staff-subscription',
    'polish-owner', 'polish-owner-callback', 'polish-generation', 'polish-storage', 'polish-poll', 'polish-poll-many', 'polish-inflight-off', 'polish-inflight-clear',
    'polish-select-service', 'polish-select-invoice', 'polish-select-account', 'polish-deferred', 'polish-deferred-first', 'polish-deferred-before',
    'polish-deferred-recovery', 'polish-token', 'polish-token-collision', 'polish-prune', 'polish-refused',
    'followup-queue-missing', 'followup-queue-progress', 'followup-queue-storage', 'followup-queue-terminal', 'followup-queue-terminal-log-failure', 'followup-queue-local-budget', 'followup-queue-save-budget', 'followup-queue-notice-budget', 'followup-queue-save-outage', 'followup-queue-state-race', 'followup-queue-malformed',
    'followup-after-commit-gateway', 'followup-after-commit-bundled', 'followup-after-commit-state', 'followup-after-commit-log',
    'followup-retention', 'followup-contention', 'followup-ineligible', 'followup-malformed', 'followup-transfer', 'followup-transfer-rollback', 'followup-prune-failure',
    'followup-poll', 'followup-staff-race', 'followup-webhook-complete', 'followup-webhook-discard', 'followup-webhook-discard-log', 'followup-webhook-save-failure',
    'restricted-on', 'restricted-off', 'restricted-started', 'restricted-renewal', 'restricted-late'];
// Eligibility is checked before either pause, so each change runs once, with the gateway disabled.
foreach (['', '-off', '-removed', '-subscription', '-owner'] as $suffix) $cases[] = 'polish-paused-disabled' . $suffix;
$cases[] = 'polish-paused-bundled';
foreach (['', '-noconsent', '-nocard'] as $suffix) $cases[] = 'paused-create-disabled' . $suffix;
$cases[] = 'paused-create-bundled';
foreach (['off', 'removed', 'cancelled', 'plan'] as $state) $cases[] = 'followup-ineligible-' . $state;
// Cards/AfterPayment.php gives 401 the warning and stop of 403 and 429 those of 503, and every other 4xx one
// warning without a stop, so one status stands for each group.
foreach (['403', '503', 'connection'] as $error) $cases[] = 'followup-queue-outage-' . $error;
foreach (['transfer-race', 'transfer-order', 'method-404', 'rotation', 'row-400', 'backoff', 'diagnostics', 'late-notice', 'delay-notice',
    'replacement', 'prune-isolation', 'terminal-status', 'diagnostics-account', 'method-row-400', 'logging', 'clean-log', 'render-pcre'] as $suffix) $cases[] = 'final-' . $suffix;
foreach (['403', 'connection'] as $error) $cases[] = 'final-method-' . $error;
foreach (['retry', 'prune', 'orphans'] as $suffix) $cases[] = 'final-residual-' . $suffix;
// Every PHP child records the test files it loads (tests/entered.php) when CI asks for the evidence. With OPcache loaded,
// the children also share one compile cache for the run; without it PHP ignores those settings.
$php = getenv('PAYMENTER_TEST_PHP') ?: PHP_BINARY;
$compiled = ['-d', 'opcache.enable_cli=1', '-d', 'opcache.file_cache=' . TemporaryRoot::create('ae-stripe-opcache-'), '-d', 'opcache.file_cache_only=1'];
$record = ['-d', 'auto_prepend_file=' . __DIR__ . '/entered.php', ...$compiled];
$runner = [$php, ...$record, '-d', 'memory_limit=256M', __DIR__ . '/run.php'];
$runs = [];
if ($mode === 'browser') {
    // Playwright drives the production views; Stripe.js, Livewire responses and HTTP are local fixtures.
    $node = getenv('PAYMENTER_TEST_NODE') ?: 'node';
    putenv('LIVEWIRE_SCRIPT=' . (getenv('LIVEWIRE_SCRIPT') ?: $app . '/vendor/livewire/livewire/dist/livewire.js'));
    $runs[] = ['final-browser', ['PAY_CHECKOUT_NATIVE' => 'final-browser'], $runner];
    foreach (['payment-errors.mjs', 'setup-modal.mjs'] as $file) $runs[] = [$file, [], [$node, __DIR__ . '/' . $file]];
} else {
    // The long suites start first, so parallel workers finish together.
    foreach (require __DIR__ . '/native-suites.php' as $suite) {
        $runs[] = [$suite, ['PAY_NATIVE_SUITE' => $suite], [$php, ...$record, '-d', 'memory_limit=512M', __DIR__ . '/native-suite.php']];
    }
    foreach (['native-transaction-method.php', 'native-receipt-returns.php', 'native-auto-pay-consent.php'] as $file) {
        $runs[] = [$file, [], [$php, ...$record, '-d', 'memory_limit=256M', __DIR__ . '/' . $file]];
    }
    $runs[] = ['notice-native', ['PAY_CLEANUP_CASE' => 'notice-native'], $runner];
    $runs[] = ['binding-native', ['PAY_BINDING_CASE' => 'native'], $runner];
    foreach ($cases as $case) $runs[] = [$case, ['PAY_CHECKOUT_NATIVE' => $case], $runner];
}
// PAY_PENDING_CASE=<label>[,<label>...] runs those cases of this mode alone.
if (($only = getenv('PAY_PENDING_CASE')) !== false && $only !== '') {
    if ($unknown = array_diff(explode(',', $only), array_column($runs, 0))) throw new RuntimeException('Unknown PAY_PENDING_CASE "' . implode(',', $unknown) . '"');
    $runs = array_values(array_filter($runs, fn ($run) => in_array($run[0], explode(',', $only), true)));
}
putenv('PAY_PENDING_MATRIX');
$base = array_diff_key(getenv(), array_fill_keys(['PAY_CHECKOUT_NATIVE', 'PAY_CLEANUP_CASE', 'PAY_BINDING_CASE', 'PAY_NATIVE_SUITE'], true));
$failed = runCases($mode === 'browser' ? 'browser' : 'native', $runs, $base);
if ($failed) throw new RuntimeException('Native integration failed: ' . implode(', ', $failed));
echo 'PASS: ' . count($runs) . " isolated native runs\n";
