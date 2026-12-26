<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Offline fakes of the Paymenter models and helpers the extension calls. Loaded by tests/fakes.php.
namespace App\Models {
    class Query {
        private bool $currentRead = false;
        public function __construct(private $value, private ?string $model = null) {}
        public function first() { return $this->value; }
        public function exists() { return (bool) $this->value; }
        public function firstOrFail() { if (!$this->currentRead && $this->model === User::class && \Illuminate\Support\Facades\DB::$trackPaymentSnapshot && !\Illuminate\Support\Facades\DB::$readCommitted && \Illuminate\Support\Facades\DB::$locked) \Illuminate\Support\Facades\DB::$paymentSnapshot ??= \App\Helpers\ExtensionHelper::$payments; return $this->value ?? throw new \RuntimeException('Missing row'); }
        public function get() { return $this->value ? [$this->value] : []; }
        public function where($key, $value) { return $this; }
        public function lockForUpdate() { $this->currentRead = true; if ($this->model === Invoice::class && ($hook = \Illuminate\Support\Facades\DB::$beforeInvoiceLock)) { \Illuminate\Support\Facades\DB::$beforeInvoiceLock = null; $hook(); } if ($this->model === Service::class && ($hook = \Illuminate\Support\Facades\DB::$beforeServiceLock)) $hook(); if ($this->model === User::class && ($hook = \Illuminate\Support\Facades\DB::$beforeUserLock)) { \Illuminate\Support\Facades\DB::$beforeUserLock = null; $before = \App\Helpers\ExtensionHelper::$payments; $hook(); foreach (\App\Helpers\ExtensionHelper::$payments as $key => $row) if (($before[$key] ?? null) !== $row) \Illuminate\Support\Facades\DB::$concurrentPayments[$key] = $row; } if ($this->model === User::class) \Illuminate\Support\Facades\DB::$userLocked = true; \Illuminate\Support\Facades\DB::$locked = true; if ($this->model) \Illuminate\Support\Facades\DB::$modelLocks[] = $this->model; return $this; }
    }
    class Property {
        public static function where(...$args) { return new class {
            public function where(...$args) { return $this; }
            public function orderBy($key) { return $this; }
            public function limit($n) { return $this; }
            // The fake holds no dispute bills or notice rows.
            public function exists() { return false; }
            public function chunkById($size, $callback) {}
            public function get() { return []; }
        }; }
    }
    class Properties {
        public array $values = [], $ids = [];
        public function __construct(public string $customer) {}
        public function where($key, $value, $like = null) {
            if ($value === 'like') { // Prefix scans only, as AutoPay uses them.
                $rows = [];
                foreach ($this->values as $name => $stored) if (str_starts_with($name, rtrim($like, '%'))) $rows[] = (object) ['key' => $name, 'value' => $stored];
                return new class($rows) { public function __construct(private $rows) {} public function lockForUpdate() { return $this; } public function get() { return $this->rows; } };
            }
            $stored = $value === 'stripe_id' ? $this->customer : ($this->values[$value] ?? null);
            $record = $stored ? new class($value, $stored, $this, $this->ids[$value] ?? null) {
                public function __construct(public string $key, public $value, private Properties $properties, public ?int $id) {}
                public function update(array $data) {
                    $this->value = $data['value'];
                    $this->properties->updateOrCreate(['key' => $this->key], $data);
                }
            } : null;
            return new class($record, $this, $value) extends Query {
                private bool $matches = true;
                public function __construct(private $record, private Properties $properties, private string $key) { parent::__construct($record); }
                public function where($key, $value) { if ($key === 'value') $this->matches = $this->matches && $this->record?->value === $value; return $this; }
                public function update(array $data) { if (!$this->record || !$this->matches) return 0; $this->record->update($data); return 1; }
                public function delete() { unset($this->properties->values[$this->key]); }
            };
        }
        public function whereIn($column, array $keys) { // Several keys in one read, as a settings save makes.
            $rows = array_values(array_filter(array_map(fn ($key) => $this->where($column, $key)->first(), $keys)));
            return new class($rows) { public function __construct(private array $rows) {} public function get() { return $this->rows; } };
        }
        public function updateOrCreate($key, $data) {
            if ($key['key'] === 'stripe_id') $this->customer = $data['value'];
            else { $this->values[$key['key']] = $data['value']; $this->ids[$key['key']] ??= count($this->ids) + 1; }
            return $this->where('key', $key['key'])->first();
        }
    }
    class User {
        public static $row;
        public static $staff = false;
        public static $noticeStaff = null;
        public $role_id = null;
        public $permissions = [];
        public function hasPermission($permission) { return in_array($permission, $this->permissions, true); }
        public function canAccessPanel($panel) { return self::$staff; }
        public $id = 7;
        public $name = 'Test';
        public $email = 'user@example.test';
        public function __construct(public Properties $props) {}
        public function properties() { return $this->props; }
        public function getMorphClass() { return self::class; }
        public function __get($key) { return $this->props; }
        public static function where($key, $id) { return new Query(self::$row && self::$row->$key == $id ? self::$row : null, User::class); }
        public static function whereIn($key, $ids) { return new class($key, $ids) {
            public function __construct(private $key, private $ids) {}
            public function get() {
                return array_filter(array_merge(User::$row ? [User::$row] : [], User::whereNotNull('role_id')->get()),
                    fn ($user) => in_array($user->{$this->key}, $this->ids));
            }
        }; }
        public static function findOrFail($id) { return self::$row; }
        public static function whereNotNull($key) { return new class { public function get() {
            if (User::$noticeStaff !== null) return User::$noticeStaff;
            $staff = new User(new Properties('')); $staff->id = 99; $staff->role_id = 1;
            $staff->permissions = ['admin.invoices.viewAny', 'admin.invoices.view', 'admin.invoices.update', 'admin.gateways.viewAny', 'admin.gateways.update', 'admin.audit.viewAny'];
            return [$staff];
        } }; }
    }
    class Invoice {
        public static $row;
        public static $rows = [];
        public $id = 12;
        public $number = 'INV-12';
        public $exists = true;
        public $user_id = 7;
        public $currency_code = 'usd', $status = 'pending';
        public $total = 20;
        public $due_at = null;
        public $items = [], $adjustmentNotes = [], $transactions = [];
        public function __construct(public ?User $user = null) {}
        public function items() { return new NativeModelQuery($this->items); }
        public function adjustmentNotes() { return new NativeModelQuery($this->adjustmentNotes); }
        public function setRelation($key, $value) { $this->$key = is_array($value) ? $value : iterator_to_array($value); return $this; }
        public function getMorphClass() { return self::class; }
        public function fresh() { return $this; }
        public static function updating($callback) {}
        public static function where($key, $id) { return new Query(self::$rows[$id] ?? (self::$row && self::$row->id == $id ? self::$row : null), Invoice::class); }
        public function transactions() { return new class($this->id) {
            private $id, $status, $currentRead = false;
            public function __construct(private $invoiceId) {}
            public function where($key, $value) { if ($key === 'transaction_id') $this->id = $value; if ($key === 'status') $this->status = $value; return $this; }
            public function lockForUpdate() { $this->currentRead = true; return $this; }
            public function orderBy($key) { return $this; }
            public function pluck($field) { return new PluckedIds(array_map('crc32', array_keys($this->get()->rows))); }
            public function get() {
                $source = !$this->currentRead && \Illuminate\Support\Facades\DB::$trackPaymentSnapshot && !\Illuminate\Support\Facades\DB::$readCommitted ? (\Illuminate\Support\Facades\DB::$paymentSnapshot ??= \App\Helpers\ExtensionHelper::$payments) : \App\Helpers\ExtensionHelper::$payments;
                $rows = array_filter($source, fn ($row, $key) => str_starts_with($key, $this->invoiceId . ':') && (!$this->id || $key === $this->invoiceId . ':' . $this->id) && (!$this->status || $row['status'] === $this->status), ARRAY_FILTER_USE_BOTH);
                return new class($rows) implements \IteratorAggregate {
                    public function __construct(public $rows) {}
                    public function all() { return iterator_to_array($this, false); }
                    public function getIterator(): \Traversable { foreach ($this->rows as $key => $row) yield (object) [...$row, "transaction_id" => substr($key, strpos($key, ":") + 1), "gateway" => (object) ["extension" => $row["gateway"] ?? "AeStripe"]]; }
                    public function sum($field) { return array_sum(array_column($this->rows, $field)); }
                };
            }
            public function exists() { return (\App\Helpers\ExtensionHelper::$payments[$this->invoiceId . ':' . $this->id]['status'] ?? null) === 'succeeded'; }
        }; }
        public function __get($key) {
            if ($key === 'remaining') return $this->total + array_sum(array_column($this->adjustmentNotes, 'amount'))
                - array_sum(array_map(fn ($row) => $row->amount - ($row->refunded_amount ?? 0), $this->transactions));
            if ($key === 'formattedTotal') return new class { public function format($amount) { return '$' . number_format($amount, 2, '.', ''); } };
            return null;
        }
        public static function findOrFail($id) {
            return self::$rows[$id] ?? ($id == self::$row->id ? self::$row : throw new \RuntimeException('Missing invoice'));
        }
    }
    class Gateway extends Extension {
        public static $rows = null;
        public static $enabled = true;
        public static $present = true, $deleted = false;
        public static $bundled = false;
        public static $bundledEnabled = false;
        public static $bundledDeleted = false;
        public static function withTrashed() { return new class {
            public function where($key, $value) { return Gateway::query($value, true); }
        }; }
        public static function where($key, $value) { return self::query($value); }
        public static function query($value, $withTrashed = false) {
            if (self::$rows !== null) {
                $rows = self::$rows[$value] ?? [];
                if (!$withTrashed) $rows = array_filter($rows, function ($row) {
                    foreach (\Illuminate\Support\Facades\DB::$tables['extensions'] as $raw) {
                        if ($raw['id'] === $row->id) return $raw['deleted_at'] === null;
                    }
                    return false;
                });
                return new NativeModelQuery($rows, Gateway::class);
            }
            $bundled = $value === 'Stripe';
            $present = $bundled ? self::$bundled : self::$present;
            $deleted = $bundled ? self::$bundledDeleted : self::$deleted;
            return new NativeModelQuery($present && ($withTrashed || !$deleted)
                ? [new Extension(['id' => $bundled ? 1 : 2, 'extension' => $value, 'enabled' => $bundled ? self::$bundledEnabled : self::$enabled])] : [], Gateway::class);
        }
    }
    class NativeServiceRow extends \stdClass {
        public function __construct(array $row) { foreach ($row as $key => $value) $this->$key = $value; }
        public function update(array $values) {
            foreach (\Illuminate\Support\Facades\DB::$tables['services'] as &$row) if ($row['id'] == $this->id) $row = array_replace($row, $values);
            foreach ($values as $key => $value) $this->$key = $value;
        }
    }
    class NativeModelQuery implements \IteratorAggregate {
        public function __construct(private array $rows, private ?string $model = null) {}
        public static function table($table) { return new self(array_map(fn ($r) => $table === 'services' ? new NativeServiceRow($r) : (object) $r, \Illuminate\Support\Facades\DB::$tables[$table] ?? []), $table === 'services' ? Service::class : null); }
        public function where($key, $value) { $this->rows = array_filter($this->rows, fn ($r) => ($r->$key ?? null) == $value); return $this; }
        public function whereIn($key, $values) { $this->rows = array_filter($this->rows, fn ($r) => in_array($r->$key ?? null, (array) $values)); return $this; }
        public function orderBy($key) { usort($this->rows, fn ($a, $b) => ($a->$key ?? null) <=> ($b->$key ?? null)); return $this; }
        public function whereNull($key) { return $this->where($key, null); }
        public function whereNotNull($key) { $this->rows = array_filter($this->rows, fn ($r) => ($r->$key ?? null) !== null); return $this; }
        public function lockForUpdate() { \Illuminate\Support\Facades\DB::$locked = true; if ($this->model === Gateway::class) \Illuminate\Support\Facades\DB::$gatewayLocked = true; if ($this->model) \Illuminate\Support\Facades\DB::$modelLocks[] = $this->model; return $this; }
        public function get() { return $this; }
        public function first() { return reset($this->rows) ?: null; }
        public function firstOrFail() { return $this->first() ?? throw new \RuntimeException('Missing row'); }
        public function exists() { return (bool) $this->rows; }
        public function pluck($key) { return array_map(fn ($r) => $r->$key, array_values($this->rows)); }
        public function count() { return count($this->rows); }
        public function getIterator(): \Traversable { return new \ArrayIterator($this->rows); }
    }
    class Service {
        public static array $updatedCallbacks = [];
        public static function updated($callback) { self::$updatedCallbacks[] = $callback; }
        public static function updating($callback) { self::$updatedCallbacks[] = $callback; }
        public const STATUS_CANCELLED = 'cancelled';
        public const STATUS_PENDING = 'pending';
        public static function with($relation) { return new class {
            public function findMany($ids) { return collect([Service::$row])->filter()->whereIn('id', $ids); }
        }; }
        public static function whereIn($key, $values) { return NativeModelQuery::table('services')->whereIn($key, $values); }
        public $user_id = 7, $status = 'active';
        public $billing_agreement_id = null, $auto_pay = false;
        public $id = 41, $subscription_id = 'sub_test', $price = '19.99', $quantity = 3;
        public static $row;
        public $currency, $plan, $product, $properties;
        public $expires_at = null, $cancellation = null, $user;
        public function getMorphClass() { return self::class; }
        public static function where($key, $value) { return new Query(self::$row && self::$row->$key === $value ? self::$row : null, Service::class); }
        public function update($values) { foreach ($values as $key => $value) $this->$key = $value; }
        public function properties() { return $this->properties; }
        public array $dirty = ['price'];
        public function __construct() {
            $this->properties = new Properties('');
            $this->currency = (object) ['code' => 'usd'];
            $this->plan = (object) ['billing_unit' => 'month', 'billing_period' => 1];
            $this->product = (object) ['id' => 8, 'name' => 'Test product'];
        }
        public function isDirty($field) { return in_array($field, $this->dirty); }
    }
    class BillingAgreement {
        public $external_reference = 'pm_test', $id = 4;
        public static ?array $snapshot = null;
        public static $beforeInsert = null;
        public static function withTrashed() { return new AgreementQuery(true); }
        public static function where($key, $value) { return (new AgreementQuery)->where($key, $value); }
        public static function whereIn($key, array $values) { return (new AgreementQuery)->whereIn($key, $values); }
        public function __construct(private array $attributes = []) {
            $this->external_reference = $attributes['external_reference'] ?? 'pm_test';
            $this->id = $attributes['id'] ?? 4;
        }
        public function __get($key) { if ($key === 'gateway') return (object) ['extension' => 'AeStripe', 'id' => $this->gateway_id]; return $this->attributes[$key] ?? null; }
        public function trashed() { return $this->deleted_at !== null; }
        public function services() { return Service::whereIn('billing_agreement_id', [$this->id]); }
        public function delete() { $this->update(['deleted_at' => '2026-10-23 12:00:00']); }
        public function update($data) {
            \App\Helpers\ExtensionHelper::$agreements[$this->attributes['external_reference']] = array_replace($this->attributes, $data);
        }
    }
    class AgreementQuery {
        private array $filters = [], $sets = [];
        private bool $current = false;
        public function __construct(private bool $trashed = false) {}
        public function where($key, $value) { $this->filters[$key] = $value; return $this; }
        public function whereIn($key, array $values) { $this->sets[$key] = $values; return $this; }
        public function lockForUpdate() { $this->current = true; return $this; }
        public function get() {
            $rows = $this->current || !\Illuminate\Support\Facades\DB::$locked
                ? \App\Helpers\ExtensionHelper::$agreements
                : (BillingAgreement::$snapshot ??= \App\Helpers\ExtensionHelper::$agreements);
            foreach ($rows as $id => $row) {
                $row += ['external_reference' => $id, 'deleted_at' => null];
                if (!$this->trashed && $row['deleted_at'] !== null) continue;
                foreach ($this->filters as $key => $value) if (($row[$key] ?? null) != $value) continue 2;
                foreach ($this->sets as $key => $values) if (!in_array($row[$key] ?? null, $values)) continue 2;
                $result[] = new BillingAgreement($row);
            }
            return $result ?? [];
        }
        public function first() { return $this->get()[0] ?? null; }
        public function exists() { return $this->get() !== []; }
        public function firstOrFail() { return $this->first() ?? throw new \RuntimeException('Missing row'); }
    }
    #[\AllowDynamicProperties]
    class Extension {
        public function getMorphClass() { return Extension::class; }
        public function __construct(array $values = []) { foreach ($values as $k => $v) $this->$k = $v; }
        public ?Properties $settingValues = null;
        public function settings() {
            if (!$this->settingValues) {
                $this->settingValues = new Properties('');
                $this->settingValues->values = ['stripe_secret_key' => 'rk_test_fixture', 'stripe_publishable_key' => 'pk_test_fixture', 'stripe_webhook_secret' => 'whsec_test'];
            }
            return $this->settingValues;
        }
        public function wasChanged($key) { return $this->changed ?? false; }
        public function update($values) {
            foreach ($values as $k => $v) $this->$k = $v;
            foreach (\Illuminate\Support\Facades\DB::$tables['extensions'] ?? [] as $i => $r) if ($r['id'] == $this->id) \Illuminate\Support\Facades\DB::$tables['extensions'][$i] = array_replace($r, $values);
            if (Gateway::$rows === null && ($this->extension ?? '') === 'Stripe') Gateway::$bundledEnabled = $this->enabled;
        }
    }
    class Audit extends \stdClass {
        public function __construct(array $row) { foreach ($row as $key => $value) $this->$key = $value; }
        public static $rows = [], $fail = false;
        public static function create($row) {
            if (!\Illuminate\Support\Facades\DB::$locked) throw new \RuntimeException('Review record lock missing');
            if (self::$fail) { self::$fail = false; throw new \RuntimeException('Review record unavailable'); }
            $row['id'] = count(self::$rows) + 1;
            self::$rows[] = $row;
            return new self($row);
        }
    }
    class Notification {
        public static $rows = [], $fail = false;
        public static function create($row) { if (self::$fail) throw new \RuntimeException('Inbox unavailable'); self::$rows[] = $row; }
    }
    class Credit {
        public $id = 1;
        public static $rows = [];
        public static function whereKey($id) { foreach (self::$rows as $row) if ($row->id === $id) return new Query($row, Credit::class); return new Query(null, Credit::class); }
        public function __construct(public $user_id, public $currency_code, public $amount) {}
        public static function where($key, $value) { return new class($value) {
            private $currency;
            public function __construct(private $user) {}
            public function where($key, $value) { $this->currency = $value; return $this; }
            public function lockForUpdate() { return $this; }
            public function orderBy($key) { return $this; }
            public function value($key) { return $this->first()?->$key; }
            public function first() { return Credit::$rows[$this->user . ':' . $this->currency] ?? null; }
        }; }
        public static function create($row) { $credit = new self(...$row); $credit->id = count(self::$rows) + 1; return self::$rows[$row['user_id'] . ':' . $row['currency_code']] = $credit; }
        public function update($row) { $this->amount = $row['amount']; }
    }
    /** The unlocked facts of an invoice without a receipt find no rows. The native suites read those of a receipt. */
    class AdjustmentNote {
        public static function whereIntegerInRaw($key, $ids) {
            if (count($ids)) throw new \RuntimeException('Read the unlocked facts of a receipt in a native suite');
            return new class { public function __call($name, $args) { return $name === 'get' ? collect() : $this; } };
        }
    }
    #[\AllowDynamicProperties]
    class InvoiceTransaction {
        public static $eventsSuppressed = false;
        public static function with($relation) { return self::whereIntegerInRaw('invoice_id', []); }
        public static function whereIntegerInRaw($key, $ids) { return AdjustmentNote::whereIntegerInRaw($key, $ids); }
        public $exists = false; // No recorded payment method.
        public function __construct(array $values = []) { foreach ($values as $key => $value) $this->$key = $value; }
        public static function withoutEvents($callback) {
            $prior = self::$eventsSuppressed; self::$eventsSuppressed = true;
            try { return $callback(); } finally { self::$eventsSuppressed = $prior; }
        }
        public static function where($key, $value, $pattern = null) { return new class($pattern ?? $value, $pattern !== null) {
            private $status, $currentRead = false;
            public function __construct(private $id, private bool $prefix) {}
            private function hasStatus(array $row) { return !$this->status || in_array($row['status'], (array) $this->status, true); }
            private function matches($key) { $id = substr($key, strpos($key, ':') + 1); return $this->prefix ? str_starts_with($id, str_replace(['\\_', '\\%'], ['_', '%'], rtrim($this->id, '%'))) : $id === $this->id; }
            public function lockForUpdate() { $this->currentRead = true; \Illuminate\Support\Facades\DB::$modelLocks[] = InvoiceTransaction::class; return $this; }
            public function first() {
                if ($this->status && !$this->currentRead && \Illuminate\Support\Facades\DB::$locked) throw new \RuntimeException('Settlement guard must use a current read');
                foreach (\App\Helpers\ExtensionHelper::$payments as $key => $row) {
                if ($this->matches($key) && $this->hasStatus($row)) return new InvoiceTransaction([...$row, 'id' => crc32($key), 'fee' => \App\Helpers\ExtensionHelper::$fees[substr($key, strpos($key, ':') + 1)] ?? null, 'invoice' => Invoice::findOrFail(explode(':', $key)[0]), 'gateway' => (object) ['extension' => $row['gateway']]]);
            } return null; }
            public function where($key, $value) { if ($key === 'status') $this->status = $value; return $this; }
            public function whereIn($key, array $values) { if ($key === 'status') $this->status = $values; return $this; }
            public function pluck($field) {
                // A plain settlement read sees every payment only under the owner lock that every payment writer holds.
                if ($this->status && !\Illuminate\Support\Facades\DB::$userLocked) throw new \RuntimeException('Settlement guard needs the owner lock');
                return new PluckedIds(array_map('crc32', array_keys(array_filter(\App\Helpers\ExtensionHelper::$payments,
                    fn ($row, $key) => $this->matches($key) && $this->hasStatus($row), ARRAY_FILTER_USE_BOTH))));
            }
            public function exists() { foreach (\App\Helpers\ExtensionHelper::$payments as $key => $row) {
                if ($this->matches($key) && $this->hasStatus($row)) return true;
            } return false; }
            public function update(array $values) {
                $count = 0;
                foreach (\App\Helpers\ExtensionHelper::$payments as $key => $row) {
                    if (!$this->matches($key) || !$this->hasStatus($row)) continue;
                    unset(\App\Helpers\ExtensionHelper::$payments[$key]);
                    \App\Helpers\ExtensionHelper::$payments[explode(':', $key)[0] . ':' . ($values['transaction_id'] ?? $this->id)] = $row;
                    ++$count;
                }
                return $count;
            }
        }; }
        /** Payments by their fake ids (crc32 of invoice:transaction_id), in id order, for locking and updating by primary key. */
        public static function whereKey($ids) { return new class((array) $ids) {
            public function __construct(private $ids) {}
            public function orderBy($key) { return $this; }
            public function first() { return $this->get()[0] ?? null; }
            public function lockForUpdate() { \Illuminate\Support\Facades\DB::$modelLocks[] = InvoiceTransaction::class; return $this; }
            public function get() {
                $rows = [];
                foreach (\App\Helpers\ExtensionHelper::$payments as $key => $row) if (in_array(crc32($key), $this->ids, true)) $rows[crc32($key)] = (object) [...$row, 'id' => crc32($key), 'fee' => \App\Helpers\ExtensionHelper::$fees[substr($key, strpos($key, ':') + 1)] ?? null,
                    'transaction_id' => substr($key, strpos($key, ':') + 1), 'invoice_id' => (int) explode(':', $key)[0], 'invoice' => Invoice::findOrFail(explode(':', $key)[0]), 'gateway' => (object) ['extension' => $row['gateway'] ?? 'AeStripe']];
                ksort($rows);
                return array_values($rows);
            }
            public function update(array $values) {
                foreach ($this->get() as $row) InvoiceTransaction::where('transaction_id', $row->transaction_id)->update($values);
            }
        }; }
    }
    class PluckedIds { public function __construct(private array $ids) {} public function all() { return $this->ids; } }
}
namespace App\Helpers {
    class NotificationHelper {
        public static int $failures = 0;
        public static function invoicePaymentFailedNotification($user, $invoice) {
            ++self::$failures;
            \App\Models\Notification::create(['user_id' => $user->id, 'title' => 'Payment failed', 'body' => '', 'url' => route('invoices.show', $invoice)]);
        }
    }
    class ExtensionHelper {
        public static function charge($gateway, $invoice, $agreement): bool {
            return self::getExtension('gateway', $gateway->extension, ['stripe_secret_key' => 'fake-secret'])->charge($invoice, $invoice->total, $agreement);
        }
        public static function getExtension($type, $extension, $config = []) {
            $class = '\\Paymenter\\Extensions\\' . ucfirst($type) . 's\\' . $extension . '\\' . $extension;
            return new $class($config);
        }
        public static $agreements = [];
        public static $agreementFailure = false;
        public static $payments = [];
        public static $applications = 0, $simulateNativeListeners = false;
        public static $fees = [], $feeWrites = 0;
        public static function addPaymentFee($id, $fee) { ++self::$feeWrites; self::$fees[$id] = $fee; }
        public static function makeBillingAgreement($user, $gateway, $name, $id, $type, $expiry) {
            if (!\Illuminate\Support\Facades\DB::$locked) throw new \RuntimeException('Agreement lock missing');
            $gateway_id = \App\Models\Gateway::where('extension', $gateway)->firstOrFail()->id;
            $row = \App\Models\BillingAgreement::where('external_reference', $id)->where('user_id', $user->id)->where('gateway_id', $gateway_id)->first();
            if (!$row) {
                if ($hook = \App\Models\BillingAgreement::$beforeInsert) {
                    \App\Models\BillingAgreement::$beforeInsert = null;
                    $hook();
                }
                if (isset(self::$agreements[$id])) throw new \Illuminate\Database\UniqueConstraintViolationException('Duplicate external_reference');
            }
            self::$agreements[$id] = compact('name', 'gateway', 'type', 'expiry', 'gateway_id')
                + ['id' => 4, 'external_reference' => $id, 'user_id' => $user->id, 'deleted_at' => null];
            // A transaction reads its own insert.
            if (\App\Models\BillingAgreement::$snapshot !== null) \App\Models\BillingAgreement::$snapshot[$id] = self::$agreements[$id];
            if (self::$agreementFailure) { self::$agreementFailure = false; throw new \RuntimeException('Interrupted agreement response'); }
            return new \App\Models\BillingAgreement(self::$agreements[$id]);
        }
        // Native helper updateOrCreate is keyed by invoice + transaction_id under an invoice lock.
        public static function addPayment($invoice, $gateway, $amount, $fee, $id, $status = 'succeeded', $isCreditTransaction = false) {
            ++self::$applications;
            $previous = self::$payments[$invoice->id . ':' . $id]['status'] ?? null;
            self::$payments[$invoice->id . ':' . $id] = compact('gateway', 'amount', 'status') + ['is_credit_transaction' => $isCreditTransaction];
            if (self::$simulateNativeListeners && !\App\Models\InvoiceTransaction::$eventsSuppressed) {
                $net = 0; foreach (self::$payments as $key => $row) if (str_starts_with($key, $invoice->id . ':') && $row['status'] === 'succeeded') $net += $row['amount'] - ($row['refunded_amount'] ?? 0);
                if ($invoice->total - $net <= 0 && !in_array($invoice->status, ['paid', 'cancelled'], true)) $invoice->status = 'paid';
            }
            // SendMailListener: core tells the customer when a payment row turns Failed.
            if ($status === 'failed' && $previous !== 'failed' && !\App\Models\InvoiceTransaction::$eventsSuppressed) {
                NotificationHelper::invoicePaymentFailedNotification($invoice->user, $invoice);
            }
            return (object) ['id' => crc32($invoice->id . ':' . $id), 'invoice_id' => $invoice->id];
        }
        public static function addProcessingPayment(...$args) { return self::addPayment(...[...$args, 'processing']); }
        public static function addFailedPayment(...$args) { return self::addPayment(...[...$args, 'failed']); }
    }
}
