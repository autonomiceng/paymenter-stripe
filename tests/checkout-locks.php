<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: runs on tests/native-app.php (real Paymenter models, listeners and SQLite).
// Pay row locks across customers. SQLite has no row locks, so this models the MariaDB REPEATABLE READ rule on the
// properties unique index (key, model_id, model_type): a locking read that finds no row locks the gap before the next
// index entry, and an insert into a gap waits for every other transaction that locked it. Two transactions that each
// lock one gap and then insert into it wait on each other, which MariaDB reports as deadlock SQLSTATE 40001.
// A locking `like` read of a key prefix scans and locks every customer's keys in that range, with the gaps between them and the gap after the last. The same rule is modelled on two more indexes: audits (auditable_type, auditable_id), where a locking read always locks the gap after the invoice's records and a new record goes into it, and the receipt returns unique index (payment_intent_id, allocation_key). Their gaps are named "audits:N" and "receipts:N".
use App\Models\{Invoice, User};
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\{DB, Event};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\EntryKind;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Payer, PaymentRequest, RenewalState};

// Deferred retirement belongs to the attempt observed before the core transaction committed.
if (!getenv('PAY_OUTBOX_CASE') || getenv('PAY_OUTBOX_CASE') === 'cancel') (function () use ($gateway, $owner) {
    $invoice = nativeInvoice(9981);
    seedCheckoutCommand($invoice, ['key' => 'original', 'intent_id' => 'pi_original']);
    $replacement = ['key' => 'replacement', 'intent_id' => 'pi_replacement'];
    $calls = 0;
    $GLOBALS['stripeHandler'] = function ($verb, $path) use (&$calls) {
        ++$calls;
        return ['id' => 'pi_replacement', 'status' => str_ends_with($path, '/cancel') ? 'canceled' : 'requires_payment_method',
            'amount_received' => 0, 'customer' => 'cus_owner', 'currency' => 'usd'];
    };
    DB::transaction(function () use ($gateway, $invoice, $replacement) {
        DB::afterCommit(fn () => seedCheckoutCommand($invoice, $replacement));
        check(!$gateway->cancelInvoicePayments($invoice), 'Core transaction defers provider retirement');
    });
    check(array_intersect_key(checkoutCommand($invoice), $replacement) === $replacement && $calls === 0,
        'Deferred retirement preserves a replacement payment form without provider cancellation');
    DB::table('ae_stripe_attempts')->where('invoice_id', $invoice->id)->delete();
})();

// A second Pay can retire the command while the owner reads its intent, but not after the owner claims the Confirm.
if (!getenv('PAY_OUTBOX_CASE') || getenv('PAY_OUTBOX_CASE') === 'caller') foreach (['reserved', 'sending'] as $phase) (function () use ($gateway, $owner, $phase) {
    Illuminate\Support\Facades\Route::get('/fixture/payment-return', fn () => null)->name('extensions.gateways.ae-stripe.payment-return');
    Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
    $invoice = nativeInvoice($phase === 'reserved' ? 9982 : 9984);
    $first = nativeAgreement(9981, 'pm_first'); $second = nativeAgreement(9982, 'pm_second');
    $intent = (object) ['id' => 'pi_overlap', 'status' => 'requires_payment_method', 'amount' => 2000,
        'amount_received' => 0, 'currency' => 'usd', 'customer' => 'cus_owner', 'confirmation_method' => 'manual', 'payment_method' => 'pm_first', 'metadata' => (object) ['invoice_id' => $invoice->id]];
    seedCheckoutCommand($invoice, ['key' => 'overlap', 'intent_id' => $intent->id, 'agreement_id' => $first->id,
        'amount_minor' => 2000, 'card' => 'pm_first']);
    $params = ['payment_method' => $first->external_reference, 'return_url' => '/return', 'use_stripe_sdk' => 'true'];
    $posts = []; $reservationBlocked = $confirmationBlocked = $paramsBlocked = false; $during = $claim = null;
    $interleaved = false;
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($gateway, $invoice, $intent, $first, $second, $params, $phase, &$posts, &$reservationBlocked, &$confirmationBlocked, &$paramsBlocked, &$during, &$claim, &$interleaved) {
        if (!$interleaved && ($phase === 'reserved' && $verb === 'get' && $path === '/payment_intents/' . $intent->id
            || $phase === 'sending' && str_ends_with($path, '/confirm'))) {
            $interleaved = true;
            $claim = checkoutClaim($invoice);
            check(checkoutCommand($invoice)['state'] === ['reserved' => 'prepared', 'sending' => 'sent'][$phase], 'The competing caller enters during the requested confirmation phase');
            try {
                invoke($gateway, 'checkoutIntent', $invoice, new PaymentRequest(Payer::SavedCard, 'cus_owner', $second->id));
            } catch (Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) { $reservationBlocked = true; }
            try {
                invoke($gateway, 'confirmAttempt', $invoice, $intent->id,
                    ['payment_method' => $second->external_reference, 'return_url' => '/return', 'use_stripe_sdk' => 'true'], null, 2000, 'usd');
            } catch (App\Exceptions\DisplayException $e) { $confirmationBlocked = $e instanceof Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException; }
            try {
                invoke($gateway, 'confirmAttempt', $invoice, $intent->id, array_replace($params, ['return_url' => '/changed-return']), 'overlap', 2000, 'usd');
            } catch (Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) { $paramsBlocked = true; }
            $during = checkoutCommand($invoice) + ['claim' => checkoutClaim($invoice)];
            check($reservationBlocked === ($phase === 'sending') && $confirmationBlocked && $paramsBlocked && $during['claim'] === $claim,
                'A competing caller preserves the original confirmation while ' . $phase);
        }
        if ($verb === 'get' && str_starts_with($path, '/payment_methods/')) return nativeCard(basename($path));
        if ($verb === 'get') return $intent;
        $posts[] = [$path, $data];
        return (object) array_replace((array) $intent, $path === '/payment_intents' ? ['id' => 'pi_second', 'status' => 'requires_payment_method']
            : ['status' => str_ends_with($path, '/confirm') ? 'requires_action' : 'canceled']);
    };
    try { $result = invoke($gateway, 'confirmAttempt', $invoice, $intent->id, $params, 'overlap', 2000, 'usd')->intent; }
    catch (Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) { $result = null; }
    $stored = checkoutCommand($invoice);
    DB::table('ae_stripe_attempts')->where('invoice_id', $invoice->id)->delete(); $first->forceDelete(); $second->forceDelete();
    if ($phase === 'reserved') return check($result === null && $stored['intent_id'] === 'pi_second' && array_column($posts, 0) === ['/payment_intents/pi_overlap/cancel', '/payment_intents'],
        'A second Pay that wins verified retirement during the first read starts its own intent; the old intent gets no Confirm');
    check($reservationBlocked && $confirmationBlocked && $paramsBlocked && count($posts) === 1 && $during['agreement_id'] === $first->id
        && $during['claim'] === $claim,
        'Overlapping Pay cannot send or replace the first instruction while ' . $phase);
    check($result->status === 'requires_action' && $stored['agreement_id'] === $first->id
        && $stored['request']['confirm']['payment_method'] === $first->external_reference && !payments(),
        'Authentication recovery stays bound to the card that was actually confirmed');
})();

