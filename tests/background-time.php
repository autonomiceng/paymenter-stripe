<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: with 400 rows in every queue, ten times today's customers, each scheduled task clears its backlog in the turns
// it is allowed and gives up at once while Stripe is down.
require __DIR__ . '/Support/background-queues.php';

same('Every scheduled task has a queue here', [], array_values(array_diff(array_keys($tasks), array_column($queues, 0))));
// Where one turn takes every row, more of them would show nothing new.
foreach (array_keys($queues) as $n => $name) $seed($name, $queues[$name][1] === 1 ? 40 : 400, 10000 + 1000 * $n);
same('With every queue waiting, a task gives up at its first lost reply', ['auto-pay-inheritance' => 0.0, 'payment-fees' => 5.0, 'charge-attempts' => 5.0, 'receipt-returns' => 5.0], $outage());
$waiting = array_combine(array_keys($queues), array_map($left, array_keys($queues)));
$GLOBALS['stripeCalls'] = [];
[$turns, $longest] = $cycle();
foreach ($queues as $name => [$task, $allowed]) {
    $taken = $turns[$task] ?? 0;
    check($taken && $left($name) <= max(0, $waiting[$name] - $seeded[$name] * $taken / $allowed), "A turn does its share of $name, to finish in $allowed: {$left($name)} of {$waiting[$name]} left after $taken");
}
check($longest['payment-fees'] <= 20.5, 'A fee backlog leaves the rest of the minute to other tasks');
$sent = array_column(array_column(array_filter($GLOBALS['stripeCalls'], fn ($call) => $call[0] === 'post' && $call[1] === '/refunds'), 2), 'payment_intent');
same('No refund is sent twice', [100, $sent], [count($sent), array_values(array_unique($sent))]);
