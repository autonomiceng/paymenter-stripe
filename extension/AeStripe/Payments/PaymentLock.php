<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use App\Models\{Credit, Invoice, InvoiceTransaction, Order, Service, User};
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** The payment lock in the shared money order, and the locked reads that run inside it. */
final class PaymentLock
{
    // Retry local settlement after rollback. Confirmation retries recording without repeating Stripe writes.
    private const SETTLEMENT_ATTEMPTS = 3;
    private const LOCK_WITHOUT_WAIT = ' nowait';

    /**
     * Runs $callback under the customer's extension scope and the invoice's exact primary key, and runs it again when MariaDB
     * rolls it back as a deadlock victim. With $rerun, a rolled back transaction runs again only while $rerun() is
     * true: a callback that sends a Stripe write makes it false first, so that write is never sent twice.
     * Shared money order: gateway scope, owner and any credit used, invoice and its items, then dependent rows.
     * An invoice-only native transaction must defer any work that needs the gateway scope or owner.
     */
    public static function withPaymentLock($invoice, callable $callback, ?callable $rerun = null, bool $withCredit = false, ?callable $missingInvoice = null)
    {
        $locked = function () use ($invoice, $callback, $withCredit, $missingInvoice) {
            $user = User::where('id', $invoice->user_id)->lockForUpdate()->firstOrFail();
            $credit = $withCredit ? self::lockedCredit($user, $invoice->currency_code) : null;
            $query = Invoice::where('id', $invoice->id)->lockForUpdate();
            $current = $missingInvoice ? $query->first() : $query->firstOrFail();
            if (!$current) return $missingInvoice();
            abort_unless($current->user_id === $user->id, 403);
            abort_unless(!$withCredit || $current->currency_code === $invoice->currency_code, 409);
            $current->setRelation('items', $current->items()->orderBy('id')->lockForUpdate()->get());
            $current->setRelation('adjustmentNotes', $current->adjustmentNotes()->orderBy('id')->lockForUpdate()->get());
            return $callback($user, $current, $credit);
        };
        for ($attempt = 1; ; ++$attempt) {
            try {
                return ExtensionLocks::transaction('user:' . $invoice->user_id, $locked, $rerun ? 1 : self::SETTLEMENT_ATTEMPTS);
            } catch (\Throwable $e) {
                if ($attempt >= self::SETTLEMENT_ATTEMPTS || DB::transactionLevel() > 0 || ($rerun && !$rerun())) throw $e;
                $queryError = $e instanceof QueryException ? $e : $e->getPrevious();
                if ($queryError instanceof QueryException && str_ends_with($queryError->getSql(), ' for update' . self::LOCK_WITHOUT_WAIT)
                    && in_array((int) ($queryError->errorInfo[1] ?? 0), [1205, 3572], true)) {
                    // Core service upgrades can already hold a service before taking its owner. Wait on that
                    // row here, after rolling back the money prefix, then recheck the complete scope.
                    $sql = substr($queryError->getSql(), 0, -strlen(self::LOCK_WITHOUT_WAIT));
                    DB::transaction(fn () => DB::select($sql, $queryError->getBindings()));
                } elseif (!$rerun || !self::lockConflict($e)) {
                    throw $e;
                }
            }
        }
    }

    /** Lock referenced orders before services and recheck a service if its order changed during discovery. */
    public static function lockPaymentServices(array $ids): array
    {
        sort($ids, SORT_NUMERIC);
        $orderIds = [];
        foreach ($ids as $id) {
            $orderId = Service::where('id', $id)->first()?->order_id ?? null;
            if ($orderId !== null) $orderIds[$orderId] = $orderId;
        }
        sort($orderIds, SORT_NUMERIC);
        $lock = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'for update' . self::LOCK_WITHOUT_WAIT : true;
        foreach ($orderIds as $id) {
            Order::where('id', $id)->lock($lock)->firstOrFail();
        }
        $services = [];
        foreach ($ids as $id) {
            $query = Service::where('id', $id);
            $service = ($lock === true ? $query->lockForUpdate() : $query->lock($lock))->first();
            if (!$service) continue;
            $orderId = $service->order_id ?? null;
            abort_unless($orderId === null || in_array($orderId, $orderIds, true), 409);
            $services[$id] = $service;
        }
        return $services;
    }

    /** A deadlock or lock wait timeout, after which MariaDB has rolled the work back and it can run again. */
    public static function lockConflict(\Throwable $e): bool
    {
        return $e instanceof \Illuminate\Database\DeadlockException || $e instanceof \Illuminate\Database\QueryException
            && preg_match('/SQLSTATE\[40001\]|Deadlock found when trying to get lock|Lock wait timeout exceeded/', $e->getMessage());
    }

    /** Read extension properties under the customer's extension scope, without locking shared index gaps. */
    public static function lockedUserProperty($user, string $key)
    {
        return $user->properties()->where('key', $key)->first();
    }

    /** Read and sort the customer's extension properties without a locking range scan. */
    public static function lockedUserProperties($user, string $prefix): array
    {
        $rows = [];
        foreach ($user->properties()->where('key', 'like', $prefix . '%')->get() as $row) {
            if ($locked = $user->properties()->where('key', $row->key)->first()) $rows[] = $locked;
        }
        return $rows;
    }

    /**
     * Discover payments after the invoice lock, then lock existing rows by primary key in id order. An enclosing
     * transaction needs locking discovery because its earlier read view can omit newly committed payments. Fresh
     * transactions avoid range locks: even indexed transaction_id and invoice_id reads may share gaps under
     * repeatable read. The receipt identity index confines the native gate's current reads to the requested key.
     */
    public static function lockedTransactions($query, ?string $status = null, bool $current = false): array
    {
        $query = $status === null ? $query : $query->where('status', $status);
        $ids = ($current ? $query->lockForUpdate() : ExtensionLocks::currentRead($query))->pluck('id')->all();
        $locked = [];
        sort($ids);
        foreach ($ids as $id) {
            $row = InvoiceTransaction::whereKey($id)->lockForUpdate()->first();
            if (!$row) continue;
            if ($status === null || ($row->status->value ?? $row->status) === $status) $locked[] = $row;
        }
        return $locked;
    }

    /**
     * The owner's account credit in a currency, then locked by primary key. Creation callers take the core user row
     * before the transaction's first plain read. Null when there is none; the caller inserts without a locking read. A locking
     * read of a missing credit locks the credits user_id index gap shared with other customers, and two customers who
     * each lock that gap and then insert their credit deadlock.
     */
    public static function lockedCredit($user, string $currency): ?Credit
    {
        $credit = Credit::where('user_id', $user->id)->where('currency_code', $currency)->orderBy('id');
        $id = ExtensionLocks::currentRead($credit)->value('id');
        return $id ? Credit::whereKey($id)->lockForUpdate()->first() : null;
    }
}
