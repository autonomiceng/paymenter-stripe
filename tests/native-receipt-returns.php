<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Real Laravel query builder, migration, native models/helper/observers; disposable SQLite only.
$release = getenv('PAYMENTER_TEST_APP');
if (!$release || !is_file($release . '/vendor/autoload.php') || file_exists($release . '/.env')) throw new RuntimeException('Use a pristine PAYMENTER_TEST_APP with vendor and no .env');
require $release . '/vendor/autoload.php';
require __DIR__ . '/../extension/AeStripe/AeStripe.php';
require_once __DIR__ . '/Support/invoke.php';

use App\Events\InvoiceTransaction\{Created, Updated};
use App\Helpers\ExtensionHelper;
use App\Listeners\InvoiceSettlementListener;
use App\Models\{Credit, Invoice, InvoiceTransaction};
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\{DB, Facade, Schema};
use Paymenter\Extensions\Gateways\AeStripe\{AeStripe, ReceiptPresence};

$container = new Container; Container::setInstance($container);
$container->instance('app', $container);
$container->instance('config', new Repository(['audit' => ['enabled' => false]]));
$events = new Dispatcher($container); $container->instance('events', $events);
$capsule = new Manager($container);
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$capsule->setEventDispatcher($events); $capsule->bootEloquent();
$container->instance('db', $capsule->getDatabaseManager());
$container->bind('db.schema', fn () => $capsule->getConnection()->getSchemaBuilder());
$capsule->getConnection()->setTransactionManager(new DatabaseTransactionsManager);
Facade::setFacadeApplication($container);
$historyInvoice = new Invoice;
$historyInvoice->forceFill(['id' => 54, 'user_id' => 1, 'currency_code' => 'USD']); $historyInvoice->exists = true;
Schema::create('users', fn ($t) => $t->id());
Schema::create('currencies', fn ($t) => $t->string('code', 3)->primary());
DB::table('currencies')->insert([['code' => 'USD'], ['code' => 'JPY']]);
Schema::create('invoices', function ($t) { $t->id(); $t->foreignId('user_id')->constrained()->cascadeOnDelete(); $t->string('currency_code'); $t->string('status'); $t->timestamps(); });
DB::table('users')->insert([['id' => 1], ['id' => 2]]);
foreach ([1, 2, 3, 54, 55, 60] as $id) DB::table('invoices')->insert(['id' => $id, 'user_id' => 1, 'currency_code' => 'USD', 'status' => 'cancelled']);
Schema::create('extensions', function ($t) { $t->id(); $t->string('extension'); $t->string('type'); $t->softDeletes(); });
Schema::create('properties', function ($t) { $t->id(); $t->string('key'); $t->string('model_type'); $t->unsignedBigInteger('model_id'); $t->text('value')->nullable(); $t->timestamps(); });
Schema::create('invoice_transactions', function ($t) { $t->id(); $t->unsignedBigInteger('invoice_id'); $t->unsignedBigInteger('gateway_id')->nullable(); $t->string('transaction_id'); $t->decimal('amount', 12, 2); $t->decimal('refunded_amount', 12, 2)->default(0); $t->decimal('fee', 12, 2)->nullable(); $t->string('status'); $t->boolean('is_credit_transaction'); $t->timestamps(); });
(require __DIR__ . '/../extension/AeStripe/database/migrations/2026_12_11_000001_create_ae_stripe_tables.php')->up();
$count = 0;
function verifyReturn(bool $ok, string $message): void { global $count; if (!$ok) throw new RuntimeException($message); ++$count; }
$gateway = new AeStripe([]);
verifyReturn(!ReceiptPresence::settlementGuardActive(), 'An autoloadable owner is not a booted settlement guard');
$read = fn (...$args) => invoke($gateway, 'readReceipt', ...$args); $write = fn (...$args) => invoke($gateway, 'writeReceipt', ...$args);
$user = (object) ['id' => 1];
$receipt = ['user_id' => 1, 'invoice_id' => 1, 'payment_intent_id' => 'pi_storage', 'customer' => 'cus_fixture', 'currency' => 'usd', 'currency_code' => 'USD',
    'received_minor' => 20000, 'closed_invoice' => false, 'allocations' => []];
