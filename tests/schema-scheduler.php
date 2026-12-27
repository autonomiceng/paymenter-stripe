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
    check(count(Schedule::$callbacks) === $beforeSchedules + 8, 'Boot registers fee and charge recovery without schema access');
    check(count(Application::$callbacks) === $beforeCommands + 2, 'Boot registers console commands without schema access');
} finally {
    Schema::$beforeCheck = null;
}
$scheduledFee = end(Schedule::$events);
check($scheduledFee->singleServer, 'Fee recovery runs on one server');
check($scheduledFee->overlapMinutes === 5, 'A crashed fee run holds its mutex for only a few minutes');
if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) echo "PASS: $count schema/scheduler assertions\n";
