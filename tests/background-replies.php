<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: which errors from Stripe end a scheduled run, which end only the step that asked, and which are about one row.
// tests/transport.php sorts every reply Stripe can give into these three.
require __DIR__ . '/Support/background-queues.php';

// A new saved-card payment whose Create still waits for its answer.
$queues['charges'][2] = function (int $count, int $base) use ($insert, $bills, $start) {
    static $card;
    $card ??= nativeAgreement(9000, 'pm_owner')->id;
    $bills($count, $base);
    $insert('ae_stripe_attempts', $count, fn ($i) => ['invoice_id' => $base + $i, 'user_id' => 7, 'agreement_id' => $card, 'key' => 'checkout_' . ($base + $i), 'state' => 'prepared', 'customer' => 'cus_owner',
        'amount_minor' => 2000, 'created_at' => $start->timestamp - 60, 'request' => json_encode(['create' => ['amount' => 2000, 'description' => (string) ($base + $i)], 'confirm' => []])]);
};
// Each task's steps in order, with the call that asks Stripe about one row.
$steps = [
    'charge-attempts' => ['charges' => 'post /payment_intents', 'saved card notices' => 'get /payment_intents/pi_save', 'replaced cards' => 'post /payment_methods/pm_old'],
    'receipt-returns' => ['returns' => 'post /refunds', 'open disputes' => 'get /disputes/du_'],
    'payment-fees' => ['fees' => 'get /payment_intents/pi_fee'],
];
$down = ['error' => ['type' => 'api_error']];
$replies = [
    'A server error ends the run' => [fn () => new StripeFixtureError(500, $down), false, false],
    'A rate limit ends its own step' => [fn () => new StripeFixtureError(429, ['error' => ['type' => 'invalid_request_error', 'code' => 'rate_limit']]), false, true],
    'A stored server error ends nothing' => [fn () => new StripeFixtureError(500, $down, ['Idempotent-Replayed' => 'true']), true, true],
    'A busy object ends nothing' => [fn () => new StripeFixtureError(429, ['error' => ['type' => 'invalid_request_error', 'code' => 'lock_timeout']]), true, true],
];
$base = 10000;
foreach ($replies as $label => [$error, $next, $later]) foreach ($steps as $task => $calls) foreach (array_keys($calls) as $n => $name) {
    foreach (['ae_stripe_attempts', 'ae_stripe_card_notices', 'ae_stripe_card_methods', 'ae_stripe_payment_fees', 'ae_stripe_receipt_entries', 'ae_stripe_outbox'] as $table) DB::table($table)->delete();
    $rest = array_slice($calls, $n + 1);
    foreach ([$name, ...array_keys($rest)] as $queue) $seed($queue, $queue === 'open disputes' ? 11 : 2, $base += 100);
    $asked = [];
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($calls, $name, $error, $healthy, &$asked) {
        foreach ($calls as $queue => $call) if (str_starts_with("$verb $path", $call)) {
            $asked[$queue][json_encode([$path, $data])] = true;
            if ($queue === $name && count($asked[$queue]) === 1) throw $error();
            if ($queue === 'charges') throw new StripeFixtureError(402, ['error' => ['type' => 'card_error', 'code' => 'card_declined']]);
        }
        return $healthy($verb, $path, $data);
    };
    Illuminate\Support\Carbon::setTestNow($start);
    $tasks[$task]->run(app());
    same("$label: $name", [$next ? 2 : 1, array_fill_keys(array_keys($rest), $later)], [min(2, count($asked[$name] ?? [])), array_map(fn ($queue) => isset($asked[$queue]), array_combine(array_keys($rest), array_keys($rest)))]);
}