DB::table('ae_stripe_receipts')->insert(['intent_id' => 'pi_storage'] + array_diff_key($receipt, ['payment_intent_id' => true, 'currency' => true, 'allocations' => true]));
verifyReturn(!ReceiptPresence::settlementGuardActive(), 'Retained receipts do not prove that the settlement guard was booted');
// No configured gateway or native payment row: the retained receipt is still present.
$connection = DB::connection();
$readPdo = $connection->getReadPdo();
$connection->setReadPdo(new PDO('sqlite::memory:'));
try {
    verifyReturn(ReceiptPresence::hasForInvoice((new Invoice)->forceFill(['id' => 1])), 'An orphan receipt is present on the writer');
    verifyReturn(!ReceiptPresence::hasForInvoice($historyInvoice), 'An unrelated invoice has no receipt on the writer');
} finally {
    $connection->setReadPdo($readPdo);
}

for ($n = 0; $n < 167; ++$n) {
    $key = str_pad('domains:' . $n . ':', 180, 'x');
    $receipt['allocations'][$key] = ['amount_minor' => 100, 'key' => 'ae-return-' . hash('sha256', $key), 'sent_at' => time(),
        'state' => 'reserved', 'refund_id' => null, 'provider_created_at' => 1793400000];
    DB::transaction(fn () => $write($user, 'pi_storage', $receipt, $key));
}
foreach ($receipt['allocations'] as $key => &$a) {
    $a['state'] = 'refunded'; $a['refund_id'] = 're_' . hash('sha256', $key);
    DB::transaction(fn () => $write($user, 'pi_storage', $receipt, $key));
}
unset($a);
$stored = DB::transaction(fn () => $read($user, 'pi_storage'));
verifyReturn(count($stored['allocations']) === 167 && array_sum(array_column($stored['allocations'], 'amount_minor')) === 16700, 'Independent SQL rows retain every completed allocation past the old aggregate TEXT limit');
verifyReturn(count(array_unique(array_column($stored['allocations'], 'provider_created_at'))) === 1
    && current($stored['allocations'])['provider_created_at'] === 1793400000, 'Allocation provider dates survive later state writes unchanged');
verifyReturn(DB::table('ae_stripe_receipt_entries')->whereNotNull('due_at')->count() === 0, 'Completion leaves the due queue');
$sample = (array) DB::table('ae_stripe_receipt_entries')->first();
try { DB::table('ae_stripe_receipt_entries')->insert($sample); throw new RuntimeException('Duplicate allocation accepted'); }
catch (Illuminate\Database\QueryException) { verifyReturn(true, 'Receipt/allocation unique constraint refuses duplicate storage'); }
verifyReturn((bool) array_filter(Schema::getIndexes('ae_stripe_receipt_entries'), fn ($index) => $index['columns'] === ['due_at']), 'Due work uses a due-time index');

