<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: today's 40 customers behind a full batch of rows Stripe has no final answer for, first during an outage and then
// once it ends.
require __DIR__ . '/Support/background-queues.php';

$rotating = array_flip(['charges', 'fees', 'returns', 'notices']);
// Last step first, so each queue goes through an outage as the first one its task asks Stripe about.
foreach (array_reverse(array_keys($queues)) as $n => $name) {
    if (isset($rotating[$name])) $seed($name, 100, 10000 + 1000 * $n, 'held');
    $seed($name, 40, 10500 + 1000 * $n);
    if (!in_array($name, ['notices', 'Auto Pay for new services'], true)) same("$name give up at their first lost reply", 5.0, $outage()[$queues[$name][0]]);
}
$cycle(); $cycle();
// Disputes take ten a turn, and there were two.
same('Rows ready behind 100 held ones are done within ten minutes', array_replace($seeded, ['open disputes' => 20]), array_combine(array_keys($queues), array_map(fn ($queue) => $queue[3](), $queues)));
