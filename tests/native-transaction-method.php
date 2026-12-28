<?php
// Native migration and storage checks use a pristine release's dependencies and in-memory SQLite.
function base_path($path = '') { return str_replace('extensions/Gateways/AeStripe', dirname(__DIR__) . '/extension/AeStripe', $path); }
$release = getenv('PAYMENTER_TEST_APP');
if (!$release || !is_file($release . '/vendor/autoload.php') || file_exists($release . '/.env')) {
    throw new RuntimeException('A pristine PAYMENTER_TEST_APP with vendor and no .env is required');
}
require $release . '/vendor/autoload.php';
require __DIR__ . '/../extension/AeStripe/AeStripe.php';
require_once __DIR__ . '/Support/invoke.php';
require __DIR__ . '/Support/ConsumerFixtures.php';

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Migrations\{DatabaseMigrationRepository, Migrator};
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\{DB, Facade, Schema};
use Paymenter\Extensions\Gateways\AeStripe\{AeStripe, ReceiptPresence, TransactionMethods};
use Paymenter\Extensions\Gateways\AeStripe\Tests\ConsumerFixtures;

$container = new Application;
Application::setInstance($container);
$container->instance('config', new Repository(['audit' => ['enabled' => false]]));
$capsule = new Manager($container);
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
$capsule->bootEloquent();
$container->instance('db', $capsule->getDatabaseManager());
$container->bind('db.schema', fn () => $capsule->getConnection()->getSchemaBuilder());
Facade::setFacadeApplication($container);
$container->instance('url', new Illuminate\Routing\UrlGenerator(new Illuminate\Routing\RouteCollection, Illuminate\Http\Request::create('https://store.test')));
$schema = $capsule->getConnection()->getSchemaBuilder();
$schema->create('extensions', function ($table) { $table->id(); $table->string('extension'); });
$schema->create('users', function ($table) { $table->id(); $table->unsignedBigInteger('role_id')->nullable(); });
$schema->create('invoices', function ($table) { $table->id(); $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); $table->string('currency_code', 3); $table->string('number')->nullable(); $table->string('status')->default('pending'); });
$schema->create('currencies', fn ($table) => $table->string('code', 3)->primary());
$schema->create('properties', function ($table) { $table->id(); $table->string('key'); $table->string('model_type'); $table->unsignedBigInteger('model_id'); $table->text('value')->nullable(); $table->timestamps(); });
DB::table('currencies')->insert(['code' => 'USD']);
DB::table('users')->insert(['id' => 7]);
DB::table('invoices')->insert([['id' => 12, 'user_id' => 7, 'currency_code' => 'USD'], ['id' => 13, 'user_id' => 7, 'currency_code' => 'USD']]);
$schema->create('invoice_transactions', function ($table) {
    $table->id(); $table->unsignedBigInteger('gateway_id'); $table->unsignedBigInteger('invoice_id');
    $table->string('status'); $table->string('transaction_id'); $table->decimal('amount', 12, 2)->default(0); $table->decimal('refunded_amount', 12, 2)->default(0); $table->boolean('is_credit_transaction')->default(false);
});
DB::table('extensions')->insert([['id' => 1, 'extension' => 'AeStripe'], ['id' => 2, 'extension' => 'Other']]);
DB::table('invoice_transactions')->insert([
    ['id' => 1, 'gateway_id' => 1, 'invoice_id' => 12, 'status' => 'succeeded', 'transaction_id' => 'pi_existing'],
    ['id' => 2, 'gateway_id' => 2, 'invoice_id' => 13, 'status' => 'succeeded', 'transaction_id' => 'pi_foreign'],
]);
$repository = new DatabaseMigrationRepository($capsule->getDatabaseManager(), 'migrations');
$repository->createRepository();
$container->instance(Migrator::class, new Migrator($repository, $capsule->getDatabaseManager(), new Filesystem));
$gateway = new AeStripe([]);
$count = 0;
function verifyNative(bool $condition): void {
    global $count;
    if (!$condition) throw new RuntimeException('Native method check failed: ' . ($count + 1));
    $count++;
}
$gateway->installed();
verifyNative(Schema::hasTable('ae_stripe_transaction_methods'));
$gateway->upgraded('0.1.0');
verifyNative(DB::table('migrations')->count() === count(glob(__DIR__ . '/../extension/AeStripe/database/migrations/*.php')));
verifyNative(Schema::hasTable('ae_stripe_receipts') && Schema::hasTable('ae_stripe_receipt_entries'));
$record = fn ($row, $intent, $success, $failed = false) => invoke($gateway, 'recordTransactionMethod', $row, $intent, $success,
    $failed ? invoke($gateway, 'assessFailure', $intent) : null);