// An interrupted provider read claims nothing; the owner's next call claims the command's one send.
if (!getenv('PAY_OUTBOX_CASE') || getenv('PAY_OUTBOX_CASE') === 'caller') (function () use ($gateway, $owner) {
    $invoice = nativeInvoice(9983);
    $agreement = nativeAgreement(9983, 'pm_reserved');
    $intent = (object) ['id' => 'pi_reserved', 'status' => 'requires_payment_method', 'amount' => 2000,
        'amount_received' => 0, 'currency' => 'usd', 'customer' => 'cus_owner', 'confirmation_method' => 'manual', 'payment_method' => 'pm_reserved'];
    $params = ['payment_method' => $agreement->external_reference, 'return_url' => '/return', 'use_stripe_sdk' => 'true'];
    seedCheckoutCommand($invoice, ['key' => 'reserved', 'intent_id' => $intent->id, 'agreement_id' => $agreement->id,
        'amount_minor' => 2000, 'card' => 'pm_reserved']);
    $claim = null; $failRead = true; $keys = [];
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($intent, $invoice, &$claim, &$failRead, &$keys) {
        if ($failRead) {
            $failRead = false;
            $claim = checkoutClaim($invoice);
            throw new Illuminate\Http\Client\ConnectionException('Provider read interrupted');
        }
        if ($verb === 'get') return str_starts_with($path, '/payment_methods/') ? nativeCard(basename($path)) : $intent;
        $keys[] = idempotencyKey($request);
        return (object) array_replace((array) $intent, ['status' => str_ends_with($path, '/confirm') ? 'requires_action' : 'requires_payment_method']);
    };
    try { invoke($gateway, 'confirmAttempt', $invoice, $intent->id, $params, 'reserved', 2000, 'usd'); }
    catch (Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) {}
    check($claim === null && checkoutClaim($invoice) === null && !$keys, 'An interrupted read claims nothing and sends no payment');
    $result = invoke($gateway, 'confirmAttempt', $invoice, $intent->id, $params, 'reserved', 2000, 'usd')->intent;
    check($result->status === 'requires_action' && $keys === ['reserved_c'] && checkoutClaim($invoice)['key'] === 'reserved_c',
        'The owner then claims the one send under the command key');
    DB::table('ae_stripe_attempts')->where('invoice_id', $invoice->id)->delete(); $agreement->forceDelete();
})();
if (getenv('PAY_OUTBOX_CASE')) return;
$GLOBALS['stripeCalls'] = [];

// The mutex must belong to the row's owner; gateway and unrelated customers do not qualify.
$guardInvoice = nativeInvoice(9991);
foreach (['gateway', 'user:8', 'user:7'] as $scope) {
    Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks::transaction($scope, function () use ($scope, $guardInvoice) {
        $read = fn () => DB::table('ae_stripe_payment_reviews')->where('intent_id', 'fixture')->where('invoice_id', $guardInvoice->id)->first();
        $write = fn () => DB::table('ae_stripe_receipts')->where('invoice_id', -1)->update(['user_id' => 7]);
        if ($scope !== 'user:7') {
            rejects($read, 'Review guard needs the owner lock');
            rejects($write, 'Return write needs owner lock');
        } else { $read(); $write(); check(true, 'The matching owner scope permits review reads and return writes'); }
    });
}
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
// Two payments from the wrong Stripe customer settle at once: each records a staff review alert for its invoice.
$GLOBALS['stripeHandler'] = fn ($verb, $path) => throw new RuntimeException('Unexpected review request: ' . $verb . ' ' . $path);
$review = fn (int $invoiceId, int $userId) => (object) ['id' => 'pi_review_' . $invoiceId, 'status' => 'succeeded', 'amount' => 2000,
    'amount_received' => 2000, 'currency' => 'usd', 'customer' => 'cus_wrong', 'metadata' => (object) ['invoice_id' => (string) $invoiceFor($invoiceId, $userId)->id, 'ae_stripe_gateway' => '1']];
