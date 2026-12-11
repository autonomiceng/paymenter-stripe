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
use Paymenter\Extensions\Gateways\AeStripe\{AeStripe, Payments, ReceiptPresence, Receipts, TransactionMethods};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentFact;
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
// Each store of an earlier release below starts from a copy of these native tables.
require_once __DIR__ . '/temporary-root.php';
$stores = TemporaryRoot::create('ae-stripe-stores-');
DB::statement('vacuum into ?', [$stores . '/native.sqlite']);
$container->instance(Migrator::class, new Migrator($repository, $capsule->getDatabaseManager(), new Filesystem));
$gateway = new AeStripe([]);
$count = 0;
function verifyNative(bool $condition): void {
    global $count;
    if (!$condition) throw new RuntimeException('Native method check failed: ' . ($count + 1));
    $count++;
}
// A store upgrading from the property-held attempt: a table without debit columns and the old record shapes.
$schema->create('ae_stripe_attempts', function ($table) {
    $table->unsignedBigInteger('invoice_id')->primary(); $table->unsignedBigInteger('user_id')->index(); $table->string('renewal', 16)->nullable();
    $table->unsignedTinyInteger('retries')->default(0); $table->date('cutoff')->nullable(); $table->unsignedBigInteger('due_at')->nullable()->index();
    $table->unsignedBigInteger('agreement_id')->nullable(); $table->text('authority')->nullable();
});
DB::table('ae_stripe_attempts')->insert(['invoice_id' => 21, 'user_id' => 7, 'renewal' => 'active', 'retries' => 1, 'cutoff' => '2026-12-20', 'agreement_id' => 5, 'authority' => '{"services":[3]}']);
$card = ['amount' => 1000, 'currency' => 'USD', 'customer' => 'cus_old', 'payment_method' => 'pm_old', 'confirmation_method' => 'manual'];
$old = [21 => ['key' => 'checkout_hold', 'created' => 1794000000, 'intent' => 'pi_hold', 'agreement_id' => 5, 'params' => $card,
        'state' => 'reconcile', 'reason' => 'Stripe received part of this payment. Check the funds before replacing it.',
        'confirmation' => ['key' => 'checkout_hold_c', 'phase' => 'sending', 'sent_at' => 1794000100.5, 'params' => ['payment_method' => 'pm_old']]],
    22 => ['key' => 'checkout_funds', 'created' => 1794000000, 'intent' => 'pi_funds', 'elements' => true, 'funds_pending' => true,
        'params' => ['amount' => 500, 'customer' => 'cus_old'], 'confirmation' => ['key' => 'checkout_funds_c', 'phase' => 'sending', 'sent_at' => 1794000200, 'params' => []]],
    23 => ['key' => 'checkout_action', 'created' => 1794000000, 'intent' => 'pi_action', 'agreement_id' => 5, 'auto_pay_agreement' => 5, 'params' => $card,
        'automatic_renewal' => true, 'renewal' => ['state' => 'active', 'retries' => 1, 'cutoff' => '2026-12-20', 'agreement_id' => 5, 'services' => [3], 'generation' => 'g1'],
        'confirmation' => ['key' => 'checkout_action_c', 'phase' => 'observed', 'sent_at' => 1794000300, 'params' => ['payment_method' => 'pm_old']]],
    24 => ['key' => 'checkout_ended', 'created' => 1794000000, 'renewal_only' => true,
        'renewal' => ['state' => 'waiting', 'retries' => 2, 'next_at' => 1794100000, 'cutoff' => '2026-12-20', 'agreement_id' => 5, 'domains' => ['service_id' => 4, 'cutoff' => 1794500000]]],
    // A renewal reserved without authority, and a pre-Dec-4 authentication whose agreement and card sit in the confirmation.
    25 => ['key' => 'checkout_unauthorized', 'created' => 1794000000, 'intent' => 'pi_unauthorized', 'agreement_id' => 5, 'params' => $card, 'automatic_renewal' => true],
    26 => ['key' => 'checkout_auth', 'created' => 1794000000, 'intent' => 'pi_auth', 'params' => ['amount' => 1000, 'customer' => 'cus_old'],
        'confirmation' => ['key' => 'checkout_auth_c', 'phase' => 'observed', 'agreement' => 5, 'sent_at' => 1794000400, 'params' => ['payment_method' => 'pm_old']]]];
$seed = fn (array $ids) => DB::table('properties')->insert(array_map(fn ($id) => ['key' => 'ae_stripe_checkout_' . $id, 'model_type' => App\Models\User::class,
    'model_id' => 7, 'value' => json_encode($old[$id])], $ids));
