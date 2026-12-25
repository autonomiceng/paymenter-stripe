<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Real sessions with normal model and console auditing. A pauses before a statement while B finishes or waits.
// Check the declared wait, deadlock count, both results and exact final rows, including deliberate victim retries.
// Usage: PAY_MARIADB_PORT=... PAY_MARIADB_PASSWORD=... php tests/mariadb-locks.php
/* Fail-first cases: deleted-notice-recipients, refusal-events, notice-retry-scope, notice-retry-fairness,
 * staff-reversals, staff-attempt-review, staff-reversal-notice-retry,
 * pay-return-card-save, access-staff-settlement,
 * gateway-access, pay-pay, pay-settlement, settlement-settlement, settlement-card-label,
 * fee-fee, receipt-returns, rollback-retry.
 * Continuity cases, with no separate red claim: access-notice-retry, gateway-signature, saved-cards,
 * saved-cards-duplicate, same-payment-duplicate, same-payment-return, reversal-duplicate.
 */
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\{DB, Schema};
$install = !in_array($argv[1] ?? null, ['worker', 'case'], true);
require __DIR__ . '/mariadb-app.php';
$count = 0;
function check($value, $label) {
    global $count;
    if (!$value) { $at = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]; throw new RuntimeException($label . ' at ' . str_replace(dirname(__DIR__) . '/', '', $at['file']) . ':' . $at['line']); }
    ++$count;
}
/** Customer $id, with Stripe customer cus_$id, owning a pending invoice of the total. */
function customerInvoice(int $userId, int $invoiceId, float $total = 20): Invoice
{
    $user = User::find($userId) ?? User::forceCreate(['id' => $userId, 'first_name' => 'Customer', 'last_name' => (string) $userId,
        'email' => "customer$userId@example.test", 'password' => 'synthetic']);
    if (!$user->properties()->where('key', 'stripe_id')->exists()) $user->properties()->create(['key' => 'stripe_id', 'value' => 'cus_' . $userId]);
    $invoice = Invoice::forceCreate(['id' => $invoiceId, 'user_id' => $userId, 'currency_code' => 'USD', 'status' => 'pending', 'due_at' => now()->addWeek()]);
    $invoice->items()->create(['quantity' => 1, 'price' => $total, 'description' => 'Fixture']);
    return $invoice;
}
/** Invoice 401's saved-card command for customer 7: card pm_401, created as pi_401 and not yet confirmed. */
function savedCardCommand(): void
{
    $invoice = customerInvoice(7, 401);
    $card = App\Models\BillingAgreement::create(['user_id' => 7, 'gateway_id' => App\Models\Gateway::where('extension', 'AeStripe')->first()->id,
        'external_reference' => 'pm_401', 'name' => 'Fixture', 'type' => 'card']);
    seedCheckoutCommand($invoice, ['key' => 'checkout_401', 'intent_id' => 'pi_401', 'agreement_id' => $card->id,
        'amount_minor' => 2000, 'card' => 'pm_401', 'request' => ['create' => ['currency' => 'USD']]]);
}
/** The Stripe PaymentIntent pi_<invoice> of an invoice's customer, as Stripe reports it. */
function intentOf(int $invoiceId, string $status, int $received = 0): object
{
    $invoice = Invoice::findOrFail($invoiceId);
    return (object) ['id' => 'pi_' . $invoiceId, 'object' => 'payment_intent', 'status' => $status, 'amount' => 2000, 'amount_received' => $received,
        'currency' => 'usd', 'customer' => 'cus_' . $invoice->user_id, 'confirmation_method' => 'manual', 'payment_method_types' => ['card'],
        'client_secret' => 'pi_secret', 'metadata' => (object) ['invoice_id' => (string) $invoiceId, 'ae_stripe_gateway' => '1'], 'latest_charge' => (object) ['id' => 'ch_' . $invoiceId, 'disputed' => false,
            'balance_transaction' => (object) ['id' => 'txn_' . $invoiceId, 'fee' => 50, 'currency' => 'usd'],
            'payment_method_details' => (object) ['type' => 'card', 'card' => (object) ['brand' => 'visa', 'last4' => '4242']]]];
}
/** Settle an invoice's PaymentIntent as its succeeded webhook does, and any receipt return it queues after commit. */
function settle($gateway, int $invoiceId, int $received = 2000): string
{
    invoke($gateway, 'recordIntentPayment', intentOf($invoiceId, 'succeeded', $received), 'succeeded');
    return 'settled';
}
/** The customer's pending invoice for a recurring service. */
function serviceInvoice(int $userId, int $invoiceId): void
{
    $invoice = customerInvoice($userId, $invoiceId);
    $product = App\Models\Product::create(['category_id' => App\Models\Category::create(['slug' => 'locks' . $invoiceId, 'name' => 'Locks'])->id,
        'name' => 'Locks', 'slug' => 'locks' . $invoiceId]);
    $plan = $product->plans()->create(['name' => 'Monthly', 'type' => 'recurring', 'billing_unit' => 'month', 'billing_period' => 1]);
    $service = App\Models\Service::create(['user_id' => $userId, 'product_id' => $product->id, 'plan_id' => $plan->id, 'price' => 20,
        'currency_code' => 'USD', 'quantity' => 1, 'status' => 'active']);
    $invoice->items()->update(['reference_type' => App\Models\Service::class, 'reference_id' => $service->id]);
}
// Stripe as the requests see it: Pay creates one intent per invoice, a refund of a receipt return fails, so the return becomes account credit, and a confirmation of pi_401 is declined. Each charge's fee is 0.50 USD (intentOf).
$GLOBALS['stripeHandler'] = function ($verb, $path, $data) {
    static $declined = false;
    if ($verb === 'get' && preg_match('#^/customers/(cus_\d+)$#', $path, $id)) return ['id' => $id[1]];
    if ($verb === 'post' && $path === '/customer_sessions') return ['client_secret' => 'cuss_' . $data['customer']];
    if ($verb === 'post' && $path === '/payment_intents') return ['id' => 'pi_' . $data['metadata']['invoice_id'], 'status' => 'requires_payment_method',
        'amount' => $data['amount'], 'amount_received' => 0, 'currency' => strtolower($data['currency']), 'customer' => $data['customer'],
        'confirmation_method' => 'automatic', 'payment_method_types' => $data['allowed_payment_method_types'], 'latest_charge' => null,
        'client_secret' => 'pi_secret', 'metadata' => $data['metadata']];
    if (preg_match('#^/payment_intents/pi_(\d+)(/confirm)?$#', $path, $id)) {
        // Invoice 401 is paid with Pay now; every other intent has succeeded, overpaying 6xx invoices.
        if ($id[1] !== '401') return intentOf((int) $id[1], 'succeeded', $id[1][0] === '6' ? 3000 : 2000);
        $intent = intentOf(401, 'requires_payment_method');
        [$intent->latest_charge, $intent->payment_method] = [null, 'pm_401']; // Stripe keeps the Create's saved card.
        if (($id[2] ?? '') === '/confirm') $declined = true;
        if ($declined) $intent->last_payment_error = (object) ['code' => 'card_declined', 'decline_code' => 'insufficient_funds'];
        if (($id[2] ?? '') === '/confirm') throw new StripeFixtureError(402, ['error' => ['code' => 'card_declined', 'decline_code' => 'insufficient_funds']]);
        return $intent;
    }
    if (preg_match('#^/payment_methods/(pm_(\\d+))$#', $path, $id)) return ['id' => $id[1], 'customer' => 'cus_' . ($id[2] === '401' ? 7 : $id[2]),
        'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'fingerprint' => 'card_' . $id[2], 'exp_year' => 2030, 'exp_month' => 5]];
    if ($verb === 'get' && $path === '/refunds') return ['has_more' => false, 'data' => []];
    if ($verb === 'get' && preg_match('#^/refunds/re_(\d+)$#', $path, $id)) return ['id' => 're_' . $id[1], 'payment_intent' => 'pi_' . $id[1],
        'currency' => 'usd', 'amount' => 2000, 'status' => 'succeeded', 'created' => time()];
    if ($verb === 'post' && $path === '/refunds') return ['id' => 're_' . $data['payment_intent'], 'payment_intent' => $data['payment_intent'],
        'amount' => (int) $data['amount'], 'currency' => 'usd', 'status' => 'failed', 'metadata' => $data['metadata']];
    throw new RuntimeException('Unexpected Stripe request: ' . $verb . ' ' . $path);
};
// Cases: seed (driver), A and B (worker processes), where A pauses, and the rows both must leave behind.
$attempt = fn (int $user, int $invoice) => checkoutCommand((object) ['id' => $invoice, 'user' => User::find($user)]);
$rows = fn (int $invoice) => DB::table('invoice_transactions')->where('invoice_id', $invoice)->orderBy('id')->get(['amount', 'status', 'is_credit_transaction'])
    ->map(fn ($row) => [(float) $row->amount, $row->status, (bool) $row->is_credit_transaction])->all();
$payAndSave = function ($gateway, int $userId, int $invoiceId) {
    config(['cache.default' => 'database']);
    Illuminate\Support\Facades\Event::listen(Illuminate\Log\Events\MessageLogged::class, fn ($event) => fwrite(STDERR, $event->message . ' ' . json_encode($event->context) . "\n"));
    auth()->login(User::find($userId));
    $page = $gateway->finishPayment(Illuminate\Http\Request::create('/', 'GET', ['invoice' => $invoiceId,
        'payment_intent' => 'pi_' . $invoiceId, 'payment_intent_client_secret' => 'pi_secret']));
    return $page instanceof Illuminate\Http\RedirectResponse ? 'redirect' : $page->getData()['message'];
};
$defaultStripe = $GLOBALS['stripeHandler'];
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($defaultStripe) {
    if (preg_match('#^/payment_methods/pm_(80[12])$#', $path, $id)) return [ 'id' => 'pm_' . $id[1], 'customer' => 'cus_' . ($id[1] === '801' ? 7 : 8), 'type' => 'card',
        'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 5, 'exp_year' => 2030, 'fingerprint' => 'fingerprint' . $id[1]], 'allow_redisplay' => 'always'];
    $answer = $defaultStripe($verb, $path, $data, $request);
    if ($verb === 'get' && preg_match('#^/payment_intents/pi_(80[12])$#', $path, $id)) {
        [$answer->metadata->ae_stripe_consent, $answer->metadata->ae_stripe_consent_version] = ['1', 'off_session_v3'];
        $answer->metadata->ae_stripe_consent_at = (string) time();
        $answer->payment_method = 'pm_' . $id[1];
        $answer->payment_method_options = (object) ['card' => (object) ['setup_future_usage' => 'off_session']];
    }
    return $answer;
};
function invoiceStaff(): void
{
    $role = App\Models\Role::create(['name' => 'Invoice staff', 'permissions' => ['admin.invoices.viewAny', 'admin.invoices.view', 'admin.invoices.update']]);
    foreach ([7, 8] as $id) User::find($id)->update(['role_id' => $role->id]);
}
function pendingNotice(string $kind, string $title = 'Queued payment notice', array $recipients = [7]): void
{
    if (!User::find(7)->role_id) invoiceStaff();
    $scope = $kind === 'ae_stripe_payment_refused' ? ['invoice_id' => 591]
        : ['staff_scope' => $kind === 'ae_stripe_access_refused' ? 'gateway' : 'invoice'];
    invoke($GLOBALS['gateway'], 'storePaymentNotices', ['kind' => $kind, 'source' => bin2hex(random_bytes(16))],
        array_map(fn ($id) => ['user_id' => $id, 'title' => $title, 'body' => 'Fixture', 'url' => '/'] + $scope, $recipients));
}
function dueNotices(): void
{
    DB::table('ae_stripe_outbox')->where('state', 'pending')->update(['next_at' => 0]);
}
function noticeCount(string $event, bool $sent): int
{
    return DB::table('ae_stripe_outbox')->where('kind', 'like', $event . ':%')->get()->groupBy('source')
        ->filter(fn ($rows) => $rows->every(fn ($row) => in_array($row->state, ['sent', 'skipped'], true)) === $sent)->count();
}
require __DIR__ . '/mariadb-locks-outbox.php';
require __DIR__ . '/mariadb-locks-notices.php';
require __DIR__ . '/mariadb-locks-payments.php';
require __DIR__ . '/mariadb-locks-outbox-changes.php';
require __DIR__ . '/mariadb-locks-core-payments.php';
require __DIR__ . '/mariadb-locks-victims.php';
require __DIR__ . '/mariadb-locks-ledger.php';
// Verify native nullability changes with AE's populated key, and AE rollback/reinstall.
if ($install) {
    // Tripwire: AE's receipt key depends on these native columns. A Paymenter pin that changes one fails here.
    $shape = DB::table('information_schema.columns')->where('table_schema', DB::getDatabaseName())
        ->where('table_name', 'invoices')->whereIn('column_name', ['id', 'user_id', 'currency_code'])
        ->selectRaw('column_name as name, data_type as type, column_type as full, character_maximum_length as size, '
            . 'is_nullable as nullable')->orderBy('column_name')->get()
        ->map(fn ($c) => implode(':', [$c->name, $c->type, str_contains($c->full, 'unsigned') ? 'unsigned' : '',
            $c->size, $c->nullable]))->all();
    check($shape === ['currency_code:varchar::3:NO', 'id:bigint:unsigned::NO', 'user_id:bigint:unsigned::YES'],
        'Native invoice columns keyed by AE changed; update the receipt key before bumping Paymenter');
    customerInvoice(9, 6015);
    $entry = ['payment_intent_id' => 'schema_fixture', 'kind' => 'allocation', 'allocation_key' => 'excess',
        'amount_minor' => 1000, 'state' => 'reserved', 'updated_at' => time()];
    try {
        DB::table('ae_stripe_receipt_entries')->insert($entry);
        throw new LogicException('Receipt entry accepted without a receipt');
    } catch (Illuminate\Database\QueryException $e) {
        check($e->errorInfo[1] === 1452, 'InnoDB refuses an entry without its receipt');
    }
    DB::table('ae_stripe_receipts')->insert(['intent_id' => 'schema_fixture', 'invoice_id' => 6015, 'user_id' => 9,
        'currency_code' => 'USD', 'received_minor' => 3000]);
    DB::table('ae_stripe_receipt_entries')->insert($entry);
    try {
        DB::table('ae_stripe_receipts')->where('intent_id', 'schema_fixture')->delete();
        throw new LogicException('Receipt deletion accepted with an allocation');
    } catch (Illuminate\Database\QueryException $e) {
        check($e->errorInfo[1] === 1451, 'InnoDB retains the receipt of an allocation');
    }
    $nativeMigration = require database_path('migrations/2026_05_15_140242_change_default_invoice_status_to_draft.php');
    $nativeMigration->down();
    $nativeMigration->up();
    check(Schema::hasForeignKey('ae_stripe_receipts', ['invoice_id', 'user_id', 'currency_code'])
        && DB::table('ae_stripe_receipts')->where('intent_id', 'schema_fixture')->value('currency_code') === 'USD',
        'Native nullable user migration preserves receipt binding');
}
// Install once, then run each case in its own process. Every worker has its own copy of the installed database, so no
// case sees the rows, locks or identities of a case that runs beside it.
if ($install && getenv('PAY_TEST_CGROUP')) {
    require_once __DIR__ . '/Support/case-pool.php';
    $only = getenv('PAY_MARIADB_CASE') ? explode(',', getenv('PAY_MARIADB_CASE')) : array_keys($cases);
    $command = [getenv('PAYMENTER_TEST_PHP') ?: PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/entered.php', '-d', 'memory_limit=256M', __FILE__, 'case'];
    // The first worker uses the installed database itself. The copies are made at once, because each waits on the disk.
    $installed = DB::getDatabaseName();
    $database = fn (int $worker) => $worker === 1 ? $installed : $installed . '_' . $worker;
    DB::disconnect();
    $copies = [];
    for ($worker = 2; $worker <= caseWorkers(); ++$worker) {
        if (($pid = pcntl_fork()) === 0) { copyDatabase($database($worker)); exit(0); }
        $copies[] = $pid;
    }
    foreach ($copies as $pid) {
        if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) throw new RuntimeException('A database copy for a worker failed.');
    }
    $failed = runCases('mariadb', array_map(fn ($name) => ['mariadb-' . $name, [], [...$command, $name]], array_intersect(array_keys($cases), $only)), getenv(),
        fn ($worker) => ['PAY_MARIADB_DATABASE' => $database($worker)], function (string $output) use (&$count) {
            $passed = preg_match('/PASS: ([0-9]+) MariaDB lock assertions\s*$/', $output, $match) ? (int) $match[1] : 0;
            $count += $passed;
            return $passed > 0;
        });
    if ($failed) throw new RuntimeException('MariaDB cases failed: ' . implode(', ', $failed));
    echo "PASS: $count MariaDB lock assertions\n";
    return;
}

function runWorker(array $case, string $role, $input, $output): void
{
    $GLOBALS['workerInput'] = $input;
    $GLOBALS['workerOutput'] = $output;
    if (isset($case['timeout'])) DB::statement('set session innodb_lock_wait_timeout = ' . (int) $case['timeout']);
    if ($role === 'b' && !empty($case['prepared_b'])) {
        pauseBefore('/^final-save$/');
        $userLocks = 0;
        DB::connection()->beforeExecuting(function ($sql) use (&$userLocks) {
            if (preg_match('/^select .* from `ae_stripe_locks`.*for update$/', $sql) && ++$userLocks === 7) pausePoint('final-save');
        });
    }
    if ($role === 'a') pauseBefore($case['pause']);
    fwrite($output, 'ready ' . DB::selectOne('select connection_id() as id')->id . "\n"); fflush($output);
    if (fgets($input) === false) throw new RuntimeException('The driver stopped before this session ran.');
    try { $result = ['ok' => $case[$role]($GLOBALS['gateway'])]; } catch (Throwable $e) { $result = ['error' => get_class($e) . ': ' . $e->getMessage()]; }
    fwrite($output, 'done ' . json_encode($result + ['deadlocks' => $GLOBALS['deadlocks']]) . "\n");
}
if (($argv[1] ?? null) === 'worker') {
    runWorker($cases[$argv[2]], $argv[3], STDIN, STDOUT);
    exit(0);
}
/** Each case driver is freshly booted. Copy that unseeded process before either worker can see a fixture.
 * Disconnect before the fork so each process opens its own PDO session. The app and its writable
 * directories are private to each worker; the immutable pinned source and vendor files stay linked. */
function forkCaseWorkers(array $roles, array $case, string $release): array
{
    DB::disconnect();
    $workers = [];
    foreach ($roles as $role) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) throw new RuntimeException('Could not open worker channel.');
        [$parent, $child] = $pair;
        $pid = pcntl_fork();
        if ($pid === -1) throw new RuntimeException('Could not fork worker.');
        if ($pid === 0) {
            fclose($parent);
            foreach ($workers as $worker) fclose($worker[1]);
            app()->setBasePath(TemporaryRoot::paymenter($release, 'ae-stripe-mariadb-'));
            $compiled = storage_path('framework/views');
            config(['view.compiled' => $compiled]);
            // Boot resolves Blade and registers its directives. Retain that compiler, but move its writable cache.
            $compiler = app('blade.compiler');
            (new ReflectionProperty($compiler, 'cachePath'))->setValue($compiler, $compiled);
            DB::statement('set session innodb_lock_wait_timeout = 20');
            runWorker($case, $role, $child, $child);
            fclose($child);
            exit(0);
        }
        fclose($child);
        $workers[$role] = [null, $parent, $parent, null, $pid];
    }
    DB::statement('set session innodb_lock_wait_timeout = 20');
    return $workers;
}
/** The next line a worker writes, or null when $stop() becomes true first. Fails after 30 seconds. */
function workerLine(array $worker, ?callable $stop = null): ?string
{
    for ($deadline = microtime(true) + 30; microtime(true) < $deadline;) {
        $read = [$worker[2]]; $none = null;
        if (stream_select($read, $none, $none, 0, 50000)) return rtrim((string) fgets($worker[2]), "\n");
        if ($stop && $stop()) return null;
    }
    throw new RuntimeException('A worker stopped answering.');
}
/** Empty the fixture tables. Row ids continue from the case before, so a case reads the ids it needs: resetting a
 * counter is a schema change, and the disk makes each one slow. */
