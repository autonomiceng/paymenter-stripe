<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Offline fakes of the extension's table queries, the schema builder and the admin panel hooks. Loaded by tests/fakes.php.
namespace {
    class FeeQuery {
        public static array $readLocks = [];
        public static $beforeRead = null;
        private $filters = [], $locked = false, $limit = 100, $order = [];
        public function where($key, $operator, $value = null) { $this->filters[$key] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value]; return $this; }
        public function orderBy($key) { $this->order[] = $key; return $this; }
        public function limit($value) { $this->limit = $value; return $this; }
        public function lockForUpdate() { $this->locked = true; return $this; }
        public function get() {
            $rows = [];
            foreach (\Illuminate\Support\Facades\DB::$tables['ae_stripe_payment_fees'] ?? [] as $row) {
                $row += ['due_at' => 0];
                foreach ($this->filters as $key => [$operator, $value]) if ($operator === '=' ? $row[$key] !== $value : $row[$key] > $value) continue 2;
                $rows[] = (object) $row;
            }
            usort($rows, function ($a, $b) { foreach ($this->order as $key) { if ($a->$key !== $b->$key) return $a->$key <=> $b->$key; } return 0; });
            return array_slice($rows, 0, $this->limit);
        }
        public function first() {
            if ($hook = self::$beforeRead) { self::$beforeRead = null; $hook(); }
            self::$readLocks[] = [$this->locked, (bool) ($this->get()[0] ?? null)];
            // Under the owner lock a plain read finds the fee row; only a row it found is then locked.
            if (!\Illuminate\Support\Facades\DB::$locked) throw new \RuntimeException('Fee current read lock missing');
            return $this->get()[0] ?? null;
        }
        public function insert($row) {
            if (!\Illuminate\Support\Facades\DB::$locked) throw new \RuntimeException('Fee insert lock missing');
            $rows = &\Illuminate\Support\Facades\DB::$tables['ae_stripe_payment_fees'];
            if (isset($rows[$row['payment_intent_id']])) throw new \RuntimeException('Duplicate PaymentIntent');
            $rows[$row['payment_intent_id']] = $row;
        }
        public function update($values) {
            foreach ($this->get() as $row) \Illuminate\Support\Facades\DB::$tables['ae_stripe_payment_fees'][$row->payment_intent_id] = $values + (array) $row;
        }
        public function delete() {
            foreach ($this->get() as $row) unset(\Illuminate\Support\Facades\DB::$tables['ae_stripe_payment_fees'][$row->payment_intent_id]);
        }
    }
}