$firstReview = $review(311, 11);
$secondReview = $review(312, 12);
$indexNow();
$firstTrace = traced(fn () => invoke($gateway, 'recordIntentPayment', $firstReview, 'succeeded', false));
$secondTrace = traced(fn () => invoke($gateway, 'recordIntentPayment', $secondReview, 'succeeded', false));
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two mismatched payments settling at once never deadlock on their review alerts');
check(App\Models\Audit::where('event', 'ae_stripe_payment_review')->whereIn('auditable_id', [311, 312])->count() === 2
    && DB::table('ae_stripe_payment_reviews')->whereIn('invoice_id', [311, 312])->count() === 2
    && !App\Models\InvoiceTransaction::whereIn('invoice_id', [311, 312])->exists(), 'Each mismatched payment gets one staff review and no payment');
// Two customers return from paying with "save card" at once: each reserves its saved card notice.
$GLOBALS['stripeHandler'] = function ($verb, $path) {
    if ($verb === 'get' && preg_match('#^/payment_methods/(pm_notice_[0-9]+)$#', $path, $id)) return ['id' => $id[1], 'type' => 'sepa_debit'];
    throw new RuntimeException('Unexpected notice request: ' . $verb . ' ' . $path);
};
$notice = fn (int $invoiceId, int $userId) => (object) ['id' => 'pi_notice_' . $invoiceId, 'status' => 'succeeded', 'customer' => 'cus_' . $userId,
    'payment_method' => 'pm_notice_' . $invoiceId, 'created' => time(), 'metadata' => (object) ['invoice_id' => (string) $invoiceFor($invoiceId, $userId)->id,
        'ae_stripe_gateway' => '1', 'ae_stripe_consent' => '1', 'ae_stripe_consent_version' => 'off_session_v3']];
$firstNotice = $notice(313, 11);
$secondNotice = $notice(314, 12);
$indexNow();
// A SEPA method is not saved, so each notice is discarded after its reservation.
$firstTrace = traced(function () use ($gateway, $firstNotice) { auth()->login(User::findOrFail(11)); invoke($gateway, 'saveConsentedMethod', $firstNotice, null); });
$secondTrace = traced(function () use ($gateway, $secondNotice) { auth()->login(User::findOrFail(12)); invoke($gateway, 'saveConsentedMethod', $secondNotice, null); });
check($insertedKey($firstTrace, 'notice:') && $insertedKey($secondTrace, 'notice:'), 'Each return reserves its saved card notice');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two customers reserving saved card notices at once never deadlock');
// Two customers remove a saved card at once: each records its removal journal before detaching.
$removing = $methods = [];
foreach ([11, 12] as $userId) {
    $removing[$userId] = nativeAgreement(500 + $userId, 'pm_remove_' . $userId, ['user_id' => $userId]);
    $methods['pm_remove_' . $userId] = (object) ['id' => 'pm_remove_' . $userId, 'customer' => 'cus_' . $userId, 'type' => 'card',
        'card' => (object) ['fingerprint' => 'fp_remove_' . $userId, 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 5, 'exp_year' => 2030]];
}
$GLOBALS['stripeHandler'] = nativeMethodHandler($methods);
$indexNow();
$firstTrace = traced(fn () => check(invoke($gateway, 'removeSavedMethodCopies', $removing[11]) === true, 'The first removal finishes'));
$secondTrace = traced(fn () => check(invoke($gateway, 'removeSavedMethodCopies', $removing[12]) === true, 'The second removal finishes'));
check($insertedKey($firstTrace, 'removal:11') && $insertedKey($secondTrace, 'removal:12'), 'Each removal inserts its journal');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two customers removing a saved card at once never deadlock on the removal journal');
// Card cleanup reserves a duplicate for a customer with no Auto Pay card. The reservation insert
// must hold no missing-row gap lock, which the Auto Pay card check would otherwise take.
foreach (['pm_keep_11' => 611, 'pm_dup_11' => 612] as $reference => $id) {
    nativeAgreement($id, $reference, ['user_id' => 11]);
    $methods[$reference] = (object) ['id' => $reference, 'customer' => 'cus_11', 'type' => 'card', 'allow_redisplay' => 'unspecified',
        'card' => (object) ['fingerprint' => 'fp_dup_11', 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 5, 'exp_year' => 2030]];
}
$indexNow();
$cleanupTrace = traced(fn () => invoke($gateway, 'cleanupCard', App\Models\BillingAgreement::findOrFail(612), $nativeGateway, true, fn () => null));
check($insertedKey($cleanupTrace, 'reservation:11') && App\Models\BillingAgreement::find(612) === null, 'Cleanup reserves and removes the duplicate card');
check(!gapWaits($cleanupTrace), 'The duplicate card reservation takes no missing-row gap lock before inserting');
// Two customers turn Auto Pay on at once, each with a renewal retry waiting on an open invoice. Stopping the retries
// must not lock the range of every customer's renewal schedules.
foreach ([11 => 341, 12 => 342] as $userId => $invoiceId) {
    nativeAgreement(700 + $userId, 'pm_auto_' . $userId, ['user_id' => $userId]);
    $invoiceFor($invoiceId, $userId);
    seedRenewalSchedule((object) ['id' => $invoiceId, 'user' => User::findOrFail($userId)], ['state' => RenewalState::Waiting]);
}
$enable = fn (int $userId) => traced(fn () => DB::transaction(function () use ($gateway, $userId) {
    invoke($gateway, 'enableAutoPay', User::where('id', $userId)->lockForUpdate()->firstOrFail(), 700 + $userId);
}));
$indexNow();
$firstTrace = $enable(11);
$secondTrace = $enable(12);
check($insertedKey($firstTrace, 'ae_stripe_auto_pay_') && $insertedKey($secondTrace, 'ae_stripe_auto_pay_'), 'Each customer stores its Auto Pay choice');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two customers turning Auto Pay on at once never deadlock on their waiting renewals');
foreach ([11 => 341, 12 => 342] as $userId => $invoiceId) {
    check((renewalSchedule((object) ['id' => $invoiceId])['state'] ?? null) === RenewalState::Stopped,
        'Turning Auto Pay on stops the customer\'s waiting renewal retry');
}