$seed(array_keys($old));
// Payment review alerts stored before the outbox: unsent, sent, and unsent on a paid invoice. Only the first is queued.
$schema->create('roles', function ($table) { $table->id(); $table->text('permissions'); });
$schema->create('audits', function ($table) { $table->id(); $table->string('event'); $table->morphs('auditable'); $table->text('old_values'); $table->text('new_values'); $table->timestamps(); });
DB::table('roles')->insert(['id' => 1, 'permissions' => '["*"]']);
DB::table('users')->insert(['id' => 8, 'role_id' => 1]);
DB::table('invoices')->where('id', 12)->update(['number' => 'A-12']);
DB::table('invoices')->where('id', 13)->update(['status' => 'paid']);
foreach (['12_pi_unsent' => false, '12_pi_sent' => true, '13_pi_paid' => false] as $key => $sent) {
    [$invoiceId, $intentId] = explode('_', $key, 2);
    DB::table('audits')->insert(['event' => 'ae_stripe_payment_review', 'auditable_type' => App\Models\Invoice::class, 'auditable_id' => $invoiceId,
        'old_values' => '[]', 'new_values' => json_encode(['payment_intent_id' => $intentId, 'reason' => 'customer mismatch'])]);
    DB::table('properties')->insert(['key' => 'ae_stripe_payment_alert_' . $key, 'model_type' => App\Models\User::class, 'model_id' => 7, 'value' => json_encode(['sent' => $sent])]);
}
// A saved-card notice queued in a user property, and a notice pass position kept as a gateway setting.
$schema->create('settings', function ($table) { $table->id(); $table->string('key'); $table->text('value')->nullable(); $table->nullableMorphs('settingable'); });
DB::table('settings')->insert(['key' => 'ae_stripe_notice_cursor_retry', 'value' => '5', 'settingable_type' => 'App\\Models\\Gateway', 'settingable_id' => 1]);
$noticeToken = str_repeat('a', 32);
$seedNotice = fn () => DB::table('properties')->insert(['key' => 'ae_stripe_notice_' . hash('sha256', $noticeToken), 'model_type' => App\Models\User::class, 'model_id' => 7,
    'value' => json_encode(['user_id' => 7, 'invoice_id' => 12, 'intent_id' => 'pi_notice', 'token' => $noticeToken, 'receipt_key' => 'ae_stripe_saved_notice',
        'created_at' => 1794000000, 'consumed' => false, 'state' => 'pending', 'attempts' => 2, 'backoff' => 3, 'retry_at' => 1794000500])]);
$seedNotice();
$gateway->installed();
$queued = DB::table('ae_stripe_outbox')->get();
verifyNative(count($queued) === 1 && [$queued[0]->kind, $queued[0]->source, (int) $queued[0]->recipient_id, $queued[0]->state]
    === ['ae_stripe_payment_review:staff', 'pi_unsent', 8, 'pending'] && !DB::table('properties')->where('key', 'like', 'ae_stripe_payment_alert_%')->exists());
$user = (object) ['id' => 7];
[$hold, $funds, $action] = array_map(fn ($id) => Payments\Attempt::find($user, (object) ['id' => $id]), [21, 22, 23]);
$schedules = array_map(fn ($id) => Payments\Attempt::schedule($user, (object) ['id' => $id]), [21, 23, 24]);
verifyNative(!DB::table('properties')->where('key', 'like', 'ae_stripe_checkout_%')->exists());
$notices = DB::table('ae_stripe_card_notices')->get();
verifyNative(count($notices) === 1 && [(int) $notices[0]->user_id, $notices[0]->token, (int) $notices[0]->invoice_id, $notices[0]->intent_id, $notices[0]->receipt_key, $notices[0]->state,
    (int) $notices[0]->attempts, (int) $notices[0]->backoff, (int) $notices[0]->retry_at, (int) $notices[0]->created_at]
    === [7, $noticeToken, 12, 'pi_notice', 'ae_stripe_saved_notice', 'pending', 2, 3, 1794000500, 1794000000]
    && !DB::table('properties')->where('key', 'like', 'ae_stripe_notice_%')->exists() && !DB::table('settings')->exists());
verifyNative([$hold->state, $hold->reason, $hold->intent_id, $hold->step, $hold->sent_at, $hold->card, $hold->amount_minor] === ['hold', $old[21]['reason'], 'pi_hold', 1, 1794000100, 'pm_old', 1000]
    && $hold->request === ['create' => $card, 'confirm' => ['payment_method' => 'pm_old']] && $schedules[0]->renewal === 'active' && $schedules[0]->authority === ['services' => [3]]);
