<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Boots the cached Paymenter release on in-memory SQLite with AeStripe installed. Real models,
// listeners, query builder and HTTP client; only Stripe responses are fixtures.
use Illuminate\Database\Events\{QueryExecuted, TransactionCommitted, TransactionRolledBack};
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{DB, Http, Schema};
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

$release = getenv('PAY_NATIVE_PINNED_APP') ?: getenv('PAYMENTER_TEST_APP');
if (!$release || !is_file($release . '/vendor/autoload.php')) throw new RuntimeException('A cached Paymenter test release is required (PAYMENTER_TEST_APP).');
require_once __DIR__ . '/temporary-root.php';
require_once __DIR__ . '/fixtures/checkout-command.php';
$root = TemporaryRoot::create('ae-stripe-native-');
foreach (['bootstrap/cache', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'extensions/Gateways'] as $path) mkdir($root . '/' . $path, 0700, true);
foreach (['app', 'config', 'database', 'routes', 'vendor', 'resources', 'public', 'themes', 'lang'] as $path) symlink($release . '/' . $path, $root . '/' . $path);
foreach (['bootstrap/app.php', 'bootstrap/providers.php', 'composer.json'] as $path) copy($release . '/' . $path, $root . '/' . $path);
foreach (['APP_ENV' => 'testing', 'APP_KEY' => 'base64:' . base64_encode(str_repeat('t', 32)), 'APP_URL' => 'https://paymenter.example.com',
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync',
    'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null', 'APP_TELEMETRY_ENABLED' => 'false'] as $key => $value) {
    putenv($key . '=' . $value); $_ENV[$key] = $_SERVER[$key] = $value;
}
require $release . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
// The console bootstrap renders uncaught errors and exits 0; a failed check must fail the run.
set_exception_handler(function (Throwable $e) { fwrite(STDERR, $e . "\n"); exit(1); });
require_once $release . '/app/Classes/helpers.php';
config(['hashing.bcrypt.rounds' => 4, 'audit.enabled' => false, 'settings.mail_disabled' => true, 'settings.default_currency' => 'USD',
    'settings.tax_enabled' => false, 'app.version' => 'development']);
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') throw new RuntimeException('In-memory fixture required.');
Http::preventStrayRequests();
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
foreach (glob(__DIR__ . '/../extension/AeStripe/database/migrations/*.php') as $migration) (require $migration)->up();
foreach (['default_currency' => 'USD', 'tax_enabled' => '0', 'mail_disabled' => '1'] as $key => $value) {
    App\Models\Setting::withoutEvents(fn () => App\Models\Setting::create(['key' => $key, 'value' => $value]));
}
foreach (['USD' => '$', 'EUR' => '€', 'JPY' => '¥', 'ISK' => 'kr', 'UGX' => 'USh'] as $code => $prefix) {
    App\Models\Currency::create(['code' => $code, 'name' => $code, 'format' => '1,000.00', 'prefix' => $prefix]);
}
App\Models\Invoice::creating(function ($invoice) { $invoice->send_create_email = false; });

