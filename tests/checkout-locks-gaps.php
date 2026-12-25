<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Checkout locks: the modeled properties index gaps, and what two customers opening Pay at once lock and insert.
// Loaded by tests/checkout-locks.php.
use App\Models\{Invoice, User};
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\{DB, Event};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Payer, PaymentRequest, RenewalState};

$transaction = 0;
Event::listen(TransactionBeginning::class, function () use (&$transaction) { if (DB::transactionLevel() === 1) ++$transaction; });
$GLOBALS['gapTrace'] = null;
$GLOBALS['gapIndex'] = [];
/** Position of a (key, model_id, model_type) entry among the index entries both transactions started from. */
function gapOf(array $entry): int
{
    $order = fn ($a, $b) => [$a[0], (int) $a[1], $a[2]] <=> [$b[0], (int) $b[1], $b[2]];
    return count(array_filter($GLOBALS['gapIndex'], fn ($row) => $order($row, $entry) < 0));
}
$GLOBALS['gapAudits'] = $GLOBALS['gapReceipts'] = [];
/** Number of entries of an index snapshot that sort before the entry, or with it when $inclusive. */
function gapCount(array $index, array $entry, bool $inclusive = false): int
{
    return count(array_filter($index, fn ($row) => ($row <=> $entry) < ($inclusive ? 1 : 0)));
}
DB::connection()->beforeExecuting(function ($sql, $bindings) use (&$transaction) {
    if (!is_array($GLOBALS['gapTrace']) || DB::transactionLevel() === 0) return;
    $trace = function ($kind, $gap, $label) use (&$transaction) { $GLOBALS['gapTrace'][] = [$transaction, $kind, $gap, $label]; };
    if (preg_match('/^select .* from "(properties|audits|ae_stripe_receipt_entries)" where (.*) \/\* for update \*\/$/', $sql, $where)
        && preg_match_all('/"([a-z_]+)" (=|like) \?/', $where[2], $columns, PREG_SET_ORDER)) {
        $values = [];
        foreach ($columns as $index => $column) $values[$column[1]] = [$column[2], $bindings[$index]];
        if ($where[1] === 'audits') {
            if (!isset($values['auditable_type'], $values['auditable_id'])) return;
            $entry = [$values['auditable_type'][1], (int) $values['auditable_id'][1]];
            $trace('lock', 'audits:' . gapCount($GLOBALS['gapAudits'], $entry, true), 'audit');
            return;
        }
        if ($where[1] === 'ae_stripe_receipt_entries') {
            if (!isset($values['payment_intent_id'])) return;
            $intent = $values['payment_intent_id'][1];
            if (isset($values['allocation_key'])) {
                $entry = [$intent, $values['allocation_key'][1]];
                if (!DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', $entry[0])->where('allocation_key', $entry[1])->exists()) {
                    $trace('lock', 'receipts:' . gapCount($GLOBALS['gapReceipts'], $entry), 'receipt');
                }
                return;
            }
            // A read of all rows of a payment locks each of its rows, the gaps before them and the gap after the last.
            $from = gapCount($GLOBALS['gapReceipts'], [$intent, '']);
            $to = count(array_filter($GLOBALS['gapReceipts'], fn ($row) => strcmp($row[0], $intent) <= 0));
            for ($gap = $from; $gap <= $to; ++$gap) $trace('lock', 'receipts:' . $gap, 'receipt');
            return;
        }
        if (!isset($values['key'], $values['model_id'], $values['model_type'])) return;
        if ($values['key'][0] === 'like') {
            $prefix = rtrim($values['key'][1], '%');
            $from = count(array_filter($GLOBALS['gapIndex'], fn ($row) => strcmp($row[0], $prefix) < 0));
            $to = count(array_filter($GLOBALS['gapIndex'], fn ($row) => strcmp($row[0], $prefix) < 0 || str_starts_with($row[0], $prefix)));
            for ($gap = $from; $gap <= $to; ++$gap) $trace('lock', $gap, $prefix . '%');
            return;
        }
        $entry = [$values['key'][1], $values['model_id'][1], $values['model_type'][1]];
        $found = DB::connection()->getPdo()->prepare('select count(*) from properties where key = ? and model_id = ? and model_type = ?');
        $found->execute($entry);
        if ((int) $found->fetchColumn() === 0) $trace('lock', gapOf($entry), $entry[0]);
        return;
    }
    if (!($write = nativeWrite($sql, $bindings)) || !str_starts_with($sql, 'insert')) return;
    [$table, $row] = $write;
    if ($table === 'properties') $trace('insert', gapOf([$row['key'], $row['model_id'], $row['model_type']]), $row['key']);
    if ($table === 'ae_stripe_attempts') $trace('insert', 'attempts', 'attempt:' . $row['invoice_id']); // No request reads this table with a lock.
    if ($table === 'ae_stripe_card_removals') $trace('insert', 'removals', 'removal:' . $row['user_id']);
    if ($table === 'ae_stripe_card_reservations') $trace('insert', 'reservations', 'reservation:' . $row['user_id']);
    if ($table === 'ae_stripe_card_saves') $trace('insert', 'saves', 'save:' . $row['user_id']);
    if ($table === 'ae_stripe_card_notices') $trace('insert', 'notices', 'notice:' . $row['user_id']); // Nor this one.
    if ($table === 'ae_stripe_auto_pay') $trace('insert', 'auto pay', 'ae_stripe_auto_pay_' . $row['user_id']); // Nor this one.
    if ($table === 'audits') $trace('insert', 'audits:' . gapCount($GLOBALS['gapAudits'], [$row['auditable_type'], (int) $row['auditable_id']], true), 'audit');
    if ($table === 'ae_stripe_receipt_entries') {
        $trace('insert', 'receipts:' . gapCount($GLOBALS['gapReceipts'], [$row['payment_intent_id'], $row['allocation_key']]), 'receipt');
    }
});
/** Gaps a request's transaction locked while missing a row and then inserted into, as gap => key. */
function lockedThenInserted(array $trace): array
{
    $held = $gaps = [];
    foreach ($trace as [$transaction, $kind, $gap, $key]) {
        if ($kind === 'lock') $held[$transaction][$gap] = true;
        elseif (isset($held[$transaction][$gap])) $gaps[$gap] = $key;
    }
    return $gaps;
}
/** Trace the properties gaps when Pay opens or reserves its command. */
$open = function ($gateway, Invoice $invoice, bool $reserve = false): array {
    auth()->login(User::findOrFail($invoice->user_id));
    $GLOBALS['gapTrace'] = [];
    try {
        $view = $reserve
            ? invoke($gateway, 'checkoutIntent', $invoice, new PaymentRequest(Payer::Form, acceptedAmount: 2000, acceptedCurrency: 'usd'))->intent
            : $gateway->pay($invoice, 20);
    } finally { $trace = $GLOBALS['gapTrace']; $GLOBALS['gapTrace'] = null; }
    return [$view, $trace];
};
$customer = function (int $id, ?string $stripeId): User {
    $user = User::forceCreate(['id' => $id, 'first_name' => 'Customer', 'last_name' => (string) $id, 'email' => "customer$id@example.test", 'password' => 'synthetic']);
    if ($stripeId) $user->properties()->create(['key' => 'stripe_id', 'value' => $stripeId]);
    return $user;
};
$invoiceFor = function (int $id, int $userId): Invoice {
    $invoice = nativeInvoice($id);
    $invoice->forceFill(['user_id' => $userId])->save();
    return $invoice->fresh();
};
// Stripe: PaymentIntents are keyed by idempotency key, as Stripe replays a repeated creation.
$intents = [];
$customers = 0;
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use (&$intents, &$customers) {
    if ($verb === 'get' && preg_match('#^/customers/(cus_[a-z0-9_]+)$#', $path, $id)) return ['id' => $id[1]];
    if ($verb === 'post' && $path === '/customers') return ['id' => 'cus_new_' . (++$customers) . '_' . $data['metadata']['user_id']];
    if ($verb === 'post' && $path === '/customer_sessions') return ['client_secret' => 'cuss_' . $data['customer']];
    if ($verb === 'get' && ($intent = current(array_filter($intents, fn ($intent) => $path === '/payment_intents/' . $intent->id)))) return $intent;
    if ($verb === 'post' && $path === '/payment_intents') {
        check(DB::transactionLevel() === 0, 'PaymentIntent creation runs outside the payment lock');
        return $intents[idempotencyKey($request)] ??= (object) ['id' => 'pi_lock_' . (count($intents) + 1), 'status' => 'requires_payment_method',
            'amount' => $data['amount'], 'amount_received' => 0, 'currency' => strtolower($data['currency']), 'customer' => $data['customer'],
            'confirmation_method' => 'automatic', 'payment_method_types' => $data['allowed_payment_method_types'], 'latest_charge' => null,
            'client_secret' => 'pi_lock_secret', 'metadata' => (object) $data['metadata']];
    }
    throw new RuntimeException('Unexpected checkout lock request: ' . $verb . ' ' . $path);
};