// Two first-time customers save a card at once: each numbers its first saved card.
$customer(13, 'cus_13');
$customer(14, 'cus_14');
foreach ([13, 14] as $userId) {
    $methods['pm_save_' . $userId] = (object) ['id' => 'pm_save_' . $userId, 'customer' => 'cus_' . $userId, 'type' => 'card', 'allow_redisplay' => 'unspecified',
        'card' => (object) ['fingerprint' => 'fp_save_' . $userId, 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 5, 'exp_year' => 2030]];
}
$GLOBALS['stripeHandler'] = nativeMethodHandler($methods);
$save = fn (int $userId) => traced(function () use ($gateway, $methods, $userId) {
    auth()->login(User::findOrFail($userId));
    invoke($gateway, 'persistSavedMethod', User::findOrFail($userId), $methods['pm_save_' . $userId], []);
});
$indexNow();
$firstTrace = $save(13);
$secondTrace = $save(14);
check($insertedKey($firstTrace, 'save:13') && $insertedKey($secondTrace, 'save:14')
    && App\Models\BillingAgreement::where('external_reference', 'pm_save_13')->where('user_id', 13)->exists()
    && App\Models\BillingAgreement::where('external_reference', 'pm_save_14')->where('user_id', 14)->exists(), 'Each first-time customer stores its save receipt and card');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two first-time customers saving a card at once never deadlock on their save receipts');
// Two held payments on neighbouring invoices go to staff review at once. Neither invoice has audit rows (core audits
// nothing from the console, as for renewal invoices), so both review records go into one audits index gap.
foreach ([11 => 351, 12 => 352] as $userId => $invoiceId) {
    $invoiceFor($invoiceId, $userId);
    seedCheckoutCommand((object) ['id' => $invoiceId, 'user' => User::findOrFail($userId)], [
        'key' => 'held_' . $invoiceId, 'state' => 'hold', 'reason' => 'Stripe cannot find this payment.']);
}
$indexNow();
$firstTrace = traced(fn () => invoke($gateway, 'sendAttemptReview', Invoice::findOrFail(351)));
$secondTrace = traced(fn () => invoke($gateway, 'sendAttemptReview', Invoice::findOrFail(352)));
check(App\Models\Audit::where('event', 'ae_stripe_attempt_review')->whereIn('auditable_id', [351, 352])->count() === 2, 'Each held payment gets one staff review record');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two held payments going to staff review at once never deadlock on their review records');
invoke($gateway, 'sendAttemptReview', Invoice::findOrFail(351));
check(App\Models\Audit::where('event', 'ae_stripe_attempt_review')->where('auditable_id', 351)->count() === 1, 'A repeated review check records nothing more');
// Two customers overpay neighbouring invoices at once: each settlement reserves its excess as a receipt return. Both
// payments sort into one receipt returns index gap.
$nativeGateway->update(['enabled' => false]); // Returns are sent after commit; this case covers only the reservation.
$overpaid = fn (int $invoiceId, int $userId) => (object) ['id' => 'pi_over_' . $invoiceId, 'status' => 'succeeded', 'amount' => 2500,
    'amount_received' => 2500, 'currency' => 'usd', 'customer' => 'cus_' . $userId, 'latest_charge' => null,
    'metadata' => (object) ['invoice_id' => (string) $invoiceFor($invoiceId, $userId)->id, 'ae_stripe_gateway' => '1']];
$firstPayment = $overpaid(361, 11);
$secondPayment = $overpaid(362, 12);
$indexNow();
$firstTrace = traced(fn () => invoke($gateway, 'recordIntentPayment', $firstPayment, 'succeeded', false));
$secondTrace = traced(fn () => invoke($gateway, 'recordIntentPayment', $secondPayment, 'succeeded', false));
$nativeGateway->update(['enabled' => true]);
$returns = tableRows('ae_stripe_receipt_entries', ['payment_intent_id', 'allocation_key']);
check(($returns['pi_over_361:excess']['amount_minor'] ?? null) == 500 && ($returns['pi_over_362:excess']['amount_minor'] ?? null) == 500
    && (moneyRows()['payments']['361:pi_over_361'] ?? 0) === 1 && (moneyRows()['payments']['362:pi_over_362'] ?? 0) === 1, 'Each overpayment is recorded once and its excess reserved for return');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two overpayments settling at once never deadlock on their receipt returns');
