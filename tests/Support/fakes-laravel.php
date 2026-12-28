<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Offline fakes of Laravel routing, requests, facades and Carbon. Loaded by tests/fakes.php.
namespace Illuminate\Routing {
    class Route {
        public function __construct($methods, public string $uri, $action) {}
    }
}
namespace Illuminate\Http {
    class Request {
        public object $attributes;
        public function __construct(public array $input = [], public string $body = '', public ?string $signature = null) {
            $this->attributes = new class { public array $values = []; public function set($key, $value) { $this->values[$key] = $value; } };
        }
        public function input($key) { return $this->input[$key] ?? null; }
        public function boolean($key) { return (bool) $this->input($key); }
        public function validate($rules) {} // Real rules: tests/native-auto-pay-consent.php; no validation here.
        public function getContent() { return $this->body; }
        public function header($name) { return $this->signature; }
    }
}
namespace Illuminate\Contracts\Queue { interface ShouldQueue {} }
namespace Illuminate\Support\Facades {
    class Queue {
        public static array $jobs = [];
        public static function push($job) { self::$jobs[] = $job; }
    }
    class Route {
        public static $routes = [], $definitions = [], $names = [], $indexNames = true;
        public static function has($name) { return isset(self::$names[$name]); }
        public static function post($path, $action) { self::$routes[] = $path; self::$definitions[$path] = ['method' => 'POST', 'action' => $action]; return new self; }
        public static function get($path, $action) { self::$routes[] = $path; self::$definitions[$path] = ['method' => 'GET', 'action' => $action]; return new self; }
        public function withoutMiddleware($value) { self::$definitions[end(self::$routes)]['withoutMiddleware'] = $value; return $this; }
        public function middleware($value) { self::$definitions[end(self::$routes)]['middleware'] = $value; return $this; }
        public function name($value) { if (self::$indexNames) self::$names[$value] = end(self::$routes); return $this; }
    }
    class RateLimiter {
        public static $limiters = [];
        public static function tooManyAttempts($key, $limit) { return false; } // Real limits: tests/card-throttle.php.
        public static function for($name, $callback) { self::$limiters[$name] = $callback; }
    }
    class Schedule {
        public static $callbacks = [], $events = [];
        public static function call($callback) { self::$callbacks[] = $callback; return self::$events[] = new self; }
        public function name($value) { return $this; }
        public function hourly() { return $this; }
        public function everyMinute() { return $this; }
        public function everyFiveMinutes() { return $this; }
        public $singleServer = false, $overlapMinutes = null;
        public function onOneServer() { $this->singleServer = true; return $this; }
        public function withoutOverlapping($minutes = 1440) { $this->overlapMinutes = $minutes; return $this; }
    }
    class View { public static function addNamespace($name, $path) {} }
    class Event { public static $listeners = []; public static function listen($type, $callback) { foreach ((array) $type as $event) self::$listeners[$event] = $callback; } }
    class Gate { public static function before($callback) {} }
    class Auth { public static $id = 7; public static function id() { return self::$id; } public static function getName() { return 'login_web'; } public static function user() { return self::$id ? \App\Models\User::$row : null; } }
    class Session {
        public static array $values = [], $flashes = [];
        public static function put($key, $value) { self::$values[$key] = $value; }
        public static function get($key) { return self::$values[$key] ?? self::$flashes[$key] ?? null; }
        public static function forget($key) { unset(self::$values[$key], self::$flashes[$key]); }
        public static function flash($key, $value) { self::$flashes[$key] = $value; }
    }
    class Cache {
        public static array $locks = [], $values = [], $expiresAt = [];
        public static ?\Throwable $addFails = null;
        /** Fake clock in seconds: a key added for N seconds can be added again once the clock reaches its expiry. */
        public static int $clock = 0;
        public static function add($key, $value, $seconds) {
            if (self::$addFails) throw self::$addFails;
            if (array_key_exists($key, self::$values) && (self::$expiresAt[$key] ?? PHP_INT_MAX) > self::$clock) return false;
            self::$values[$key] = $value; self::$expiresAt[$key] = self::$clock + $seconds; return true;
        }
        public static function get($key, $default = null) { return self::$values[$key] ?? $default; }
        public static function put($key, $value, $until) { self::$values[$key] = $value; }
        public static function forget($key) { unset(self::$values[$key]); }
        public static $beforeBlock = null;
        public static function lock($key, $seconds) { return new class($key) {
            public function __construct(private string $key) {}
            public function get() { if (Cache::$locks[$this->key] ?? false) return false; return Cache::$locks[$this->key] = true; }
            public function block($seconds) {
                if (Cache::$beforeBlock) { $callback = Cache::$beforeBlock; Cache::$beforeBlock = null; $callback(); }
                if (!$this->get()) throw new \Illuminate\Contracts\Cache\LockTimeoutException;
                return true;
            }
            public function release() { unset(Cache::$locks[$this->key]); }
        }; }
    }
    class DB {
        public static $tables = [];
        public static function connection() { return new class { public function getDatabaseName() { return 'paymenter'; } public function getDriverName() { return DB::$driver; } }; }
        public static $concurrentAgreements = [], $concurrentPayments = [];
        public static function table($name) { return match ($name) { 'ae_stripe_outbox' => new \OutboxQuery,  'ae_stripe_locks' => new \ExtensionLockQuery, 'invoice_transactions' => new \TransactionClassificationQuery, 'ae_stripe_receipts', 'ae_stripe_receipt_entries' => new \ReceiptReturnQuery($name), 'ae_stripe_transaction_methods' => new \TransactionMethodQuery, 'ae_stripe_payment_fees' => new \FeeQuery, 'ae_stripe_attempts', 'ae_stripe_renewals' => new \AttemptQuery($name),
            'ae_stripe_card_saves' => new \KeyedQuery($name, 'id', ['retired' => false, 'notice_consumed' => false,
                'kept' => null, 'message' => null, 'consent_version' => null]),
            'ae_stripe_customer_claims', 'ae_stripe_setup_claims' => new \KeyedQuery($name, 'user_id', []),
            'ae_stripe_card_reservations' => new \KeyedQuery($name, ['user_id', 'reference'], []),
            'ae_stripe_card_removals' => new \KeyedQuery($name, ['user_id', 'clicked', 'reference'], ['detached' => false]),
            'ae_stripe_card_methods' => new \KeyedQuery($name, ['user_id', 'reference'], ['identity' => null, 'save_id' => null,
                'missing' => false, 'removing' => null, 'removed' => false, 'replaced_by' => null]),
            'ae_stripe_card_notices' => new \CardNoticeQuery, 'ae_stripe_auto_pay' => new \KeyedQuery($name, 'user_id', ['generation' => 0]
            + array_fill_keys(['card_id', 'consent_version', 'consented_at', 'consent_generation', 'consent_staff_id', 'card_set_by', 'card_set_at'], null)),
            'ae_stripe_payment_reviews' => new \KeyedQuery($name, 'intent_id', ['accounted_at' => null]),
            'ae_stripe_auto_pay_pending', 'ae_stripe_service_holds' => new \KeyedQuery($name, 'service_id', []) }; }
        public static $beforeUserLock = null, $beforeServiceLock = null, $beforeInvoiceLock = null, $afterTransaction = null;
        public static string $driver = 'sqlite';
        public static bool $readCommitted = false;
        private static bool $nextReadCommitted = false;
        public static function statement($sql) {
            if ($sql !== 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' || self::transactionLevel() !== 0) throw new \RuntimeException('Unexpected isolation change');
            self::$nextReadCommitted = true;
        }
        public static bool $trackPaymentSnapshot = false;
        public static ?array $paymentSnapshot = null;
        private static int $level = 0;
        public static function transactionLevel() { return max(self::$level, self::$locked ? 1 : 0); }
        private static $afterCommit = [];
        public static function afterCommit($callback) { if (!self::$locked) $callback(); else self::$afterCommit[] = $callback; }
        public static $locked = false, $userLocked = false, $gatewayLocked = false;
        public static $modelLocks = [];
        public static function transaction($callback) {
            $priorUserLock = self::$userLocked;
            $priorGatewayLock = self::$gatewayLocked;
            $outerLocked = self::$locked;
            $previousIsolation = self::$readCommitted;
            if (!$outerLocked) { self::$readCommitted = self::$nextReadCommitted; self::$nextReadCommitted = false; }
            // A completed transaction's read view cannot survive into a new save transaction.
            $agreementSnapshot = \App\Models\BillingAgreement::$snapshot;
            if (!$outerLocked) \App\Models\BillingAgreement::$snapshot = null;
            if (!$outerLocked) { self::$concurrentPayments = []; self::$paymentSnapshot = null; }
            $callbacks = count(self::$afterCommit);
            $properties = \App\Models\User::$row?->props->values;
            $before = self::$tables;
            $agreements = \App\Helpers\ExtensionHelper::$agreements;
            $payments = \App\Helpers\ExtensionHelper::$payments;
            $credits = unserialize(serialize(\App\Models\Credit::$rows));
            $fees = \App\Helpers\ExtensionHelper::$fees;
            $audit = \App\Models\Audit::$rows;
            $notifications = \App\Models\Notification::$rows;
            self::$locked = true;
            ++self::$level;
            try { $result = $callback(); } catch (\Throwable $e) { self::$afterCommit = array_slice(self::$afterCommit, 0, $callbacks); if (\App\Models\User::$row && $properties !== null) \App\Models\User::$row->props->values = $properties; self::$tables = $before; \App\Helpers\ExtensionHelper::$payments = array_replace($payments, self::$concurrentPayments); \App\Models\Credit::$rows = $credits; \App\Helpers\ExtensionHelper::$agreements = array_replace($agreements, self::$concurrentAgreements); \App\Helpers\ExtensionHelper::$fees = $fees; \App\Models\Audit::$rows = $audit; \App\Models\Notification::$rows = $notifications; throw $e; }
            finally { self::$readCommitted = $previousIsolation; --self::$level; self::$locked = $outerLocked; self::$userLocked = $priorUserLock; self::$gatewayLocked = $priorGatewayLock; if (!$outerLocked) \App\Models\BillingAgreement::$snapshot = $agreementSnapshot; }
            if ($hook = self::$afterTransaction) { self::$afterTransaction = null; $hook(); }
            if (!$outerLocked) { $pending = self::$afterCommit; self::$afterCommit = []; foreach ($pending as $callback) $callback(); }
            return $result;
        }
    }
    class Log { public static $lines = [], $contexts = [], $warnings = [], $errors = []; public static function info($message, $context = []) { self::$lines[] = $message; self::$contexts[] = $context; } public static function warning($message, $context = []) { self::$warnings[] = [$message, $context]; } public static function error($message, $context = []) { self::$errors[] = [$message, $context]; } }
    class Http {
        public static $calls = [];
        public static $handler;

    }
}
namespace Carbon {
    class Carbon extends \DateTime {
        public static function createFromDate($y, $m, $d) { return new self(sprintf('%04d-%02d-%02d', $y, $m, $d)); }
        public static function createFromTimestamp($timestamp): static { return new static('@' . (int) $timestamp); }
        public function startOfDay() { return $this->setTime(0, 0); }
        public function __get($name) { return match ($name) { 'timestamp' => $this->getTimestamp() }; }
        public function endOfMonth() { $this->modify('last day of this month'); return $this; }
    }
}