// Two customers submit Pay, each on an invoice with no stored attempt (demo invoice 239). Each reservation
// inserts the invoice's attempt row, outside the properties index.
$customer(8, 'cus_second');
$first = $invoiceFor(301, 7);
$second = $invoiceFor(302, 8);
$GLOBALS['gapIndex'] = DB::table('properties')->get(['key', 'model_id', 'model_type'])->map(fn ($row) => [$row->key, $row->model_id, $row->model_type])->all();
// Positive control for the trace: the native grammar renders the lock as a trailing comment, and a locking read of a
// missing property is recorded as a lock on its gap, while a locking read of an existing row is not. Two Stripe
// customer IDs are indexed; a key that sorts before both is missing (gap 0) and a third customer's stripe_id after both (gap 2).
check(count($GLOBALS['gapIndex']) === 2 && !array_diff(array_column($GLOBALS['gapIndex'], 0), ['stripe_id']), 'The control index holds only two Stripe customer IDs');
$GLOBALS['gapTrace'] = [];
$unsaved = new User;
$unsaved->id = 30;
DB::transaction(function () use ($unsaved) {
    User::findOrFail(8)->properties()->where('key', 'absent')->lockForUpdate()->first();
    User::findOrFail(8)->properties()->where('key', 'stripe_id')->lockForUpdate()->first();
    $unsaved->properties()->where('key', 'stripe_id')->lockForUpdate()->first();
});
check(array_map(fn ($event) => array_slice($event, 1), $GLOBALS['gapTrace']) === [['lock', 0, 'absent'], ['lock', 2, 'stripe_id']], 'The trace records a locking read of a missing property as a lock on its index gap, and none for an existing row');
$GLOBALS['gapTrace'] = null;
[$firstView, $firstTrace] = $open($gateway, $first, true);
[$secondView, $secondTrace] = $open($gateway, $second, true);
$inserted = fn ($trace, $key) => (bool) array_filter($trace, fn ($event) => $event[1] === 'insert' && $event[3] === $key);
check($inserted($firstTrace, 'attempt:301') && $inserted($secondTrace, 'attempt:302'), 'Each reservation inserts its attempt row');
check(!array_intersect_key(lockedThenInserted($firstTrace), lockedThenInserted($secondTrace)),
    'Two customers submitting Pay never both lock the same properties gap and insert into it, so neither deadlocks');