function resetFixtureTables(): void
{
    $tables = ['ae_stripe_payment_reviews', 'ae_stripe_outbox', 'ae_stripe_receipt_entries', 'ae_stripe_receipts', 'ae_stripe_attempts', 'ae_stripe_renewals', 'ae_stripe_locks', 'invoice_transactions', 'ae_stripe_transaction_methods', 'ae_stripe_payment_fees', 'credits', 'audits', 'notifications',
        'ae_stripe_customer_claims', 'ae_stripe_setup_claims',
        'ae_stripe_card_removals', 'ae_stripe_card_reservations', 'ae_stripe_card_methods', 'ae_stripe_card_saves', 'ae_stripe_auto_pay', 'ae_stripe_auto_pay_pending', 'ae_stripe_service_holds', 'billing_agreements', 'properties', 'adjustment_notes', 'invoice_items', 'invoices', 'service_upgrades', 'services', 'prices', 'plans', 'product_upgrades', 'products', 'categories', 'users', 'roles'];
    DB::statement('set foreign_key_checks = 0');
    try {
        // The fixture tables have no delete triggers. Clear them in one transaction.
        DB::transaction(function () use ($tables) { foreach ($tables as $table) DB::table($table)->delete(); });
    } finally {
        DB::statement('set foreign_key_checks = 1');
    }
}
$php = getenv('PAYMENTER_TEST_PHP') ?: PHP_BINARY;
foreach ($cases as $name => $case) {
    if (($argv[1] ?? null) === 'case' && $name !== ($argv[2] ?? null)) continue;
    if (getenv('PAY_MARIADB_CASE') && !in_array($name, explode(',', getenv('PAY_MARIADB_CASE')), true)) continue;
    $roles = !empty($case['prepared_b']) ? ['b', 'a'] : ['a', 'b'];
    $workers = ($argv[1] ?? null) === 'case' && function_exists('pcntl_fork') ? forkCaseWorkers($roles, $case, $release) : [];
    resetFixtureTables();
    DB::table('settings')->where('key', 'ae_stripe_webhook_continuity')->delete();
    App\Models\Gateway::where('extension', 'AeStripe')->update(['enabled' => true]);
    $case['seed']();
    if (!$workers) foreach ($roles as $role) {
        $process = proc_open([$php, '-d', 'auto_prepend_file=' . __DIR__ . '/entered.php', '-d', 'memory_limit=256M', __FILE__, 'worker', $name, $role],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes); // Errors go to the inherited stderr; passing it would rewind a log file.
        $workers[$role] = [$process, $pipes[0], $pipes[1]];
    }
    // Both sessions boot at once; each starts its request only when told, the first until its pause point.
    foreach ($roles as $role) {
        $workers[$role][3] = (int) substr(workerLine($workers[$role]), 6);
        fwrite($workers[$role][1], "run\n");
        if ($role === 'b' && !empty($case['prepared_b'])) check(workerLine($workers['b']) === 'paused', $name . ': B prepares consent before its final save locks');
        if ($role === 'a') check(($line = workerLine($workers['a'])) === 'paused', $name . ': request A reaches its pause point: ' . $line);
    }
    // B runs until it finishes or waits on a lock that A holds. InnoDB can omit a waiting session. One-second
    // cases identify the exact locking statement on A's row; older cases also allow a statement running for 1.5s.
    $waiting = fn () => (bool) DB::selectOne("select count(*) as n from information_schema.innodb_trx where trx_mysql_thread_id = ? and trx_state = 'LOCK WAIT'", [$workers['b'][3]])->n
        || (!empty($case['blocked_sql']) && preg_match($case['blocked_sql'], DB::selectOne('select info from information_schema.processlist where id = ?', [$workers['b'][3]])?->info ?? ''))
        || (bool) DB::selectOne("select count(*) as n from information_schema.processlist where id = ? and command in ('Query', 'Execute') and time_ms > 1500", [$workers['b'][3]])->n;
    if (!empty($case['prepared_b'])) fwrite($workers['b'][1], "go\n");
    $early = workerLine($workers['b'], $waiting);
    fwrite($workers['a'][1], "go\n");
    for ($round = 1; $round < ($case['rounds'] ?? 1); ++$round) {
        check(workerLine($workers['b']) === 'paused', $name . ': winner waits for the next settlement attempt');
        check(workerLine($workers['a']) === 'paused', $name . ': the next settlement attempt holds the invoice');
        fwrite($workers['b'][1], "go\n");
        check(workerLine($workers['b'], $waiting) === null, $name . ': winner waits on the next victim invoice lock');
        fwrite($workers['a'][1], "go\n");
    }
    $results = ['a' => json_decode(substr(workerLine($workers['a']), 5), true), 'b' => json_decode(substr($early ?? workerLine($workers['b']), 5), true)];
    foreach ($workers as $worker) {
        fclose($worker[1]);
        if (isset($worker[4])) {
            pcntl_waitpid($worker[4], $status);
            if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) throw new RuntimeException('A worker did not exit cleanly.');
        } else {
            fclose($worker[2]); proc_close($worker[0]);
        }
    }
    echo $name . ': B ' . ($early === null ? 'waited on A' : 'finished while A was paused') . "\n";
    echo $name . ': requests ' . json_encode($results) . '; deadlocks=' . ($deadlocks = array_sum(array_column($results, 'deadlocks'))) . "\n";
    if (!empty($case['prepared_b'])) echo $name . ': saved_cards=' . DB::table('billing_agreements')->count()
        . '; paid_invoices=' . Invoice::where('status', 'paid')->count() . "\n";
    check(($early === null) === !empty($case['waits']), $name . ': B ' . (empty($case['waits']) ? 'never waits on A' : 'waits on A'));
    check(isset($results['a']['ok'], $results['b']['ok']), $name . ': both requests finish: ' . json_encode($results));
    check($deadlocks === ($case['deadlocks'] ?? 0), $name . ': InnoDB reports ' . ($case['deadlocks'] ?? 0) . ' deadlocks between the two');
    check($case['check']($results), $name . ': each request leaves its own rows, once: ' . json_encode($results));
}
echo "PASS: $count MariaDB lock assertions\n";