// Native settlement does not reopen cancelled invoices.
Schema::create('invoice_items', function ($t) { $t->id(); $t->unsignedBigInteger('invoice_id'); $t->decimal('price', 12, 2); $t->unsignedInteger('quantity'); });
Schema::create('adjustment_notes', function ($t) { $t->id(); $t->unsignedBigInteger('invoice_id'); $t->string('type'); $t->decimal('amount', 12, 2); $t->string('status'); });
DB::table('extensions')->insert(['id' => 1, 'extension' => 'AeStripe', 'type' => 'gateway']);
foreach ([1, 2, 3] as $id) {
    DB::table('invoice_items')->insert(['invoice_id' => $id, 'price' => 10, 'quantity' => 1]);
}
$activation = new class { public $calls = 0; public function handle(Invoice $invoice): void { ++$this->calls; } };
$container->instance(App\Services\Invoice\ProcessPaidInvoiceService::class, $activation);
$listener = new InvoiceSettlementListener;
$events->listen(Created::class, fn ($event) => $listener->handle($event));
$events->listen(Updated::class, fn ($event) => $listener->handle($event));
ExtensionHelper::addPayment(Invoice::findOrFail(1), 'AeStripe', 20, null, 'pi_control');
verifyReturn(Invoice::findOrFail(1)->status === 'cancelled' && $activation->calls === 0, 'Native settlement leaves a cancelled invoice closed');
DB::table('invoice_transactions')->where('invoice_id', 1)->delete();
$receipt['received_minor'] = 2000;
$receipt['closed_invoice'] = true;
DB::table('invoice_items')->whereIn('invoice_id', [2, 3])->update(['price' => 0]);
$create = function ($id, $intent, $closed) use (&$receipt) {
    $receipt['invoice_id'] = $id; $receipt['payment_intent_id'] = $intent; $receipt['closed_invoice'] = $closed;
    $receipt['allocations'] = [];
    DB::table('ae_stripe_receipts')->insert(['intent_id' => $intent] + array_diff_key($receipt, ['payment_intent_id' => true, 'currency' => true, 'allocations' => true]));
    InvoiceTransaction::withoutEvents(fn () => ExtensionHelper::addPayment(Invoice::findOrFail($id), 'AeStripe', 20, null, $intent));
};
$record = function (array $allocation) use (&$receipt, $write, $gateway, $user) {
    $receipt['allocations']['test'] = $allocation + ['sent_at' => null];
    DB::transaction(fn () => $write($user, $receipt['payment_intent_id'], $receipt, 'test', Invoice::findOrFail($receipt['invoice_id'])));
};
$cash = fn ($id) => (float) DB::table('invoice_transactions')->where('invoice_id', $id)->where('status', 'succeeded')
    ->where('is_credit_transaction', false)->selectRaw('SUM(amount - refunded_amount) as cash')->value('cash');
$create(2, 'pi_closed2', true);
$allocation = ['amount_minor' => 2000, 'key' => 'ae-return-2', 'refund_id' => 're_closed2', 'state' => 'refunded', 'cash_status' => 'confirmed'];
$record($allocation); $record($allocation);
verifyReturn(Invoice::findOrFail(2)->status === 'cancelled' && $activation->calls === 0, 'Closed refund retains native closed status');
verifyReturn(DB::table('invoice_transactions')->where('invoice_id', 2)->count() === 1
    && (float) DB::table('invoice_transactions')->where('invoice_id', 2)->value('refunded_amount') === 20.0
    && Invoice::findOrFail(2)->remaining === 0.0 && $cash(2) === 0.0, 'Closed refund projects once on its gross receipt and clears native balance and revenue');
$create(3, 'pi_closed3', true);
$allocation = ['amount_minor' => 2000, 'key' => 'ae-return-3', 'refund_id' => 're_closed3', 'state' => 'credited', 'cash_status' => 'failed', 'credit_id' => 1];
$record($allocation); $record($allocation);
verifyReturn(DB::table('invoice_transactions')->where('invoice_id', 3)->count() === 2
    && Invoice::findOrFail(3)->remaining === 0.0 && $cash(3) === 20.0, 'Credit transfer keeps retained cash and clears the closed balance once');
// The same owned refund can fail later. A hold is not evidence that cash came back.
DB::table('invoices')->insert(['id' => 4, 'user_id' => 1, 'currency_code' => 'USD', 'status' => 'paid']);
DB::table('invoice_items')->insert(['invoice_id' => 4, 'price' => 10, 'quantity' => 1]);
$create(4, 'pi_guarded', false);
// A literal key: the formula fixes the idempotency key of a return already sent, so it must never change.
$allocation = ['amount_minor' => 1000, 'key' => 'ae-return-ada1185810cf967778a08cb63e20cda274cc973a739edbc6bc3feb26dbe58547', 'refund_id' => 're_guarded', 'state' => 'refunded', 'cash_status' => 'confirmed']; // gitleaks:allow (a derived return key for a made-up payment, not a credential)
$record($allocation);
$allocation['state'] = 'review';
$record($allocation);
verifyReturn($cash(4) === 10.0 && Invoice::findOrFail(4)->remaining === 0.0, 'Review does not erase the confirmed cash refund');
$allocation['state'] = 'credited'; $allocation['cash_status'] = 'failed'; $allocation['credit_id'] = 1;
$record($allocation); $record($allocation);
verifyReturn(DB::table('invoice_transactions')->where('invoice_id', 4)->count() === 2
    && (float) DB::table('invoice_transactions')->where('transaction_id', $allocation['key'])->value('amount') === -10.0
    && (bool) DB::table('invoice_transactions')->where('transaction_id', $allocation['key'])->value('is_credit_transaction')
    && $cash(4) === 20.0 && Invoice::findOrFail(4)->remaining === 0.0, 'Proved failure withdraws cash refund and posts one keyed credit transfer');

