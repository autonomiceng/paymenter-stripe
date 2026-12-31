<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Every queue the scheduled tasks empty, for the native suites that limit how long scheduled work can keep someone waiting.
// Each task runs as registered, on its own schedule; Stripe's replies are fixtures that move the clock.
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

nativeSharedCache();
$start = Carbon::parse('2026-11-10 12:01:00');
$old = $start->timestamp - 700; // Past recovery's cutoff for a lost answer.
$nativeGateway->settings()->create(['key' => 'ae_stripe_webhook_continuity', 'encrypted' => true, 'value' => json_encode(['account' => 'acct_fixture', 'mode' => 'live'])]);
$since = fn (string $kind) => $old - ($kind === 'held' ? 60 : 0);

$tasks = [];
foreach (app(Schedule::class)->events() as $event) if (str_starts_with($event->description ?? '', 'ae-stripe:')) $tasks[substr($event->description, 10)] = $event;
/** One minute of the real schedule: the seconds each due task took, by name. */
$minute = function () use ($tasks, $start): array {
    static $at;
    $at = $at ? $at->copy()->addMinute() : $start;
    $took = [];
    foreach ($tasks as $name => $task) {
        Carbon::setTestNow($at);
        if (!$task->isDue(app())) continue;
        $task->run(app());
        $took[$name] = $at->diffInSeconds(now());
    }
    return $took;
};