$intent = json_decode('{"latest_charge":{"payment_method_details":{"type":"card","card":{"brand":"visa","last4":"4242","fingerprint":"never-store"}}}}');
DB::transaction(fn () => $record((object) ['id' => 1, 'invoice_id' => 12], $intent, false));
verifyNative(DB::table('ae_stripe_transaction_methods')->value('label') === 'Visa **** 4242');
$intent->latest_charge->payment_method_details->card->last4 = '5555';
DB::transaction(fn () => $record((object) ['id' => 1, 'invoice_id' => 12], $intent, false));
verifyNative(DB::table('ae_stripe_transaction_methods')->count() === 1);
verifyNative(DB::table('ae_stripe_transaction_methods')->value('label') === 'Visa **** 4242');
verifyNative(Schema::getColumnListing('ae_stripe_transaction_methods') === ['invoice_transaction_id', 'label', 'failure_reason', 'staff_failure', 'checked_charge_sha256']);
// A digest from before the upgrade did not prove the lookup succeeded.
$upgrade = require __DIR__ . '/../extension/AeStripe/database/migrations/2026_12_27_000005_add_checked_charge_to_ae_stripe_transaction_methods.php';
$upgrade->down();
DB::table('ae_stripe_transaction_methods')->insert(['invoice_transaction_id' => 2, 'label' => '', 'staff_failure' => 'blocked:' . hash('sha256', 'ch_old')]);
$upgrade->up();
$old = DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', 2)->first();
verifyNative($old->staff_failure === 'blocked' && $old->checked_charge_sha256 === null);
DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', 2)->delete();
// Consumers read what settlement recorded through TransactionMethods and seed the same records through the fixture.
$transaction = fn (int $id) => (new App\Models\InvoiceTransaction)->newFromBuilder(['id' => $id]);
verifyNative(TransactionMethods::recorded($transaction(1)) === ['label' => 'Visa **** 4242', 'failure_reason' => null]
    && TransactionMethods::recorded($transaction(2)) === null && TransactionMethods::recorded(new App\Models\InvoiceTransaction) === null);
foreach (['{"last_payment_error":{"decline_code":"insufficient_funds","payment_method":{"type":"card","card":{"brand":"visa","last4":"0002"}}}}' => ['Visa **** 0002', 'Insufficient funds.'],
    '{"last_payment_error":{"code":"card_declined"}}' => [null, 'This payment was declined.']] as $failure => [$label, $reason]) {
    DB::transaction(fn () => $record((object) ['id' => 2, 'invoice_id' => 13], json_decode($failure), false, true));
    $settled = TransactionMethods::recorded($transaction(2));
    ConsumerFixtures::recordTransactionMethod($transaction(2), null);
    verifyNative($settled === ['label' => $label, 'failure_reason' => $reason] && TransactionMethods::recorded($transaction(2)) === null);
    ConsumerFixtures::recordTransactionMethod($transaction(2), $label ?? '', $reason);
    verifyNative(TransactionMethods::recorded($transaction(2)) === $settled);
    ConsumerFixtures::recordTransactionMethod($transaction(2), null);
}
// Staff see the specific reason. The same transaction in customer mail and history never reveals it.
foreach (['lost_card', 'stolen_card', 'fraudulent', 'generic_decline'] as $code) {
    $failure = (object) ['last_payment_error' => (object) ['code' => 'card_declined', 'decline_code' => $code]];
    if ($code === 'stolen_card') $failure->last_payment_error->advice_code = 'do_not_try_again';
    if ($code === 'generic_decline') $failure->latest_charge = (object) ['outcome' => (object) ['type' => 'blocked', 'reason' => 'highest_risk_level']];
    DB::transaction(fn () => $record((object) ['id' => 2], $failure, false, true));
    $staff = TransactionMethods::staffFailuresFor([$transaction(1), $transaction(2)]);
    verifyNative($staff === [2 => invoke($gateway, 'staffFailureWords', $code === 'generic_decline' ? 'high_risk' : $code)]);
    verifyNative(TransactionMethods::recorded($transaction(2)) === ['label' => null, 'failure_reason' => 'This payment was declined.']);
}
ConsumerFixtures::recordTransactionMethod($transaction(2), null);
// The failure reason reads exactly as settlement stored it.
ConsumerFixtures::recordTransactionMethod($transaction(2), 'Visa **** 0002', ' Insufficient funds. ');
verifyNative(TransactionMethods::recorded($transaction(2)) === ['label' => 'Visa **** 0002', 'failure_reason' => ' Insufficient funds. ']);
ConsumerFixtures::recordTransactionMethod($transaction(2), null);
// A list of payments costs the same reads as one, and each answer is the one recorded() gives.
$payments = array_map($transaction, range(101, 125));
DB::table('invoice_transactions')->insert(array_map(fn ($payment) => ['id' => $payment->id, 'gateway_id' => 1, 'invoice_id' => 13,
    'status' => 'succeeded', 'transaction_id' => 'pi_list_' . $payment->id], $payments));
