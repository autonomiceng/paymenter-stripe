<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{IntentRead, RefundRead, Money, DisputeRead, Client};
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Reviews, Settlement, Fees};
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;

use App\Models\{Audit, Credit, Invoice, InvoiceTransaction, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\{ConnectionException, RequestException};

/** Money going back from a receipt: each return reserved, sent, checked and recorded, and the refunds and disputes Stripe reports on the receipt. */
final class Returns
{
    private bool $receiptStripeUnavailable = false;

    public function __construct(private Client $client, private Fees $fees) {}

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
        foreach (Ledger::receiptGroups($invoice, true) as [$header, $entries]) {
            foreach ($entries as $entry) $ledger[] = (array) Ledger::receiptRow((object) ((array) $entry + (array) $header));
        }
        return $ledger;
    }

    /** Advisory joined ledger read, including inside an enclosing transaction. */
    public function receiptLedgerProjection(Invoice $invoice): array
    {
        return Ledger::receiptRows()->where('invoice_id', $invoice->id)->orderBy('intent_id')->orderBy('allocation_key')
            ->get()->map(fn ($row) => (array) Ledger::receiptRow($row))->all();
    }

    /** Stable discovery pages; recent observations remain behind the five-minute cutoff. */
    public function lostDisputes(int $afterAt, string $afterKey, int $limit): array
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        abort_unless($limit > 0, 409);
        $key = DB::connection()->getDriverName() === 'sqlite'
            ? "(payment_intent_id || ':' || allocation_key) COLLATE BINARY" : "BINARY CONCAT(payment_intent_id, ':', allocation_key)";
        return Ledger::receiptRows()->where('kind', 'dispute')->where('state', 'lost')
            ->where('updated_at', '<=', now()->timestamp - 300)
            ->where(fn ($q) => $q->where('updated_at', '>', $afterAt)
                ->orWhere(fn ($q) => $q->where('updated_at', $afterAt)->whereRaw("$key > ?", [$afterKey])))
            ->orderBy('updated_at')->orderByRaw($key)->limit($limit)
            ->get()->map(fn ($row) => (array) Ledger::receiptRow($row))->all();
    }

    public function receiptReturnStatus(Invoice $invoice, string $paymentIntentId, string $allocationKey): ?array
    {
        if (DB::transactionLevel() > 0) {
            // Close already owns native locks. Read its current ledger without entering the gateway scope.
            $current = Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->user_id === $invoice->user_id, 403);
            $header = Ledger::receiptHeaders()->where('intent_id', $paymentIntentId)->where('invoice_id', $current->id)->lockForUpdate()->first();
            $receipt = Ledger::receiptWithAllocations((int) $current->user_id, $header, locked: true);
            return $receipt['allocations'][$allocationKey] ?? null;
        }
        return PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($paymentIntentId, $allocationKey) {
            $receipt = Ledger::readReceipt($user, $paymentIntentId);
            abort_unless(!$receipt || $receipt['invoice_id'] === $current->id, 409);
            return $receipt['allocations'][$allocationKey] ?? null;
        });
    }

    /** Every capture records its receipt before the native payment, so null is the only answer; a payment without one is refused. */
    public function prepareReceiptReturn(Invoice $invoice, string $paymentIntentId): ?array
    {
        abort_unless(DB::transactionLevel() === 0 && preg_match('/^pi_[a-zA-Z0-9]+$/D', $paymentIntentId), 409);
        if (!Ledger::receiptHeaders()->where('intent_id', $paymentIntentId)->exists()) Ledger::refuseMissingReceipt();
        return null;
    }

    /** Under caller locks, reserve from the current ledger. The prepared argument is kept for the contract and unused. */
    public function allocateReceiptReturn(Invoice $invoice, string $paymentIntentId, string $allocationKey, int $amountMinor, ?array $preparedReceipt = null): array
    {
        abort_unless(preg_match('/^pi_[a-zA-Z0-9]+$/D', $paymentIntentId) && $allocationKey !== 'excess' && !Ledger::isReceiptObservation($allocationKey) && strlen($allocationKey) <= 180 && $allocationKey !== '' && $amountMinor > 0, 409);
        if (DB::transactionLevel() === 0) {
            PaymentLock::withPaymentLock($invoice, fn ($user, $current) => $this->reserveLocalReceiptReturn(
                $user, $current, $paymentIntentId, $allocationKey, $amountMinor));
        } else {
            abort_unless(ExtensionLocks::holds('user:' . $invoice->user_id), 409);
            // The caller already holds the native prefix. Refresh the invoice by its exact key.
            $current = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->user_id === $invoice->user_id, 403);
            $this->reserveLocalReceiptReturn($current->user, $current, $paymentIntentId, $allocationKey, $amountMinor);
        }
        return $this->receiptReturnStatus($invoice, $paymentIntentId, $allocationKey);
    }

    private function reserveLocalReceiptReturn(User $user, Invoice $invoice, string $id, string $key, int $amount): void
    {
        $receipt = Ledger::readReceipt($user, $id) ?? Ledger::refuseMissingReceipt();
        abort_unless($receipt['invoice_id'] === (int) $invoice->id && $receipt['currency'] === strtolower($invoice->currency_code), 409);
        if (!isset($receipt['allocations'][$key])) abort_if(Ledger::invoiceFunding($invoice)['invalid'], 409,
            'Payment records do not agree. Check Transactions and the Audit Log on the invoice against Stripe before requesting another return.');
        Ledger::reserveReceiptReturn($receipt, $key, $amount);
        $this->writeReceipt($user, $id, $receipt, $key);
        DB::afterCommit(fn () => $this->processReceiptReturns($invoice, $id, $key));
    }

    private function writeReceipt($user, string $id, array $receipt, string $key, ?Invoice $invoice = null): void
    {
        Ledger::writeAllocation($user, $id, $receipt, $key);
        // Reservation/review-only writes do not change cash evidence; an observed outcome projects in this commit.
        if ($invoice) Settlement::project($invoice, $receipt);
    }

    public function retryReceiptReturns(): void
    {
        if (!Bundled::gatewayEnabled()) return;
        $this->receiptStripeUnavailable = false;
        foreach (Ledger::receiptRows()->where('due_at', '<=', time())->orderBy('due_at')->limit(100)->get() as $row) {
            try {
                $invoice = Invoice::findOrFail($row->invoice_id);
                abort_unless((int) $row->user_id === (int) $invoice->user_id, 409);
                $this->processReceiptReturns($invoice, $row->payment_intent_id, $row->allocation_key);
            } catch (\Throwable $e) {
                report($e);
                // Unusable native bindings cannot send money; keep them off the due queue.
                Ledger::receiptEntries()->where('payment_intent_id', $row->payment_intent_id)->where('kind', 'allocation')
                    ->where('allocation_key', $row->allocation_key)->where('state', $row->state)->update(['due_at' => null, 'state' => 'review',
                    'reason' => 'Automatic checks for this return stopped. Check the error log and verify the original invoice, its customer and payment against Stripe. Restore the original invoice and its original customer if missing or changed. Do not issue another refund or credit until the error is resolved.']);
            }
            if ($this->receiptStripeUnavailable) break;
        }
    }

    /** A webhook for our own refund runs its return's step at once. False: the refund is not one of this ledger's returns. */
    public function advanceReturnOnRefund($refund): bool
    {
        $row = null;
        foreach (Ledger::receiptRows()->where('payment_intent_id', $refund->payment_intent ?? '')->where('kind', 'allocation')->get() as $own) {
            if (Ledger::returnKey($own->payment_intent_id, $own->allocation_key, (int) $own->amount_minor) === ($refund->metadata->ae_stripe_return ?? null)) {
                $row = Ledger::receiptRow($own);
            }
        }
        if (!$row || ($refund->payment_intent ?? null) !== $row->payment_intent_id || ($refund->amount ?? null) !== (int) $row->amount_minor
            || strtolower($refund->currency ?? '') !== $row->currency || empty($refund->id)
            || $row->refund_id !== null && $row->refund_id !== $refund->id) return false;
        $this->advanceReceiptReturn(Invoice::findOrFail($row->invoice_id), $row->payment_intent_id, $row->allocation_key, refundEvent: true);
        return true;
    }

    /** A recorded outside refund withdraws a return's completion: it waits in review, due for its next step. Credit and void stand. */
    private function holdReceiptReturn($user, $current, array $receipt, string $key, string $reason): void
    {
        $a = &$receipt['allocations'][$key];
        if (in_array($a['state'], ['credited', 'void'], true)) return;
        [$a['state'], $a['reason']] = ['review', $reason];
        $this->writeReceipt($user, $receipt['payment_intent_id'], $receipt, $key);
        $this->queueReceiptReturn($user, $current, $receipt, $key);
        DB::afterCommit(fn () => $this->processReceiptReturns($current, $receipt['payment_intent_id'], $key));
    }

    /** The worker and each settlement run the step for one return, or for every return of a payment; a failed step is reported, never thrown. */
    public function processReceiptReturns($invoice, string $id, ?string $onlyKey = null): void
    {
        if (!Bundled::gatewayEnabled()) return;
        try {
            $keys = $onlyKey !== null ? [$onlyKey] : PaymentLock::withPaymentLock($invoice, fn ($user) => array_keys(Ledger::readReceipt($user, $id)['allocations'] ?? []));
            foreach ($keys as $key) {
                try { $this->advanceReceiptReturn($invoice, $id, $key); } catch (\Throwable $e) { report($e); }
                if ($this->receiptStripeUnavailable) break;
            }
        } catch (\Throwable $e) { report($e); } // Settlement is committed; the scheduler retries.
    }

    /**
     * The one step that moves a return: read Stripe, then record under the payment lock what the read means for its row.
     * A reservation, the worker, the reply to our own refund and that refund's webhook all run it. A refunded return is
     * read only for its refund's webhook, and only that refund's failure changes it. A step that fails leaves the return
     * in review and due, then throws: the worker reports it, and the webhook answers an error so Stripe sends it again.
     */
    private function advanceReceiptReturn($invoice, string $id, string $key, bool $refundEvent = false): void
    {
        $this->receiptStripeUnavailable = false;
        // Rotate checked receipts, including failures, so one outage cannot starve the queue.
        $snapshot = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($id, $key) {
            $receipt = Ledger::readReceipt($user, $id);
            abort_unless(($receipt['invoice_id'] ?? null) === $current->id, 409);
            Ledger::receiptEntries()->where('payment_intent_id', $id)->where('kind', 'allocation')->where('allocation_key', $key)
                ->whereNotNull('due_at')->update(['due_at' => time()]);
            return $receipt;
        });
        $allocation = $snapshot['allocations'][$key];
        if (in_array($allocation['state'], ['credited', 'void'], true) || $allocation['state'] === 'refunded' && !$refundEvent) return;
        try {
            $intent = $this->client->request('get', '/payment_intents/' . $id, ['expand' => ['latest_charge']]);
            $invoiceMatches = $this->receiptInvoiceMatches($snapshot);
            $otherRefunds = [];
            $refund = $this->findReceiptRefund($snapshot, $allocation, $otherRefunds);
            // Remote observations belong to the immutable receipt checked before HTTP, not to the allocation's state.
            $bound = function ($user, $current, array $receipt) use ($id, $snapshot, $intent, $invoiceMatches) {
                $payments = PaymentLock::lockedTransactions(InvoiceTransaction::where('transaction_id', $id), 'succeeded');
                $payment = $payments[0] ?? null;
                abort_unless(strtolower($current->currency_code) === $receipt['currency'] && count($payments) === 1
                    && $payment->invoice->id === $current->id && ($payment->gateway->extension ?? null) === 'AeStripe'
                    && !$payment->is_credit_transaction
                    && Money::toMinorUnits($payment->amount, $receipt['currency']) === $receipt['received_minor'], 409);
                foreach (['customer', 'currency', 'currency_code', 'received_minor', 'invoice_id', 'closed_invoice', 'subscription_invoice_id'] as $field) {
                    abort_unless(($receipt[$field] ?? null) === ($snapshot[$field] ?? null), 409);
                }
                abort_unless(($intent->id ?? null) === $id && IntentRead::classify($intent) === IntentRead::Succeeded
                    && !empty($receipt['customer']) && $receipt['customer'] === $user->properties()->where('key', 'stripe_id')->first()?->value
                    && ($intent->customer ?? null) === $receipt['customer'] && strtolower($intent->currency ?? '') === $receipt['currency']
                    && ($intent->amount_received ?? null) === $receipt['received_minor']
                    && $invoiceMatches, 409);
            };
            // Commit each outside refund this complete list shows, as its webhook would, before any decision or exit,
            // so neither a skipped decision nor a rolled back settlement can discard it.
            if ($otherRefunds) PaymentLock::withPaymentLock($invoice, function ($user, $current, ?Credit $credit) use ($id, $bound, $otherRefunds) {
                $receipt = Ledger::readReceipt($user, $id);
                $bound($user, $current, $receipt);
                $released = false;
                foreach ($otherRefunds as $r) if (count(array_filter($receipt['allocations'], fn ($o) => $o['key'] === ($r->metadata->ae_stripe_return ?? null)
                    && $o['amount_minor'] === ($r->amount ?? null))) !== 1) {
                    $released = $this->recordReceiptReversal($user, $current, $credit, $receipt, $r, 'refund', $r->payment_intent ?? null) || $released;
                }
                if ($released) Settlement::release($current);
            }, withCredit: true);
            $sending = false;
            $process = function ($user, $current, ?Credit $credit) use ($id, $key, $intent, $bound, &$refund, $otherRefunds, &$sending) {
                $receipt = Ledger::readReceipt($user, $id);
                $a = &$receipt['allocations'][$key];
                // A finished return ignores every read but the failure of the refund that finished it, which always applies.
                if (in_array($a['state'], ['credited', 'void'], true) || $a['state'] === 'refunded'
                    && !(RefundRead::classify($refund)->failed() && $refund->id === $a['refund_id'])) return false;
                $bound($user, $current, $receipt);
                $reversals = Ledger::receiptObservations($id);
                $hasDispute = $hold = $openDispute = false;
                foreach ($reversals as $row) {
                    $hasDispute = $hasDispute || $row->kind === 'dispute';
                    $hold = $hold || $row->kind === 'refund' || !in_array($row->state, ['won', 'cleared'], true);
                    $openDispute = $openDispute || $row->kind === 'dispute' && !in_array($row->state, ['won', 'cleared'], true);
                }
                $canVoid = $key !== 'excess' && $a['sent_at'] === null && $a['refund_id'] === null && !$refund;
                $charge = $intent->latest_charge ?? null;
                // D15 voids keep priority. Otherwise only recorded disputes that ended in our favor allow a match.
                $external = !$canVoid && !$openDispute && is_object($charge) && isset($charge->disputed) && (!$charge->disputed || $hasDispute)
                    ? $this->externalReceiptReturn($receipt, $a, $charge, $refund, $otherRefunds, $reversals) : null;
                $found = $external ?? $refund; // The captured own refund stays unchanged for a locked retry.
                // A matched outside refund counts as paid from its recorded state, never from the older list object.
                $read = $external ? RefundRead::Succeeded : RefundRead::classify($refund);
                if ($found) {
                    abort_unless(($found->payment_intent ?? null) === $id && ($found->amount ?? null) === $a['amount_minor']
                        && strtolower($found->currency ?? '') === $receipt['currency'] && !empty($found->id)
                        && ($found === $external || ($found->metadata->ae_stripe_return ?? null) === $a['key']), 409);
                    abort_unless($a['refund_id'] === null || $a['refund_id'] === $found->id || $found === $external, 409);
                    if ($a['refund_id'] !== $found->id) $a['cash_status'] = null;
                    $a['refund_id'] = $found->id;
                    $a['provider_created_at'] ??= Ledger::providerCreatedAt($found);
                    // A failure is final: no later read counts this refund's cash again.
                    if ($read->failed()) $a['cash_status'] = 'failed';
                    elseif ($read === RefundRead::Succeeded && ($a['cash_status'] ?? null) !== 'failed') $a['cash_status'] = 'confirmed';
                }
                // A recorded or linked outside refund bars our send, even after it fails.
                if (!$external && (!is_object($charge) || !isset($charge->disputed) || $charge->disputed
                    || $hold || !$found && $a['refund_id'] !== null)) {
                    $a['state'] = $canVoid && (!empty($charge->disputed) ? $hasDispute : $hold) ? 'void' : 'review';
                    $a['reason'] = $a['state'] === 'void' ? null : Ledger::heldReturnReason($receipt, $reversals, array_filter([$refund]));
                } else {
                    if (!$found && $a['sent_at'] === null) {
                        // Commit a send reservation only after reads prove a refund can run; the next pass decides again.
                        $a['sent_at'] = time();
                        $this->writeReceipt($user, $id, $receipt, $key);
                        return true;
                    }
                    if (!$found && time() - $a['sent_at'] >= 23 * 3600) {
                        $a['state'] = 'review'; $a['reason'] = 'The refund outcome is unknown. Check this payment in Stripe and the invoice Audit Log; do not send another refund or credit.';
                    } else {
                        if (!$found) {
                            // Send under the lock that made this decision, for one bounded request, never in a caller's transaction.
                            abort_unless(DB::transactionLevel() === 1, 409);
                            $sending = true;
                            $refund = $this->client->request('post', '/refunds', ['payment_intent' => $id, 'amount' => $a['amount_minor'],
                                'metadata' => ['ae_stripe_return' => $a['key']]], $a['key']);
                            abort_unless(is_object($refund), 409);
                            return true; // Apply the response under the locks it needs.
                        }
                        $a['state'] = match (true) {
                            $read->failed() => 'credited',
                            $read === RefundRead::Succeeded => $external || $a['cash_status'] === 'confirmed' ? 'refunded' : 'review',
                            default => 'pending',
                        };
                        if ($found !== $external && ($found->failure_reason ?? '') === 'charge_for_pending_refund_disputed') $a['state'] = 'review';
                        if ($a['state'] === 'credited') {
                            $a['credit_id'] = Settlement::credit($user, $receipt, $a['amount_minor'], $credit)->id;
                        }
                        if (in_array($a['state'], ['refunded', 'credited'], true)) {
                            unset($a['reason']);
                        } else {
                            $a['reason'] = $a['state'] === 'review' ? Ledger::heldReturnReason($receipt, $reversals, [$found])
                                : ($read === RefundRead::NeedsAction ? 'Complete the refund instructions in Stripe. Do not issue account credit while this refund is open.' : 'Stripe is processing the refund. We will check it automatically.');
                        }
                    }
                }
                // A completed refund or credit normally replaces reserved money with a debit.
                // Only a decrease in worst exposure makes more funding available to settle.
                $canRelease = $current->status === 'pending' && !$receipt['closed_invoice']
                    && in_array($a['state'], ['void', 'refunded', 'credited'], true);
                $entries = Ledger::receiptEntries()->where('payment_intent_id', $id)->orderBy('allocation_key');
                $worstBefore = $canRelease ? Ledger::receiptPostingPlan($id, $receipt['received_minor'],
                    ExtensionLocks::currentRead($entries)->get())['worst'] : null;
                $this->writeReceipt($user, $id, $receipt, $key, $found ? $current : null);
                if ($a['state'] === 'void') Reversals::flagFailedRefunds($user, $current, $receipt);
                if ($worstBefore !== null && Ledger::receiptPostingPlan($id, $receipt['received_minor'],
                    ExtensionLocks::currentRead($entries)->get())['worst'] < $worstBefore) {
                    Settlement::release($current);
                }
                $this->queueReceiptReturn($user, $current, $receipt, $key, $read === RefundRead::NeedsAction);
                return false;
            };
            // Each pass reserves, sends or applies a response. A lock conflict reruns a pass only before its send.
            while (PaymentLock::withPaymentLock($invoice, $process, fn () => !$sending, withCredit: RefundRead::classify($refund)->failed())) $sending = false;
        } catch (\Throwable $e) {
            if ($e instanceof ConnectionException || $e instanceof RequestException
                && (in_array($e->response->status(), [401, 403], true) || $e->response->status() >= 500)) $this->receiptStripeUnavailable = true;
            PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($id, $key, $refundEvent) {
                $receipt = Ledger::readReceipt($user, $id);
                $a = &$receipt['allocations'][$key];
                // A lost commit acknowledgement can follow a successful local commit. A refund event that could not be
                // read or applied leaves even a refunded return unproved, so the worker checks it again.
                if (in_array($a['state'], ['credited', 'void'], true) || $a['state'] === 'refunded' && !$refundEvent) return;
                $a['state'] = 'review';
                $a['reason'] = 'Could not verify the return. Check Stripe access and this payment in the invoice Audit Log. Automatic checks will continue; do not issue another refund or credit.';
                $this->writeReceipt($user, $id, $receipt, $key);
                $this->queueReceiptReturn($user, $current, $receipt, $key);
            });
            throw $e;
        }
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
            && ($refund->charge ?? null) === $charge->id
            // A known refund ID of ours is replaced only when this list shows that refund definitively failed.
            && (!$own || RefundRead::classify($own)->failed())
            && in_array($a['refund_id'], [null, $refund->id, $own->id ?? null], true) ? $refund : null;
    }

    private function receiptInvoiceMatches(array $receipt): bool
    {
        if (!$receipt['closed_invoice'] || $receipt['subscription_invoice_id'] === null) return true;
        // Subscription intents need no checkout metadata. Revalidate their stored invoice and exact paid receipt.
        $invoice = $this->client->request('get', '/invoices/' . $receipt['subscription_invoice_id']);
        if (($invoice->id ?? null) !== $receipt['subscription_invoice_id'] || ($invoice->status ?? null) !== 'paid'
            || (int) ($invoice->metadata->ae_stripe_invoice_id ?? 0) !== $receipt['invoice_id']
            || ($invoice->customer ?? null) !== $receipt['customer'] || strtolower($invoice->currency ?? '') !== $receipt['currency']
            || ($invoice->amount_paid ?? null) !== $receipt['received_minor']
            || ($invoice->parent->type ?? null) !== 'subscription_details' || empty($invoice->parent->subscription_details->subscription)) return false;
        $payments = $this->client->request('get', '/invoice_payments', ['invoice' => $invoice->id, 'limit' => 100]);
        $paid = array_values(array_filter($payments->data ?? [], fn ($p) => ($p->status ?? null) === 'paid'));
        return ($payments->has_more ?? true) === false && count($paid) === 1
            && ($paid[0]->amount_paid ?? null) === $receipt['received_minor']
            && ($paid[0]->payment->type ?? null) === 'payment_intent'
            && ($paid[0]->payment->payment_intent ?? null) === $receipt['payment_intent_id'];
    }

    private function findReceiptRefund(array $receipt, array $allocation, array &$otherRefunds): ?object
    {
        $cursor = null; $found = null;
        for ($page = 0; $page < 10; $page++) {
            $list = $this->client->request('get', '/refunds', array_filter(['payment_intent' => $receipt['payment_intent_id'], 'limit' => 100, 'starting_after' => $cursor]));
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

    /** $needsAction: Stripe asks for a step on the refund, so staff are told while the return is still pending. */
    private function queueReceiptReturn($user, $current, array $receipt, string $key, bool $needsAction = false): void
    {
        $a = $receipt['allocations'][$key];
        $id = $receipt['payment_intent_id'];
        $outcome = ['payment_intent_id' => $id, 'allocation' => $key, 'state' => $a['state'],
            'reason' => $a['reason'] ?? '', 'staff_only' => (int) $this->receiptStripeUnavailable];
        if (!Reviews::invoiceAuditExists($current, 'ae_stripe_receipt_return', $outcome)) {
            $audit = Audit::create(['event' => 'ae_stripe_receipt_return', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
                'old_values' => [], 'new_values' => $outcome + $a]);
            $notices = [];
            if (!$this->receiptStripeUnavailable && $a['state'] !== 'void') $notices[] = ['user_id' => $user->id, 'title' => 'Payment return', 'url' => route('invoices.show', $current),
                'body' => match ($a['state']) {
                    'refunded' => 'A payment of ' . number_format(Money::fromMinorUnits($a['amount_minor'], $receipt['currency']), Money::currencyDecimals($receipt['currency']), '.', '') . ' ' . strtoupper($receipt['currency']) . ' has been returned to your original payment method.',
                    'credited' => 'Stripe could not refund your original payment method. The returned amount is now account credit. Open the invoice or contact support for help.',
                    'pending' => 'Your payment return is processing. We are checking it automatically. Open the invoice or contact support for help.',
                    default => 'Your payment return needs attention. We are checking it automatically. Contact support with invoice ' . Staff::invoiceLabel($current) . ' for help.',
                }];
            if ($a['state'] === 'review' || $needsAction) {
                $notices = array_merge($notices, Staff::staffPaymentNotices('invoice', [
                    'title' => 'Stripe payment return needs attention', 'url' => Staff::adminInvoiceUrl($current),
                    'body' => 'Invoice ' . Staff::invoiceLabel($current) . ', payment ' . $id . ': ' . $a['reason']]));
            }
            Outbox::queuePaymentNotices($audit, $notices);
            if (!$this->receiptStripeUnavailable && in_array($a['state'], ['refunded', 'credited'], true)) {
                Outbox::queuePaymentNotices($audit, [$notices[0]], [
                    'kind' => 'ae_stripe_return_mail:' . $a['state'], 'source' => $a['key'],
                ]);
            }
        }
    }

    public function recordReceiptReversalEvent($object, string $kind): void
    {
        $id = $object->id ?? '';
        // The event type selects the resource; its opaque ID must be a safe path segment.
        abort_unless(is_string($id) && preg_match('/^[a-zA-Z0-9_]+$/D', $id), 409);
        // The signed event locates the receipt; only canonical state is recorded below.
        $paymentId = $object->payment_intent ?? null;
        if (!$paymentId && is_string($object->charge ?? null)) {
            $charge = $this->client->request('get', '/charges/' . $object->charge);
            abort_unless(($charge->id ?? null) === $object->charge, 409);
            $paymentId = $charge->payment_intent ?? null;
        }
        if (!$paymentId) return; // Not a PaymentIntent receipt.
        abort_unless(is_string($paymentId) && preg_match('/^pi_[a-zA-Z0-9]+$/D', $paymentId), 409);
        $payment = InvoiceTransaction::where('transaction_id', $paymentId)->first();
        if ($payment && ($payment->gateway->extension ?? null) !== 'AeStripe') return;
        $row = Ledger::receiptHeaders()->where('intent_id', $paymentId)->first();
        if (!$payment && !$row) {
            // Reuse the gateway's checkout/subscription ownership checks. A reversal can
            // arrive before settlement; retry it rather than discarding owned money.
            if ($this->fees->feeSettlementExpected((object) ['payment_intent' => $paymentId], $paymentId)) abort(409);
            return;
        }
        $invoice = $payment?->invoice ?? Invoice::findOrFail($row->invoice_id);
        $intent = $this->client->request('get', '/payment_intents/' . $paymentId);
        $latest = $this->client->request('get', ($kind === 'refund' ? '/refunds/' : '/disputes/') . $id);
        $latestPayment = $latest->payment_intent ?? null;
        if (!$latestPayment && is_string($latest->charge ?? null)) {
            $charge = $this->client->request('get', '/charges/' . $latest->charge);
            abort_unless(($charge->id ?? null) === $latest->charge, 409);
            $latestPayment = $charge->payment_intent ?? null;
        }
        PaymentLock::withPaymentLock($invoice, function ($user, $current, ?Credit $credit) use ($id, $kind, $paymentId, $intent, $latest, $latestPayment) {
            $receipt = Ledger::readReceipt($user, $paymentId) ?? Ledger::refuseMissingReceipt();
            $payment = PaymentLock::lockedTransactions(InvoiceTransaction::where('transaction_id', $paymentId), 'succeeded')[0] ?? null;
            if ($payment) abort_unless($payment->invoice->id === $current->id && ($payment->gateway->extension ?? null) === 'AeStripe', 409);
            abort_unless(($intent->id ?? null) === $paymentId && IntentRead::classify($intent) === IntentRead::Succeeded
                && !empty($intent->customer) && strtolower($intent->currency ?? '') === strtolower($current->currency_code)
                && is_int($intent->amount_received ?? null) && $intent->amount_received > 0, 409);
            abort_unless($receipt['invoice_id'] === $current->id && $receipt['customer'] === $intent->customer
                && $receipt['received_minor'] === $intent->amount_received && $receipt['currency'] === strtolower($intent->currency)
                && $payment && Money::toMinorUnits($payment->amount, $receipt['currency']) === $receipt['received_minor'], 409);
            abort_unless(($latest->id ?? null) === $id, 409);
            if ($this->recordReceiptReversal($user, $current, $credit, $receipt, $latest, $kind, $latestPayment)) {
                Settlement::release($current);
            }
        }, withCredit: true);
    }

    /** Webhooks and complete refund lists record the same observation under the payment lock; a terminal outcome never reverts. */
    private function recordReceiptReversal($user, $current, ?Credit $credit, array $receipt, object $latest, string $kind, $latestPayment): bool
    {
        $id = $latest->id ?? ''; $paymentId = $receipt['payment_intent_id'];
        abort_unless(is_string($id) && preg_match('/^[a-zA-Z0-9_]+$/D', $id) && $latestPayment === $paymentId
            && strtolower($latest->currency ?? '') === $receipt['currency'] && is_int($latest->amount ?? null)
            && $latest->amount > 0 && $latest->amount <= $receipt['received_minor'], 409);
        $read = RefundRead::classify($latest);
        $state = match (true) {
            $kind === 'dispute' => DisputeRead::classify($latest)->value,
            $read === RefundRead::Succeeded => 'refunded', $read->failed() => 'failed', default => 'open',
        };
        $key = 'stripe:' . $kind . ':' . $id;
        $entry = Ledger::receiptEntries()->where('payment_intent_id', $paymentId)->where('kind', $kind)->where('allocation_key', $key);
        $previous = ExtensionLocks::currentRead($entry)->first();
        $created = !empty($previous->provider_created_at) ? (int) $previous->provider_created_at : Ledger::providerCreatedAt($latest);
        if ($previous) {
            abort_unless((int) $previous->amount_minor === $latest->amount, 409);
            if (empty($previous->provider_created_at) && $created) $entry->update(['provider_created_at' => $created]);
            if ($kind === 'dispute' && $previous->state === 'open' && $state === 'inquiry') return false;
            if ($kind === 'dispute' && in_array($previous->state, ['won', 'lost', 'cleared'], true) && in_array($state, ['open', 'inquiry'], true)) return false;
            // A succeeded refund can later fail; neither outcome can become pending again.
            if ($kind === 'refund' && ($previous->state === 'failed'
                || $previous->state === 'refunded' && $state === 'open')) return false;
            if ($previous->state === $state) return false;
        }
        $values = ['payment_intent_id' => $paymentId, 'allocation_key' => $key, 'kind' => $kind,
            'amount_minor' => $latest->amount, 'state' => $state, 'updated_at' => time(),
            'provider_created_at' => $created, 'refund_id' => $kind === 'refund' ? $id : null];
        $details = Reversals::receiptReversalDetails($user, $current, $receipt, (object) ($values + ['credit_id' => null]), $credit);
        $money = fn ($amount) => Money::fromMinorUnits($amount, $receipt['currency']) . ' ' . strtoupper($receipt['currency']);
        // A pooled balance cannot prove which credit was spent or what can be debited.
        $auditStep = 'Invoice ' . $current->id . ', customer ' . $user->id . ' (' . $receipt['customer'] . '), payment ' . $paymentId
            . ': ' . $kind . ' ' . $id . ' ' . $state . ', ' . $money($latest->amount)
            . '; total returned as account credit for this payment ' . $money($details['credited_minor']) . ', current account credit ' . $money($details['credit_balance_minor']) . '. '
            . (!$details['needs_review'] ? 'Finance work cleared; check any earlier manual adjustment against Stripe.'
                : ($kind === 'dispute' && in_array($state, ['open', 'inquiry'], true) ? 'Review the dispute in Stripe and submit evidence before its deadline; '
                    : 'Check this refund or dispute in Stripe against the invoice and customer credit history; ')
                . 'only staff can confirm spent credit and any recovery amount. Do not issue another refund or debit without that proof.');
        $amount = $current->formattedTotal->format(Money::fromMinorUnits($latest->amount, $receipt['currency']));
        $bellText = ($kind === 'refund' ? match ($state) {
            'refunded' => $amount . ' refunded on invoice ', 'failed' => $amount . ' refund failed on invoice ',
            default => $amount . ' refund pending on invoice ',
        } : match ($state) {
            'won' => 'Dispute won on invoice ', 'cleared' => 'Inquiry closed on invoice ',
            'lost' => $amount . ' lost to a dispute on invoice ', 'inquiry' => 'Stripe inquiry on invoice ',
            default => $amount . ' disputed on invoice ',
        }) . Staff::invoiceLabel($current) . '.';
        $failedReview = $state === 'failed' && $details['needs_review'];
        if ($failedReview) [$auditStep, $bellText] = Reversals::failedRefundWords($user, $current, $receipt, $id, $latest->amount);
        $values['reason'] = $auditStep;
        Ledger::receiptEntries()->upsert($values, ['payment_intent_id', 'kind', 'allocation_key']);
        Settlement::project($current, $receipt);
        // The failure of the refund a return matched, or another refund beside a completed return, withdraws that completion.
        foreach ($receipt['allocations'] as $return => $a) if ($kind === 'refund' && ($a['refund_id'] === $id ? $state === 'failed' : $a['state'] === 'refunded')) {
            $this->holdReceiptReturn($user, $current, $receipt, $return, Ledger::heldReturnReason($receipt, Ledger::receiptObservations($paymentId), []));
        }
        $audit = Audit::create(['event' => 'ae_stripe_receipt_reversal', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
            'old_values' => $previous ? ['status' => $previous->state] : [],
            'new_values' => array_diff_key($details, ['id' => true]) + ['stripe_id' => $id, 'next_step' => $auditStep]]);
        Outbox::queuePaymentNotices($audit, Staff::staffPaymentNotices('invoice', [
            'title' => $failedReview ? 'Failed Stripe refund needs review' : ($details['needs_review'] ? 'Stripe reversal needs review' : 'Stripe reversal cleared'),
            'url' => Staff::adminInvoiceUrl($current), 'body' => Staff::invoiceNoticeBody('reversal', $bellText, $auditStep)]));
        return $previous !== null && in_array($state, ['won', 'cleared', 'failed'], true);
    }
}