// Stripe reports a dispute on two customers' neighbouring payments at once. Each event checks for a staff resolution,
// then records the dispute beside the receipt and a staff record on the invoice. Both payments sort into one receipt
// returns gap and both invoices into one audits gap.
$disputed = [];
foreach ([11 => 391, 12 => 392] as $userId => $invoiceId) {
    $disputed[$invoiceId] = (object) ['id' => 'pi_rev' . $invoiceId, 'status' => 'succeeded', 'amount' => 2000, 'amount_received' => 2000,
        'currency' => 'usd', 'customer' => 'cus_' . $userId, 'latest_charge' => null, 'metadata' => (object) ['invoice_id' => (string) $invoiceFor($invoiceId, $userId)->id, 'ae_stripe_gateway' => '1']];
    invoke($gateway, 'recordIntentPayment', $disputed[$invoiceId], 'succeeded', false);
}
$GLOBALS['stripeHandler'] = function ($verb, $path) use ($disputed) {
    if ($verb === 'get' && preg_match('#^/payment_intents/pi_rev([0-9]+)$#', $path, $id)) return $disputed[$id[1]];
    if ($verb === 'get' && preg_match('#^/disputes/dp_rev_([0-9]+)$#', $path, $id)) return ['id' => 'dp_rev_' . $id[1], 'payment_intent' => 'pi_rev' . $id[1],
        'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response', 'created' => time()];
    throw new RuntimeException('Unexpected dispute request: ' . $verb . ' ' . $path);
};
$indexNow();
$dispute = fn (int $invoiceId) => traced(fn () => invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 'dp_rev_' . $invoiceId, 'payment_intent' => 'pi_rev' . $invoiceId], EntryKind::Dispute));
$firstTrace = $dispute(391);
$secondTrace = $dispute(392);
$returns = tableRows('ae_stripe_receipt_entries', ['payment_intent_id', 'allocation_key']);
check(($returns['pi_rev391:stripe:dispute:dp_rev_391']['state'] ?? null) === 'open' && ($returns['pi_rev392:stripe:dispute:dp_rev_392']['state'] ?? null) === 'open'
    && App\Models\Audit::where('event', 'ae_stripe_receipt_reversal')->whereIn('auditable_id', [391, 392])->count() === 2, 'Each dispute is recorded once beside its receipt, with one staff record');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two disputes reported at once never deadlock on their receipt rows or staff records');
// Pay chosen as a deadlock victim runs again from the locked balance check, so the customer gets a working page.
$victims = 0;
$loseWrites = function (string $table) use (&$victims) {
    beforeWrite($table, function ($values, $sql) use (&$victims) {
        if ($victims <= 0 || !str_starts_with($sql, 'insert')) return;
        --$victims;
        throw new Illuminate\Database\QueryException('mysql', $sql, [],
            new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
    });
};
$loseWrites('ae_stripe_attempts');
$created = 0;
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use (&$created) {
    if ($verb === 'get' && $path === '/customers/cus_11') return ['id' => 'cus_11'];
    if ($verb === 'post' && $path === '/customer_sessions') return ['client_secret' => 'cuss_11'];
    if ($verb === 'post' && $path === '/payment_intents') {
        ++$created;
        return ['id' => 'pi_victim_371', 'status' => 'requires_payment_method', 'amount' => $data['amount'], 'amount_received' => 0,
            'currency' => strtolower($data['currency']), 'customer' => $data['customer'], 'confirmation_method' => 'automatic',
            'payment_method_types' => $data['allowed_payment_method_types'], 'latest_charge' => null, 'client_secret' => 'pi_victim_secret',
            'metadata' => (object) $data['metadata']];
    }
    throw new RuntimeException('Unexpected Pay request: ' . $verb . ' ' . $path);
};
$victims = 1;
try {
    try { [$view] = $open($gateway, $invoiceFor(371, 11), true); } catch (Throwable $e) { $view = get_class($e) . ': ' . $e->getMessage(); }
} finally {
    beforeWrite('ae_stripe_attempts', null);
}
$attempt = checkoutCommand((object) ['id' => 371, 'user' => User::find(11)]);
check(is_object($view) && $victims === 0 && $view->id === 'pi_victim_371' && $created === 1
    && ($attempt['intent_id'] ?? null) === 'pi_victim_371',
    'A Pay chosen as a deadlock victim runs again and reserves one intent: ' . (is_string($view) ? $view : ''));
// A deadlock while recording a declined renewal never resends its Confirm; the decline is recorded in new transactions.
$invoice = nativeInvoice(381, 20, 'USD');
$due = now()->addDays(7)->format('Y-m-d');
$invoice->update(['due_at' => $due]);
$agreement = nativeAgreement(381, 'pm_renewal381');
$service = nativeService([$invoice]);
$service->update(['billing_agreement_id' => $agreement->id, 'expires_at' => $due]);
$intent = (object) ['id' => 'pi_renewal381', 'status' => 'requires_payment_method', 'amount' => 2000, 'amount_received' => 0, 'currency' => 'usd',
    'customer' => 'cus_owner', 'confirmation_method' => 'manual', 'payment_method_types' => ['card'], 'latest_charge' => 'ch_previous381',
    'metadata' => (object) ['invoice_id' => '381', 'ae_stripe_gateway' => '1'], 'payment_method' => 'pm_renewal381'];
$params = ['payment_method' => 'pm_renewal381', 'off_session' => 'true'];
seedCheckoutCommand($invoice, ['key' => 'checkout_renewal381', 'intent_id' => $intent->id,
    'agreement_id' => $agreement->id, 'amount_minor' => 2000, 'card' => 'pm_renewal381']);
$schedule = ['state' => RenewalState::Active, 'agreement_id' => $agreement->id, 'cutoff' => $due, 'retries' => 0, 'due_at' => null,
    'authority' => ['services' => [(int) $service->id], 'generation' => 0]];
seedRenewalSchedule($invoice, $schedule);
$claimed = checkoutCommand($invoice);
$earlierRefusal = function () use ($gateway, $invoice) {
    $row = $gateway->withReceiptScope((int) $invoice->user_id, fn () => App\Helpers\ExtensionHelper::addFailedPayment($invoice, 'AeStripe', 20, null, 'pi_previous381')); // The previous intent's refusal.
    DB::table('ae_stripe_transaction_methods')->insert(['invoice_transaction_id' => $row->id,
        'label' => 'Visa ending in 1111', 'failure_reason' => 'This card has expired.']);
    return $row->id;
};
$earlierId = $earlierRefusal();
$posts = [];
$GLOBALS['stripeHandler'] = function ($verb, $path) use (&$intent, &$posts) {
    if ($verb === 'get' && preg_match('~^/payment_intents/pi_bank(\d+)$~', $path, $match)) {
        return ['id' => basename($path), 'status' => 'requires_action', 'amount' => 2000, 'amount_received' => 0,
            'currency' => 'usd', 'customer' => 'cus_owner', 'metadata' => ['invoice_id' => $match[1], 'ae_stripe_gateway' => '1']];
    }
    if ($verb === 'get' && $path === '/payment_intents/pi_renewal381') return $intent;
    if ($verb === 'get' && $path === '/payment_methods/pm_renewal381') return nativeCard('pm_renewal381');
    if ($verb === 'get' && $path === '/charges/ch_declined381') return ['id' => 'ch_declined381', 'payment_intent' => $intent->id, 'status' => 'failed'];
    if ($verb !== 'post' || !str_starts_with($path, '/payment_intents/pi_renewal381')) throw new RuntimeException('Unexpected renewal request: ' . $verb . ' ' . $path);
    $posts[] = $path;
    if ($path === '/payment_intents/pi_renewal381') return $intent;
    $intent->last_payment_error = (object) ['code' => 'card_declined', 'decline_code' => 'insufficient_funds'];
    $intent->latest_charge = 'ch_declined381'; // Stripe keeps the declined charge on the intent.
    throw new StripeFixtureError(402, ['error' => ['code' => 'card_declined', 'decline_code' => 'insufficient_funds']]);
};
$victims = 1;
$loseWrites('invoice_transactions');
// Core tells the customer about a failed payment; discovery misses its listener under this fixture's linked app folder.
(new Database\Seeders\EmailTemplateSeeder)->run();
Event::listen(App\Events\InvoiceTransaction\Created::class, App\Listeners\SendMailListener::class);
// A host builds the failed payment mail once the payment commits, in its own transaction.
[$atMail, $told] = [[], count(notices())];
Event::listen(App\Events\InvoiceTransaction\Created::class, function ($event) use ($gateway, &$atMail) {
    $payment = $event->invoiceTransaction;
    if ($payment->transaction_id === 'pi_renewal381') DB::afterCommit(function () use ($gateway, $payment, &$atMail) {
        $atMail[] = DB::transaction(fn () => $gateway->autoPayRetryAt(Invoice::find($payment->invoice_id)));
    });
});
try {
    try { invoke($gateway, 'confirmAttempt', $invoice, $intent->id, $params, 'checkout_renewal381', 2000, 'usd'); $declined = 'not declined'; }
    catch (Throwable $e) { $declined = get_class($e) . ': ' . $e->getMessage(); }
} finally {
    beforeWrite('invoice_transactions', null);
}
$stored = checkoutCommand($invoice);
check($victims === 0 && $posts === ['/payment_intents/pi_renewal381/confirm']
    && str_ends_with($declined, 'PaymentDeclinedException: Insufficient funds. Try a different card, or contact your bank.')
    && App\Models\InvoiceTransaction::where('invoice_id', 381)->where('status', 'failed')->count() === 2 && !isset($stored['step'])
    && App\Models\InvoiceTransaction::find($earlierId)->transaction_id === 'pi_previous381'
    && DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $earlierId)->value('label') === 'Visa ending in 1111',
    'A deadlock recording a declined renewal sends one confirmation and keeps both refusals and the earlier method label: '
        . json_encode(['posts' => $posts, 'result' => $declined]));