namespace Illuminate\Database\Migrations {
    class Migration {}
    class Migrator {
        public static $ran = [];
        public function run($path) {
            foreach (glob($path . '/*.php') as $file) {
                if (isset(self::$ran[$file])) continue;
                (require $file)->up(); self::$ran[$file] = true;
            }
        }
    }
}
namespace Illuminate\Database\Schema {
    class Blueprint {
        public ?string $collation = null;
        public static $primary = [];
        public function __construct(private ?string $table = null) {}
        public function __call($method, $args) {
            if ($method === 'primary') self::$primary[] = $GLOBALS['feeColumn']; else $GLOBALS['feeColumn'] = $args[0] ?? null;
            if ($this->table && $method === 'unsignedBigInteger') \Illuminate\Support\Facades\Schema::$columns[$this->table][] = $args[0];
            if ($this->table && in_array($method, ['index', 'unique'], true) && isset($args[0])) {
                \Illuminate\Support\Facades\Schema::$indexes[$this->table][] = (array) $args[0];
                if (isset($args[1])) \Illuminate\Support\Facades\Schema::$indexes[$this->table][] = $args[1];
            }
            if ($this->table && $method === 'foreign') \Illuminate\Support\Facades\Schema::$foreignKeys[$this->table][] = (array) $args[0];
            return $this;
        }
    }
}
namespace Illuminate\Support\Facades {
    class Schema {
        public static $checks = 0, $beforeCheck = null, $afterRename = null, $afterColumnRename = null;
        public static function rename($from, $to) { if (DB::$locked) throw new \RuntimeException('MySQL DDL ends the active transaction'); DB::$tables[$to] = DB::$tables[$from]; unset(DB::$tables[$from]); if ($hook = self::$afterRename) $hook(); }
        public static function table($table, $callback) { if (DB::$locked) throw new \RuntimeException('MySQL DDL ends the active transaction'); $callback(new class($table) extends \Illuminate\Database\Schema\Blueprint {
            public function __construct(private $table) { parent::__construct($table); }
            public function renameColumn($from, $to) { foreach (DB::$tables[$this->table] as &$row) { $row[$to] = $row[$from]; unset($row[$from]); } if ($hook = Schema::$afterColumnRename) $hook(); }
        }); }
        public static $foreignTables = [], $inspectedTables = [], $columns = [], $indexes = [], $foreignKeys = [];
        public static function hasForeignKey($table, $columns) { return in_array($columns, self::$foreignKeys[$table] ?? [], true); }
        public static function hasIndex($table, $columns) { return in_array($columns, self::$indexes[$table] ?? [], true); }
        public static function getIndexes($table) { return []; }
        public static function hasColumn($table, $column) { return in_array($column, self::$columns[$table] ?? []) || in_array($column, self::getColumnListing($table)); }
        public static function getTableListing($schema = null, $schemaQualified = true) {
            $schemas = ['paymenter' => DB::$tables] + self::$foreignTables;
            $names = [];
            foreach ($schemas as $database => $tables) {
                if ($schema !== null && $schema !== $database) continue;
                foreach ($tables as $table => $rows) $names[] = $schemaQualified ? $database . '.' . $table : $table;
            }
            return $names;
        }
        public static function getColumnListing($name) {
            self::$inspectedTables[] = $name;
            [$schema, $table] = str_contains($name, '.') ? explode('.', $name, 2) : ['paymenter', $name];
            $rows = $schema === 'paymenter' ? (DB::$tables[$table] ?? []) : (self::$foreignTables[$schema][$table] ?? []);
            return array_keys($rows[array_key_first($rows)] ?? []);
        }
        public static function hasTable($name) { ++self::$checks; if ($hook = self::$beforeCheck) $hook(); return isset(DB::$tables[$name]); }
        public static function create($name, $callback) { if (isset(DB::$tables[$name])) throw new \RuntimeException('Table exists'); DB::$tables[$name] = []; $callback(new \Illuminate\Database\Schema\Blueprint($name)); }
        public static function dropIfExists($name) { unset(DB::$tables[$name], self::$columns[$name], self::$foreignKeys[$name]); }
    }
}

namespace Filament\Forms\Components { class Select { public static function configureUsing($callback) {} } }
namespace Filament\Tables\Columns { class TextColumn { public static function configureUsing($callback) {} } }
namespace Livewire { class EventBus { public function on($event, $callback) {} } }

namespace Filament\Support\Exceptions { class Halt extends \Exception {} }
namespace Filament\Notifications {
    class Notification {
        public static $sent = [];
        private $title;
        public static function make() { return new self; }
        public function title($value) { $this->title = $value; return $this; }
        public function body($value) { return $this; }
        public function success() { return $this; }
        public function danger() { return $this; }
        public function send() { self::$sent[] = $this->title; }
    }
}

namespace Filament\Facades {
    class Filament {
        public static $panel = 'admin';
        public static function getPanel($id) { return null; }
        public static function getCurrentPanel() { return new class { public function getId() { return Filament::$panel; } }; }
    }
}
namespace Filament\Support\Facades {
    class FilamentView {
        public static $hooks = [];
        public static function registerRenderHook($name, $callback, $scopes = null) { self::$hooks[$name] = $callback; }
    }
}
namespace Filament\View { class PanelsRenderHook { const PAGE_HEADER_WIDGETS_BEFORE = 'panels::page.header-widgets.before'; const PAGE_START = 'panels::page.start'; const CONTENT_START = 'panels::content.start'; } }

