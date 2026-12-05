<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
if (!function_exists('check')) {
    require __DIR__ . '/fakes.php';
    require __DIR__ . '/../extension/AeStripe/AeStripe.php';
    $count = 0;
    function check($value, $label) { global $count; if (!$value) throw new RuntimeException($label); ++$count; }
}

use Illuminate\Console\Application;
use Illuminate\Support\Facades\{DB, Schedule, Schema};
use Paymenter\Extensions\Gateways\AeStripe\AeStripe;

$schemaFailure = new RuntimeException('DDL unavailable');
$beforeSchedules = count(Schedule::$callbacks);
$beforeCommands = count(Application::$callbacks);
$schemaChecks = Schema::$checks;
$reports = count($GLOBALS['reportedErrors'] ?? []);
Schema::$beforeCheck = function () use ($schemaFailure) { throw $schemaFailure; };
try {
    (new AeStripe)->boot();
    (new AeStripe)->boot();
    check(Schema::$checks === $schemaChecks, 'Boot never checks or migrates the fee schema');
    check(count($GLOBALS['reportedErrors'] ?? []) === $reports, 'Boot never reports fee schema failures');
    check(count(Schedule::$callbacks) === $beforeSchedules + 12, 'Boot registers fee, charge and Auto Pay consent recovery without schema access');
    check(count(Application::$callbacks) === $beforeCommands + 2, 'Boot registers adoption command without schema access');
} finally {
    Schema::$beforeCheck = null;
}
$scheduledFee = end(Schedule::$events);
check($scheduledFee->singleServer, 'Fee recovery runs on one server');
check($scheduledFee->overlapMinutes === 55, 'Fee recovery mutex expires before the next hourly run');
$schemaTable = DB::$tables['ae_stripe_payment_fees'] ?? null;
unset(DB::$tables['ae_stripe_payment_fees']);
$migration = require __DIR__ . '/../extension/AeStripe/database/migrations/2026_10_22_000001_create_ae_stripe_payment_fees.php';
Schema::$beforeCreate = function () { DB::$tables['ae_stripe_payment_fees'] = []; };
try {
    $migration->up();
    check(isset(DB::$tables['ae_stripe_payment_fees']), 'Concurrent schema creator does not abort migration');
} finally {
    Schema::$beforeCreate = null;
    if ($schemaTable !== null) DB::$tables['ae_stripe_payment_fees'] = $schemaTable;
    else unset(DB::$tables['ae_stripe_payment_fees']);
}
unset(DB::$tables['ae_stripe_payment_fees']);
Schema::$beforeCreate = function () use ($schemaFailure) { throw $schemaFailure; };
try {
    $caught = null;
    try { $migration->up(); } catch (Throwable $error) { $caught = $error; }
    check($caught === $schemaFailure, 'Migration preserves failures when no table was created');
} finally {
    Schema::$beforeCreate = null;
    if ($schemaTable !== null) DB::$tables['ae_stripe_payment_fees'] = $schemaTable;
}
if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) echo "PASS: $count schema/scheduler assertions\n";