verifyNative([$funds->state, $funds->agreement_id, $funds->step, $funds->customer, $funds->request['confirm']] === ['funds', null, 1, 'cus_old', []]);
verifyNative([$action->state, $action->step, $action->key, (bool) $action->needs_auto_pay, (int) $action->agreement_id] === ['action', 1, 'checkout_action', true, 5]
    && Payments\Attempt::automatic($action, $schedules[1]) && $schedules[1]->authority === ['services' => [3], 'generation' => 'g1']);
$read = fn (string $id) => IntentFact::of((object) ['id' => $id, 'status' => 'requires_confirmation', 'amount_received' => 0], $id);
[$unauthorized, $auth] = array_map(fn ($id) => Payments\Attempt::find($user, (object) ['id' => $id]), [25, 26]);
verifyNative([$unauthorized->state, $unauthorized->reason] === ['retiring', 'Auto Pay stopped for this renewal. Open the invoice to pay the amount due.']
    && Payments\Attempt::step($unauthorized, $read('pi_unauthorized'), 'checkout_unauthorized', false, true) === null);
verifyNative([$auth->state, (int) $auth->agreement_id, $auth->card] === ['action', 5, 'pm_old'] && Payments\Attempt::step($auth, $read('pi_auth'), null, false, false) === 2);
verifyNative(Payments\Attempt::find($user, (object) ['id' => 24]) === null && [$schedules[2]->renewal, $schedules[2]->retries, $schedules[2]->due_at, $schedules[2]->authority]
    === ['waiting', 2, 1794100000, ['domains' => ['service_id' => 4, 'cutoff' => 1794500000]]] && array_diff([21, 22, 23, 24], Payments\Attempt::due(10)) === []);
// A second run, and a run after a copy whose property delete was lost, change nothing more.
$rows = DB::table('ae_stripe_attempts')->orderBy('invoice_id')->get();
$seed([21, 23]);
(require __DIR__ . '/../extension/AeStripe/database/migrations/2026_12_11_000001_copy_ae_stripe_checkout_attempts.php')->up();
verifyNative(DB::table('ae_stripe_attempts')->orderBy('invoice_id')->get() == $rows && !DB::table('properties')->exists());
(require __DIR__ . '/../extension/AeStripe/database/migrations/2026_12_11_000002_queue_ae_stripe_payment_alerts.php')->up();
verifyNative(DB::table('ae_stripe_outbox')->get() == $queued);
$seedNotice();
(require __DIR__ . '/../extension/AeStripe/database/migrations/2026_12_11_000005_create_ae_stripe_card_notices.php')->up();
verifyNative(DB::table('ae_stripe_card_notices')->get() == $notices && !DB::table('properties')->exists());
verifyNative(Schema::hasTable('ae_stripe_transaction_methods'));
$gateway->upgraded('0.1.0');
verifyNative(DB::table('migrations')->count() === count(glob(__DIR__ . '/../extension/AeStripe/database/migrations/*.php')));
verifyNative(Schema::hasTable('ae_stripe_receipts') && Schema::hasTable('ae_stripe_receipt_entries'));
// A store whose outbox still has the unread error column loses it on upgrade.
Schema::table('ae_stripe_outbox', fn ($table) => $table->string('last_error')->nullable());
(require __DIR__ . '/../extension/AeStripe/database/migrations/2026_12_10_000002_drop_ae_stripe_outbox_last_error.php')->up();
verifyNative(!Schema::hasColumn('ae_stripe_outbox', 'last_error') && Schema::hasColumn('ae_stripe_outbox', 'sent_at'));
$record = fn (...$args) => invoke($gateway, 'recordTransactionMethod', ...$args);
$intent = json_decode('{"latest_charge":{"payment_method_details":{"type":"card","card":{"brand":"visa","last4":"4242","fingerprint":"never-store"}}}}');
DB::transaction(fn () => $record((object) ['id' => 1, 'invoice_id' => 12], $intent, false));
verifyNative(DB::table('ae_stripe_transaction_methods')->value('label') === 'Visa **** 4242');
$intent->latest_charge->payment_method_details->card->last4 = '5555';
DB::transaction(fn () => $record((object) ['id' => 1, 'invoice_id' => 12], $intent, false));
verifyNative(DB::table('ae_stripe_transaction_methods')->count() === 1);
verifyNative(DB::table('ae_stripe_transaction_methods')->value('label') === 'Visa **** 4242');
verifyNative(Schema::getColumnListing('ae_stripe_transaction_methods') === ['invoice_transaction_id', 'label', 'failure_reason']);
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
(require __DIR__ . '/../extension/AeStripe/database/migrations/2026_11_15_000001_create_ae_stripe_receipts.php')->down();
verifyNative(!Schema::hasIndex('invoices', 'ae_stripe_invoice_binding') && !Schema::hasIndex('invoice_transactions', 'ae_stripe_receipt_identity')
    && !Schema::hasTable('ae_stripe_receipts'));
