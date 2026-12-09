<?php
// Native migration and storage checks use a pristine release's dependencies and in-memory SQLite.
function base_path($path = '') { return str_replace('extensions/Gateways/AeStripe', dirname(__DIR__) . '/extension/AeStripe', $path); }
$release = getenv('PAYMENTER_TEST_APP');
if (!$release || !is_file($release . '/vendor/autoload.php') || file_exists($release . '/.env')) {
    throw new RuntimeException('A pristine PAYMENTER_TEST_APP with vendor and no .env is required');
}
require $release . '/vendor/autoload.php';
require __DIR__ . '/../extension/AeStripe/AeStripe.php';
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
$schema = $capsule->getConnection()->getSchemaBuilder();
$schema->create('extensions', function ($table) { $table->id(); $table->string('extension'); });
$schema->create('users', fn ($table) => $table->id());
$schema->create('invoices', function ($table) { $table->id(); $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); $table->string('currency_code', 3); });
$schema->create('currencies', fn ($table) => $table->string('code', 3)->primary());
DB::table('currencies')->insert(['code' => 'USD']);
DB::table('users')->insert(['id' => 7]);
DB::table('invoices')->insert([['id' => 12, 'user_id' => 7, 'currency_code' => 'USD'], ['id' => 13, 'user_id' => 7, 'currency_code' => 'USD']]);
// Upgrade also backfills legacy notices through Paymenter's models and the application facade.
$schema->create('audits', function ($table) {
    $table->id(); $table->string('auditable_type'); $table->unsignedBigInteger('auditable_id');
    $table->string('event'); $table->json('new_values');
});
$schema->create('properties', function ($table) {
    $table->id(); $table->string('key'); $table->text('value'); $table->string('model_type'); $table->unsignedBigInteger('model_id');
});
DB::table('audits')->insert(['auditable_type' => App\Models\Invoice::class, 'auditable_id' => 12,
    'event' => 'ae_stripe_payment_refused', 'new_values' => json_encode(['notice_sent' => false, 'notice_source' => 'legacy-storage-fixture',
        'notices' => [['user_id' => 7, 'title' => 'Fixture', 'body' => 'Fixture', 'url' => '/invoices/12']]])]);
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
verifyNative(DB::table('ae_stripe_outbox')->where('source', 'legacy-storage-fixture')->where('state', 'pending')->count() === 1);
verifyNative(DB::table('migrations')->count() === count(glob(__DIR__ . '/../extension/AeStripe/database/migrations/*.php')));
verifyNative(Schema::hasTable('ae_stripe_receipts') && Schema::hasTable('ae_stripe_receipt_entries'));
$record = new ReflectionMethod($gateway, 'recordTransactionMethod');
$intent = json_decode('{"latest_charge":{"payment_method_details":{"type":"card","card":{"brand":"visa","last4":"4242","fingerprint":"never-store"}}}}');
DB::transaction(fn () => $record->invoke($gateway, (object) ['id' => 1, 'invoice_id' => 12], $intent, false));
verifyNative(DB::table('ae_stripe_transaction_methods')->value('label') === 'Visa **** 4242');
$intent->latest_charge->payment_method_details->card->last4 = '5555';
DB::transaction(fn () => $record->invoke($gateway, (object) ['id' => 1, 'invoice_id' => 12], $intent, false));
verifyNative(DB::table('ae_stripe_transaction_methods')->count() === 1);
verifyNative(DB::table('ae_stripe_transaction_methods')->value('label') === 'Visa **** 4242');
verifyNative(Schema::getColumnListing('ae_stripe_transaction_methods') === ['invoice_transaction_id', 'label', 'failure_reason']);
// Consumers read what settlement recorded through TransactionMethods and seed the same records through the fixture.
$transaction = fn (int $id) => (new App\Models\InvoiceTransaction)->newFromBuilder(['id' => $id]);
verifyNative(TransactionMethods::recorded($transaction(1)) === ['label' => 'Visa **** 4242', 'failure_reason' => null]
    && TransactionMethods::recorded($transaction(2)) === null && TransactionMethods::recorded(new App\Models\InvoiceTransaction) === null);
