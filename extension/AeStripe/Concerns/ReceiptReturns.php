<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use Paymenter\Extensions\Gateways\AeStripe\{ExtensionLocks, NativeMoneyGuard};

use App\Helpers\ExtensionHelper;
use App\Models\{Audit, Credit, Invoice, InvoiceTransaction, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\{ConnectionException, RequestException};

trait ReceiptReturns
{
    private bool $receiptStripeUnavailable = false;

    private function receiptHeaders()
    {
        return DB::table('ae_stripe_receipts');
    }

    private function receiptEntries()
    {
        return DB::table('ae_stripe_receipt_entries');
    }

    private function receiptRows()
    {
        return $this->receiptEntries()->join('ae_stripe_receipts', 'intent_id', '=', 'payment_intent_id');
    }

    /** Take the gateway scope before the caller takes any native money locks. */
    public function withReceiptScope(int $ownerId, callable $callback): mixed
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        return ExtensionLocks::transaction('user:' . $ownerId, $callback);
    }

    /** Current ledger rows inside the caller's invoice transaction, without gateway scope locks or DDL. */
    public function receiptLedger(Invoice $invoice): array
    {
        $ledger = [];
        foreach ($this->receiptGroups($invoice, true) as [$header, $entries]) {
            foreach ($entries as $entry) $ledger[] = (array) $entry + (array) $header;
        }
        return $ledger;
    }

    private function receiptGroups(Invoice $invoice, bool $locked): iterable
    {
        abort_if($locked && DB::transactionLevel() === 0, 409,
            'Receipt facts need an invoice transaction. Lock the invoice before reading current payment records.');
        $headers = $this->receiptHeaders()->where('invoice_id', $invoice->id)->orderBy('intent_id');
        foreach (($locked ? $headers->lockForUpdate() : $headers)->get() as $header) {
            $entries = $this->receiptEntries()->where('payment_intent_id', $header->intent_id)->orderBy('allocation_key');
            yield [$header, ($locked ? $entries->lockForUpdate() : $entries)->get()];
        }
    }

    /** Verified local posting facts. Pass locked: true only with the caller's invoice lock held. */
    public function receiptPostingFacts(Invoice $invoice, bool $locked = false): array
    {
        abort_if($locked && DB::transactionLevel() === 0, 409,
            'Receipt facts need an invoice transaction. Lock the invoice before reading current payment records.');
        $native = !ExtensionLocks::holds('user:' . $invoice->user_id);
        $transactions = $this->receiptTransactions($invoice->transactions(), 'succeeded', $native, $locked);
        if ($locked) $invoice->setRelation('transactions', collect($transactions));
        $payments = [];
        foreach ($transactions as $payment) $payments[$payment->transaction_id] = true;
        $receipts = []; $hold = false; $invalid = false;
        foreach ($this->receiptGroups($invoice, $locked) as [$header, $entries]) {
            $id = $header->intent_id; $gross = (int) $header->received_minor;
            $payment = $this->receiptPayment($invoice, $id, $gross, $native, $locked);
            if (!$payment || $header->currency !== strtolower($invoice->currency_code) || (int) $header->user_id !== (int) $invoice->user_id) {
                $receipts[$id] = ['receipt_id' => null, 'invalid' => true, 'hold' => true,
                    'reason' => 'Receipt identity or amount does not match the invoice. Reconcile the original payment before using these facts.'];
                $invalid = true; continue;
            }
            $plan = $this->receiptPostingPlan($id, $gross, $entries);
            $plan['invalid'] = $plan['invalid'] || $this->toMinorUnits($payment->refunded_amount ?? 0, $invoice->currency_code) !== $plan['refunded'];
            foreach ($plan['movements'] as $key => [$minor, $credit]) {
                $row = isset($payments[$key]) ? $this->receiptMovement($invoice, $key, $credit, $native, $locked) : null;
                $plan['invalid'] = $plan['invalid'] || $row === false || ($minor === null ? $row !== null
                    : $this->toMinorUnits($row->amount ?? 0, $invoice->currency_code) !== $minor);
            }
            $plan['hold'] = $plan['hold'] || $plan['invalid'];
            $reason = $plan['invalid'] ? 'Payment records do not agree. Check the invoice return history before using these facts.'
                : ($plan['hold'] ? 'A return or reversal remains unresolved. Check the invoice return history and reconcile the outstanding amount.' : null);
            $receipts[$id] = ['receipt_id' => $payment->id, 'gross' => $gross, 'reason' => $reason] + $plan;
            $invalid = $invalid || $plan['invalid'];
            $hold = $hold || $plan['hold'];
        }
        return ['authoritative' => $locked, 'receipts' => $receipts, 'hold' => $hold || $invalid, 'invalid' => $invalid];
    }

    /** Available funding in invoice currency, under the current invoice lock. Invalid evidence is never spendable. */
    public function invoiceFunding(Invoice $invoice): array
    {
        $facts = $this->receiptPostingFacts($invoice, locked: true);
        $held = array_sum(array_column($facts['receipts'], 'reservation'));
        $remaining = $invoice->remaining + $this->fromMinorUnits($held, $invoice->currency_code);
        return ['available' => $invoice->total - $remaining, 'remaining' => $remaining, 'hold' => $facts['hold'], 'invalid' => $facts['invalid']];
    }

    /** Advisory joined ledger read, including inside an enclosing transaction. */
    public function receiptLedgerProjection(Invoice $invoice): array
    {
        return $this->receiptRows()->where('invoice_id', $invoice->id)->orderBy('intent_id')->orderBy('allocation_key')
            ->get()->map(fn ($row) => (array) $row)->all();
    }

    /** Stable discovery pages; recent observations remain behind the five-minute cutoff. */
    public function lostDisputes(int $afterAt, string $afterKey, int $limit): array
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        abort_unless($limit > 0, 409);
        $key = DB::connection()->getDriverName() === 'sqlite'
            ? "(payment_intent_id || ':' || allocation_key) COLLATE BINARY" : "BINARY CONCAT(payment_intent_id, ':', allocation_key)";
        return $this->receiptRows()->where('kind', 'dispute')->where('state', 'lost')
            ->where('updated_at', '<=', now()->timestamp - 300)
            ->where(fn ($q) => $q->where('updated_at', '>', $afterAt)
                ->orWhere(fn ($q) => $q->where('updated_at', $afterAt)->whereRaw("$key > ?", [$afterKey])))
            ->orderBy('updated_at')->orderByRaw($key)->limit($limit)
            ->get()->map(fn ($row) => (array) $row)->all();
    }

    public function receiptReturnStatus(Invoice $invoice, string $paymentIntentId, string $allocationKey): ?array
    {
        if (DB::transactionLevel() > 0) {
            // Close already owns native locks. Read its current ledger without entering the gateway scope.
            $current = Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->user_id === $invoice->user_id, 403);
            $header = $this->receiptHeaders()->where('intent_id', $paymentIntentId)->where('invoice_id', $current->id)->lockForUpdate()->first();
            $receipt = $this->receiptWithAllocations((int) $current->user_id, $header, locked: true);
            return $receipt['allocations'][$allocationKey] ?? null;
        }
        return $this->withPaymentLock($invoice, function ($user, $current) use ($paymentIntentId, $allocationKey) {
            $receipt = $this->readReceipt($user, $paymentIntentId);
            abort_unless(!$receipt || $receipt['invoice_id'] === $current->id, 409);
            return $receipt['allocations'][$allocationKey] ?? null;
        });
    }

    /**
     * Prepare a historical receipt before entering withReceiptScope. Pass the result to allocateReceiptReturn.
     * A null result means the receipt was already in the ledger.
     */
    public function prepareReceiptReturn(Invoice $invoice, string $paymentIntentId): ?array
    {
        abort_unless(DB::transactionLevel() === 0 && preg_match('/^pi_[a-zA-Z0-9]+$/D', $paymentIntentId), 409);
        if ($this->receiptHeaders()->where('intent_id', $paymentIntentId)->exists()) return null;

        $intent = $this->request('get', '/payment_intents/' . $paymentIntentId);
        abort_unless(($intent->id ?? null) === $paymentIntentId && ($intent->status ?? null) === 'succeeded'
            && is_string($intent->customer ?? null) && $intent->customer !== ''
            && is_string($intent->currency ?? null) && is_int($intent->amount_received ?? null) && $intent->amount_received > 0, 409);
        return ['invoice_id' => (int) $invoice->id, 'user_id' => (int) $invoice->user_id, 'payment_intent_id' => $paymentIntentId,
            'charge_id' => $intent->latest_charge ?? null, 'customer' => $intent->customer, 'currency' => strtolower($intent->currency), 'received_minor' => $intent->amount_received];
    }

    /** Advisory local quote in minor units. The staff reservation checks again under the payment lock. */
    public function receiptRefundable(Invoice $invoice, string $paymentIntentId): array
    {
        return $this->refundableReceipt($invoice, $paymentIntentId, locked: false);
    }

    private function refundableReceipt(Invoice $invoice, string $id, bool $locked): array
    {
        $blocked = fn ($block, $reason) => ['amount_minor' => 0, 'block' => $block, 'reason' => $reason];
        if (!$this->gatewayEnabled()) return $blocked('gateway_off', 'AE Stripe is disabled. Enable the gateway before refunding.');
        $facts = $this->receiptPostingFacts($invoice, $locked);
        $plan = $facts['receipts'][$id] ?? null;
        if (!$plan || $facts['invalid']) return $blocked('review_pending',
            'Payment records are missing or do not agree. Reconcile the original payment and invoice return history before refunding.');
        $query = $this->receiptEntries()->where('payment_intent_id', $id);
        $entries = ($locked ? ExtensionLocks::currentRead($query) : $query)->get();
        $observations = $entries->whereIn('kind', ['refund', 'dispute']);
        foreach ($observations as $row) {
            if ($row->kind === 'dispute' && in_array($row->state, ['open', 'inquiry'], true)) return $blocked('open_dispute',
                'Stripe has an open dispute on this payment. Resolve it in Stripe before refunding.');
        }
        if ($plan['hold']) return $blocked('review_pending',
            'A payment return is unresolved. Check the invoice return history and wait for it to be reconciled before refunding.');
        $allocations = $entries->where('kind', 'allocation')->map(fn ($row) => (array) $row)->all();
        $remaining = max(0, min($plan['gross'] - $plan['worst'], $this->receiptAllocationRemaining($plan['gross'], $allocations)));
        if (!$remaining) return $blocked('nothing_left', 'This payment has no refundable amount left. Check its refund and credit history.');
        foreach ($observations as $row) {
            if ($this->receiptObservationBlocksReturn($row)) return $blocked('review_pending',
                'Stripe recorded a refund or dispute on this payment. Reconcile it in Stripe and the invoice return history before returning more money.');
        }
        return ['amount_minor' => $remaining, 'block' => null, 'reason' => null];
    }

    private function receiptObservationBlocksReturn(object $row): bool
    {
        return $row->kind === 'refund' || !in_array($row->state, ['won', 'cleared'], true);
    }

    /** Under caller locks, reserve from the current ledger or evidence returned by prepareReceiptReturn. */
    public function allocateReceiptReturn(Invoice $invoice, string $paymentIntentId, string $allocationKey, int $amountMinor, ?array $preparedReceipt = null, ?User $staffActor = null, ?string $staffReason = null): array
    {
        abort_unless(preg_match('/^pi_[a-zA-Z0-9]+$/D', $paymentIntentId) && $allocationKey !== 'excess' && !$this->isReceiptObservation($allocationKey) && strlen($allocationKey) <= 180 && $allocationKey !== '' && $amountMinor > 0, 409);
        if (DB::transactionLevel() === 0) {
            $preparedReceipt ??= $this->prepareReceiptReturn($invoice, $paymentIntentId);
            $this->withPaymentLock($invoice, fn ($user, $current) => $this->reserveLocalReceiptReturn(
                $user, $current, $paymentIntentId, $allocationKey, $amountMinor, $preparedReceipt, $staffActor, $staffReason));
        } else {
            abort_unless(ExtensionLocks::holds('user:' . $invoice->user_id), 409);
            // The caller already holds the native prefix. Refresh the invoice by its exact key.
            $current = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->user_id === $invoice->user_id, 403);
            $this->reserveLocalReceiptReturn($current->user, $current, $paymentIntentId, $allocationKey, $amountMinor, $preparedReceipt, $staffActor, $staffReason);
        }
        return $this->receiptReturnStatus($invoice, $paymentIntentId, $allocationKey);
    }

    private function reserveLocalReceiptReturn(User $user, Invoice $invoice, string $id, string $key, int $amount, ?array $prepared, ?User $staffActor, ?string $staffReason): void
    {
        $receipt = $this->readReceipt($user, $id);
        if (!$receipt) {
            abort_unless(($prepared['invoice_id'] ?? null) === (int) $invoice->id
                && ($prepared['user_id'] ?? null) === (int) $user->id && ($prepared['payment_intent_id'] ?? null) === $id
                && ($prepared['currency'] ?? null) === strtolower($invoice->currency_code)
                && is_int($prepared['received_minor'] ?? null) && $prepared['received_minor'] > 0, 409);
            $customer = ExtensionLocks::currentRead($user->properties()->where('key', 'stripe_id'))->first()?->value;
            abort_unless($customer && $customer === ($prepared['customer'] ?? null)
                && $this->receiptPayment($invoice, $id, $prepared['received_minor']), 409);
            $intent = (object) ['id' => $id, 'customer' => $customer, 'currency' => $prepared['currency'],
                'amount_received' => $prepared['received_minor'], 'latest_charge' => $prepared['charge_id'] ?? null];
            $receipt = $this->claimReceipt($invoice, $intent);
            abort_unless($receipt, 409);
            $this->projectReceipt($invoice, $receipt);
        }
        abort_unless($receipt['invoice_id'] === (int) $invoice->id && $receipt['currency'] === strtolower($invoice->currency_code), 409);
        $staff = str_starts_with($key, 'staff:');
        if ($staff && isset($receipt['allocations'][$key])) {
            abort_unless($receipt['allocations'][$key]['amount_minor'] === $amount, 409,
                'This return was already requested with a different amount. Refresh the invoice and check its return history.');
            return;
        }
        if (!isset($receipt['allocations'][$key])) {
            if ($staff) {
                $quote = $this->refundableReceipt($invoice, $id, locked: true);
                abort_unless($amount <= $quote['amount_minor'], 409, $quote['reason']
                    ?? 'The refundable amount changed. Refresh the payment and enter an amount within the current limit.');
            } else abort_if($this->invoiceFunding($invoice)['invalid'], 409,
                'Payment records do not agree. Check the invoice return history before reserving another return.');
        }
        $this->reserveReceiptReturn($receipt, $key, $amount);
        $this->writeReceipt($user, $id, $receipt, $key);
        if ($staff) {
            Audit::create(['event' => 'ae_stripe_receipt_return', 'auditable_type' => $invoice->getMorphClass(),
                'auditable_id' => $invoice->id, 'user_type' => $staffActor?->getMorphClass(), 'user_id' => $staffActor?->id,
                'old_values' => [], 'new_values' => ['payment_intent_id' => $id, 'allocation' => $key, 'staff_reason' => $staffReason]
                    + $receipt['allocations'][$key]]);
        }
        DB::afterCommit(fn () => $this->processReceiptReturns($invoice, $id, $key));
    }

    private function readReceipt($user, string $id): ?array
    {
        $row = ExtensionLocks::currentRead($this->receiptHeaders()->where('intent_id', $id))->first();
        return $this->receiptWithAllocations((int) $user->id, $row);
    }

    private function receiptWithAllocations(int $ownerId, ?object $row, bool $locked = false): ?array
    {
        if (!$row) return null;
        abort_unless((int) $row->user_id === $ownerId, 409);
        $receipt = ['user_id' => (int) $row->user_id, 'invoice_id' => (int) $row->invoice_id, 'payment_intent_id' => $row->intent_id,
            'customer' => $row->customer, 'charge_id' => $row->charge_id, 'currency' => $row->currency, 'currency_code' => $row->currency_code,
            'received_minor' => (int) $row->received_minor, 'closed_invoice' => (bool) $row->closed_invoice,
            'subscription_invoice_id' => $row->subscription_invoice_id, 'allocations' => []];
        $entries = $this->receiptEntries()->where('payment_intent_id', $row->intent_id)
            ->where('kind', 'allocation')->orderBy('allocation_key');
        foreach (($locked ? $entries->lockForUpdate() : ExtensionLocks::currentRead($entries))->get() as $entry) {
            $receipt['allocations'][$entry->allocation_key] = ['amount_minor' => (int) $entry->amount_minor,
                'state' => $entry->state, 'refund_id' => $entry->refund_id, 'credit_id' => $entry->credit_id,
                'cash_status' => $entry->cash_status ?? null,
                'provider_created_at' => $entry->provider_created_at, 'key' => $entry->return_key,
                'sent_at' => $entry->sent_at === null ? null : (int) $entry->sent_at, 'reason' => $entry->reason,
                'recheck' => (bool) $entry->recheck, 'recheck_generation' => (int) $entry->recheck_generation];
        }
        return $receipt;
    }

    private function writeReceipt($user, string $id, array $receipt, string $key, ?Invoice $invoice = null): void
    {
        abort_unless((int) $user->id === (int) $receipt['user_id'], 409);
        $a = $receipt['allocations'][$key];
        $this->receiptEntries()->upsert([
            'payment_intent_id' => $id, 'kind' => 'allocation', 'allocation_key' => $key,
            'amount_minor' => $a['amount_minor'], 'return_key' => $a['key'], 'state' => $a['state'],
            'refund_id' => $a['refund_id'], 'cash_status' => $a['cash_status'] ?? null, 'credit_id' => $a['credit_id'] ?? null, 'sent_at' => $a['sent_at'],
            'provider_created_at' => $a['provider_created_at'] ?? null, 'reason' => $a['reason'] ?? null,
            'recheck' => $a['recheck'] ?? false, 'recheck_generation' => $a['recheck_generation'] ?? 0,
            'due_at' => $a['state'] !== 'void' && (!in_array($a['state'], ['refunded', 'credited'], true) || !empty($a['recheck'])) ? time() : null,
            'updated_at' => time(),
        ], ['payment_intent_id', 'kind', 'allocation_key']);
        // Reservation/review-only writes do not change cash evidence; an observed outcome projects in this commit.
        if ($invoice) $this->projectReceipt($invoice, $receipt);
    }

    private function reserveReceiptReturn(array &$receipt, string $key, int $amount): void
    {
        if (isset($receipt['allocations'][$key])) {
            abort_unless($receipt['allocations'][$key]['amount_minor'] === $amount, 409);
            return;
        }
        abort_unless($amount > 0 && $amount <= $this->receiptAllocationRemaining($receipt['received_minor'], $receipt['allocations']), 409);
        $receipt['allocations'][$key] = ['amount_minor' => $amount, 'state' => 'reserved', 'refund_id' => null,
            'key' => 'ae-return-' . hash('sha256', $receipt['payment_intent_id'] . ':' . $key . ':' . $amount), 'sent_at' => null];
    }

    private function receiptAllocationRemaining(int $gross, array $allocations): int
    {
        return $gross - array_sum(array_column(array_filter($allocations, fn ($a) => $a['state'] !== 'void'), 'amount_minor'));
    }

    private function claimReceipt($invoice, $intent, bool $closed = false, ?string $subscriptionInvoiceId = null): ?array
    {
        $charge = $intent->latest_charge ?? null;
        $header = ['intent_id' => $intent->id, 'invoice_id' => (int) $invoice->id, 'user_id' => (int) $invoice->user_id,
            'charge_id' => is_string($charge) ? $charge : ($charge->id ?? null),
            'customer' => $intent->customer ?? null, 'currency' => strtolower($intent->currency), 'currency_code' => $invoice->currency_code,
            'received_minor' => $intent->amount_received, 'closed_invoice' => $closed, 'subscription_invoice_id' => $subscriptionInvoiceId];
        if ($this->receiptHeaders()->insertOrIgnore($header) !== 1) return null;
        return ['payment_intent_id' => $intent->id, 'allocations' => []] + $header;
    }

    private function reserveCapturedExcess($invoice, array $receipt, int $excess): void
    {
        if ($excess <= 0) return;
        $id = $receipt['payment_intent_id'];
        $this->reserveReceiptReturn($receipt, 'excess', $excess);
        $this->writeReceipt($invoice->user, $id, $receipt, 'excess');
        DB::afterCommit(fn () => $this->processReceiptReturns($invoice, $id, 'excess'));
    }

    public function retryReceiptReturns(): void
    {
        if (!$this->gatewayEnabled()) return;
        $this->receiptStripeUnavailable = false;
        foreach ($this->receiptRows()->where('due_at', '<=', time())->orderBy('due_at')->limit(100)->get() as $row) {
            try {
                $invoice = Invoice::findOrFail($row->invoice_id);
                abort_unless((int) $row->user_id === (int) $invoice->user_id, 409);
                $this->processReceiptReturns($invoice, $row->payment_intent_id, $row->allocation_key);
            } catch (\Throwable $e) {
                report($e);
                // Unusable native bindings cannot send money; keep them off the due queue.
                $update = ['due_at' => null];
                if (!in_array($row->state, ['refunded', 'credited'], true)) $update += ['state' => 'review',
                    'reason' => 'Original invoice or owner unavailable. Restore the invoice binding before returning money.'];
                $this->receiptEntries()->where('return_key', $row->return_key)->where('state', $row->state)
                    ->where('recheck_generation', $row->recheck_generation)->update($update);
            }
            if ($this->receiptStripeUnavailable) break;
        }
    }

    private function recordReceiptRefundEvent($refund): bool
    {
        $row = $this->receiptRows()->where('return_key', $refund->metadata->ae_stripe_return ?? '')->first();
        if (!$row || ($refund->payment_intent ?? null) !== $row->payment_intent_id || ($refund->amount ?? null) !== (int) $row->amount_minor
            || strtolower($refund->currency ?? '') !== $row->currency || empty($refund->id)
            || $row->refund_id !== null && $row->refund_id !== $refund->id) return false;
        $invoice = Invoice::findOrFail($row->invoice_id);
        $this->withPaymentLock($invoice, fn ($user, $current) => $this->recheckReceiptReturn($user, $current,
            $this->readReceipt($user, $row->payment_intent_id), $row->allocation_key));
        return true;
    }

    /** Commit due work before HTTP, so an outage or worker crash cannot lose this event. A failure reason also withdraws completion now. */
    private function recheckReceiptReturn($user, $current, array $receipt, string $key, ?string $failure = null): void
    {
        $a = &$receipt['allocations'][$key];
        if (in_array($a['state'], ['credited', 'void'], true)) return;
        $a['recheck'] = true;
        $a['recheck_generation'] = ($a['recheck_generation'] ?? 0) + 1;
        if ($failure !== null) [$a['state'], $a['reason']] = ['review', $failure];
        $this->writeReceipt($user, $receipt['payment_intent_id'], $receipt, $key);
        if ($failure !== null) $this->queueReceiptReturn($user, $current, $receipt, $key);
        DB::afterCommit(fn () => $this->processReceiptReturns($current, $receipt['payment_intent_id'], $key));
    }

    /** Commit the money evidence before attempting the native Paid transition under fresh payment locks. */
    private function settleReleasedFundingAfterCommit($invoice): void
    {
        if ($invoice->status !== 'pending') return;
        DB::afterCommit(function () use ($invoice) {
            try {
                $this->withPaymentLock($invoice, fn ($user, $current) => NativeMoneyGuard::settleReleasedFunding($this, $current));
            } catch (\Throwable $e) {
                // Payment-lock retries have finished. The invoice and its recorded payments remain available for staff.
                report($e);
            }
        });
    }

    private function processReceiptReturns($invoice, string $id, ?string $onlyKey = null): void
    {
        if (!$this->gatewayEnabled()) return;
        $this->receiptStripeUnavailable = false;
        try {
            $keys = $onlyKey !== null ? [$onlyKey] : $this->withPaymentLock($invoice, fn ($user) => array_keys($this->readReceipt($user, $id)['allocations'] ?? []));
            foreach ($keys as $key) {
                // Rotate checked receipts, including failures, so one outage cannot starve the queue.
                $snapshot = $this->withPaymentLock($invoice, function ($user, $current) use ($id, $key) {
                    $receipt = $this->readReceipt($user, $id);
                    abort_unless(($receipt['invoice_id'] ?? null) === $current->id, 409);
                    $this->receiptEntries()->where('return_key', $receipt['allocations'][$key]['key'])
                        ->whereNotNull('due_at')->update(['due_at' => time()]);
                    return $receipt;
                });
                try {
                    $allocation = $snapshot['allocations'][$key];
                    if (in_array($allocation['state'], ['credited', 'void'], true) || $allocation['state'] === 'refunded' && empty($allocation['recheck'])) {
                        continue;
                    }
                    $intent = $this->request('get', '/payment_intents/' . $id, ['expand' => ['latest_charge']]);
                    $invoiceMatches = $this->receiptInvoiceMatches($snapshot, $intent);
                    $otherRefunds = [];
                    $refund = $this->findReceiptRefund($snapshot, $allocation, $otherRefunds);
                    // Remote observations belong to the immutable receipt checked before HTTP, not to the allocation's state.
                    $bound = function ($user, $current, array $receipt) use ($id, $snapshot, $intent, $invoiceMatches) {
                        $payments = $this->lockedTransactions(InvoiceTransaction::where('transaction_id', $id), 'succeeded');
                        $payment = $payments[0] ?? null;
                        abort_unless(strtolower($current->currency_code) === $receipt['currency'] && count($payments) === 1
                            && $payment->invoice->id === $current->id && ($payment->gateway->extension ?? null) === 'AeStripe'
                            && !$payment->is_credit_transaction
                            && $this->toMinorUnits($payment->amount, $receipt['currency']) === $receipt['received_minor'], 409);
                        foreach (['customer', 'currency', 'currency_code', 'received_minor', 'invoice_id', 'closed_invoice', 'subscription_invoice_id'] as $field) {
                            abort_unless(($receipt[$field] ?? null) === ($snapshot[$field] ?? null), 409);
                        }
                        abort_unless(($intent->id ?? null) === $id && ($intent->status ?? null) === 'succeeded'
                            && !empty($receipt['customer']) && $receipt['customer'] === $user->properties()->where('key', 'stripe_id')->first()?->value
                            && ($intent->customer ?? null) === $receipt['customer'] && strtolower($intent->currency ?? '') === $receipt['currency']
                            && ($intent->amount_received ?? null) === $receipt['received_minor']
                            && $invoiceMatches, 409);
                    };
                    // Commit each outside refund this complete list shows, as its webhook would, before any decision or exit,
                    // so neither a skipped decision nor a rolled back settlement can discard it.
                    if ($otherRefunds) $this->withPaymentLock($invoice, function ($user, $current, ?Credit $credit) use ($id, $bound, $otherRefunds) {
                        $receipt = $this->readReceipt($user, $id);
                        $bound($user, $current, $receipt);
                        $released = false;
                        foreach ($otherRefunds as $r) if (count(array_filter($receipt['allocations'], fn ($o) => $o['key'] === ($r->metadata->ae_stripe_return ?? null)
                            && $o['amount_minor'] === ($r->amount ?? null))) !== 1) {
                            $released = $this->recordReceiptReversal($user, $current, $credit, $receipt, $r, 'refund', $r->payment_intent ?? null) || $released;
                        }
                        if ($released) $this->settleReleasedFundingAfterCommit($current);
                    }, withCredit: true);
                    $sending = false;
                    $process = function ($user, $current, ?Credit $credit) use ($id, $key, $snapshot, $intent, $bound, &$refund, $otherRefunds, &$sending) {
                        $receipt = $this->readReceipt($user, $id);
                        $a = &$receipt['allocations'][$key];
                        // An event committed after the read owns the next observation, even if recheck was already true.
                        if (($a['recheck_generation'] ?? 0) !== ($snapshot['allocations'][$key]['recheck_generation'] ?? 0)) return false;
                        if (in_array($a['state'], ['credited', 'void'], true) || $a['state'] === 'refunded' && empty($a['recheck'])) return;
                        $bound($user, $current, $receipt);
                        $reversals = $this->receiptObservations($id);
                        $hasDispute = $hold = $openDispute = false;
                        foreach ($reversals as $row) {
                            $hasDispute = $hasDispute || $row->kind === 'dispute';
                            $hold = $hold || $this->receiptObservationBlocksReturn($row);
                            $openDispute = $openDispute || $row->kind === 'dispute' && !in_array($row->state, ['won', 'cleared'], true);
                        }
                        $canVoid = $key !== 'excess' && $a['sent_at'] === null && $a['refund_id'] === null && !$refund && empty($a['recheck']);
                        $charge = $intent->latest_charge ?? null;
                        // D15 voids keep priority. Otherwise only recorded disputes that ended in our favor allow a match.
                        $external = !$canVoid && !$openDispute && is_object($charge) && isset($charge->disputed) && (!$charge->disputed || $hasDispute)
                            ? $this->externalReceiptReturn($receipt, $a, $charge, $refund, $otherRefunds, $reversals) : null;
                        $found = $external ?? $refund; // The captured own refund stays unchanged for a locked retry.
                        if ($found) {
                            abort_unless(($found->payment_intent ?? null) === $id && ($found->amount ?? null) === $a['amount_minor']
                                && strtolower($found->currency ?? '') === $receipt['currency'] && !empty($found->id)
                                && ($found === $external || ($found->metadata->ae_stripe_return ?? null) === $a['key']), 409);
                            abort_unless($a['refund_id'] === null || $a['refund_id'] === $found->id || $found === $external, 409);
                            if ($a['refund_id'] !== $found->id) $a['cash_status'] = null;
                            $a['refund_id'] = $found->id;
                            $a['provider_created_at'] ??= $this->providerCreatedAt($found);
                            if ($found === $external || ($found->status ?? '') === 'succeeded') {
                                if (($a['cash_status'] ?? null) !== 'failed') $a['cash_status'] = 'confirmed';
                            } elseif (in_array($found->status ?? null, ['failed', 'canceled'], true)) $a['cash_status'] = 'failed';
                        }
                        // A recorded or linked outside refund bars our send, even after it fails.
                        if (!$external && (!is_object($charge) || !isset($charge->disputed) || $charge->disputed
                            || $receipt['charge_id'] !== null && $receipt['charge_id'] !== ($charge->id ?? null)
                            || $hold || !$found && $a['refund_id'] !== null)) {
                            $a['state'] = $canVoid && (!empty($charge->disputed) ? $hasDispute : $hold) ? 'void' : 'review';
                            $a['reason'] = $a['state'] === 'void' ? null : $this->heldReturnReason($receipt, $reversals, array_filter([$refund]));
                        } else {
                            if (!$found && $a['sent_at'] === null) {
                                // Commit a send reservation only after reads prove a refund can run; the next pass decides again.
                                $a['sent_at'] = time();
                                $this->writeReceipt($user, $id, $receipt, $key);
                                return true;
                            }
                            if (!$found && time() - $a['sent_at'] >= 23 * 3600) {
                                $a['state'] = 'review'; $a['reason'] = 'Refund outcome missing. Check this payment in Stripe and its return key in the invoice Audit Log; do not send another refund or credit.';
                            } else {
                                if (!$found) {
                                    // Send under the lock that made this decision, for one bounded request, never in a caller's transaction.
                                    abort_unless(DB::transactionLevel() === 1, 409);
                                    $sending = true;
                                    $refund = $this->request('post', '/refunds', ['payment_intent' => $id, 'amount' => $a['amount_minor'],
                                        'metadata' => ['ae_stripe_return' => $a['key']]], $a['key']);
                                    abort_unless(is_object($refund), 409);
                                    return true; // Apply the response under the locks it needs.
                                }
                                $a['recheck'] = false;
                                // A matched outside refund completes from its recorded state, never from the older list object.
                                $a['state'] = $found === $external ? 'refunded' : match ($found->status ?? '') {
                                    'succeeded' => $a['cash_status'] === 'confirmed' ? 'refunded' : 'review', 'failed', 'canceled' => 'credited', default => 'pending',
                                };
                                if ($found !== $external && ($found->failure_reason ?? '') === 'charge_for_pending_refund_disputed') $a['state'] = 'review';
                                if ($a['state'] === 'credited') {
                                    if (!$credit) $credit = Credit::create(['user_id' => $user->id, 'currency_code' => $receipt['currency_code'], 'amount' => 0]);
                                    $a['credit_id'] = $credit->id;
                                    $credit->update(['amount' => $this->fromMinorUnits($this->toMinorUnits($credit->amount, $receipt['currency']) + $a['amount_minor'], $receipt['currency'])]);
                                }
                                if (in_array($a['state'], ['refunded', 'credited'], true)) {
                                    unset($a['reason']);
                                } else {
                                    $a['reason'] = $a['state'] === 'review' ? $this->heldReturnReason($receipt, $reversals, [$found])
                                        : (($found->status ?? '') === 'requires_action' ? 'Complete the refund instructions in Stripe. Do not issue account credit while this refund is open.' : 'Stripe is processing the refund. We will check it automatically.');
                                }
                            }
                        }
                        // A completed refund or credit normally replaces reserved money with a debit.
                        // Only a decrease in worst exposure makes more funding available to settle.
                        $canRelease = $current->status === 'pending' && !$receipt['closed_invoice']
                            && in_array($a['state'], ['void', 'refunded', 'credited'], true);
                        $entries = $this->receiptEntries()->where('payment_intent_id', $id)->orderBy('allocation_key');
                        $worstBefore = $canRelease ? $this->receiptPostingPlan($id, $receipt['received_minor'],
                            ExtensionLocks::currentRead($entries)->get())['worst'] : null;
                        $this->writeReceipt($user, $id, $receipt, $key, $found ? $current : null);
                        if ($worstBefore !== null && $this->receiptPostingPlan($id, $receipt['received_minor'],
                            ExtensionLocks::currentRead($entries)->get())['worst'] < $worstBefore) {
                            $this->settleReleasedFundingAfterCommit($current);
                        }
                        $this->queueReceiptReturn($user, $current, $receipt, $key);
                        return false;
                    };
                    // Each pass reserves, sends or applies a response. A lock conflict reruns a pass only before its send.
                    while ($this->withPaymentLock($invoice, $process, fn () => !$sending, withCredit: in_array($refund->status ?? null, ['failed', 'canceled'], true))) $sending = false;
                } catch (\Throwable $e) {
                    report($e);
                    if ($e instanceof ConnectionException || $e instanceof RequestException
                        && (in_array($e->response->status(), [401, 403], true) || $e->response->status() >= 500)) $this->receiptStripeUnavailable = true;
                    $this->withPaymentLock($invoice, function ($user, $current) use ($id, $key) {
                        $receipt = $this->readReceipt($user, $id);
                        // A lost commit acknowledgement can follow a successful local commit.
                        if (in_array($receipt['allocations'][$key]['state'], ['refunded', 'credited', 'void'], true) && empty($receipt['allocations'][$key]['recheck'])) return;
                        $receipt['allocations'][$key]['state'] = 'review';
                        $receipt['allocations'][$key]['reason'] = 'Could not verify the return. Check Stripe access and this payment in the invoice Audit Log. Automatic checks will continue; do not issue another refund or credit.';
                        $this->writeReceipt($user, $id, $receipt, $key);
                        $this->queueReceiptReturn($user, $current, $receipt, $key);
                    });
                }
                if ($this->receiptStripeUnavailable) break;
            }
        } catch (\Throwable $e) { report($e); } // Settlement is committed; the scheduler retries.
    }

    /**
     * One Stripe refund outside this ledger that returned the whole charge is this whole-receipt allocation's return.
     * The list proves its identity and charge; the locked ledger must record it, and no other foreign refund, as succeeded.
     */
    private function externalReceiptReturn(array $receipt, array $a, object $charge, ?object $own, array $others, $reversals): ?object
    {
        $refund = count($others) === 1 ? $others[0] : null;
        $recorded = array_values(array_filter([...$reversals], fn ($row) => $row->kind === 'refund'));
        return $refund && !empty($refund->id) && empty($refund->metadata->ae_stripe_return)
            && count($recorded) === 1 && $recorded[0]->refund_id === $refund->id && $recorded[0]->state === 'refunded'
            && ($refund->payment_intent ?? null) === $receipt['payment_intent_id'] && strtolower($refund->currency ?? '') === $receipt['currency']
            && $a['amount_minor'] === $receipt['received_minor'] && ($refund->amount ?? null) === $receipt['received_minor']
            && ($charge->amount_refunded ?? null) === $receipt['received_minor'] && !empty($charge->id)
            && ($refund->charge ?? null) === $charge->id && in_array($receipt['charge_id'], [null, $charge->id], true)
            // A known refund ID of ours is replaced only when this list shows that refund definitively failed.
            && (!$own || in_array($own->status ?? null, ['failed', 'canceled'], true))
            && in_array($a['refund_id'], [null, $refund->id, $own->id ?? null], true) ? $refund : null;
    }

    /** Staff evidence for a held return: our own refund, then each recorded Stripe refund and dispute. No manual refund step. */
    private function heldReturnReason(array $receipt, iterable $reversals, array $own): string
    {
        $money = fn ($amount) => $this->fromMinorUnits((int) $amount, $receipt['currency']) . ' ' . strtoupper($receipt['currency']);
        $found = array_map(fn ($r) => 'refund ' . $r->id . ' (' . $money($r->amount ?? 0) . ', ' . ($r->status ?? 'unknown') . ')', $own);
        foreach ($reversals as $row) {
            [, $kind, $id] = explode(':', $row->allocation_key, 3);
            $found[] = $kind . ' ' . $id . ' (' . ($kind === 'refund' ? $money($row->amount_minor) . ', ' : '') . $row->state . ')';
        }
        return 'Stripe shows ' . ($found ? implode(', ', $found) : 'a disputed or changed charge') . ' on this payment. '
            . 'Checks continue automatically; do not send another refund or credit.';
    }

    private function receiptInvoiceMatches(array $receipt, $intent): bool
    {
        if (!$receipt['closed_invoice']) return true; // The succeeded native receipt proves ordinary settlement.
        if ($receipt['subscription_invoice_id'] === null) return (int) ($intent->metadata->invoice_id ?? 0) === $receipt['invoice_id'];
        // Subscription intents need no checkout metadata. Revalidate their stored invoice and exact paid receipt.
        $invoice = $this->request('get', '/invoices/' . $receipt['subscription_invoice_id']);
        if (($invoice->id ?? null) !== $receipt['subscription_invoice_id'] || ($invoice->status ?? null) !== 'paid'
            || (int) ($invoice->metadata->ae_stripe_invoice_id ?? 0) !== $receipt['invoice_id']
            || ($invoice->customer ?? null) !== $receipt['customer'] || strtolower($invoice->currency ?? '') !== $receipt['currency']
            || ($invoice->amount_paid ?? null) !== $receipt['received_minor']
            || ($invoice->parent->type ?? null) !== 'subscription_details' || empty($invoice->parent->subscription_details->subscription)) return false;
        $payments = $this->request('get', '/invoice_payments', ['invoice' => $invoice->id, 'limit' => 100]);
        $paid = array_values(array_filter($payments->data ?? [], fn ($p) => ($p->status ?? null) === 'paid'));
        return ($payments->has_more ?? true) === false && count($paid) === 1
            && ($paid[0]->amount_paid ?? null) === $receipt['received_minor']
            && ($paid[0]->payment->type ?? null) === 'payment_intent'
            && ($paid[0]->payment->payment_intent ?? null) === $receipt['payment_intent_id'];
    }

    private function receiptTransactions($query, ?string $status, bool $native, bool $locked): array
    {
        if ($locked) return $this->lockedTransactions($query, $status, $native);
        return ($status === null ? $query : $query->where('status', $status))->orderBy('id')->get()->all();
    }

    private function receiptPayment(Invoice $invoice, string $id, int $gross, bool $native = false, bool $locked = true)
    {
        $payments = $this->receiptTransactions(InvoiceTransaction::where('transaction_id', $id), 'succeeded', $native, $locked);
        $payment = $payments[0] ?? null;
        return count($payments) === 1 && $payment->transaction_id === $id && $payment->invoice->id === $invoice->id
            && ($payment->gateway->extension ?? null) === 'AeStripe' && !$payment->is_credit_transaction
            && $this->toMinorUnits($payment->amount, $invoice->currency_code) === $gross ? $payment : null;
    }

    /** Actual native debits and worst additional exposure from the same receipt evidence. */
    private function receiptPostingPlan(string $id, int $gross, iterable $entries): array
    {
        $confirmed = $failed = $amounts = $pendingAllocations = $pendingCash = $disputes = $movements = [];
        $creditAllocations = $disputeLosses = [];
        $credit = 0; $hold = $invalid = false;
        foreach ($entries as $row) {
            $kind = $row->kind; $state = $row->state; $minor = (int) $row->amount_minor;
            $key = $row->refund_id ? 'refund:' . $row->refund_id : $kind . ':' . $row->allocation_key;
            $invalid = $invalid || $minor <= 0 || $minor > $gross || ($amounts[$key] ?? $minor) !== $minor;
            $amounts[$key] = $minor;
            if ($kind === 'allocation') {
                $credited = $state === 'credited';
                $movements[$row->return_key] = [$credited ? -$minor : null, true];
                $invalid = $invalid || !$row->return_key || $credited && !$row->credit_id;
                if ($credited) {
                    $credit += $minor;
                    $creditAllocations[$row->allocation_key] = ['key' => $row->return_key, 'credit_id' => $row->credit_id, 'amount_minor' => $minor];
                }
                if ($row->cash_status === 'confirmed') {
                    $invalid = $invalid || !$row->refund_id;
                    if ($row->refund_id) $confirmed[$key] = $minor;
                }
                if ($state !== 'void' && !$credited) $pendingAllocations[$key] = $minor;
                $hold = $hold || (bool) $row->recheck;
            } elseif ($kind === 'refund') {
                $invalid = $invalid || !$row->refund_id;
                if ($state === 'refunded') $confirmed[$key] = $minor;
                elseif ($state === 'failed') $failed[$key] = true;
                else $pendingCash[$key] = $minor;
            } else {
                $disputes[] = $row;
                if (in_array($state, ['open', 'inquiry'], true)) $pendingCash[$key] = $minor;
            }
        }
        // Canonical failures supersede allocations with the same refund ID.
        $confirmed = array_diff_key($confirmed, $failed);
        $refunded = min($gross, array_sum($confirmed));
        $remaining = $gross - $refunded;
        foreach ($disputes as $row) {
            $loss = $row->state === 'lost' ? min($remaining, (int) $row->amount_minor) : 0;
            $remaining -= $loss;
            $key = 'ae-loss-' . hash('sha256', $id . ':' . $row->allocation_key);
            $movements[$key] = [-$loss, false];
            $disputeLosses[$row->allocation_key] = ['key' => $key, 'amount_minor' => $loss];
        }
        $pendingAllocations = array_diff_key($pendingAllocations, $confirmed);
        $pendingCash = array_diff_key($pendingCash, $confirmed, $pendingAllocations);
        // Credit is independent of the cash ceiling. An unresolved allocation can become cash OR credit, not both.
        $cash = $gross - $remaining;
        $actual = $cash + $credit;
        $worst = min($gross, $cash + array_sum($pendingCash)) + $credit + array_sum($pendingAllocations);
        return ['refunded' => $refunded, 'credit' => $credit, 'loss' => $cash - $refunded, 'movements' => $movements,
            'confirmed_refunds' => $confirmed, 'credit_allocations' => $creditAllocations, 'dispute_losses' => $disputeLosses,
            'actual' => $actual, 'worst' => $worst, 'reservation' => max(0, $worst - $actual),
            'hold' => $hold || (bool) $pendingCash || (bool) $pendingAllocations, 'invalid' => $invalid];
    }

    /** Native record of one receipt. Allocation workflow state is not proof of cash movement. */
    private function projectReceipt(Invoice $invoice, array $receipt): void
    {
        abort_unless($receipt['invoice_id'] === (int) $invoice->id && $receipt['user_id'] === (int) $invoice->user_id
            && $receipt['currency'] === strtolower($invoice->currency_code), 409);
        $id = $receipt['payment_intent_id'];
        $payment = $this->receiptPayment($invoice, $id, $receipt['received_minor']);
        abort_unless($payment, 409);
        $entries = ExtensionLocks::currentRead($this->receiptEntries()->where('payment_intent_id', $id)->orderBy('allocation_key'))->get();
        $plan = $this->receiptPostingPlan($id, $receipt['received_minor'], $entries);
        if ($plan['invalid']) abort(409, 'Payment records do not agree. Check the invoice return history before recording another return.');
        $refunded = $plan['refunded'];
        if ($this->toMinorUnits($payment->refunded_amount ?? 0, $receipt['currency']) !== $refunded) {
            DB::table('invoice_transactions')->where('id', $payment->id)->update([
                'refunded_amount' => $this->fromMinorUnits($refunded, $receipt['currency']),
            ]);
        }
        foreach ($plan['movements'] as $key => [$minor, $credit]) {
            if ($minor !== null) $this->postReceiptMovement($invoice, $receipt, $key, $minor, $credit);
        }
    }

    /** A missing movement differs from a conflicting identity. */
    private function receiptMovement(Invoice $invoice, string $key, bool $credit, bool $native = false, bool $locked = true)
    {
        $rows = $this->receiptTransactions(InvoiceTransaction::where('transaction_id', $key), null, $native, $locked);
        if (!$rows) return null;
        $row = $rows[0];
        return count($rows) === 1 && $row->transaction_id === $key && $row->invoice->id === $invoice->id && ($row->gateway->extension ?? null) === 'AeStripe'
            && ($row->status->value ?? $row->status) === 'succeeded' && (bool) $row->is_credit_transaction === $credit
            && $row->amount <= 0 && (float) ($row->refunded_amount ?? 0) === 0.0 ? $row : false;
    }

    private function postReceiptMovement(Invoice $invoice, array $receipt, string $key, int $minor, bool $credit): void
    {
        $row = $this->receiptMovement($invoice, $key, $credit);
        abort_if($row === false, 409);
        if ($row) {
            if ($this->toMinorUnits($row->amount, $receipt['currency']) !== $minor) {
                abort_if($credit, 409); // Only a dispute's unreturned share may change.
                DB::table('invoice_transactions')->where('id', $row->id)->update(['amount' => $this->fromMinorUnits($minor, $receipt['currency'])]);
            }
        } elseif ($minor !== 0) {
            $post = fn () => ExtensionHelper::addPayment($invoice, 'AeStripe',
                $this->fromMinorUnits($minor, $receipt['currency']), null, $key, isCreditTransaction: $credit);
            $this->writeNativeTransaction($invoice, $post, $receipt['closed_invoice']);
        }
    }

    private function findReceiptRefund(array $receipt, array $allocation, array &$otherRefunds): ?object
    {
        $cursor = null; $found = null;
        for ($page = 0; $page < 10; $page++) {
            $list = $this->request('get', '/refunds', array_filter(['payment_intent' => $receipt['payment_intent_id'], 'limit' => 100, 'starting_after' => $cursor]));
            abort_unless(is_array($list->data ?? null) && is_bool($list->has_more ?? null), 409);
            foreach ($list->data as $refund) {
                if (($refund->metadata->ae_stripe_return ?? null) === $allocation['key']) {
                    abort_unless($found === null && $allocation['amount_minor'] === ($refund->amount ?? null), 409); $found = $refund;
                } else $otherRefunds[] = $refund; // Attribute against the current ledger under the payment lock.
            }
            if (!$list->has_more) return $found;
            $next = end($list->data)->id ?? null;
            abort_unless($next && $next !== $cursor, 409); $cursor = $next;
        }
        abort(409); // Truncated history cannot prove it is safe to send.
    }

    private function queueReceiptReturn($user, $current, array $receipt, string $key): void
    {
        $a = $receipt['allocations'][$key];
        $id = $receipt['payment_intent_id'];
        $outcome = ['payment_intent_id' => $id, 'allocation' => $key, 'state' => $a['state'],
            'reason' => $a['reason'] ?? '', 'staff_only' => (int) $this->receiptStripeUnavailable];
        if (!$this->invoiceAuditExists($current, 'ae_stripe_receipt_return', $outcome)) {
            $audit = Audit::create(['event' => 'ae_stripe_receipt_return', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
                'old_values' => [], 'new_values' => $outcome + $a]);
            $notices = [];
            if (!$this->receiptStripeUnavailable && $a['state'] !== 'void') $notices[] = ['user_id' => $user->id, 'title' => 'Payment return', 'url' => route('invoices.show', $current),
                'body' => match ($a['state']) {
                    'refunded' => 'A payment of ' . number_format($this->fromMinorUnits($a['amount_minor'], $receipt['currency']), $this->currencyDecimals($receipt['currency']), '.', '') . ' ' . strtoupper($receipt['currency']) . ' has been returned to your original payment method.',
                    'credited' => 'Stripe could not refund your original payment method. The returned amount is now account credit. Open the invoice or contact support for help.',
                    'pending' => 'Your payment return is processing. We are checking it automatically. Open the invoice or contact support for help.',
                    default => 'Your payment return needs attention. We are checking it automatically. Contact support with invoice ' . $this->invoiceLabel($current) . ' for help.',
                }];
            if ($a['state'] === 'review' || str_contains($a['reason'] ?? '', 'instructions')) {
                $notices = array_merge($notices, $this->staffPaymentNotices('invoice', [
                    'title' => 'Stripe payment return needs attention', 'url' => $this->adminInvoiceUrl($current),
                    'body' => 'Invoice ' . $this->invoiceLabel($current) . ', payment ' . $id . ': ' . $a['reason']]));
            } elseif ($a['state'] === 'credited') {
                $notices = array_merge($notices, $this->staffPaymentNotices('invoice', [
                    'title' => 'Refund became credit', 'url' => $this->adminInvoiceUrl($current),
                    'body' => 'Stripe could not complete the refund on invoice ' . $this->invoiceLabel($current)
                        . '. The returned amount is now account credit. Check the invoice return history before issuing another return.']));
            }
            $this->queuePaymentNotices($audit, $notices);
            if (!$this->receiptStripeUnavailable && in_array($a['state'], ['refunded', 'credited'], true)) {
                $this->queuePaymentNotices($audit, [$notices[0]], [
                    'kind' => 'ae_stripe_return_mail:' . $a['state'], 'source' => $a['key'],
                ]);
            }
        }
    }
}
