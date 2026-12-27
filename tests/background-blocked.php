<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: today's 40 customers behind a full batch of rows Stripe has no final answer for, once an outage
// ends.
require __DIR__ . '/Support/background-queues.php';

$insert('ae_stripe_attempts', 101, fn ($i) => ['invoice_id' => $i, 'user_id' => 7, 'key' => 'k' . $i, 'state' => 'sent', 'request' => '{}', 'created_at' => $i, 'tried_at' => $i < 101 ? 200 : 150]);
$insert('ae_stripe_renewals', 1, fn () => ['invoice_id' => 500, 'user_id' => 7, 'state' => 'active', 'cutoff' => $start, 'agreement_id' => 1, 'authority' => '{}', 'tried_at' => 100]);
same('Charge recovery starts with the longest untried, also past the first hundred', [500, 101, 1], array_slice(Paymenter\Extensions\Gateways\AeStripe\Payments\Attempt::due(100), 0, 3));
DB::table('ae_stripe_attempts')->delete();
DB::table('ae_stripe_renewals')->delete();
$rotating = array_flip(['charges', 'fees', 'returns', 'notices']);
foreach (array_keys($queues) as $n => $name) {
    if (isset($rotating[$name])) $seed($name, 100, 10000 + 1000 * $n, 'held');
    $seed($name, 40, 10500 + 1000 * $n);
}
$outage();
for ($i = 0; $i < 4; ++$i) $cycle();
same('Within twenty minutes only refunds behind 100 held ones still wait', ['returns' => 40], array_filter(array_combine(array_keys($queues), array_map($left, array_keys($queues)))));
for ($i = 0; $i < 4; ++$i) $cycle();
same('Within forty minutes none do', 0, $left('returns'));