same('The failed payment mail reads the next try once, after a rolled back decline too', [now()->addDays(2)->format('Y-m-d')], array_map(fn ($at) => date('Y-m-d', $at), $atMail));
same('One declined charge gives the customer one notice, about its invoice', [route('invoices.show', $invoice)], array_column(array_slice(notices(), $told), 'url'));
App\Models\NotificationTemplate::query()->delete();
// Native transaction rollback must preserve the earlier refusal until recovery commits both rows.
// Run the same fixture for automatic renewal and an ordinary customer saved-card payment.
foreach ([true, false] as $automatic) {
    App\Models\InvoiceTransaction::where('invoice_id', 381)->delete();
    DB::table('ae_stripe_attempts')->delete();
    DB::table('ae_stripe_renewals')->delete();
    if ($automatic) seedRenewalSchedule($invoice, $schedule);
    seedCheckoutCommand($invoice, ['by_customer' => !$automatic] + $claimed);
    [$intent->latest_charge, $posts, $victims] = ['ch_previous381', [], 3];
    $earlierId = $earlierRefusal();
    unset($intent->last_payment_error);
    $loseWrites('invoice_transactions');
    try {
        try { invoke($gateway, 'confirmAttempt', $invoice, $intent->id, $params, 'checkout_renewal381', 2000, 'usd'); $declined = 'not declined'; }
        catch (Throwable $e) { $declined = get_class($e) . ': ' . $e->getMessage(); }
    } finally {
        beforeWrite('invoice_transactions', null);
    }
    $stored = checkoutCommand($invoice);
    check($victims === 0 && DB::transactionLevel() === 0 && $declined === 'Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException: '
        . 'We are checking this payment automatically. Refresh the invoice for its status.'
        && checkoutClaim($invoice)['key'] === 'checkout_renewal381_c'
        && (!$automatic || renewalSchedule($invoice)['state'] === RenewalState::Active) && App\Models\InvoiceTransaction::where('invoice_id', 381)->count() === 1,
        'A decline whose every recording is a deadlock victim keeps its claimed confirmation and records nothing alone: '
            . json_encode(['result' => $declined, 'attempt' => $stored]));
    if ($automatic) {
        $writes = 0;
        $countWrite = function () use (&$writes) { ++$writes; };
        beforeWrite('ae_stripe_attempts', $countWrite);
        beforeWrite('ae_stripe_renewals', $countWrite);
        beforeWrite('invoice_transactions', $countWrite);
        try { $pending = $gateway->charge($invoice->fresh(), 20, $agreement); }
        finally {
            beforeWrite('ae_stripe_attempts', null);
            beforeWrite('ae_stripe_renewals', null);
            beforeWrite('invoice_transactions', null);
        }
        check($pending === true && count($posts) === 1 && $writes === 0 && checkoutCommand($invoice) === $stored
            && App\Models\InvoiceTransaction::where('invoice_id', 381)->count() === 1,
            'Competing console dispatch returns pending without writing Stripe or recording a local payment');
    }
    // The interrupted customer send must be recovered in one scan even behind a full batch of bank checks.
    if (!$automatic) {
        for ($id = 12000; $id < 12100; ++$id) {
            seedCheckoutCommand(nativeInvoice($id), ['state' => 'action', 'intent_id' => 'pi_bank' . $id,
                'amount_minor' => 2000, 'step' => 1, 'sent_at' => time() - 600, 'created_at' => time() - 600]);
        }
    }
    try { $next = $gateway->retryChargeAttempts(); } catch (Throwable $e) { $next = get_class($e) . ': ' . $e->getMessage(); }
    $stored = checkoutCommand($invoice);
    check(count($posts) === 1 && !isset($stored['step']) && (!$automatic || renewalSchedule($invoice)['state'] === RenewalState::Waiting)
        && App\Models\InvoiceTransaction::where('invoice_id', 381)->where('status', 'failed')->count() === 2
        && App\Models\InvoiceTransaction::find($earlierId)->transaction_id === 'pi_previous381'
        && DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $earlierId)->value('label') === 'Visa ending in 1111',
        ($automatic ? 'The renewal worker' : 'Ordinary saved-card recovery') . ' records that decline once and never confirms it again: ' . json_encode(['posts' => $posts, 'result' => $next]));
}
// A key that can read but not charge refuses the Confirm, while the read after it still works. The renewal waits for the key.
seedRenewalSchedule($invoice, $schedule);
seedCheckoutCommand($invoice, $claimed);
$next = nativeInvoice(382, 20, 'USD');
seedCheckoutCommand($next, ['key' => 'checkout_next382', 'intent_id' => 'pi_next382', 'agreement_id' => $agreement->id, 'amount_minor' => 2000, 'card' => 'pm_renewal381', 'created_at' => time() + 60]);
unset($intent->last_payment_error);
$told = count(notices()); $normal = $GLOBALS['stripeHandler']; $calls = [];
$GLOBALS['stripeHandler'] = function ($verb, $path, ...$rest) use ($normal, &$calls) {
    $calls[] = $path;
    return $verb === 'post' ? throw new StripeFixtureError(403) : $normal($verb, $path, ...$rest);
};
$gateway->retryChargeAttempts();
same('A refused key at Confirm keeps the debit and its renewal, tells the customer nothing and stops the run',
    ['checkout_renewal381', RenewalState::Active, 0, '/payment_intents/pi_renewal381/confirm', false],
    [checkoutCommand($invoice)['key'] ?? null, renewalSchedule($invoice)['state'] ?? null, count(array_filter(array_slice(notices(), $told), fn ($notice) => $notice['user_id'] == $invoice->user_id)), end($calls),
        in_array('/payment_intents/pi_next382', $calls, true)]);