// SQLite has no row locks. Render them as SQL comments so tests can prove which rows a
// transaction locked, exactly as MariaDB would receive them.
$connection = DB::connection();
$connection->setQueryGrammar(new class($connection) extends SQLiteGrammar {
    protected function compileLock(Builder $query, $value) { return is_string($value) ? '/* ' . $value . ' */' : ($value ? '/* for update */' : '/* lock in share mode */'); }
});
$GLOBALS['nativeLocks'] = []; $GLOBALS['nativeScopes'] = [];
Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionBeginning::class, function () {
    if (DB::transactionLevel() === 1) { $GLOBALS['nativeLocks'] = []; $GLOBALS['nativeScopes'] = []; }
});
$GLOBALS['nativeBeforeWrite'] = [];
$GLOBALS['nativeAfterCommit'] = null;
DB::listen(function (QueryExecuted $query) {
    if (DB::transactionLevel() > 0 && str_contains($query->sql, '/* for update */') && preg_match('/ from "([a-z_]+)"/', $query->sql, $table)) {
        $GLOBALS['nativeLocks'][$table[1]] = true;
        if ($table[1] === 'ae_stripe_locks') $GLOBALS['nativeScopes'][$query->bindings[0]] = true;
    }
});
Illuminate\Support\Facades\Event::listen(TransactionCommitted::class, function () {
    if (DB::transactionLevel() === 0) { $GLOBALS['nativeLocks'] = []; $GLOBALS['nativeScopes'] = []; }
    if ($hook = $GLOBALS['nativeAfterCommit']) { $GLOBALS['nativeAfterCommit'] = null; $hook(); }
});
Illuminate\Support\Facades\Event::listen(TransactionRolledBack::class, function () { if (DB::transactionLevel() === 0) { $GLOBALS['nativeLocks'] = []; $GLOBALS['nativeScopes'] = []; } });
/** Column values of one INSERT or UPDATE statement, or null for other statements. */
function nativeWrite(string $sql, array $bindings): ?array
{
    if (preg_match('/^insert(?: or ignore)? into "([a-z_]+)" \(([^)]*)\) values/', $sql, $match)) {
        $columns = array_map(fn ($c) => trim($c, ' "'), explode(',', $match[2]));
        return [$match[1], array_combine($columns, array_slice($bindings, 0, count($columns)))];
    }
    if (preg_match('/^update "([a-z_]+)" set (.+?) where /', $sql, $match)) {
        preg_match_all('/"([a-z_]+)" = \?/', $match[2], $columns);
        return [$match[1], array_combine($columns[1], array_slice($bindings, 0, count($columns[1])))];
    }
    return null;
}
$connection->beforeExecuting(function ($sql, $bindings) {
    $level = DB::transactionLevel();
    $locked = str_contains($sql, '/* for update */');
    // Guards that MariaDB and the payment design require but SQLite cannot enforce.
    if (str_starts_with($sql, 'insert into "audits"') && $level === 0) throw new RuntimeException('Review record lock missing');
    // A plain review read sees every record only under the owner lock that every review writer holds.
    if (preg_match('/^select .* from "audits"/', $sql) && $level > 0 && !$locked) {
        $type = nativePredicate($sql, $bindings, 'auditable_type');
        $id = nativePredicate($sql, $bindings, 'auditable_id');
        $owner = $type === App\Models\Invoice::class ? DB::table('invoices')->where('id', $id)->value('user_id') : null;
        if (!($type === App\Models\Gateway::class ? holdsScope('gateway') : holdsOwnerScope($owner))) {
            throw new RuntimeException('Review guard needs the owner lock');
        }
    }
    // Existing settlements identify their invoice owner; an absent settlement still requires a user scope.
    if (preg_match('/^select .* from "invoice_transactions" where "transaction_id" = \? and "status" = \?/', $sql) && $level > 0 && !$locked) {
        $owner = DB::table('invoice_transactions')->join('invoices', 'invoices.id', '=', 'invoice_transactions.invoice_id')
            ->where('transaction_id', $bindings[0])->value('invoices.user_id');
        if (!holdsOwnerScope($owner)) throw new RuntimeException('Settlement guard needs the owner lock');
    }
    if (preg_match('/^select .* from "ae_stripe_receipt_entries"/', $sql) && $locked && $level === 0) throw new RuntimeException('Return read needs transaction');
    if (preg_match('/^update "invoice_transactions" set "(?:refunded_amount|amount)" = \? where "id" = \?$/', $sql) && !holdsOwnerScope(DB::table('invoice_transactions')->join('invoices', 'invoices.id', '=', 'invoice_transactions.invoice_id')
            ->where('invoice_transactions.id', $bindings[1])->value('invoices.user_id'))) {
        throw new RuntimeException('Receipt projection requires payment locks');
    }
    if (!$write = nativeWrite($sql, $bindings)) return;
    [$table, $values] = $write;
    if ($table === 'ae_stripe_receipts' && !holdsOwnerScope($values['user_id'])) throw new RuntimeException('Return write needs owner lock');
    if ($table === 'ae_stripe_receipt_entries') {
        if (isset($values['payment_intent_id']) && !holdsOwnerScope(DB::table('ae_stripe_receipts')
            ->where('intent_id', $values['payment_intent_id'])->value('user_id'))) throw new RuntimeException('Return write needs owner lock');
        if (strlen((string) ($values['return_key'] ?? '')) > 74) throw new Illuminate\Database\QueryException('sqlite', $sql, $bindings, new PDOException('Data too long for column return_key'));
    }
    foreach ($GLOBALS['nativeBeforeWrite'][$table] ?? [] as $hook) $hook($values, $sql);
});