check($firstView->id !== $secondView->id
    && $firstView->customer === 'cus_owner' && $secondView->customer === 'cus_second',
    'Each customer reserves their own intent');

// Trace the money prefix through the invoice items.
User::findOrFail(7)->credits()->create(['currency_code' => 'USD', 'amount' => 1]);
$paymentLocks = []; $tracePaymentLocks = true;
DB::connection()->beforeExecuting(function ($sql) use (&$paymentLocks, &$tracePaymentLocks) {
    if ($tracePaymentLocks && preg_match('/^select .* from "(ae_stripe_locks|invoices|invoice_items|adjustment_notes|users|credits)" /', $sql, $table)) {
        $paymentLocks[] = [$table[1], str_ends_with($sql, '/* for update */')];
    }
});
try { invoke($gateway, 'withPaymentLock', $first, fn ($user, $current) => $current->id, null, true); }
finally { $tracePaymentLocks = false; }
check(array_values(array_filter($paymentLocks, fn ($read) => $read[1])) === [
    ['ae_stripe_locks', true], ['users', true], ['credits', true], ['invoices', true], ['invoice_items', true], ['adjustment_notes', true],
], 'Credit-return locks follow the shared money order');
User::findOrFail(7)->credits()->delete();

// Two first-time customers open Pay at once: each saves its new Stripe customer ID as stripe_id.
$customer(9, null);
$customer(10, null);
$third = $invoiceFor(303, 9);
$fourth = $invoiceFor(304, 10);
$GLOBALS['gapIndex'] = DB::table('properties')->get(['key', 'model_id', 'model_type'])->map(fn ($row) => [$row->key, $row->model_id, $row->model_type])->all();
[$thirdView, $thirdTrace] = $open($gateway, $third);
[$fourthView, $fourthTrace] = $open($gateway, $fourth);
check($inserted($thirdTrace, 'stripe_id') && $inserted($fourthTrace, 'stripe_id'), 'Each first-time customer inserts its stripe_id');
check(!array_intersect_key(lockedThenInserted($thirdTrace), lockedThenInserted($fourthTrace)),
    'Two first-time customers opening Pay never both lock the stripe_id gap and insert into it');