$insert = function (string $table, int $count, Closure $row): void {
    foreach (array_chunk(array_map($row, range(1, $count)), 50) as $rows) DB::table($table)->insert($rows);
};
/** Customers from $base up, each with a Stripe customer of the same number. */
$customers = function (int $count, int $base) use ($insert): void {
    $insert('users', $count, fn ($i) => ['id' => $base + $i, 'email' => 'c' . ($base + $i) . '@example.com', 'password' => 'synthetic']);
    $insert('properties', $count, fn ($i) => ['model_type' => App\Models\User::class, 'model_id' => $base + $i, 'key' => 'stripe_id', 'value' => 'cus_' . ($base + $i)]);
};
/** Invoices of the owner from $base up, paid by the named PaymentIntents if $paid. */
$bills = function (int $count, int $base, ?string $paid = null) use ($insert, $start, $nativeGateway): void {
    $insert('invoices', $count, fn ($i) => ['id' => $base + $i, 'user_id' => 7, 'currency_code' => 'USD', 'status' => $paid ? 'paid' : 'pending', 'due_at' => $start->copy()->addWeek()]);
    $insert('invoice_items', $count, fn ($i) => ['invoice_id' => $base + $i, 'price' => 20, 'quantity' => 1, 'description' => 'Fixture']);
    if ($paid) $insert('invoice_transactions', $count, fn ($i) => ['invoice_id' => $base + $i, 'gateway_id' => $nativeGateway->id, 'transaction_id' => 'pi_' . $paid . ($base + $i),
        'amount' => 20, 'status' => 'succeeded', 'is_credit_transaction' => false]);
};
// Each queue: the task that empties it, the turns it may take for 400 rows, how to add rows, and how many ready ones reached
// their end. A row that only left its queue doesn't count as done.
// $kind 'held' adds rows Stripe has no final answer for yet.
$queues = [
    'charges' => ['charge-attempts', 10, function (int $count, int $base, string $kind) use ($insert, $bills, $old, $since) {
        $bills($count, $base);
        $insert('ae_stripe_attempts', $count, fn ($i) => ['invoice_id' => $base + $i, 'user_id' => 7, 'intent_id' => 'pi_open' . $kind . ($base + $i), 'key' => 'checkout_' . ($base + $i),
            'state' => 'sent', 'step' => 1, 'sent_at' => $old, 'customer' => 'cus_owner', 'amount_minor' => 2000, 'created_at' => $since($kind), 'request' => '{"create":[],"confirm":[]}']);
    }, fn () => DB::table('invoice_transactions')->where('transaction_id', 'like', 'pi_openready%')->where('status', 'succeeded')->count()],
    'fees' => ['payment-fees', 10, function (int $count, int $base, string $kind) use ($insert, $bills, $old) {
        $bills($count, $base, 'fee' . $kind);
        $insert('ae_stripe_payment_fees', $count, fn ($i) => ['payment_intent_id' => 'pi_fee' . $kind . ($base + $i), 'created_at' => $kind === 'held' ? $old : $old - 60]);
    }, fn () => DB::table('invoice_transactions')->where('transaction_id', 'like', 'pi_feeready%')->where('fee', '>', 0)->count()],
    'returns' => ['receipt-returns', 30, function (int $count, int $base, string $kind) use ($insert, $bills, $old, $since, $gateway) {
        $bills($count, $base, 'back' . $kind);
        $gateway->withReceiptScope(7, function () use ($insert, $count, $base, $kind, $old, $since) {
            $insert('ae_stripe_receipts', $count, fn ($i) => ['intent_id' => 'pi_back' . $kind . ($base + $i), 'invoice_id' => $base + $i, 'user_id' => 7, 'customer' => 'cus_owner', 'currency_code' => 'USD', 'received_minor' => 2000]);
            $insert('ae_stripe_receipt_entries', $count, fn ($i) => ['payment_intent_id' => 'pi_back' . $kind . ($base + $i), 'kind' => 'allocation', 'allocation_key' => 'excess', 'amount_minor' => 500, 'state' => 'pending',
                'due_at' => $since($kind), 'updated_at' => $old]);
        });
    }, fn () => DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'like', 'pi_backready%')->where('state', 'refunded')->count()],
    'notices' => ['charge-attempts', 4, fn (int $count, int $base, string $kind) => $insert('ae_stripe_outbox', $count, fn ($i) => ['kind' => 'ae_stripe_auto_pay_on:customer', 'source' => $kind . ($base + $i),
        'recipient_id' => 7, 'payload' => $kind === 'held' ? '{' : json_encode(['user_id' => 7, 'title' => 'Fixture', 'body' => 'Fixture', 'url' => '/']), 'next_at' => $since($kind)]),
        fn () => DB::table('ae_stripe_outbox')->where('source', 'like', 'ready%')->where('state', 'sent')->count()],
    'saved card notices' => ['charge-attempts', 40, function (int $count, int $base) use ($insert, $customers, $bills, $old) {
        $customers($count, $base);
        $bills($count, $base);
        DB::table('invoices')->whereBetween('id', [$base + 1, $base + $count])->update(['user_id' => DB::raw('id')]);
        $insert('ae_stripe_card_notices', $count, fn ($i) => ['user_id' => $base + $i, 'token' => 'token' . ($base + $i), 'invoice_id' => $base + $i, 'intent_id' => 'pi_save' . ($base + $i), 'state' => 'pending', 'created_at' => $old]);
    }, fn () => DB::table('ae_stripe_card_notices')->where('state', 'ready')->count()],
    'replaced cards' => ['charge-attempts', 30, function (int $count, int $base) use ($insert, $customers, $nativeGateway) {
        $customers($count, $base);
        foreach (['old' => 0, 'new' => 50000] as $card => $offset) $insert('billing_agreements', $count, fn ($i) => ['id' => $base + $offset + $i, 'external_reference' => 'pm_' . $card . ($base + $i),
            'user_id' => $base + $i, 'gateway_id' => $nativeGateway->id, 'name' => 'Visa **** 4242', 'type' => 'visa', 'ulid' => (string) Str::ulid()]);
        $insert('ae_stripe_card_methods', $count, fn ($i) => ['user_id' => $base + $i, 'reference' => 'pm_old' . ($base + $i), 'gateway_id' => $nativeGateway->id, 'customer' => 'cus_' . ($base + $i),
            'version' => 'v', 'replaced_by' => $base + 50000 + $i]);
    }, fn () => DB::table('billing_agreements')->where('external_reference', 'like', 'pm_old%')->whereNotNull('deleted_at')->count()],
    'Auto Pay for new services' => ['auto-pay-inheritance', 1, function (int $count, int $base) use ($insert, $owner) {
        seedAutoPay($owner, nativeAgreement($base, 'pm_auto')->id);
        $service = array_diff_key(nativeService()->getAttributes(), ['id' => 0]);
        $insert('services', $count, fn ($i) => ['id' => $base + $i] + $service);
        $insert('ae_stripe_auto_pay_pending', $count, fn ($i) => ['service_id' => $base + $i, 'user_id' => 7, 'consent_generation' => 0]);
    }, fn () => DB::table('services')->where('id', '>', 10000)->whereNotNull('billing_agreement_id')->count()],
    // Nine were found earlier and still wait for their own check; the rest are found from Stripe's list.
    'open disputes' => ['receipt-returns', 40, function (int $count) use ($start, $nativeGateway, &$disputes) {
        $disputes = $count - 9;
        $nativeGateway->settings()->updateOrCreate(['key' => 'ae_stripe_dispute_scan'], ['encrypted' => true, 'value' => json_encode(['scope' => 'live:acct_fixture', 'since' => $start->timestamp,
            'after' => null, 'more' => true, 'waiting' => array_fill_keys(array_map(fn ($i) => 'du_' . (900000 + $i), range(1, 9)), true)])]);
    }, fn () => DB::table('ae_stripe_outbox')->where('kind', 'like', 'ae_stripe_other_dispute%')->distinct()->count('source')],
];
$disputes = 0;
$replyMs = 500;
$seeded = array_fill_keys(array_keys($queues), 0);
$seed = function (string $name, int $count, int $base, string $kind = 'ready') use (&$queues, &$seeded): void {
    $queues[$name][2]($count, $base, $kind);
    if ($kind === 'ready') $seeded[$name] += $count;
};
/** The ready rows of a queue that haven't reached their end. */
$left = function (string $name) use ($queues, &$seeded): int { return $seeded[$name] - $queues[$name][3](); };
$healthy = function ($verb, $path, $data) use (&$disputes, &$replyMs) {
    Carbon::setTestNow(now()->addMilliseconds($replyMs));
    $id = basename($path);
    $number = (int) preg_replace('/\D/', '', $id);
    if ($verb === 'post' && $path === '/refunds') return ['id' => 're_' . $data['payment_intent'], 'payment_intent' => $data['payment_intent'], 'amount' => $data['amount'], 'currency' => 'usd', 'metadata' => $data['metadata'],
        'created' => 1793400000, 'status' => str_contains($data['payment_intent'], 'held') ? 'pending' : 'succeeded'];
    if (str_ends_with($path, '/detach')) return ['id' => basename(dirname($path)), 'customer' => null];
    // A payment whose customer chose to save the card.
    if (str_starts_with($id, 'pi_save')) return ['id' => $id, 'status' => 'succeeded', 'amount' => 2000, 'amount_received' => 2000, 'currency' => 'usd', 'customer' => 'cus_' . $number, 'payment_method' => 'pm_save' . $number,
        'payment_method_options' => ['card' => ['setup_future_usage' => 'off_session']], 'metadata' => ['invoice_id' => (string) $number, 'ae_stripe_gateway' => '1', 'ae_stripe_consent' => '1', 'ae_stripe_consent_version' => 'off_session_v3']];
    return match (dirname($path)) {
        '/payment_intents' => ['id' => $id, 'status' => str_contains($id, 'held') ? 'processing' : 'succeeded', 'amount' => 2000, 'amount_received' => str_contains($id, 'held') ? 0 : 2000, 'currency' => 'usd', 'customer' => 'cus_owner',
            'metadata' => ['invoice_id' => (string) $number, 'ae_stripe_gateway' => '1'],
            'latest_charge' => ['customer' => 'cus_owner', 'id' => 'ch_' . $number, 'disputed' => false, 'payment_intent' => $id, 'currency' => 'usd', 'paid' => true,
                'amount_captured' => 2000, 'amount_refunded' => 0, 'refunded' => false, 'refunds' => ['data' => [], 'has_more' => false]] + (str_contains($id, 'held') ? [] : ['balance_transaction' => ['fee' => 88, 'currency' => 'usd']])],
        '/payment_methods' => ['customer' => 'cus_' . $number] + (array) nativeCard($id, 'fp_' . $id),
        '/disputes' => ['id' => $id, 'status' => 'needs_response', 'payment_intent' => null, 'amount' => 2000, 'currency' => 'usd', 'livemode' => true],
        '/' => match ($id) {
            'refunds' => ['data' => [], 'has_more' => false],
            'disputes' => ['data' => array_map(fn ($i) => ['id' => 'du_' . $i, 'status' => 'needs_response'], range($from = (int) substr($data['starting_after'] ?? 'du_0', 3) + 1, $to = min($disputes, $from + $data['limit'] - 1))),
                'has_more' => $to < $disputes],
        },
    };
};
/** Five minutes of the schedule, in which every task has a turn: the turns each took and its longest one in seconds. */
$cycle = function () use ($minute): array {
    $turns = $longest = [];
    for ($i = 0; $i < 5; ++$i) foreach ($minute() as $task => $seconds) {
        $turns[$task] = ($turns[$task] ?? 0) + 1;
        $longest[$task] = max($longest[$task] ?? 0.0, $seconds);
    }
    return [$turns, $longest];
};
/** A cycle while Stripe is down: the longest run of each task in seconds, where a lost reply takes five. */
$outage = function () use ($cycle, $healthy): array {
    $GLOBALS['stripeHandler'] = function () { Carbon::setTestNow(now()->addSeconds(5)); throw new ConnectionException('Timed out'); };
    [, $longest] = $cycle();
    $GLOBALS['stripeHandler'] = $healthy;
    return array_map(floatval(...), $longest);
};