/** Run a hook before each write to a table; the hook may throw to interrupt the statement. */
function beforeWrite(string $table, ?callable $hook): void
{
    if ($hook) $GLOBALS['nativeBeforeWrite'][$table][] = $hook; else unset($GLOBALS['nativeBeforeWrite'][$table]);
}
/** Whether the open transaction holds a row lock on this table. */
function holdsLock(string $table): bool { return DB::transactionLevel() > 0 && isset($GLOBALS['nativeLocks'][$table]); }
/** Value of an equality predicate, accounting for bindings before it. */
function nativePredicate(string $sql, array $bindings, string $column): mixed
{
    $at = strpos($sql, '"' . $column . '" = ?');
    return $at === false ? null : ($bindings[substr_count(substr($sql, 0, $at), '?')] ?? null);
}
function holdsScope(string $scope): bool { return DB::transactionLevel() > 0 && isset($GLOBALS['nativeScopes'][$scope]); }
function holdsOwnerScope($owner): bool
{
    if ($owner !== null) return holdsScope('user:' . $owner);
    foreach ($GLOBALS['nativeScopes'] as $scope => $held) if (str_starts_with($scope, 'user:') && holdsScope($scope)) return true;
    return false;
}
/** Run once after the next committed transaction, as if its acknowledgement were lost. */
function afterNextCommit(callable $hook): void { $GLOBALS['nativeAfterCommit'] = $hook; }

// Row lock order and interleavings. Each locking read is logged by table before it runs. A hook set with
// beforeLock() runs once, just before the next locking read of its table, as another process that commits first.
$GLOBALS['nativeLockLog'] = [];
$GLOBALS['nativeBeforeLock'] = [];
$connection->beforeExecuting(function ($sql) {
    if (!str_contains($sql, '/* for update */') || !preg_match('/^select .*? from "([a-z_]+)"/', $sql, $table)) return;
    if ($hook = $GLOBALS['nativeBeforeLock'][$table[1]] ?? null) { unset($GLOBALS['nativeBeforeLock'][$table[1]]); $hook(); }
    $GLOBALS['nativeLockLog'][] = $table[1];
});
/** Tables locked for update, in statement order, since the process started. */
function lockLog(): array { return $GLOBALS['nativeLockLog']; }
/** Run a hook once, just before the next row lock on this table. */
function beforeLock(string $table, callable $hook): void { if ($table === 'users') $table = 'ae_stripe_locks'; $GLOBALS['nativeBeforeLock'][$table] = $hook; }
// Log entries as [level, message, context]; the null log channel still dispatches each entry.
$GLOBALS['nativeLog'] = [];
Illuminate\Support\Facades\Event::listen(Illuminate\Log\Events\MessageLogged::class, function ($entry) { $GLOBALS['nativeLog'][] = [$entry->level, $entry->message, $entry->context]; });
/** Warnings logged since the process started, as [message, context]. */
function warnings(): array
{
    return array_values(array_map(fn ($entry) => [$entry[1], $entry[2]], array_filter($GLOBALS['nativeLog'], fn ($entry) => $entry[0] === 'warning')));
}

$count = 0;
function check($value, $label) {
    global $count;
    if (!$value) throw new RuntimeException($label);
    ++$count;
}
/** Expect an exception message; native aborts compare as "HTTP <status>". */
function rejects($callback, $message) {
    try { $callback(); } catch (Throwable $e) {
        $actual = $e instanceof HttpExceptionInterface ? 'HTTP ' . $e->getStatusCode() : $e->getMessage();
        if ($actual !== $message) throw new RuntimeException('Expected: ' . $message . '; got: ' . $actual, 0, $e);
        ++$GLOBALS['count']; return;
    }
    throw new RuntimeException('Expected: ' . $message);
}
function invoke($gateway, $method, ...$args) { return (new ReflectionMethod($gateway, $method))->invoke($gateway, ...$args); }
function eventRequest($object, $time = null, $type = 'payment_intent.succeeded') {
    if (str_starts_with($type, 'charge.') && !str_starts_with($type, 'charge.dispute.')) $object = (object) array_merge(['paid' => true, 'status' => 'succeeded'], (array) $object);
    $body = json_encode(['api_version' => StripeRequest::API_VERSION, 'type' => $type, 'data' => ['object' => $object]]);
    $time ??= time();
    return Illuminate\Http\Request::create('/extensions/ae-stripe/webhook', 'POST', [], [], [],
        ['HTTP_STRIPE_SIGNATURE' => 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, 'whsec_test')], $body);
}