check($customers === 2 && User::find(9)->properties()->where('key', 'stripe_id')->value('value') === 'cus_new_1_9'
    && User::find(10)->properties()->where('key', 'stripe_id')->value('value') === 'cus_new_2_10',
    'Each first-time customer gets one Stripe customer and a working Pay page');

// Two page opens quote the same balance without creating an intent or a command.
$fifth = $invoiceFor(305, 7);
$created = count($intents);
[$inner] = $open($gateway, $fifth);
[$outer] = $open($gateway, $fifth);
check($inner->getData()['quote']->amount === $outer->getData()['quote']->amount && count($intents) === $created
    && checkoutCommand($fifth) === null, 'Two page opens leave the invoice ready for submit');
check(!array_filter($GLOBALS['stripeCalls'], fn ($call) => str_contains($call[1], '/confirm') || str_starts_with($call[1], '/charges')),
    'Opening Pay never confirms or charges');

/** [locked gap, inserted gap] pairs: a transaction locked a missing property's gap and later inserted a property. */
function gapWaits(array $trace): array
{
    $held = $pairs = [];
    foreach ($trace as [$transaction, $kind, $gap]) {
        if ($kind === 'lock') { $held[$transaction][$gap] = true; continue; }
        foreach (array_keys($held[$transaction] ?? []) as $locked) $pairs[$locked . ':' . $gap] = [$locked, $gap];
    }
    return $pairs;
}
/** Two requests at once deadlock when each inserts into a gap the other locked before its own insert. A request
 * with no gapWaits() pairs cannot be either side of such a cycle, whatever the other request does. */
function gapDeadlock(array $first, array $second): bool
{
    $other = gapWaits($second);
    foreach (gapWaits($first) as [$locked, $inserted]) if (isset($other[$inserted . ':' . $locked])) return true;
    return false;
}
/** Run a request with the properties gap trace on. */
function traced(callable $request): array
{
    $GLOBALS['gapTrace'] = [];
    try { $request(); } finally { $trace = $GLOBALS['gapTrace']; $GLOBALS['gapTrace'] = null; }
    return $trace;
}
$indexNow = function () {
    $GLOBALS['gapIndex'] = DB::table('properties')->get(['key', 'model_id', 'model_type'])->map(fn ($row) => [$row->key, $row->model_id, $row->model_type])->all();
    $GLOBALS['gapAudits'] = DB::table('audits')->get(['auditable_type', 'auditable_id'])->map(fn ($row) => [$row->auditable_type, (int) $row->auditable_id])->all();
    $GLOBALS['gapReceipts'] = DB::table('ae_stripe_receipt_entries')->get(['payment_intent_id', 'allocation_key'])->map(fn ($row) => [$row->payment_intent_id, $row->allocation_key])->all();
};
$insertedKey = fn ($trace, $prefix) => (bool) array_filter($trace, fn ($event) => $event[1] === 'insert' && str_starts_with($event[3], $prefix));
$customer(11, 'cus_11');
$customer(12, 'cus_12');
