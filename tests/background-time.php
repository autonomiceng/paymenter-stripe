<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: with 400 rows in every queue, ten times today's customers, each step clears its backlog in the turns it is allowed,
// stops at its first lost reply and leaves the other scheduled tasks their time.
require __DIR__ . '/Support/background-queues.php';

same('Every scheduled task has a queue here', [], array_values(array_diff(array_keys($tasks), array_column($queues, 0))));
// One turn sets up Auto Pay for every new service, so more of them would show nothing new.
foreach (array_keys($queues) as $n => $name) $seed($name, $queues[$name][1] === 1 ? 40 : 400, 10000 + 1000 * $n);
same('With every queue waiting, an outage costs each step one lost reply', ['auto-pay-inheritance' => 0.0, 'payment-fees' => 5.0, 'charge-attempts' => 15.0, 'receipt-returns' => 10.0], $outage());
$waiting = array_combine(array_keys($queues), array_map($left, array_keys($queues)));
$GLOBALS['stripeCalls'] = [];
[$turns, $longest] = $cycle();
foreach ($queues as $name => [$task, $allowed]) {
    $taken = $turns[$task] ?? 0;
    check($taken && $left($name) <= max(0, $waiting[$name] - $seeded[$name] * $taken / $allowed), "A turn does its share of $name, to finish in $allowed: {$left($name)} of {$waiting[$name]} left after $taken");
}
// Twenty seconds a step, and the row it was on.
check($longest['payment-fees'] <= 20.5 && $longest['charge-attempts'] <= 63 && $longest['receipt-returns'] <= 42, 'Each step keeps to its time: ' . json_encode($longest));
$sent = array_column(array_column(array_filter($GLOBALS['stripeCalls'], fn ($call) => $call[0] === 'post' && $call[1] === '/refunds'), 2), 'payment_intent');
same('No refund is sent twice', array_values(array_unique($sent)), $sent);
$replyMs = 4900;
[, $longest] = $cycle();
check(array_sum($longest) < 300, 'A Stripe that takes 4.9 seconds a reply still leaves every step its next turn: ' . json_encode($longest));
// Four earlier cases take the whole 20 seconds, so the list of older ones waits for the next run.
$nativeGateway->settings()->where('key', 'ae_stripe_dispute_scan')->first()->update(['value' => json_encode(['scope' => 'live:acct_fixture', 'since' => $start->timestamp,
    'after' => null, 'more' => true, 'waiting' => array_fill_keys(['du_910001', 'du_910002', 'du_910003', 'du_910004'], true)])]);
$replyMs = 5000;
$GLOBALS['stripeCalls'] = [];
$cycle();
$asked = array_filter(array_column($GLOBALS['stripeCalls'], 1), fn ($path) => str_starts_with($path, '/disputes'));
same('The dispute check asks Stripe for no list once its time is up', [4, false], [count($asked), in_array('/disputes', $asked, true)]);