// A store upgrades in place from any earlier release: that release's own migrations build its tables and keep what it
// wrote, then today's leave the shape a new store has (columns, nullability and keys) and its records readable and writable.
$git = function (string ...$args): string {
    $process = proc_open(['git', '-C', dirname(__DIR__), ...$args], [1 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0) throw new RuntimeException('git ' . implode(' ', $args) . ' failed');
    return $output;
};
$shape = fn (array $tables) => collect($tables)->mapWithKeys(fn ($table) => [$table => [
    collect(Schema::getColumns($table))->map(fn ($column) => $column['name'] . ($column['nullable'] ? '?' : ''))->sort()->values()->all(),
    collect(Schema::getIndexes($table))->map(fn ($index) => implode(',', $index['columns']) . ($index['unique'] ? '!' : ''))->sort()->values()->all(),
    collect(Schema::getForeignKeys($table))->map(fn ($key) => implode(',', $key['columns']))->sort()->values()->all()]])->all();
$fee = ['payment_intent_id' => 'pi_fee', 'invoice_id' => 12, 'created_at' => 1794000000];
$returned = ['payment_intent_id' => 'pi_old', 'allocation_key' => 'excess', 'user_id' => 7, 'invoice_id' => 12, 'currency' => 'usd', 'received_minor' => 1000,
    'amount_minor' => 100, 'return_key' => 'ae-return-old', 'state' => 'refunded', 'updated_at' => 1794000000];
$header = ['intent_id' => 'pi_existing', 'invoice_id' => 12, 'user_id' => 7, 'currency' => 'usd', 'received_minor' => 1000];
// A refunded return whose refund event was recorded before the read it needed.
$owed = ['state' => 'refunded', 'refund_id' => 're_old', 'cash_status' => 'confirmed', 'amount_minor' => 100, 'due_at' => 1794000050];
// Nov 1: fee rows kept every state, methods had no failure reason, returns had their own table (left as recorded).
// Dec 4: the receipt kept Stripe's lowercase currency, without the native code or keys; a native code may be lowercase too.
// Dec 9: both, the old one still required, and the return still owed its read. A lost dispute kept its bill and evidence
// due date as invoice properties named by its ledger key.
$dispute = ['payment_intent_id' => 'pi_existing', 'kind' => 'dispute', 'allocation_key' => 'stripe:dispute:du_old', 'amount_minor' => 1000,
    'state' => 'lost', 'updated_at' => 1794000060];
$disputeProperties = [['key' => 'ae_stripe_dispute_bill:stripe:dispute:du_old', 'value' => '13'],
    ['key' => 'ae_stripe_dispute_evidence_due:stripe:dispute:du_old', 'value' => '1794500000']];
foreach (['' => null, '87428f6fd665de65330e8a59414635b9e9222ba5' => ['ae_stripe_receipt_returns' => $returned],
    'ff2cb799c21188fd9189a5f745a8c58bfa2c623e' => ['currencies' => ['code' => 'eur'], 'invoices' => ['id' => 14, 'user_id' => 7, 'currency_code' => 'eur'],
        'ae_stripe_receipts' => [$header, ['intent_id' => 'pi_lower', 'invoice_id' => 14, 'currency' => 'eur', 'received_minor' => 700] + $header]],
    '5982a14bd9eefaefce8b353c379655269a8a7d05' => ['ae_stripe_receipts' => $header + ['currency_code' => 'USD'], 'ae_stripe_receipt_entries' => $owed
        + ['payment_intent_id' => 'pi_existing', 'kind' => 'allocation', 'allocation_key' => 'excess', 'sent_at' => 1794000000, 'recheck' => true,
        'recheck_generation' => 1, 'updated_at' => 1794000050], 'dispute' => $dispute,
        'properties' => array_map(fn ($property) => $property + ['model_type' => 'App\\Models\\Invoice', 'model_id' => 12], $disputeProperties)]] as $release => $records) {
    copy($stores . '/native.sqlite', $path = $stores . '/' . ($release ?: 'new') . '.sqlite');
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $path, 'foreign_key_constraints' => true], $path);
    $capsule->getDatabaseManager()->setDefaultConnection($path);
    if ($release) {
        mkdir($migrations = $stores . '/' . $release);
        foreach (explode("\n", trim($git('ls-tree', '--name-only', $release, 'extension/AeStripe/database/migrations/'))) as $file) {
            file_put_contents($migrations . '/' . basename($file), $git('show', $release . ':' . $file));
        }
        $container->make(Migrator::class)->run($migrations);
        DB::table('ae_stripe_payment_fees')->insert([['state' => 'pending'] + $fee, ['payment_intent_id' => 'pi_fee_done', 'state' => 'completed'] + $fee]);
        DB::table('ae_stripe_transaction_methods')->insert(['invoice_transaction_id' => 1, 'label' => 'Visa **** 4242']);
        foreach ($records as $table => $rows) DB::table($table === 'dispute' ? 'ae_stripe_receipt_entries' : $table)->insert($rows);
    }
    // A second run of the upgrade changes nothing more.
    $gateway->upgraded();
    DB::table('migrations')->where('migration', 'like', '%_upgrade_ae_stripe_earlier_tables')->orWhere('migration', 'like', '%_move_dispute_facts_to_ae_stripe_receipt_entries')->delete();
    $gateway->upgraded();
    if (!$release) { $newStore = $shape([...preg_grep('/^ae_stripe_/', Schema::getTableListing(schemaQualified: false)), 'invoices', 'invoice_transactions']); continue; }
    // Today's code writes a pending fee and a receipt, and reads that receipt, the old one and the saved method.
    DB::table('ae_stripe_payment_fees')->insert(['payment_intent_id' => 'pi_fee_new', 'created_at' => 1794000100]);
    $claimed = invoke($gateway, 'claimReceipt', (object) ['id' => 13, 'user_id' => 7, 'currency_code' => 'USD'], (object) ['id' => 'pi_new', 'customer' => null, 'amount_received' => 500]);
    $read = fn (string $id) => array_intersect_key(Receipts\Ledger::readReceipt($user, $id) ?? [], array_flip(['invoice_id', 'currency', 'currency_code', 'received_minor']));
    verifyNative($claimed !== null && $read('pi_new') === ['invoice_id' => 13, 'currency' => 'usd', 'currency_code' => 'USD', 'received_minor' => 500]
        && TransactionMethods::recorded($transaction(1)) === ['label' => 'Visa **** 4242', 'failure_reason' => null]);
    verifyNative(isset($records['ae_stripe_receipts']) ? $read('pi_existing') === ['invoice_id' => 12, 'currency' => 'usd', 'currency_code' => 'USD', 'received_minor' => 1000]
        : DB::table('ae_stripe_receipt_returns')->count() === 1);
    // The lowercase native code is kept as written, so that receipt reads back and takes the keys (shape below).
    verifyNative(!isset($records['invoices']) || $read('pi_lower') === ['invoice_id' => 14, 'currency' => 'eur', 'currency_code' => 'eur', 'received_minor' => 700]);
    // The owed read stays due, and its return waits in review with its refund, cash status and amount, so the invoice is held.
    $entries = DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', 'pi_existing')->where('kind', 'allocation')->get();
    verifyNative(!isset($records['ae_stripe_receipt_entries']) || collect($owed)->keys()->mapWithKeys(fn ($column) => [$column => $entries[0]->$column])->all()
        === ['state' => 'review'] + $owed && Receipts\Ledger::receiptPostingPlan('pi_existing', 1000, $entries)['hold']);
    // The dispute's id, bill and evidence due date are on its row, read in one query, and the properties are gone.
    verifyNative(!isset($records['dispute']) || Receipts\Disputes::accountDisputes(7) === [['invoice_id' => 12, 'dispute' => 'stripe:dispute:du_old',
        'amount_minor' => 1000, 'state' => 'lost', 'bill_invoice_id' => 13]] && DB::table('properties')->doesntExist()
        && (array) DB::table('ae_stripe_receipt_entries')->where('kind', 'dispute')->first(['dispute_id', 'evidence_due_at', 'bill_invoice_id'])
        === ['dispute_id' => 'du_old', 'evidence_due_at' => 1794500000, 'bill_invoice_id' => 13]);
    // The pending fee keeps its first-seen time and the completed one is gone.
    verifyNative($shape(array_keys($newStore)) === $newStore);
    verifyNative(DB::table('ae_stripe_payment_fees')->orderBy('created_at')->get()->map(fn ($row) => (array) $row)->all()
        === [array_diff_key($fee, ['invoice_id' => 0]), ['payment_intent_id' => 'pi_fee_new', 'created_at' => 1794000100]]);
}
echo "PASS: $count native migration and storage assertions\n";
