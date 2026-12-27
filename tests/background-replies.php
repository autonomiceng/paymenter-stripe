<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: one row Stripe fails every time stops only its own step, and the next run reaches the rows behind it.
require __DIR__ . '/Support/background-queues.php';

// A new saved-card payment whose Create still waits for its answer.
$queues['charges'][2] = function (int $count, int $base) use ($insert, $bills, $start) {
    static $card;
    $card ??= nativeAgreement(9000, 'pm_owner')->id;
    $bills($count, $base);
    $insert('ae_stripe_attempts', $count, fn ($i) => ['invoice_id' => $base + $i, 'user_id' => 7, 'agreement_id' => $card, 'key' => 'checkout_' . ($base + $i), 'state' => 'prepared', 'customer' => 'cus_owner',
        'amount_minor' => 2000, 'created_at' => $start->timestamp - 60, 'request' => json_encode(['create' => ['amount' => 2000, 'description' => (string) ($base + $i)], 'confirm' => []])]);
};
// Each task's steps, with the call that asks Stripe about one row.
$steps = [
    'charge-attempts' => ['charges' => 'post /payment_intents', 'saved card notices' => 'get /payment_intents/pi_save', 'replaced cards' => 'post /payment_methods/pm_old'],
    'receipt-returns' => ['returns' => 'post /refunds', 'open disputes' => 'get /disputes/du_'],
    'payment-fees' => ['fees' => 'get /payment_intents/pi_fee'],
];
$base = 10000;
foreach ($steps as $task => $calls) foreach (array_keys($calls) as $name) {
    foreach (['ae_stripe_attempts', 'ae_stripe_card_notices', 'ae_stripe_card_methods', 'ae_stripe_payment_fees', 'ae_stripe_receipt_entries', 'ae_stripe_outbox'] as $table) DB::table($table)->delete();
    foreach (array_keys($calls) as $queue) $seed($queue, $queue === 'open disputes' ? 11 : 2, $base += 100);
    $asked = [];
    $failing = null;
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($calls, $name, $healthy, &$asked, &$failing) {
        foreach ($calls as $queue => $call) if (str_starts_with("$verb $path", $call)) {
            $asked[$queue][$row = json_encode([$path, $data])] = true;
            if ($queue === $name && $row === $failing ??= $row) throw new StripeFixtureError(500);
            if ($queue === 'charges') throw new StripeFixtureError(402, ['error' => ['type' => 'card_error', 'code' => 'card_declined']]);
        }
        return $healthy($verb, $path, $data);
    };
    Illuminate\Support\Carbon::setTestNow($start);
    $tasks[$task]->run(app());
    same("Only $name stop at a row Stripe fails", [array_keys($calls), 1], [array_values(array_intersect(array_keys($calls), array_keys($asked))), count($asked[$name])]);
    $asked = [];
    Illuminate\Support\Carbon::setTestNow($start->copy()->addMinutes(5));
    $tasks[$task]->run(app());
    check(array_diff(array_keys($asked[$name]), [$failing]) !== [], "The next run reaches the $name behind that row");
}