/** A Stripe API error response; the client raises a real RequestException for it. */
class StripeFixtureError extends RuntimeException
{
    public function __construct(public int $status, public array $body = []) { parent::__construct('Stripe fixture HTTP ' . $status); }
}
// Stripe fixtures: $handler($verb, $path, $data, $request) returns an object/array or throws.
$GLOBALS['stripeHandler'] = fn ($verb, $path) => throw new RuntimeException('Unexpected HTTP request: ' . $path);
$GLOBALS['stripeCalls'] = [];
Http::fake(function ($request) {
    $path = substr(strtok($request->url(), '?'), strlen('https://api.stripe.com/v1'));
    $verb = strtolower($request->method());
    $data = $request->data();
    if (!$data && ($query = parse_url($request->url(), PHP_URL_QUERY))) parse_str($query, $data);
    // Stripe parses form integers; metadata values stay strings.
    $typed = function ($value, $key = null) use (&$typed) {
        if ($key === 'metadata') return $value;
        if (is_array($value)) { foreach ($value as $k => $v) $value[$k] = $typed($v, $k); return $value; }
        return is_string($value) && preg_match('/^(0|-?[1-9][0-9]*)$/D', $value) ? (int) $value : $value;
    };
    $data = $typed($data);
    $headers = array_map(fn ($values) => $values[0] ?? null, $request->headers());
    $GLOBALS['stripeCalls'][] = [$verb, $path, $data, $headers];
    try { $value = ($GLOBALS['stripeHandler'])($verb, $path, $data, $request); }
    catch (StripeFixtureError $e) { return Http::response($e->body, $e->status); }
    catch (ConnectionException $e) { return Http::failedConnection($e->getMessage())($request); }
    // Encode the body directly so empty Stripe objects stay objects.
    return Http::response(json_encode($value, JSON_THROW_ON_ERROR), 200, ['Content-Type' => 'application/json']);
});
/** Idempotency key of a fixture request. */
function idempotencyKey($request): ?string { return $request->header('Idempotency-Key')[0] ?? null; }

/** Native ledger as invoice:transaction => gateway, amount, status, credit flag. */
function payments(): array
{
    $rows = [];
    foreach (App\Models\InvoiceTransaction::with('gateway')->orderBy('id')->get() as $row) {
        $rows[$row->invoice_id . ':' . $row->transaction_id] = ['gateway' => $row->gateway?->extension, 'amount' => (float) $row->amount,
            'status' => $row->status->value ?? $row->status, 'is_credit_transaction' => (bool) $row->is_credit_transaction];
    }
    return $rows;
}
/** Account credit balances as user:currency => amount. */
function credits(): array
{
    $rows = [];
    foreach (App\Models\Credit::orderBy('id')->get() as $row) $rows[$row->user_id . ':' . strtolower($row->currency_code)] = (float) $row->amount;
    return $rows;
}
/** Raw row counts per ledger (invoice:transaction) and credit (user:currency) identity; the projections above keep one row per key. */
function moneyRows(): array
{
    $rows = ['payments' => [], 'credits' => []];
    foreach (DB::table('invoice_transactions')->orderBy('id')->get(['invoice_id', 'transaction_id']) as $row) {
        $key = $row->invoice_id . ':' . $row->transaction_id;
        $rows['payments'][$key] = ($rows['payments'][$key] ?? 0) + 1;
    }
    foreach (DB::table('credits')->orderBy('id')->get(['user_id', 'currency_code']) as $row) {
        $key = $row->user_id . ':' . strtolower($row->currency_code);
        $rows['credits'][$key] = ($rows['credits'][$key] ?? 0) + 1;
    }
    return $rows;
}
/** In-app notifications in creation order. */
function notices(): array { return App\Models\Notification::orderBy('id')->get(['user_id', 'title', 'body', 'url'])->map->toArray()->all(); }
/** Audit records in creation order, with decoded values. */
function audits(): array
{
    return App\Models\Audit::orderBy('id')->get()->map(fn ($a) => ['event' => $a->event, 'user_id' => $a->user_id,
        'auditable_id' => $a->auditable_id, 'old_values' => $a->old_values, 'new_values' => $a->new_values])->all();
}
/** Rows of an extension table keyed by the given columns. */
function tableRows(string $table, array $key): array
{
    $rows = [];
    foreach (DB::table($table)->orderBy('rowid')->get() as $row) $rows[implode(':', array_map(fn ($c) => $row->$c, $key))] = (array) $row;
    return $rows;
}