$paid = Invoice::findOrFail(4);
$credited = $gateway->invoiceReversalHistory($paid);
verifyReturn(count($credited) === 1 && $credited[0]['status'] === 'credited' && $credited[0]['id'] === $allocation['refund_id']
    && $credited[0]['return_key'] === $allocation['key'] && !$credited[0]['cash_confirmed'],
    'A failed refund keeps its provider identity and matches the one native credit transfer');
$limit = fn () => $gateway->receiptPostingFacts($paid)['receipts'][$receipt['payment_intent_id']];
verifyReturn($limit()['refundable_minor'] === 1000, 'Posted credit counts toward the refund limit even with zero refunded cash');
DB::table('invoice_transactions')->where('transaction_id', $allocation['key'])->update(['amount' => -5]);
verifyReturn($limit()['refundable_minor'] === 0 && $limit()['refund_refusal'], 'A mismatched credit transfer blocks further refunds');

// Display reads use the real SQL builder: no locks, transactions, migrations, provider calls or writes.
$sample = (array) DB::table('ae_stripe_receipt_entries')->first();
$historyRow = function (string $key, array $changes = []) use ($sample) {
    $header = $changes + ['invoice_id' => 54, 'user_id' => 1, 'currency_code' => 'USD', 'received_minor' => 1200];
    $binding = array_intersect_key($header, array_flip(['invoice_id', 'user_id', 'currency_code', 'received_minor']));
    $intent = $changes['payment_intent_id'] ?? 'pi_visible_' . implode('_', $binding);
    DB::table('ae_stripe_receipts')->insertOrIgnore(['intent_id' => $intent] + $binding);
    $kind = str_starts_with($key, 'stripe:') ? explode(':', $key)[1] : 'allocation';
    DB::table('ae_stripe_receipt_entries')->insert(array_replace($sample, [
        'payment_intent_id' => $intent, 'kind' => $kind, 'allocation_key' => $key,
        'amount_minor' => 100, 'state' => 'refunded', 'updated_at' => 1793489520, 'provider_created_at' => null,
        'refund_id' => $kind === 'refund' ? substr($key, strlen('stripe:refund:')) : null,
        'dispute_id' => $kind === 'dispute' ? substr($key, strlen('stripe:dispute:')) : null,
        'cash_status' => $kind === 'allocation' ? 'confirmed' : null,
    ], array_diff_key($changes, $binding)));
};
$historyRow('stripe:refund:re_first'); $historyRow('stripe:refund:re_second');
$historyRow('stripe:refund:re_pending', ['state' => 'open']);
$historyRow('stripe:dispute:du_lost', ['state' => 'lost', 'amount_minor' => 1200]);
$historyRow('domains:owned', ['refund_id' => 're_owned', 'provider_created_at' => 1793400000]);
$historyRow('stripe:refund:re_owned'); // Same money is displayed and totalled once.
$historyRow('stripe:refund:re_other_invoice', ['invoice_id' => 55]);
$historyRow('stripe:refund:re_other_owner', ['user_id' => 2]);
$historyRow('stripe:refund:re_other_currency', ['currency_code' => 'EUR']);
$unchanged = DB::table('ae_stripe_receipt_entries')->get()->toJson();
$queries = []; DB::listen(function ($event) use (&$queries) { $queries[] = $event->sql; });
$history = $gateway->invoiceReversalHistory($historyInvoice);
verifyReturn(count($history) === 5 && count(array_filter($history, fn ($row) => $row['kind'] === 'refund' && $row['status'] === 'refunded')) === 3,
    'History keeps distinct refunds/disputes, deduplicates allocation observations and excludes other owners, invoices and currencies');