namespace {
    /** Saved-card notice rows by id, with the filters the notice owner uses. */
    class CardNoticeQuery {
        private array $filters = [];
        public function where($key, $operator, $value = null) { $this->filters[] = func_num_args() === 2 ? [$key, '=', $operator] : [$key, $operator, $value]; return $this; }
        public function whereIn($key, $values) { $this->filters[] = [$key, 'in', $values]; return $this; }
        public function orderBy($key) { return $this; }
        public function limit($value) { return $this; }
        public function get() {
            $rows = array_filter(\Illuminate\Support\Facades\DB::$tables['ae_stripe_card_notices'] ?? [], fn ($row) => !array_filter($this->filters, fn ($filter) => !match ($filter[1]) {
                '=' => $row[$filter[0]] == $filter[2], '<' => $row[$filter[0]] < $filter[2], '<=' => $row[$filter[0]] <= $filter[2], 'in' => in_array($row[$filter[0]], $filter[2]) }));
            return array_values(array_map(fn ($row) => (object) $row, $rows));
        }
        public function first() { return $this->get()[0] ?? null; }
        public function value($key) { return $this->first()?->$key; }
        public function exists() { return (bool) $this->get(); }
        public function insert($row) {
            $id = max([0, ...array_keys(\Illuminate\Support\Facades\DB::$tables['ae_stripe_card_notices'] ?? [])]) + 1;
            \Illuminate\Support\Facades\DB::$tables['ae_stripe_card_notices'][$id] = ['id' => $id] + $row + ['incoming' => null, 'message' => null, 'attempts' => 0, 'backoff' => 0, 'retry_at' => 0];
        }
        public function update($values) { $rows = $this->get(); foreach ($rows as $row) \Illuminate\Support\Facades\DB::$tables['ae_stripe_card_notices'][$row->id] = array_replace((array) $row, $values); return count($rows); }
        public function delete() { foreach ($this->get() as $row) unset(\Illuminate\Support\Facades\DB::$tables['ae_stripe_card_notices'][$row->id]); }
    }
    function tablesExceptCardRecords(): array {
        return array_diff_key(\Illuminate\Support\Facades\DB::$tables, array_flip(['ae_stripe_card_methods', 'ae_stripe_card_saves']));
    }
    /** Fake keyed tables use plain arrays so DB::transaction can restore the pre-write snapshot. */
    class KeyedQuery {
        public static $beforeUpdate = null;
        private array $filters = [];
        private bool $distinct = false;
        public function __construct(private string $table, private string|array $key, private array $defaults) {}
        private function key(array $row) {
            if (is_string($this->key)) return $row[$this->key];
            return serialize(array_map(fn ($column) => $row[$column], $this->key));
        }
        public function where($key, $value = null) {
            if (is_array($key)) foreach ($key as $column => $expected) $this->where($column, $expected);
            else $this->filters[] = fn ($row) => $row[$key] == $value;
            return $this;
        }
        public function whereIn($key, $values) { $this->filters[] = fn ($row) => in_array($row[$key], $values, true); return $this; }
        public function whereNull($key) { $this->filters[] = fn ($row) => $row[$key] === null; return $this; }
        public function whereNotNull($key) { $this->filters[] = fn ($row) => $row[$key] !== null; return $this; }
        public function orderBy($key) { return $this; }
        public function lockForUpdate() { return $this; }
        public function get() {
            $rows = \Illuminate\Support\Facades\DB::$tables[$this->table] ?? [];
            foreach ($this->filters as $filter) $rows = array_filter($rows, $filter);
            return array_values(array_map(fn ($row) => (object) $row, $rows));
        }
        public function exists() { return (bool) $this->get(); }
        public function count() { return count($this->get()); }
        public function distinct() { $this->distinct = true; return $this; }
        public function pluck($column, $key = null) {
            $values = array_column($this->get(), $column, $key);
            return new \App\Models\PluckedIds($this->distinct ? array_values(array_unique($values)) : $values);
        }
        public function insert(array $row) {
            if (!$this->insertOrIgnore($row)) throw new RuntimeException('Duplicate row in ' . $this->table);
        }
        public function insertGetId(array $row) {
            $id = max([0, ...array_keys(\Illuminate\Support\Facades\DB::$tables[$this->table] ?? [])]) + 1;
            $this->insertOrIgnore(['id' => $id] + $row);
            return $id;
        }
        public function first() { return $this->get()[0] ?? null; }
        public function select($key) { return array_column(array_map(fn ($row) => (array) $row, $this->get()), $key); }
        public function insertOrIgnore(array $row) {
            $rows = &\Illuminate\Support\Facades\DB::$tables[$this->table];
            if (isset($rows[$this->key($row)])) return 0;
            $rows[$this->key($row)] = $row + $this->defaults;
            return 1;
        }
        public function upsert(array $row, array $unique, array $update) {
            if (!$this->insertOrIgnore($row)) {
                foreach ($unique as $key) $this->where($key, $row[$key]);
                $this->update(array_intersect_key($row, array_flip($update)));
            }
        }
        public function updateOrInsert(array $match, array $values) {
            $rows = &\Illuminate\Support\Facades\DB::$tables[$this->table];
            $rows[$this->key($match)] = array_replace($rows[$this->key($match)] ?? $match + $this->defaults, $values);
            return true;
        }
        public function update($values) {
            if (self::$beforeUpdate) (self::$beforeUpdate)($this->table, $values);
            $rows = $this->get();
            foreach ($rows as $row) \Illuminate\Support\Facades\DB::$tables[$this->table][$this->key((array) $row)] = array_replace((array) $row, $values);
            return count($rows);
        }
        public function delete() { $rows = $this->get(); foreach ($rows as $row) unset(\Illuminate\Support\Facades\DB::$tables[$this->table][$this->key((array) $row)]); return count($rows); }
    }
    class AttemptQuery extends KeyedQuery {
        public static $beforeRenewalWrite = null;
        public function __construct(private string $name) {
            parent::__construct($name, 'invoice_id', $name === 'ae_stripe_renewals' ? ['retries' => 0, 'due_at' => null, 'tried_at' => 0]
                : array_fill_keys(['intent_id', 'step', 'sent_at', 'card', 'customer', 'amount_minor', 'reason', 'agreement_id'], null)
                    + ['by_customer' => false, 'needs_auto_pay' => false, 'tried_at' => 0]);
        }
        public function orderBy($key) { return $this; }
        public function orderByRaw($sql, $bindings) { return $this; }
        public function orderByDesc($key) { return $this; }
        public function limit($value) { return $this; }
        public function exists() { return (bool) $this->get(); }
        public function insert($row) {
            if (isset(\Illuminate\Support\Facades\DB::$tables[$this->name][$row['invoice_id']])) throw new \RuntimeException('Duplicate invoice');
            return $this->updateOrInsert(['invoice_id' => $row['invoice_id']], $row);
        }
        public function update($values) {
            if ($this->name === 'ae_stripe_renewals' && self::$beforeRenewalWrite && !isset($values['tried_at'])) (self::$beforeRenewalWrite)();
            return parent::update($values);
        }
    }
    class ReceiptReturnQuery {
        private $filters = [], $order = [], $limit = PHP_INT_MAX, $joined = false;
        public function __construct(private string $table) {}
        public function join(...$args) { $this->joined = true; return $this; }
        public function leftJoin(...$args) { return $this; } // Only an invoice without a receipt is read this way: see AdjustmentNote.
        public function where($key, $operator, $value = null) {
            if (func_num_args() === 2) return $this->whereIn($key, [$operator]);
            $this->filters[] = fn ($row) => $row[$key] !== null && $row[$key] <= $value;
            return $this;
        }
        public function whereIn($key, $values) { $this->filters[] = fn ($row) => in_array($row[$key] ?? null, collect($values)->all()); return $this; }
        public function whereIntegerInRaw($key, $values) { return $this->whereIn($key, $values); }
        public function whereNotNull($key) { $this->filters[] = fn ($row) => isset($row[$key]); return $this; }
        public function orderBy($key) { $this->order[] = $key; return $this; }
        public function limit($value) { $this->limit = $value; return $this; }
        public function lockForUpdate() { if (!\Illuminate\Support\Facades\DB::$locked) throw new RuntimeException('Return read needs transaction'); return $this; }
        public function get() {
            $tables = \Illuminate\Support\Facades\DB::$tables;
            $rows = [];
            foreach ($tables[$this->table] ?? [] as $row) {
                if ($this->joined) {
                    if (!isset($tables['ae_stripe_receipts'][$row['payment_intent_id']])) continue;
                    $row += $tables['ae_stripe_receipts'][$row['payment_intent_id']];
                }
                foreach ($this->filters as $matches) if (!$matches($row)) continue 2;
                $rows[] = (object) $row;
            }
            usort($rows, function ($a, $b) { foreach ($this->order as $key) if ($a->$key !== $b->$key) return $a->$key <=> $b->$key; return 0; });
            return collect(array_slice($rows, 0, $this->limit));
        }
        public function first() { return $this->get()[0] ?? null; }
        public function exists() { return $this->first() !== null; }
        public function insertOrIgnore($row) {
            $rows = &\Illuminate\Support\Facades\DB::$tables[$this->table];
            if (isset($rows[$row['intent_id']])) return 0;
            $rows[$row['intent_id']] = $row;
            return 1;
        }
        public function upsert($row, $uniqueBy) {
            if (!\Illuminate\Support\Facades\DB::$userLocked) throw new RuntimeException('Return write needs owner lock');
            $rows = &\Illuminate\Support\Facades\DB::$tables[$this->table];
            $key = $row['payment_intent_id'] . ':' . $row['allocation_key'];
            $rows[$key] = $row + ($rows[$key] ?? ['due_at' => null, 'credit_id' => null, 'cash_status' => null]);
        }
        public function update($values) {
            foreach ($this->get() as $row) \Illuminate\Support\Facades\DB::$tables[$this->table][$row->payment_intent_id . ':' . $row->allocation_key] = array_replace((array) $row, $values);
        }
    }
}

namespace Illuminate\Contracts\Cache { class LockTimeoutException extends \RuntimeException {} }
