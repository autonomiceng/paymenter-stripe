<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.

/** How many cases may run at once: PAY_TEST_JOBS, one unless set. */
function caseWorkers(): int
{
    $workers = (int) (getenv('PAY_TEST_JOBS') ?: 1);
    if ($workers < 1 || $workers > 6) throw new RuntimeException('PAY_TEST_JOBS must be between one and six.');
    return $workers;
}
/**
 * Run each [label, environment, command] in its own process, as many at once as caseWorkers() allows, and print a case's
 * output when it ends. Under PAY_TEST_CGROUP each case has its own time and memory limit and prints its cost.
 * $slot gives the environment of the worker a case runs on; no two cases hold one worker number at once.
 * $passed says from its output whether a case that exited 0 really passed. Returns the labels that failed.
 */
function runCases(string $kind, array $runs, array $environment, ?Closure $slot = null, ?Closure $passed = null): array
{
    $free = range(1, caseWorkers());
    $active = $failed = [];
    while ($runs || $active) {
        while ($runs && $free) {
            [$label, $own, $command] = array_shift($runs);
            $worker = array_shift($free);
            $receipt = null;
            if (getenv('PAY_TEST_CGROUP')) {
                $receipt = getenv('PAY_TEST_RECEIPTS') . '/' . $label . '.json';
                $command = ['python3', getenv('PAY_TEST_BUDGET'), '--name', $label, '--test-scope', '--receipt', $receipt, '--', ...$command];
            }
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null,
                array_replace($environment, $slot ? $slot($worker) : [], $own));
            if (!is_resource($process)) { $failed[] = $label; $free[] = $worker; continue; }
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            $active[$worker] = ['process' => $process, 'stream' => $pipes[1], 'label' => $label, 'output' => '', 'started' => microtime(true), 'receipt' => $receipt];
        }
        $read = array_column($active, 'stream');
        $write = $except = null;
        if ($read) stream_select($read, $write, $except, 1);
        foreach ($active as $worker => &$case) {
            $case['output'] .= stream_get_contents($case['stream']);
            if (!feof($case['stream'])) continue;
            fclose($case['stream']);
            $code = proc_close($case['process']);
            echo $case['output'];
            $resources = $case['receipt'] && is_file($case['receipt']) ? json_decode(file_get_contents($case['receipt']), true, 16, JSON_THROW_ON_ERROR) : null;
            if ($case['receipt'] && !$resources || $passed && !$passed($case['output'])) $code = $code ?: 1;
            if ($case['receipt']) echo json_encode(['label' => $case['label'], 'argv' => [$kind . '-case', $case['label']],
                'seconds' => microtime(true) - $case['started'], 'exit' => $code, 'resources' => $resources]) . "\n";
            if ($code !== 0) $failed[] = $case['label'];
            unset($active[$worker]);
            $free[] = $worker;
        }
        unset($case);
    }
    return $failed;
}