DB::table('ae_stripe_attempts')->delete(); DB::table('ae_stripe_renewals')->delete();
// A Pay that is a deadlock victim on every attempt is rolled back and asks the customer to try again.
$created = 0;
$GLOBALS['stripeHandler'] = function ($verb, $path) use (&$created) {
    if ($verb === 'get' && $path === '/customers/cus_11') return ['id' => 'cus_11'];
    if ($verb === 'post' && $path === '/customer_sessions') return ['client_secret' => 'cuss_11'];
    if ($verb === 'post' && $path === '/payment_intents') ++$created;
    throw new RuntimeException('Unexpected Pay request: ' . $verb . ' ' . $path);
};
$victims = 3;
$loseWrites('ae_stripe_attempts');
try {
    try { $open($gateway, $invoiceFor(372, 11), true); $view = 'no error'; } catch (Throwable $e) { $view = $e; }
} finally {
    beforeWrite('ae_stripe_attempts', null);
}
check($victims === 0 && $view instanceof Illuminate\Database\QueryException && $created === 0
    && DB::transactionLevel() === 0 && checkoutCommand((object) ['id' => 372, 'user' => User::find(11)]) === null,
    'A reservation that loses every attempt to a deadlock writes no intent or command');

// Expired customer claims: remote success is recovered, failed creation can be retried, and stale readers cannot bind.
if (getenv('AE_STRIPE_BLOCKER_CASE') !== 'staff') (function () use ($gateway, $customer) {
    $failures = [];
    foreach (['lost', 'failed', 'incomplete', 'ambiguous', 'replaced'] as $case) {
        try {
            $owner = $customer(100 + array_search($case, ['lost', 'failed', 'incomplete', 'ambiguous', 'replaced']), null);
            $claim = ['key' => 'customer_expired_' . $case, 'previous' => null, 'created' => time() - 25 * 3600,
                'payload' => ['email' => $owner->email, 'name' => $owner->name, 'metadata' => ['user_id' => $owner->id]]];
            $claim['payload']['metadata']['ae_stripe_customer_claim'] = $claim['key'];
            seedCustomerClaim($owner, $claim);
            $posts = $pages = 0;
            $GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($owner, $claim, $case, &$posts, &$pages) {
                check(DB::transactionLevel() === 0, 'Customer recovery HTTP holds no database locks');
                if ($verb === 'get' && $path === '/customers') {
                    ++$pages;
                    if ($pages === 1) return ['data' => [['id' => 'cus_unrelated', 'metadata' => ['user_id' => 999]]], 'has_more' => true];
                    check(($data['starting_after'] ?? null) === 'cus_unrelated', 'Customer recovery reads beyond an unrelated first page');
                    if ($case === 'incomplete') throw new RuntimeException('Customer list unavailable');
                    if ($case === 'replaced') DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->update(['key' => 'customer_new_owner']);
                    $matches = $case === 'failed' ? [] : [['id' => 'cus_recovered', 'metadata' => $claim['payload']['metadata']]];
                    if ($case === 'ambiguous') $matches[] = ['id' => 'cus_duplicate', 'metadata' => $claim['payload']['metadata']];
                    return ['data' => $matches, 'has_more' => false];
                }
                if ($verb === 'post' && $path === '/customers') {
                    ++$posts;
                    check($case === 'failed' && $data['metadata']['ae_stripe_customer_claim'] !== $claim['key'], 'Only fully listed absent claims get a new creation marker');
                    return ['id' => 'cus_replacement'];
                }
                throw new RuntimeException('Unexpected customer recovery HTTP');
            };
            try { $result = invoke($gateway, 'createOrGetStripeCustomer', $owner, false); $error = null; }
            catch (Throwable $e) { $error = $e; }
            if (in_array($case, ['incomplete', 'ambiguous', 'replaced'], true)) {
                check($error !== null && $pages === 2 && !$posts && !$owner->properties()->where('key', 'stripe_id')->exists()
                    && DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->exists(), 'Incomplete, ambiguous or superseded recovery cannot replace or bind a claim: ' . $case);
            } else {
                check($error === null && $pages === 2 && $posts === ($case === 'failed' ? 1 : 0)
                    && $owner->properties()->where('key', 'stripe_id')->value('value') === $result->id
                    && !DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->exists(), 'Expired customer claim recovers without blocking or duplicate creation: ' . $case);
            }
        } catch (Throwable $e) { $failures[] = $case . ': ' . $e->getMessage(); }
    }
    check(!$failures, implode('; ', $failures));
    // A profile Stripe refuses drops the claim, so the corrected profile is sent on the next try.
    $owner = $customer(120, null);
    $owner->properties()->createMany([['key' => 'country', 'value' => 'United States'], ['key' => 'phone', 'value' => 'refused']]);
    $sent = [];
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data) use (&$sent) {
        $sent[] = [$data['address']['country'] ?? null, $data['phone'] ?? null];
        if (count($sent) === 1) throw new StripeFixtureError(400, ['error' => ['type' => 'invalid_request_error', 'param' => 'phone']]);
        return ['id' => 'cus_corrected'];
    };
    try { invoke($gateway, 'createOrGetStripeCustomer', $owner, true); $refusal = null; } catch (Throwable $e) { $refusal = $e; }
    $dropped = !DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->exists();
    $owner->properties()->where('key', 'phone')->update(['value' => '+1 555 0100']);
    $result = invoke($gateway, 'createOrGetStripeCustomer', $owner, true);
    check($refusal instanceof App\Exceptions\DisplayException && $dropped && $sent === [['US', 'refused'], ['US', '+1 555 0100']] && $result->id === 'cus_corrected'
        && $owner->properties()->where('key', 'stripe_id')->value('value') === 'cus_corrected', 'A refused customer profile drops its claim, the corrected profile is sent next and a country name goes out as its code: ' . json_encode($sent));
})();

