<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
namespace Paymenter\Extensions\Gateways\AeStripe {
    function time(): int {
        $clock = $GLOBALS['fakeCustomerTime'] ?? null;
        return is_callable($clock) ? $clock() : ($clock ?? \time());
    }
}
// Every extension namespace that reads time() needs a block here; tests/architecture.php fails on a missing one.
namespace { function fakeStripeClock(): int { return $GLOBALS['fakeStripeTime'] ?? \time(); } }
namespace { function fakeCustomerClock(): int {
    $clock = $GLOBALS['fakeCustomerTime'] ?? null;
    return is_callable($clock) ? $clock() : ($clock ?? \fakeStripeClock());
} }
namespace Paymenter\Extensions\Gateways\AeStripe\Payments {
    function time(): int { return \fakeStripeClock(); }
}
// Stripe\Claim reads the clock for the customer and setup claims in Cards, so both follow the customer clock.
namespace Paymenter\Extensions\Gateways\AeStripe\Stripe {
    function time(): int { return \fakeCustomerClock(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Receipts {
    function time(): int { return \fakeStripeClock(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay {
    function time(): int { return \fakeStripeClock(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Cards {
    function time(): int { return \fakeCustomerClock(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Notices {
    function time(): int { return \fakeStripeClock(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Move {
    function time(): int { return \fakeStripeClock(); }
}
namespace Illuminate\Console {
    class Command {
        const SUCCESS = 0, FAILURE = 1;
        public array $options = [], $output = [];
        public function option($key) { return $this->options[$key] ?? null; }
        public function line($message) { $this->output[] = $message; }
        public function info($message) { $this->line($message); }
        public function error($message) { $this->line($message); }
    }
    class Application { public static $callbacks = []; public static function starting($callback) { self::$callbacks[] = $callback; } }
}
namespace { if (!class_exists('PDOException')) { class PDOException extends \RuntimeException {} } }
namespace App\Exceptions { class DisplayException extends \Exception {} }
namespace Livewire {
    class Livewire {
        public static $component;
        public static function current() { return self::$component; }
    }
    /** A component's state for this request, as Livewire keeps it. */
    function store($component) {
        static $stores; $stores ??= new \WeakMap;
        return $stores[$component] ??= new class { private array $data = []; public function get($key, $default = null) { return $this->data[$key] ?? $default; } public function set($key, $value) { $this->data[$key] = $value; } };
    }
}
namespace Livewire\Features\SupportEvents {
    class Event { public function __construct(private $name, private $params) {} public function serialize() { return ['name' => $this->name, 'params' => $this->params]; } }
}
namespace App\Admin\Resources\GatewayResource\Pages {
    class EditGateway {
        public array $data = [];
        public function __construct(private $record) {}
        public function getRecord() { return $this->record; }
    }
}
namespace Illuminate\Database { class UniqueConstraintViolationException extends \RuntimeException {} class QueryException extends \RuntimeException { public function getSql(): string { return ''; } } class ConcurrencyErrorDetector { public function causedByConcurrencyError(\Throwable $e): bool { return false; } } }
namespace Illuminate\Http\Client {
    class ConnectionException extends \RuntimeException {}
    class RequestException extends \RuntimeException {
        public function __construct(public int $status, public array $body = []) {
            parent::__construct('sensitive request payload');
        }
    }
}
namespace App\Events\Invoice { class Updated { public function __construct(public $invoice) {} } }
namespace App\Events\Service { class Updated { public function __construct(public $service) {} } }
namespace App\Events\Service { class Created { public function __construct(public $service) {} } }
namespace App\Events\ServiceCancellation { class Created { public function __construct(public $cancellation) {} } }
namespace App\Attributes { #[\Attribute] class ExtensionMeta { public function __construct(...$args) {} } }
namespace App\Classes\Extension {
    class Gateway {
        public function __construct(public array $config = []) {}
        public function config($key) { return $this->config[$key] ?? null; }
    }
}
namespace { require __DIR__ . '/Support/fakes-models.php'; }
namespace { require __DIR__ . '/Support/fakes-laravel.php'; }
namespace {
    require_once __DIR__ . '/fixtures/checkout-command.php';
    $GLOBALS['fakeConfig']['cache.default'] = 'database';
    $GLOBALS['fakeConfig']['cache.stores.database.driver'] = 'database';
    function failedPaymentRowForKey(string $key): ?array {
        [$invoice, $id] = explode(':', $key, 2);
        return failedPaymentRow((int) $invoice, $id);
    }
    function failedPaymentRow(int $invoice, string $id): ?array {
        $rows = array_filter(\App\Helpers\ExtensionHelper::$payments, function ($row, $key) use ($invoice, $id) {
            return ($row['status'] ?? null) === 'failed' && ($key === $invoice . ':' . $id || str_starts_with($key, $invoice . ':' . $id . ':'));
        }, ARRAY_FILTER_USE_BOTH);
        return count($rows) === 1 ? array_values($rows)[0] : null;
    }
    class OutboxQuery {
        private array $filters = [], $order = [];
        private int $maximum = PHP_INT_MAX;
        public function where($key, $op, $value = null) {
            if (func_num_args() === 2) { $value = $op; $op = '='; }
            $this->filters[] = [$key, $op, $value]; return $this;
        }
        public function whereIn($key, $values) { return $this->where($key, 'in', $values); }
        public function orderBy($key) { $this->order[] = $key; return $this; }
        public function limit($n) { $this->maximum = $n; return $this; }
        public function lockForUpdate() {
            $db = \Illuminate\Support\Facades\DB::class;
            if (!$db::$locked || $db::$userLocked || $db::$gatewayLocked || count($this->filters) !== 1 || $this->filters[0][0] !== 'id') {
                throw new RuntimeException('Notice delivery locks only its outbox primary key');
            }
            return $this;
        }
        public function get() {
            $rows = array_filter(\Illuminate\Support\Facades\DB::$tables['ae_stripe_outbox'] ?? [], function ($row) {
                foreach ($this->filters as [$key, $op, $value]) {
                    if (!match ($op) { '=' => $row[$key] === $value, '<=' => $row[$key] <= $value, 'in' => in_array($row[$key], $value, true) }) return false;
                }
                return true;
            });
            usort($rows, function ($a, $b) { foreach ($this->order as $key) if ($a[$key] !== $b[$key]) return $a[$key] <=> $b[$key]; return 0; });
            return array_map(fn ($row) => (object) $row, array_slice($rows, 0, $this->maximum));
        }
        public function first() { return $this->get()[0] ?? null; }
        public function exists() { return $this->first() !== null; }
        public function insertOrIgnore($row) {
            foreach (\Illuminate\Support\Facades\DB::$tables['ae_stripe_outbox'] ?? [] as $stored) {
                if ($stored['kind'] === $row['kind'] && $stored['source'] === $row['source'] && $stored['recipient_id'] === $row['recipient_id']) return 0;
            }
            $row['id'] = count(\Illuminate\Support\Facades\DB::$tables['ae_stripe_outbox'] ?? []) + 1;
            \Illuminate\Support\Facades\DB::$tables['ae_stripe_outbox'][$row['id']] = $row;
            return 1;
        }
        public function update($values) { foreach ($this->get() as $row) \Illuminate\Support\Facades\DB::$tables['ae_stripe_outbox'][$row->id] = array_replace((array) $row, $values); }
    }
    function pendingOutbox(): array { return array_filter(\Illuminate\Support\Facades\DB::$tables['ae_stripe_outbox'] ?? [], fn ($row) => $row['state'] === 'pending'); }
    function dueOutbox(): void { foreach (\Illuminate\Support\Facades\DB::$tables['ae_stripe_outbox'] ?? [] as $id => $row) \Illuminate\Support\Facades\DB::$tables['ae_stripe_outbox'][$id]['next_at'] = 0; }
    class ExtensionLockQuery {
        private ?string $scope = null;
        public function insertOrIgnore(array $row) {
            $key = $row['scope'];
            if (isset(\Illuminate\Support\Facades\DB::$tables['ae_stripe_locks'][$key])) return 0;
            \Illuminate\Support\Facades\DB::$tables['ae_stripe_locks'][$key] = $row;
            return 1;
        }
        public function where($key, $value) {
            if ($key !== 'scope') throw new RuntimeException('Lock query needs its primary key');
            $this->scope = $value; return $this;
        }
        public function lockForUpdate() {
            $db = \Illuminate\Support\Facades\DB::class;
            if (!$db::$locked || !$this->scope || !isset($db::$tables['ae_stripe_locks'][$this->scope])) throw new RuntimeException('Lock row must exist before locking');
            if (str_starts_with($this->scope, 'user:')) {
                if ($hook = $db::$beforeUserLock) {
                    $db::$beforeUserLock = null;
                    $before = \App\Helpers\ExtensionHelper::$payments;
                    $hook();
                    foreach (\App\Helpers\ExtensionHelper::$payments as $key => $row) if (($before[$key] ?? null) !== $row) $db::$concurrentPayments[$key] = $row;
                }
                $db::$userLocked = true;
            } else $db::$gatewayLocked = true;
            $db::$modelLocks[] = 'ae_stripe_locks:' . $this->scope;
            return $this;
        }
        public function firstOrFail() { return (object) \Illuminate\Support\Facades\DB::$tables['ae_stripe_locks'][$this->scope]; }
    }
    class TransactionClassificationQuery {
        private $id;
        public function where($key, $value) {
            if ($key !== 'id') throw new \RuntimeException('Unexpected transaction classification filter');
            $this->id = $value; return $this;
        }
        public function update($values) {
            if (!\Illuminate\Support\Facades\DB::$locked || !\Illuminate\Support\Facades\DB::$userLocked) throw new \RuntimeException('Classification requires payment locks');
            foreach (\App\Helpers\ExtensionHelper::$payments as $key => $row) {
                if (crc32($key) === $this->id) {
                    \App\Helpers\ExtensionHelper::$payments[$key] = array_replace($row, $values); return 1;
                }
            }
            return 0;
        }
    }
    class TransactionMethodQuery {
        public function eachById($callback, $column) {} // Fresh install. The native migration test covers existing rows.
        private $id;
        public function where($key, $value) { $this->id = $value; return $this; }
        public function exists() { return isset(\Illuminate\Support\Facades\DB::$tables['ae_stripe_transaction_methods'][$this->id]); }
        public function first() { $row = \Illuminate\Support\Facades\DB::$tables['ae_stripe_transaction_methods'][$this->id] ?? null; return $row ? (object) ($row + ['failure_reason' => null]) : null; }
        public function delete() {
            if (!\Illuminate\Support\Facades\DB::$locked) throw new \RuntimeException('Method deletion requires settlement locks');
            unset(\Illuminate\Support\Facades\DB::$tables['ae_stripe_transaction_methods'][$this->id]);
        }
        public function insertOrIgnore($row) {
            if (!\Illuminate\Support\Facades\DB::$locked) throw new \RuntimeException('Method write requires settlement locks');
            \Illuminate\Support\Facades\DB::$tables['ae_stripe_transaction_methods'][$row['invoice_transaction_id']] ??= $row;
        }
    }
    function report($error) { $GLOBALS['reportedErrors'][] = $error; }
    function config($key, $default = null) { return $GLOBALS['fakeConfig'][$key] ?? $default; }
    function now() { return new class { public function format($format) { return (new \DateTimeImmutable($GLOBALS['fakeToday'] ?? '2026-10-31'))->format($format); } public $timestamp = 1700000000; public function getPreciseTimestamp() { return $this->timestamp * 1000000; } public function startOfDay() { return $this; } }; }
    function base_path($path) { return ($GLOBALS['paymenterBase'] ?? dirname(__DIR__)) . '/' . (isset($GLOBALS['paymenterBase']) ? $path : str_replace('extensions/Gateways/', 'extension/', $path)); }
    function app($class = null) { if ($class) { $concrete = $GLOBALS['fakeBindings'][$class] ?? $class; return new $concrete; } return new class { public function bind($class, $callback) {} public function bound($class) { return isset($GLOBALS['fakeBindings'][$class]) || class_exists($class); } public function runningConsoleCommand($command) { return false; } public function runningInConsole() { return $GLOBALS['fakeConsole'] ?? true; } public function booted($callback) { $callback(); } }; }
    function abort($status, $message = '') { throw new \RuntimeException('HTTP ' . $status); }
    function abort_unless($condition, $status) { if (!$condition) throw new \RuntimeException('HTTP ' . $status); }
    function abort_if($condition, $status, $message = '') { if ($condition) throw new \RuntimeException('HTTP ' . $status); }
    function __($key, $values = []) { return $key; }
    function view($name, $data) { return compact('name', 'data'); }
    function url($path = null) {
        if ($path === null) return new class { public function toRoute($route, $parameters, $absolute) { return url($route->uri); } };
        return ($GLOBALS['fakeAppUrl'] ?? 'https://paymenter.example.com') . $path;
    }
    function route($name, $model = null) { if (!\Illuminate\Support\Facades\Route::$indexNames && !\Illuminate\Support\Facades\Route::has($name)) throw new \RuntimeException('Named route not indexed: ' . $name); return url(\Illuminate\Support\Facades\Route::$names[$name] ?? '/invoices/' . ($model->id ?? '')); }
    function redirect() { return new class { public function to($url) { return $url; } public function route($name) { return $this; } public function with($key, $value) { return $value; } }; }
    function response() { return new class { public function json($data, $status = 200) { return compact('data', 'status'); } }; }
    function csrf_token() { return 'fixture-csrf'; }
}

namespace { require __DIR__ . '/Support/fakes-tables.php'; }