foreach (['{"last_payment_error":{"decline_code":"insufficient_funds","payment_method":{"type":"card","card":{"brand":"visa","last4":"0002"}}}}' => ['Visa **** 0002', 'Insufficient funds.'],
    '{"last_payment_error":{"code":"card_declined"}}' => [null, 'This payment was declined.']] as $failure => [$label, $reason]) {
    DB::transaction(fn () => $record->invoke($gateway, (object) ['id' => 2, 'invoice_id' => 13], json_decode($failure), false, true));
    $settled = TransactionMethods::recorded($transaction(2));
    ConsumerFixtures::recordTransactionMethod($transaction(2), null);
    verifyNative($settled === ['label' => $label, 'failure_reason' => $reason] && TransactionMethods::recorded($transaction(2)) === null);
    ConsumerFixtures::recordTransactionMethod($transaction(2), $label ?? '', $reason);
    verifyNative(TransactionMethods::recorded($transaction(2)) === $settled);
    ConsumerFixtures::recordTransactionMethod($transaction(2), null);
}
// The failure reason reads exactly as settlement stored it.
ConsumerFixtures::recordTransactionMethod($transaction(2), 'Visa **** 0002', ' Insufficient funds. ');
verifyNative(TransactionMethods::recorded($transaction(2)) === ['label' => 'Visa **** 0002', 'failure_reason' => ' Insufficient funds. ']);
ConsumerFixtures::recordTransactionMethod($transaction(2), null);
// An unreadable receipt ledger is an error for consumers, never an empty ledger.
$ledgerInvoice = (new App\Models\Invoice)->newFromBuilder(['id' => 12]);
try {
    ConsumerFixtures::withoutReceiptLedger(fn () => ReceiptPresence::hasForInvoice($ledgerInvoice));
    throw new LogicException('An unreadable receipt ledger read as empty');
} catch (Illuminate\Database\QueryException) { verifyNative(Schema::hasTable('ae_stripe_receipts') && !ReceiptPresence::hasForInvoice($ledgerInvoice)); }
try {
    DB::transaction(function () use ($record, $gateway, $intent) {
        $record->invoke($gateway, (object) ['id' => 2, 'invoice_id' => 12], $intent, false);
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
// A row from before the reason column keeps its label.
(require __DIR__ . '/../extension/AeStripe/database/migrations/2026_10_26_000001_create_ae_stripe_transaction_methods.php')->up();
DB::table('ae_stripe_transaction_methods')->insert(['invoice_transaction_id' => 2, 'label' => 'Visa **** 4242']);
verifyNative(TransactionMethods::recorded($transaction(2)) === ['label' => 'Visa **** 4242', 'failure_reason' => null]);
Schema::drop('ae_stripe_transaction_methods');
ConsumerFixtures::installTransactionMethods();
verifyNative(Schema::getColumnListing('ae_stripe_transaction_methods') === ['invoice_transaction_id', 'label', 'failure_reason']);
Schema::drop('ae_stripe_transaction_methods');
Schema::create('ae_stripe_transaction_methods', fn ($table) => $table->id());
try {
    $gateway->upgraded('0.1.0');
    throw new RuntimeException('Incomplete existing schema was accepted');
} catch (Illuminate\Database\QueryException $e) { verifyNative(true); }
verifyNative(!DB::table('migrations')->where('migration', '2026_10_26_000001_create_ae_stripe_transaction_methods')->exists());
Schema::drop('ae_stripe_transaction_methods');
$gateway->upgraded('0.1.0');
verifyNative(Schema::hasTable('ae_stripe_transaction_methods'));
// Exercise the migration on the old schema, with each incompatible state in isolation.
$upgrade = require __DIR__ . '/../extension/AeStripe/database/migrations/2026_12_07_000001_add_receipt_cash_status.php';
$upgrade->down();
$retention = require __DIR__ . '/../extension/AeStripe/database/migrations/2026_12_07_000002_retain_receipt_invoices.php';
$retention->down();
verifyNative(!Schema::hasIndex('invoice_transactions', 'ae_stripe_receipt_identity'));
$refuseUpgrade = function (string $case) use ($upgrade) {
    $before = array_map(fn ($table) => DB::table($table)->get()->toJson(), ['ae_stripe_receipts', 'ae_stripe_receipt_entries', 'invoice_transactions']);
    try { $upgrade->up(); throw new LogicException('Legacy ' . $case . ' accepted'); }
    catch (RuntimeException $e) {
        verifyNative($e->getMessage() !== '' && !Schema::hasColumn('ae_stripe_receipt_entries', 'cash_status')
            && $before === array_map(fn ($table) => DB::table($table)->get()->toJson(), ['ae_stripe_receipts', 'ae_stripe_receipt_entries', 'invoice_transactions']));
    }
};
DB::table('ae_stripe_receipts')->insert(['intent_id' => 'legacy', 'invoice_id' => 12, 'user_id' => 7, 'currency' => 'usd', 'received_minor' => 1000, 'closed_invoice' => true]);
foreach (['allocation' => 'pending', 'refund' => 'refunded', 'dispute' => 'lost'] as $kind => $state) {
    DB::table('ae_stripe_receipt_entries')->insert(['payment_intent_id' => 'legacy', 'kind' => $kind, 'allocation_key' => 'legacy',
        'state' => $state, 'amount_minor' => 1000, 'updated_at' => 1]);
    $refuseUpgrade($kind);
    DB::table('ae_stripe_receipt_entries')->delete();
}
DB::table('ae_stripe_receipts')->delete();
foreach ([['ae-return-legacy', -2, 0, false], ['ae-return-credit', -2, 0, true], ['ae-loss-legacy', -2, 0, false], ['native_refund', 10, 2, false]] as [$key, $amount, $refund, $credit]) {
    DB::table('invoice_transactions')->insert(['gateway_id' => 1, 'invoice_id' => 12, 'status' => 'succeeded', 'transaction_id' => $key,
        'amount' => $amount, 'refunded_amount' => $refund, 'is_credit_transaction' => $credit]);
    $refuseUpgrade($key);
    DB::table('invoice_transactions')->where('transaction_id', $key)->delete();
}
// An ordinary receipt header and foreign gateway refund alone are compatible.
DB::table('ae_stripe_receipts')->insert(['intent_id' => 'ordinary', 'invoice_id' => 12, 'user_id' => 7, 'currency' => 'usd', 'received_minor' => 1000]);
DB::table('invoice_transactions')->where('id', 2)->update(['amount' => 10, 'refunded_amount' => 2]);
$upgrade->up();
verifyNative(Schema::hasColumn('ae_stripe_receipt_entries', 'cash_status'));
DB::table('ae_stripe_receipts')->where('intent_id', 'ordinary')->update(['currency' => 'eur']);
try { $retention->up(); throw new LogicException('Inconsistent receipt binding accepted'); }
catch (RuntimeException $e) {
    verifyNative($e->getMessage() !== '' && !Schema::hasForeignKey('ae_stripe_receipts', ['invoice_id', 'user_id', 'currency_code']));
}
DB::table('ae_stripe_receipts')->where('intent_id', 'ordinary')->update(['currency' => 'usd']);
$retention->up();
verifyNative(Schema::hasIndex('invoice_transactions', 'ae_stripe_receipt_identity'));
verifyNative(Schema::hasColumn('ae_stripe_receipts', 'currency_code')
    && DB::table('ae_stripe_receipts')->where('intent_id', 'ordinary')->value('currency_code') === 'USD');
try {
    DB::table('ae_stripe_receipts')->where('intent_id', 'ordinary')->update(['currency_code' => null]);
    throw new LogicException('Nullable receipt binding accepted');
} catch (Illuminate\Database\QueryException) { verifyNative(true); }
foreach ([['invoices', 'id', 12], ['users', 'id', 7], ['currencies', 'code', 'USD']] as [$parent, $column, $id]) {
    try { DB::table($parent)->where($column, $id)->delete(); throw new LogicException('Retained parent deletion accepted'); }
    catch (Illuminate\Database\QueryException) { verifyNative(true); }
}
$retention->down();
verifyNative(!Schema::hasIndex('invoices', 'ae_stripe_invoice_binding')
    && !Schema::hasForeignKey('ae_stripe_receipts', ['invoice_id', 'user_id', 'currency_code'])
    && !Schema::hasColumn('ae_stripe_receipts', 'currency_code'));
echo "PASS: $count native migration and storage assertions\n";