// Shared fixture: invoice owner 7 with Stripe customer cus_owner, staff 99 who can open
// invoices, gateways and audits, and the enabled AeStripe gateway.
$owner = App\Models\User::forceCreate(['id' => 7, 'first_name' => 'Test', 'last_name' => 'Owner', 'email' => 'user@example.test', 'password' => 'synthetic']);
$owner->properties()->create(['key' => 'stripe_id', 'value' => 'cus_owner']);
$staffRole = App\Models\Role::create(['name' => 'Staff', 'permissions' => ['admin.invoices.viewAny', 'admin.invoices.view', 'admin.invoices.update',
    'admin.gateways.viewAny', 'admin.gateways.update', 'admin.audit.viewAny']]);
$staff = App\Models\User::forceCreate(['id' => 99, 'first_name' => 'Staff', 'last_name' => 'Member', 'email' => 'staff@example.test', 'password' => 'synthetic', 'role_id' => $staffRole->id]);
$nativeGateway = App\Models\Gateway::create(['name' => 'AE Stripe', 'extension' => 'AeStripe', 'type' => 'gateway', 'enabled' => true]);
// Paymenter autoloads installed extensions from extensions/; this fixture loads AeStripe from the checkout the same way.
spl_autoload_register(function (string $class) {
    $prefix = 'Paymenter\\Extensions\\Gateways\\AeStripe\\';
    if (str_starts_with($class, $prefix) && is_file($file = __DIR__ . '/../extension/AeStripe/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php')) require $file;
});
// Webhook endpoint continuity is covered by its own suite; mark it current so sweeps make no account calls.
require_once __DIR__ . '/../extension/AeStripe/AeStripe.php';
$gateway = new Paymenter\Extensions\Gateways\AeStripe\AeStripe(['stripe_webhook_secret' => 'whsec_test', 'stripe_secret_key' => 'fake-secret']);
$gateway->boot();
auth()->login($owner);
/** A pending invoice for the owner with one item of the given total. */
function nativeInvoice(int $id, float $total = 20, string $currency = 'USD', ?string $number = null): App\Models\Invoice
{
    $invoice = App\Models\Invoice::forceCreate(['id' => $id, 'number' => $number, 'user_id' => 7, 'currency_code' => $currency,
        'status' => 'pending', 'due_at' => now()->addWeek()]);
    $invoice->items()->create(['quantity' => 1, 'price' => $total, 'description' => 'Fixture']);
    return $invoice->fresh();
}
/** An active service of the owner, for a Stripe subscription when one is named, billed by the given invoices. */
function nativeService(?string $subscriptionId, array $invoices = []): App\Models\Service
{
    static $plan;
    if (!$plan) {
        $category = App\Models\Category::create(['slug' => 'native-fixture', 'name' => 'Fixture']);
        $product = App\Models\Product::create(['category_id' => $category->id, 'name' => 'Fixture', 'slug' => 'native-fixture']);
        $plan = $product->plans()->create(['name' => 'Monthly', 'type' => 'recurring', 'billing_unit' => 'month', 'billing_period' => 1]);
        $plan->prices()->create(['currency_code' => 'USD', 'price' => 20]);
    }
    $service = App\Models\Service::create(['user_id' => 7, 'product_id' => $plan->priceable_id, 'plan_id' => $plan->id, 'price' => 20,
        'currency_code' => 'USD', 'quantity' => 1, 'status' => 'active', 'subscription_id' => $subscriptionId]);
    foreach ($invoices as $invoice) $invoice->items()->update(['reference_type' => App\Models\Service::class, 'reference_id' => $service->id]);
    return $service;
}

