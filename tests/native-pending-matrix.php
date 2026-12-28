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
$cases = ['transaction', 'checkout', 'pending-removing', 'subscription', 'polish-staff', 'polish-staff-select', 'polish-staff-delayed', 'polish-staff-subscription',
    'polish-owner', 'polish-owner-callback', 'polish-inflight-off', 'polish-select-service', 'polish-select-account', 'polish-select-invoice', 'polish-paused-disabled-off',
    'paused-create-disabled-noconsent', 'followup-after-commit-gateway', 'followup-after-commit-state', 'followup-staff-race', 'followup-contention',
    'followup-ineligible-off', 'followup-ineligible-removed', 'followup-ineligible-cancelled', 'followup-ineligible-plan', 'followup-malformed',
    'followup-transfer', 'followup-transfer-rollback', 'followup-queue-outage-503', 'followup-retention', 'followup-webhook-complete', 'followup-webhook-save-failure', 'restricted-on', 'restricted-started', 'restricted-late', 'restricted-renewal',
    'final-transfer-race', 'final-transfer-order', 'final-render-pcre', 'payment-check'];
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
    // An invoice payment (subscription, polish-select-invoice) runs as a web request, and the PCRE case replaces a
    // function for good: each boots alone. The payment check is the longest case, so it gets its own time limit.
    // The other checkout cases share one boot that resets the fixture before each (tests/native-saved-notices.php).
    $alone = ['subscription', 'polish-select-invoice', 'final-render-pcre', 'payment-check'];
    foreach ($alone as $case) $runs[] = [$case, ['PAY_CHECKOUT_NATIVE' => $case], $runner];
    $runs[] = ['checkout-cases', ['PAY_CHECKOUT_NATIVE' => implode(',', array_diff($cases, $alone))], $runner];
}
// PAY_PENDING_CASE=<label>[,<label>...] runs those cases of this mode alone; a checkout case gets its own boot.
if (($only = getenv('PAY_PENDING_CASE')) !== false && $only !== '') {
    $only = explode(',', $only);
    if ($mode !== 'browser') foreach (array_diff(array_intersect($only, $cases), array_column($runs, 0)) as $case) $runs[] = [$case, ['PAY_CHECKOUT_NATIVE' => $case], $runner];
    if ($unknown = array_diff($only, array_column($runs, 0))) throw new RuntimeException('Unknown PAY_PENDING_CASE "' . implode(',', $unknown) . '"');
    $runs = array_values(array_filter($runs, fn ($run) => in_array($run[0], $only, true)));
}
putenv('PAY_PENDING_MATRIX');
$base = array_diff_key(getenv(), array_fill_keys(['PAY_CHECKOUT_NATIVE', 'PAY_CLEANUP_CASE', 'PAY_BINDING_CASE', 'PAY_NATIVE_SUITE'], true));
$failed = runCases($mode === 'browser' ? 'browser' : 'native', $runs, $base);
if ($failed) throw new RuntimeException('Native integration failed: ' . implode(', ', $failed));
echo 'PASS: ' . count($runs) . " isolated native runs\n";