verifyReturn(array_sum(array_column(array_filter($history, fn ($row) => $row['kind'] === 'refund' && $row['status'] === 'refunded'), 'amount')) === 3.0,
    'USD refunds retain their stored minor-unit scale');
verifyReturn(count(array_filter($history, fn ($row) => $row['id'] === 're_owned' && $row['provider_created_at'] === 1793400000)) === 1,
    'A known allocation date survives deduplication with an older undated observation');
verifyReturn(!array_filter($queries, fn ($sql) => !str_starts_with(strtolower($sql), 'select') || str_contains(strtolower($sql), 'for update'))
    && DB::transactionLevel() === 0 && DB::table('ae_stripe_receipt_entries')->get()->toJson() === $unchanged,
    'History emits only unlocked SELECTs and leaves the ledger unchanged');
$historyRow('stripe:refund:re_yen', ['currency_code' => 'JPY']);
$historyInvoice->currency_code = 'JPY';
verifyReturn($gateway->invoiceReversalHistory($historyInvoice)[0]['amount'] === 100.0, 'History reuses the gateway zero-decimal currency conversion');

$historyInvoice->currency_code = 'USD'; $historyInvoice->id = 60;
$case = function (array $rows, array $expected, bool $overlap = false) use ($historyRow, $gateway, $historyInvoice) {
    static $caseId = 0;
    ++$caseId;
    foreach ($rows as $n => $row) {
        $kind = $row['kind']; unset($row['kind']);
        $historyRow('stripe:'.$kind.':case'.$caseId.'_'.$n, ['invoice_id' => 60] + $row);
    }
    $actual = $gateway->invoiceReversalSummary($historyInvoice);
    verifyReturn($actual['totals'] === $expected && $actual['overlap'] === $overlap, 'Per-payment gross cash summary case '.$caseId);
    $headers = DB::table('ae_stripe_receipts')->where('invoice_id', 60);
    DB::table('ae_stripe_receipt_entries')->whereIn('payment_intent_id', $headers->pluck('intent_id'))->delete();
    $headers->delete();
};
$totals = fn ($refund, $open, $lost, $net) => ['refunded' => (float) $refund, 'open_disputes' => (float) $open,
    'lost_disputes' => (float) $lost, 'net_received' => (float) $net];
$case([['kind' => 'refund', 'state' => 'refunded', 'amount_minor' => 300]], $totals(3, 0, 0, 9));
foreach (['open', 'lost', 'won', 'inquiry', 'cleared', 'failed', 'pending', 'review'] as $state) {
    $case([['kind' => 'dispute', 'state' => $state, 'amount_minor' => 1200]],
        $totals(0, $state === 'open' ? 12 : 0, $state === 'lost' ? 12 : 0, in_array($state, ['open', 'lost']) ? 0 : 12));
}
$overlap = [['kind' => 'refund', 'state' => 'refunded', 'amount_minor' => 300],
    ['kind' => 'dispute', 'state' => 'lost', 'amount_minor' => 1200]];
$case($overlap, $totals(3, 0, 12, -3), true);
$case([...$overlap, ['kind' => 'refund', 'state' => 'refunded', 'payment_intent_id' => 'pi_second', 'received_minor' => 800, 'amount_minor' => 100],
    ['kind' => 'dispute', 'state' => 'open', 'payment_intent_id' => 'pi_second', 'received_minor' => 800, 'amount_minor' => 800]], $totals(4, 8, 12, -4), true);
DB::table('invoice_transactions')->insert(['invoice_id' => 60, 'gateway_id' => 1, 'transaction_id' => 'pi_unaffected',
    'amount' => 5, 'status' => 'succeeded', 'is_credit_transaction' => false]);
$case($overlap, $totals(3, 0, 12, 2), true);
echo "PASS: $count native receipt storage/accounting assertions\n";