/** Saved method locks need a shared cache store; use the database store. */
function nativeSharedCache(): void
{
    config(['cache.default' => 'database']);
    foreach (['cache' => false, 'cache_locks' => true] as $table => $locks) if (!Schema::hasTable($table)) Schema::create($table, function ($schema) use ($locks) {
        $schema->string('key')->primary();
        if ($locks) $schema->string('owner'); else $schema->text('value');
        $schema->integer('expiration');
    });
}
/** A Stripe card of the owner's customer. */
function nativeCard(string $id, string $fingerprint = 'fp_same', int $month = 5): object
{
    return (object) ['id' => $id, 'customer' => 'cus_owner', 'type' => 'card', 'allow_redisplay' => 'unspecified',
        'card' => (object) ['fingerprint' => $fingerprint, 'brand' => 'visa', 'last4' => '4242', 'exp_month' => $month, 'exp_year' => 2030]];
}
/** A saved Visa agreement of the owner on AeStripe. A fixed creation time keeps ordering by ID. */
function nativeAgreement(int $id, string $reference, array $extra = []): App\Models\BillingAgreement
{
    return App\Models\BillingAgreement::forceCreate($extra + ['id' => $id, 'external_reference' => $reference, 'user_id' => 7,
        'gateway_id' => $GLOBALS['nativeGateway']->id, 'name' => 'Visa **** 4242', 'type' => 'visa', 'expiry' => '2030-05-31',
        'created_at' => '2026-10-01 12:00:00', 'updated_at' => '2026-10-01 12:00:00']);
}
/** Saved agreements, removed ones included, as reference => row. */
function agreements(): array { return tableRows('billing_agreements', ['external_reference']); }
/** A succeeded off-session setup of the given method, with the owner's consent. */
function nativeSetupIntent(string $name, string $method = 'pm_new'): object
{
    return (object) ['id' => 'seti_' . str_pad($name, 24, '0'), 'status' => 'succeeded', 'customer' => 'cus_owner', 'payment_method' => $method,
        'latest_attempt' => null, 'metadata' => (object) ['user_id' => '7', 'ae_stripe_gateway' => '1', 'is_billing_agreement' => '1',
            'ae_stripe_setup_consent' => 'off_session_v1', 'ae_stripe_setup_consent_user' => '7', 'ae_stripe_setup_consent_at' => '1700000000']];
}
/** Stripe fixture for the setup and the given methods: posts update redisplay, detach clears the customer. */
function nativeMethodHandler(array &$methods, ?object $setup = null): Closure
{
    return function ($verb, $path, $data) use (&$methods, $setup) {
        if ($setup && $path === '/setup_intents/' . $setup->id) return $setup;
        foreach ($methods as $id => $method) {
            if ($path === '/payment_methods/' . $id . '/detach') { $method->customer = null; return $method; }
            if ($path !== '/payment_methods/' . $id) continue;
            if ($verb === 'post') $method->allow_redisplay = $data['allow_redisplay'];
            return $method;
        }
        throw new RuntimeException('Unexpected saved method request: ' . $verb . ' ' . $path);
    };
}
/** Finish a saved method return; the notification it flashed. */
function setupReturn($gateway, object $setup): array
{
    $response = $gateway->setupAgreement(Illuminate\Http\Request::create('/extensions/ae-stripe/setup-agreement', 'GET', ['setup_intent' => $setup->id]));
    return $response->getSession()->pull('notification');
}
/** Run the duplicate card command as the console does: [exit code, output lines]. */
function dedupeCommand(bool $apply): array
{
    require_once __DIR__ . '/../extension/AeStripe/DeduplicateCardsCommand.php';
    $command = new Paymenter\Extensions\Gateways\AeStripe\DeduplicateCardsCommand;
    $command->setLaravel(app());
    $output = new Symfony\Component\Console\Output\BufferedOutput;
    $code = $command->run(new Symfony\Component\Console\Input\ArrayInput($apply ? ['--apply' => true] : []), $output);
    return [$code, array_values(array_filter(explode("\n", $output->fetch()), 'strlen'))];
}
/** The owner's properties other than the Stripe customer, as key => value. */
function ownerProperties(): array
{
    return App\Models\Property::where('model_type', App\Models\User::class)->where('model_id', 7)->where('key', '!=', 'stripe_id')
        ->orderBy('id')->pluck('value', 'key')->all();
}
/** Clear saved methods, services and the owner's properties other than the Stripe customer. */
function resetSavedMethods(): void
{
    DB::table('services')->delete();
    App\Models\BillingAgreement::withTrashed()->forceDelete();
    App\Models\Property::where('model_type', App\Models\User::class)->where('model_id', 7)->where('key', '!=', 'stripe_id')->delete();
}