foreach (array_slice($payments, 1) as $payment) ConsumerFixtures::recordTransactionMethod($payment, 'Visa **** 0' . $payment->id);
$reads = function (array $payments): array {
    DB::flushQueryLog(); DB::enableQueryLog();
    try { return [TransactionMethods::recordedFor($payments), count(DB::getQueryLog())]; } finally { DB::disableQueryLog(); }
};
[$one, $readsOfOne] = $reads([$payments[1]]);
[$many, $readsOfMany] = $reads([...$payments, new App\Models\InvoiceTransaction]);
verifyNative($readsOfOne > 0 && $readsOfMany === $readsOfOne);
verifyNative($one === [102 => ['label' => 'Visa **** 0102', 'failure_reason' => null]] && count($many) === 24 && !isset($many[101]));
foreach ($payments as $payment) verifyNative(($many[$payment->id] ?? null) === TransactionMethods::recorded($payment));
// A page of payments is itself a list, and answers as its payments do.
verifyNative(TransactionMethods::recordedFor(new Illuminate\Pagination\LengthAwarePaginator($payments, count($payments), count($payments))) === $many);
DB::table('invoice_transactions')->where('id', '>', 100)->delete();
// An unreadable receipt ledger is an error for consumers, never an empty ledger.
$ledgerInvoice = (new App\Models\Invoice)->newFromBuilder(['id' => 12]);
try {
    ConsumerFixtures::withoutReceiptLedger(fn () => ReceiptPresence::hasForInvoice($ledgerInvoice));
    throw new LogicException('An unreadable receipt ledger read as empty');
} catch (Illuminate\Database\QueryException) { verifyNative(Schema::hasTable('ae_stripe_receipts') && !ReceiptPresence::hasForInvoice($ledgerInvoice)); }
// A consumer compares a digest, not receipt storage. Both payment and return records affect its equality.
$emptyDigest = ConsumerFixtures::invoiceStateDigest(12);
$otherDigest = ConsumerFixtures::invoiceStateDigest(13);
verifyNative($emptyDigest === ConsumerFixtures::invoiceStateDigest(12));
$headers = [
    ['intent_id' => 'digest-second', 'invoice_id' => 12, 'user_id' => 7, 'currency_code' => 'USD', 'received_minor' => 2000],
    ['intent_id' => 'digest-first', 'invoice_id' => 12, 'user_id' => 7, 'currency_code' => 'USD', 'received_minor' => 1000],
];
DB::table('ae_stripe_receipts')->insert($headers);
$paidDigest = ConsumerFixtures::invoiceStateDigest(12);
verifyNative($paidDigest !== $emptyDigest && $paidDigest === ConsumerFixtures::invoiceStateDigest(12));
// Receipt order comes from the receipt identity, not the order in which rows were written.
DB::table('ae_stripe_receipts')->where('invoice_id', 12)->delete();
DB::table('ae_stripe_receipts')->insert(array_reverse($headers));
verifyNative(ConsumerFixtures::invoiceStateDigest(12) === $paidDigest);
DB::table('ae_stripe_receipt_entries')->insert([
    'payment_intent_id' => 'digest-first', 'kind' => 'allocation', 'allocation_key' => 'excess',
    'amount_minor' => 500, 'state' => 'refunded', 'refund_id' => 'digest-refund',
    'cash_status' => 'succeeded', 'updated_at' => 1794071800,
]);
$returnedDigest = ConsumerFixtures::invoiceStateDigest(12);
verifyNative($returnedDigest !== $paidDigest && $returnedDigest === ConsumerFixtures::invoiceStateDigest(12)
    && ConsumerFixtures::invoiceStateDigest(13) === $otherDigest);
DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'digest-first')->delete();
DB::table('ae_stripe_receipts')->where('invoice_id', 12)->delete();
verifyNative(ConsumerFixtures::invoiceStateDigest(12) === $emptyDigest);
try {
    DB::transaction(function () use ($record, $gateway, $intent) {
        $record((object) ['id' => 2, 'invoice_id' => 12], $intent, false);
        throw new RuntimeException('rollback');
    });
} catch (RuntimeException $e) { if ($e->getMessage() !== 'rollback') throw $e; }
verifyNative(DB::table('ae_stripe_transaction_methods')->count() === 1);
try {
    DB::table('ae_stripe_transaction_methods')->insert(['invoice_transaction_id' => 999, 'label' => 'Invalid']);
    throw new RuntimeException('Foreign key accepted missing transaction');
} catch (Illuminate\Database\QueryException $e) { verifyNative(true); }
// Only disposable fixture records are removed to verify the migration's foreign key.
DB::table('invoice_transactions')->where('id', 1)->delete();
verifyNative(DB::table('ae_stripe_transaction_methods')->count() === 0);
$container->make(Migrator::class)->rollback([__DIR__ . '/../extension/AeStripe/database/migrations']);
verifyNative(!Schema::hasTable('ae_stripe_transaction_methods') && TransactionMethods::recorded($transaction(2)) === null);
ConsumerFixtures::installTransactionMethods();
verifyNative(Schema::getColumnListing('ae_stripe_transaction_methods') === ['invoice_transaction_id', 'label', 'failure_reason', 'staff_failure', 'checked_charge_sha256']);
Schema::drop('ae_stripe_transaction_methods');
$gateway->upgraded('0.1.0');
verifyNative(Schema::hasTable('ae_stripe_transaction_methods'));
// A receipt header stays bound to its invoice, owner and native currency code.
verifyNative(Schema::hasIndex('invoice_transactions', 'ae_stripe_receipt_identity'));
DB::table('ae_stripe_receipts')->insert(['intent_id' => 'ordinary', 'invoice_id' => 12, 'user_id' => 7, 'currency_code' => 'USD', 'received_minor' => 1000]);
try {
    DB::table('ae_stripe_receipts')->where('intent_id', 'ordinary')->update(['currency_code' => null]);
    throw new LogicException('Nullable receipt binding accepted');
} catch (Illuminate\Database\QueryException) { verifyNative(true); }
foreach ([['invoices', 'id', 12], ['users', 'id', 7], ['currencies', 'code', 'USD']] as [$parent, $column, $id]) {
    try { DB::table($parent)->where($column, $id)->delete(); throw new LogicException('Retained parent deletion accepted'); }
    catch (Illuminate\Database\QueryException) { verifyNative(true); }
}
DB::table('ae_stripe_receipts')->delete();
(require __DIR__ . '/../extension/AeStripe/database/migrations/2026_12_11_000001_create_ae_stripe_tables.php')->down();
verifyNative(!Schema::hasIndex('invoices', 'ae_stripe_invoice_binding') && !Schema::hasIndex('invoice_transactions', 'ae_stripe_receipt_identity')
    && !Schema::hasTable('ae_stripe_receipts'));
echo "PASS: $count native migration and storage assertions\n";