// Staff creation and delivery must both preserve invoice permissions, including an empty authorized audience.
if (getenv('AE_STRIPE_BLOCKER_CASE') !== 'customer') (function () use ($gateway) {
    $staff = User::findOrFail(7);
    $permissions = ['admin.invoices.viewAny', 'admin.invoices.view', 'admin.invoices.update'];
    $role = App\Models\Role::create(['name' => 'Privacy fixture', 'permissions' => $permissions]);
    foreach (App\Models\User::whereNotNull('role_id')->get() as $candidate) $candidate->update(['role_id' => null]);
    $staff->update(['role_id' => $role->id]);
    $notice = ['title' => 'Private staff review', 'body' => 'Private invoice', 'url' => '/admin/invoices'];
    $audit = invoke($gateway, 'withPaymentLock', Invoice::findOrFail(372), fn () => App\Models\Audit::create([
        'event' => 'ae_stripe_attempt_review', 'auditable_type' => Invoice::class,
        'auditable_id' => 372, 'old_values' => [], 'new_values' => ['attempt_key' => 'customer_privacy']]));
    $role->update(['permissions' => []]);
    DB::transaction(fn () => invoke($gateway, 'queuePaymentNotices', ['kind' => 'ae_stripe_attempt_review', 'source' => 'customer_privacy'],
        invoke($gateway, 'staffPaymentNotices', 'invoice', $notice)));
    $creationSafe = !DB::table('ae_stripe_outbox')->where('source', 'customer_privacy')->exists()
        && App\Models\Audit::find($audit->id);
    $role->update(['permissions' => $permissions]);
    $queued = invoke($gateway, 'staffPaymentNotices', 'invoice', $notice);
    check(count($queued) === 1, 'An authorized recipient can be queued');
    DB::transaction(fn () => invoke($gateway, 'storePaymentNotices', ['kind' => 'ae_stripe_attempt_review', 'source' => 'revoked_privacy'], $queued));
    $role->update(['permissions' => []]);
    $row = DB::table('ae_stripe_outbox')->where('source', 'revoked_privacy')->first();
    invoke($gateway, 'deliverPaymentNotices', $row->id);
    $deliverySafe = DB::table('ae_stripe_outbox')->where('id', $row->id)->value('state') === 'skipped'
        && !App\Models\Notification::where('title', $notice['title'])->exists();
    check($creationSafe && $deliverySafe, 'Private staff notice creation authorized: ' . (int) $creationSafe . '; delivery after revocation authorized: ' . (int) $deliverySafe);
})();
