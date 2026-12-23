<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Claim, ErrorRead, IntentRead, RefundRead, Money, Client};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{PaymentLock, Refusals, Settlement};
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\{BundledGateway, DomainsRenewal, TransactionMethods};
use Paymenter\Extensions\Gateways\AeStripe\Cards\{Customers, Details};

use App\Models\{Audit, Credit, Invoice, InvoiceTransaction, User};
use Illuminate\Support\Facades\{Auth, DB};
use Illuminate\Support\Str;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException;

/** Money going back from a receipt: each return reserved, sent, checked and recorded. */
final class Returns
{
    private const UNVERIFIED = 'Could not verify the return. Check Stripe access and this payment in the invoice Audit Log. Automatic checks continue. Do not send another refund or credit.';
    private const UNKNOWN = 'The refund outcome is unknown. Check this payment in Stripe and the invoice Audit Log. Do not send another refund or credit.';
    private const ACTION = 'Complete the refund instructions in Stripe. Do not issue account credit while this refund is open.';

    private bool $receiptStripeUnavailable = false;

    public function __construct(private Client $client, private Refusals $refusals) {}

    private static function entry(string $id, string $key)
    {
        return Ledger::receiptEntries()->where('payment_intent_id', $id)->where('kind', EntryKind::Allocation->value)->where('allocation_key', $key);
    }

    /** Under caller locks, reserve from the current ledger. */
    public function allocateReceiptReturn(Invoice $invoice, string $paymentIntentId, string $allocationKey, int $amountMinor): array
    {
        abort_unless(preg_match('/^pi_[a-zA-Z0-9]+$/D', $paymentIntentId) && $allocationKey !== 'excess' && !Ledger::isReceiptObservation($allocationKey) && strlen($allocationKey) <= 180 && $allocationKey !== '' && $amountMinor > 0, 409);
        abort_if(Ledger::isStaffReturn($allocationKey), 409, 'Only staff can make this refund request. Ask billing staff to review the payment.');
        $this->withReturnLock($invoice, function ($user, $current) use ($paymentIntentId, $allocationKey, $amountMinor) {
            $receipt = Ledger::readReceipt($user, $paymentIntentId) ?? Ledger::refuseMissingReceipt();
            abort_unless($receipt['invoice_id'] === (int) $current->id && $receipt['currency'] === strtolower($current->currency_code), 409);
            if (!isset($receipt['allocations'][$allocationKey])) abort_if(Ledger::invoiceFunding($current)['invalid'], 409, Ledger::DISAGREE);
            $this->reserveLocalReceiptReturn($user, $current, $receipt, $allocationKey, $amountMinor);
        });
        return Ledger::receiptReturnStatus($invoice, $paymentIntentId, $allocationKey);
    }

    public function refundPayment(Invoice $invoice, int $transactionId, string $key, int $minor, string $reason): array
    {
        $actor = Auth::user()?->fresh();
        abort_unless($actor?->role_id && $actor->hasPermission('admin.invoices.view') && $actor->hasPermission('admin.invoices.update')
            && $actor->hasPermission('admin.invoice_transactions.update'), 403,
            'You cannot refund this payment. Ask billing staff who can view and update invoices and update payments.');
        abort_unless(str_starts_with($key, 'staff:') && $key === strtolower($key) && Str::isUuid(substr($key, 6)), 422,
            'This refund request is invalid. Refresh Transactions and reopen Refund.');
        $reason = trim($reason);
        abort_unless(preg_match('/^[^\p{C}\p{Zl}\p{Zp}]{5,500}$/uD', $reason) && preg_match('/\S/u', $reason), 422,
            'The refund reason is missing or invalid. Enter 5 to 500 characters on one line.');
        abort_unless($minor > 0, 422, 'Enter a refund amount greater than zero.');

        $id = $this->withReturnLock($invoice, function ($user, $current) use ($actor, $transactionId, $key, $minor, $reason) {
            abort_unless($current->status === 'paid', 409, 'Only paid invoices qualify for a refund. Refresh the invoice and check its status.');
            $facts = Ledger::receiptPostingFacts($current, locked: true);
            $payment = $current->transactions->firstWhere('id', $transactionId);
            $id = $payment?->transaction_id;
            $fact = $facts['receipts'][$id] ?? Ledger::refuseMissingReceipt();
            abort_unless($fact['receipt_id'] === $transactionId && $payment->amount > 0 && preg_match('/^pi_[a-zA-Z0-9]+$/D', $id), 409, Ledger::DISAGREE);
            $receipt = Ledger::readReceipt($user, $id) ?? Ledger::refuseMissingReceipt();
            if (isset($receipt['allocations'][$key])) {
                abort_unless($receipt['allocations'][$key]['amount_minor'] === $minor, 409,
                    'This refund was requested for a different amount. Check the first request in Transactions and reopen Refund.');
                return $id;
            }
            abort_unless(BundledGateway::recordsPayments(), 409, 'AE Stripe is disabled. Restore it and refresh the invoice before requesting a refund.');
            abort_unless(Customers::owns($user, $receipt['customer']), 409, Ledger::DISAGREE);
            if ($fact['refund_refusal'] !== null) abort(409, $fact['refund_refusal']);
            if ($minor > $fact['refundable_minor']) {
                $limit = Money::display($fact['refundable_minor'], $receipt['currency'], $current);
                abort(422, "The refund exceeds the available amount. Enter $limit or less.");
            }
            $this->reserveLocalReceiptReturn($user, $current, $receipt, $key, $minor);
            Audit::create(['event' => 'ae_stripe_staff_refund', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
                'user_type' => $actor->getMorphClass(), 'user_id' => $actor->id, 'old_values' => [],
                'new_values' => ['transaction_id' => $transactionId, 'allocation' => $key, 'amount_minor' => $minor, 'reason' => $reason]]);
            return $id;
        });
        return Ledger::receiptReturnStatus($invoice, $id, $key);
    }

    private function withReturnLock(Invoice $invoice, callable $reserve): mixed
    {
        if (DB::transactionLevel() === 0) return PaymentLock::withPaymentLock($invoice, $reserve);
        abort_unless(ExtensionLocks::holdsUser($invoice->user_id), 409, 'This refund cannot start during the current invoice update. Ask billing staff to review the payment.');
        // The caller already holds the native prefix. Refresh the invoice by its exact key.
        $current = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        abort_unless($current->user_id === $invoice->user_id, 403, Ledger::DISAGREE);
        return $reserve($current->user, $current);
    }

    private function reserveLocalReceiptReturn(User $user, Invoice $invoice, array $receipt, string $key, int $amount): void
    {
        $id = $receipt['payment_intent_id'];
        Ledger::reserveReceiptReturn($receipt, $key, $amount);
        $this->writeReceipt($user, $id, $receipt, $key);
        DB::afterCommit(fn () => $this->processReceiptReturns($invoice, $id, $key));
    }

    private function writeReceipt($user, string $id, array $receipt, string $key, ?Invoice $invoice = null): void
    {
        Ledger::writeAllocation($user, $id, $receipt, $key);
        // Reservation/review-only writes do not change cash evidence; an observed outcome projects in this commit.
        if ($invoice) Settlement::project($invoice, $receipt, $key);
    }

    public function retryReceiptReturns(): void
    {
        if (!BundledGateway::recordsPayments()) return;
        $this->receiptStripeUnavailable = false;
        foreach (Ledger::receiptRows()->where('due_at', '<=', time())->orderBy('due_at')->limit(100)->get() as $row) {
            try {
                $invoice = Invoice::findOrFail($row->invoice_id);
                abort_unless((int) $row->user_id === (int) $invoice->user_id, 409);
                $this->processReceiptReturns($invoice, $row->payment_intent_id, $row->allocation_key);
            } catch (\Throwable $e) {
                report($e);
                // Unusable native bindings cannot send money; keep them off the due queue.
                self::entry($row->payment_intent_id, $row->allocation_key)->where('state', $row->state)->update(['due_at' => null, 'state' => 'review',
                    'reason' => 'Automatic checks for this return stopped. Check the error log. Compare the invoice and its customer with Stripe and restore them if they changed. Do not send another refund or credit until it is fixed.']);
            }
            if ($this->receiptStripeUnavailable) break;
        }
    }

    /** A webhook for our own refund runs its return's step at once. False: the refund is not one of this ledger's returns. */
    public function advanceReturnOnRefund($refund): bool
    {
        $row = null;
        foreach (Ledger::receiptRows()->where('payment_intent_id', $refund->payment_intent ?? '')->where('kind', EntryKind::Allocation->value)->get() as $own) {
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
    public function holdReceiptReturn($user, $current, array $receipt, string $key, string $reason): void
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
        if (!BundledGateway::recordsPayments()) return;
        try {
            $keys = $onlyKey !== null ? [$onlyKey] : PaymentLock::withPaymentLock($invoice, fn ($user) => array_keys(Ledger::readReceipt($user, $id)['allocations'] ?? []));
            foreach ($keys as $key) {
                try { $this->advanceReceiptReturn($invoice, $id, $key); }
                catch (\Throwable $e) { ErrorRead::report($e, 'receipt return step', ['invoice_id' => $invoice->id]); }
                if ($this->receiptStripeUnavailable) break;
            }
        } catch (\Throwable $e) { ErrorRead::report($e, 'receipt returns', ['invoice_id' => $invoice->id]); } // Settlement is committed; the scheduler retries.
    }

    /**
     * The one step that moves a return: read Stripe, then record under the payment lock what the read means for its row.
     * A reservation, the worker, the reply to our own refund and that refund's webhook all run it. A refunded return is
     * read only for its refund's webhook, and only that refund's failure changes it. A failed step leaves unfinished
     * returns in review and due, or unchanged and due while Stripe can't answer or refuses the key, then throws: the worker
     * reports it, and the webhook answers an error so Stripe sends it again.
     */
    private function advanceReceiptReturn($invoice, string $id, string $key, bool $refundEvent = false): void
    {
        $this->receiptStripeUnavailable = false;
        // Rotate checked receipts, including failures, so one outage cannot starve the queue.
        $snapshot = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($id, $key) {
            $receipt = Ledger::readReceipt($user, $id);
            abort_unless(($receipt['invoice_id'] ?? null) === $current->id, 409);
            self::entry($id, $key)->whereNotNull('due_at')->update(['due_at' => time()]);
            return $receipt;
        });
        $allocation = $snapshot['allocations'][$key];
        if (in_array($allocation['state'], ['credited', 'void'], true) || $allocation['state'] === 'refunded' && !$refundEvent) return;
        try {
            $intent = $this->client->request('get', '/payment_intents/' . $id, ['expand' => ['latest_charge']]);
            $otherRefunds = [];
            $refund = $this->findReceiptRefund($snapshot, $allocation, $otherRefunds);
            // Remote observations belong to the immutable receipt checked before HTTP, not to the allocation's state.
            $checked = ['id' => $id, 'snapshot' => $snapshot, 'intent' => $intent, 'others' => $otherRefunds];
            // Commit each outside refund this complete list shows, as its webhook would, before any decision or exit,
            // so neither a skipped decision nor a rolled back settlement can discard it.
            if ($otherRefunds) PaymentLock::withPaymentLock($invoice, function ($user, $current, ?Credit $credit) use ($id, $checked, $otherRefunds) {
                $receipt = Ledger::readReceipt($user, $id);
                $this->requireReturnBinding($user, $current, $receipt, $checked);
                $released = false;
                foreach ($otherRefunds as $r) if (count(array_filter($receipt['allocations'], fn ($o) => $o['key'] === ($r->metadata->ae_stripe_return ?? null)
                    && $o['amount_minor'] === ($r->amount ?? null))) !== 1) {
                    $released = Observations::recordReceiptReversal($this, $user, $current, $credit, $receipt, $r, EntryKind::Refund, $r->payment_intent ?? null) || $released;
                }
                if ($released) Settlement::release($current);
            }, withCredit: true);
            // Each pass reserves, sends or applies a response. A send leaves its response in $refund, so the next pass,
            // or a pass rerun after a lock conflict, applies it and never sends again.
            $pass = function ($user, $current, ?Credit $credit) use ($checked, $key, &$refund) {
                return $this->advanceReturnPass($user, $current, $credit, $checked, $key, $refund);
            };
            while (PaymentLock::withPaymentLock($invoice, $pass, fn () => true, withCredit: RefundRead::classify($refund)->failed())) {}
        } catch (\Throwable $e) {
            $this->receiptStripeUnavailable = $e instanceof RequestException && $e->error->stopsRun();
            // The refund is sent inside the payment transaction, whose rollback drops the notice Client queued.
            if ($e instanceof RequestException && $e->error->accessRefused()) $this->refusals->notifyPaymentAccessRefusal();
            PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($id, $key, $refundEvent) {
                $receipt = Ledger::readReceipt($user, $id);
                $a = &$receipt['allocations'][$key];
                // An outage gives no new evidence about a confirmed refund. Stripe retries the failed webhook.
                if (in_array($a['state'], ['credited', 'void'], true)
                    || $a['state'] === 'refunded' && (!$refundEvent || $this->receiptStripeUnavailable)) return;
                // The row was last written at Stripe's last answer. Until the claim window ends, it stays due as it is and nobody is told.
                if ($this->receiptStripeUnavailable && Claim::live((int) self::entry($id, $key)->first()->updated_at)) return;
                $a['state'] = 'review';
                $a['reason'] = self::UNVERIFIED;
                $this->writeReceipt($user, $id, $receipt, $key);
                $this->queueReceiptReturn($user, $current, $receipt, $key);
            });
            throw $e;
        }
    }

    /** The receipt, its one native payment and the intent read before the lock must still agree. */
    private function requireReturnBinding($user, $current, array $receipt, array $checked): void
    {
        ['id' => $id, 'snapshot' => $snapshot, 'intent' => $intent] = $checked;
        $payments = PaymentLock::lockedTransactions(InvoiceTransaction::where('transaction_id', $id), 'succeeded');
        $payment = $payments[0] ?? null;
        abort_unless(strtolower($current->currency_code) === $receipt['currency'] && count($payments) === 1
            && $payment->invoice->id === $current->id && ($payment->gateway->extension ?? null) === 'AeStripe'
            && !$payment->is_credit_transaction
            && Money::toMinorUnits($payment->amount, $receipt['currency']) === $receipt['received_minor'], 409);
        foreach (['customer', 'currency', 'currency_code', 'received_minor', 'invoice_id', 'closed_invoice'] as $field) {
            abort_unless(($receipt[$field] ?? null) === ($snapshot[$field] ?? null), 409);
        }
        abort_unless(($intent->id ?? null) === $id && IntentRead::classify($intent) === IntentRead::Succeeded
            && Customers::owns($user, $receipt['customer'] ?? null)
            && ($intent->customer ?? null) === $receipt['customer'] && strtolower($intent->currency ?? '') === $receipt['currency']
            && ($intent->amount_received ?? null) === $receipt['received_minor'], 409);
    }

    /** One pass under the payment lock. True: pass again, after a send reservation or a send whose response is now $refund. */
    private function advanceReturnPass($user, $current, ?Credit $credit, array $checked, string $key, ?object &$refund): bool
    {
        $id = $checked['id'];
        $receipt = Ledger::readReceipt($user, $id);
        $a = &$receipt['allocations'][$key];
        // A finished return ignores every read but the failure of the refund that finished it, which always applies.
        if (in_array($a['state'], ['credited', 'void'], true) || $a['state'] === 'refunded'
            && !(RefundRead::classify($refund)->failed() && $refund->id === $a['refund_id'])) return false;
        $this->requireReturnBinding($user, $current, $receipt, $checked);
        $reversals = Ledger::receiptObservations($id);
        $hasDispute = $hold = $openDispute = false;
        foreach ($reversals as $row) {
            $kind = EntryKind::from($row->kind);
            $hasDispute = $hasDispute || $kind === EntryKind::Dispute;
            $hold = $hold || $kind === EntryKind::Refund || !in_array($row->state, ['won', 'cleared'], true);
            $openDispute = $openDispute || $kind === EntryKind::Dispute && !in_array($row->state, ['won', 'cleared'], true);
        }
        $canVoid = $key !== 'excess' && $a['sent_at'] === null && $a['refund_id'] === null && !$refund;
        $charge = $checked['intent']->latest_charge ?? null;
        // A void keeps priority. Otherwise only recorded disputes that ended in our favor allow a match.
        $external = !$canVoid && !$openDispute && is_object($charge) && isset($charge->disputed) && (!$charge->disputed || $hasDispute)
            ? $this->externalReceiptReturn($receipt, $a, $charge, $refund, $checked['others'], $reversals) : null;
        $found = $external ?? $refund; // The captured own refund stays unchanged for a locked retry.
        // A matched outside refund counts as paid from its recorded state, never from the older list object.
        $read = $external ? RefundRead::Succeeded : RefundRead::classify($refund);
        if ($found) $a = $this->withFoundRefund($a, $receipt, $id, $found, $external, $read);
        // Stripe keeps the flag after closure. Only staff refunds can rely on recorded wins or clearances.
        $staffReturn = Ledger::isStaffReturn($key);
        $disputeBlocks = !empty($charge->disputed) && !($staffReturn && $hasDispute && !$openDispute);
        // A recorded or linked outside refund bars our send, even after it fails.
        if (!$external && (!is_object($charge) || !isset($charge->disputed) || $disputeBlocks
            || $hold || !$found && $a['refund_id'] !== null)) {
            $a['state'] = $canVoid && ($disputeBlocks ? $hasDispute : $hold) ? 'void' : 'review';
            $a['reason'] = $a['state'] === 'void' ? null : Ledger::heldReturnReason($receipt, $reversals, array_filter([$refund]));
            if ($a['state'] === 'void' && $staffReturn) {
                $conflict = $openDispute ? EntryKind::Dispute->value : 'other refund';
                $a['reason'] = "No refund was sent for this request. Check the $conflict in Stripe against Transactions and the invoice Audit Log before moving money.";
            }
        } elseif (!$found && $a['sent_at'] === null) {
            // Commit a send reservation only after reads prove a refund can run; the next pass decides again.
            $a['sent_at'] = time();
            $this->writeReceipt($user, $id, $receipt, $key);
            return true;
        } elseif (!$found && !Claim::live($a['sent_at'])) {
            $a['state'] = 'review'; $a['reason'] = self::UNKNOWN;
        } elseif (!$found) {
            // Send under the lock that made this decision, for one bounded request, never in a caller's transaction.
            abort_unless(DB::transactionLevel() === 1, 409);
            $refund = $this->client->request('post', '/refunds', ['payment_intent' => $id, 'amount' => $a['amount_minor'],
                'metadata' => ['ae_stripe_return' => $a['key']]], $a['key']);
            abort_unless(is_object($refund), 409);
            return true; // Apply the response under the locks it needs.
        } else {
            $a['state'] = match (true) {
                $read->failed() => 'credited',
                $read === RefundRead::Succeeded => $external || CashStatus::tryFrom($a['cash_status'] ?? '') === CashStatus::Confirmed ? 'refunded' : 'review',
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
                    : ($read === RefundRead::NeedsAction ? self::ACTION : 'Stripe is processing the refund. We will check it automatically.');
            }
        }
        $this->recordReturnPass($user, $current, $receipt, $id, $key, $found, $read);
        return false;
    }

    private function withFoundRefund(array $a, array $receipt, string $id, object $found, ?object $external, RefundRead $read): array
    {
        abort_unless(($found->payment_intent ?? null) === $id && ($found->amount ?? null) === $a['amount_minor']
            && strtolower($found->currency ?? '') === $receipt['currency'] && !empty($found->id)
            && ($found === $external || ($found->metadata->ae_stripe_return ?? null) === $a['key']), 409);
        abort_unless($a['refund_id'] === null || $a['refund_id'] === $found->id || $found === $external, 409);
        if ($a['refund_id'] !== $found->id) $a['cash_status'] = null;
        $a['refund_id'] = $found->id;
        $a['provider_created_at'] ??= Ledger::providerCreatedAt($found);
        // A failure is final: no later read counts this refund's cash again.
        if ($read->failed()) $a['cash_status'] = CashStatus::Failed->value;
        elseif ($read === RefundRead::Succeeded && CashStatus::tryFrom($a['cash_status'] ?? '') !== CashStatus::Failed) $a['cash_status'] = CashStatus::Confirmed->value;
        return $a;
    }

    private function recordReturnPass($user, $current, array $receipt, string $id, string $key, ?object $found, RefundRead $read): void
    {
        $a = $receipt['allocations'][$key];
        // A completed refund or credit normally replaces reserved money with a debit.
        // Only a decrease in worst exposure makes more funding available to settle.
        $canRelease = $current->status === 'pending' && !$receipt['closed_invoice']
            && in_array($a['state'], ['void', 'refunded', 'credited'], true);
        $entries = Ledger::receiptEntries()->where('payment_intent_id', $id)->orderBy('allocation_key');
        $worstBefore = $canRelease ? Ledger::receiptPostingPlan($id, $receipt['received_minor'],
            ExtensionLocks::currentRead($entries)->get())['worst'] : null;
        $this->writeReceipt($user, $id, $receipt, $key, $found ? $current : null);
        $facts = $found ? Disputes::settle((int) $user->id) : [];
        if ($a['state'] === 'void') Reversals::flagFailedRefunds($current, $receipt);
        if ($worstBefore !== null && Ledger::receiptPostingPlan($id, $receipt['received_minor'],
            ExtensionLocks::currentRead($entries)->get())['worst'] < $worstBefore) {
            Settlement::release($current);
        }
        $this->queueReceiptReturn($user, $current, $receipt, $key, $read === RefundRead::NeedsAction, $facts);
    }

    /**
     * One Stripe refund outside this ledger that returned the whole charge is this whole-receipt allocation's return.
     * The list proves its identity and charge; the locked ledger must record it, and no other foreign refund, as succeeded.
     */
    private function externalReceiptReturn(array $receipt, array $a, object $charge, ?object $own, array $others, $reversals): ?object
    {
        $refund = count($others) === 1 ? $others[0] : null;
        $recorded = array_values(array_filter([...$reversals], fn ($row) => EntryKind::from($row->kind) === EntryKind::Refund));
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

    /**
     * What a whole-invoice return was for, from the invoice's charged items: "<first>[ and N other items]".
     * A return records no invoice lines, so a partial return, or any payment that differs from the items (debit note,
     * partial payment, overpayment), names nothing.
     */
    private static function wholeInvoice(Invoice $invoice, array $receipt, string $key): ?string
    {
        // The items' total: the invoice total also counts the credit note this refund has already posted.
        $issued = 0; $named = [];
        foreach ($invoice->items as $item) {
            $issued += Money::toMinorUnits($item->price, $receipt['currency']) * (int) $item->quantity;
            if ($item->price > 0 && trim((string) $item->description) !== '') $named[] = rtrim(trim($item->description), '.');
        }
        // Only a return of everything this payment received, when that payment was exactly the items, covers every item.
        if ($key === 'excess' || !$named || $receipt['allocations'][$key]['amount_minor'] !== $receipt['received_minor']
            || $receipt['received_minor'] !== $issued) return null;
        $others = count($named) - 1;
        return $named[0]
            . match ($others) { 0 => '', 1 => ' and 1 other item', default => ' and ' . $others . ' other items' };
    }

    /** The customer's words for a refund Stripe confirmed. $order: what the cancelled order it returns was for, when known. */
    private static function refundSent($user, $current, array $receipt, int $minor, ?string $order = null): array
    {
        $payment = InvoiceTransaction::where('transaction_id', $receipt['payment_intent_id'])->where('invoice_id', $current->id)->first();
        $card = Details::endingIn($payment ? TransactionMethods::recorded($payment)['label'] ?? null : null) ?? 'the payment method';
        $refunded = Money::display($minor, $receipt['currency'], $current) . ' was refunded to ' . $card . '.';
        return ['user_id' => $user->id, 'invoice_id' => $current->id, 'url' => route('invoices.show', $current), 'title' => 'Refund sent',
            'body' => $order === null ? $refunded : 'The order for ' . $order . ' was cancelled and ' . $refunded];
    }

    /**
     * A refund made in Stripe sends the mail of a refund made here. Both name the Stripe refund as their source, so one that
     * a return is later matched to sends nothing more. Dispute prevention's own mail says what else it did, in either order.
     */
    public static function queueOutsideRefundMail($user, $current, array $receipt, string $refundId, int $minor): void
    {
        self::queueReturnMail('refunded', $refundId, $current, self::refundSent($user, $current, $receipt, $minor));
    }

    private static function queueReturnMail(string $state, string $source, $current, array $notice): void
    {
        $number = (string) ($current->number ?: $current->id);
        $notice['link_label'] = __('Open invoice :number', ['number' => preg_match('/^[0-9]+$/D', $number) ? '#' . $number : $number]);
        Outbox::queueMail(['kind' => 'ae_stripe_return_mail:' . $state, 'source' => $source], $notice);
    }

    /** $needsAction: Stripe asks for a step on the refund, so staff are told while the return is still pending. $facts: what the return did to dispute holds. */
    private function queueReceiptReturn($user, $current, array $receipt, string $key, bool $needsAction = false, array $facts = []): void
    {
        $a = $receipt['allocations'][$key];
        $id = $receipt['payment_intent_id'];
        $outcome = ['payment_intent_id' => $id, 'allocation' => $key, 'state' => $a['state'],
            'reason' => $a['reason'] ?? '', 'staff_only' => (int) $this->receiptStripeUnavailable];
        // Even a void return with no recipients has a recorded outcome.
        $entry = self::entry($id, $key);
        $noticeKey = hash('sha256', json_encode($outcome, JSON_THROW_ON_ERROR));
        if ((ExtensionLocks::currentRead($entry)->first()->notice_key ?? null) === $noticeKey) return;
        $entry->update(['notice_key' => $noticeKey]);
        Audit::create(['event' => 'ae_stripe_receipt_return', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
            'old_values' => [], 'new_values' => $outcome + $a + $facts]);
        $kind = 'ae_stripe_receipt_return:' . $a['state'];
        $source = $a['refund_id'] ?? $a['key'];
        $amount = Money::display($a['amount_minor'], $receipt['currency'], $current);
        if (!$this->receiptStripeUnavailable && $a['state'] !== 'void') {
            // Pending until Stripe confirms the refund. A review, or a step Stripe asks staff to take on a pending refund,
            // needs review: its own notice, so a refund already said to be pending still tells the customer.
            $said = $a['state'] === 'pending' && $needsAction ? 'review' : $a['state'];
            $whole = self::wholeInvoice($current, $receipt, $key);
            // The invoice's owner returns money only for an order it closed (docs/receipt-returns.md), so its return means the
            // order was cancelled. Excess and staff refunds have other reasons. A renewal line has no service to name it.
            $order = $key === 'excess' || Ledger::isStaffReturn($key) ? null : DomainsRenewal::cancelledOrder($current) ?? $whole;
            $notice = $said === 'refunded' ? self::refundSent($user, $current, $receipt, $a['amount_minor'], $order)
                : ['user_id' => $user->id, 'invoice_id' => $current->id, 'url' => route('invoices.show', $current)] + match ($said) {
                'credited' => ['title' => 'Added to account credit', 'body' => 'Your payment method could not receive the ' . $amount . ' refund.'],
                'pending' => ['title' => 'Refund pending', 'body' => $amount . ' should reach your payment method in 5 to 10 business days.'],
                default => ['title' => 'Refund needs review', 'body' => 'Our staff are reviewing your ' . $amount . ' refund.'],
            };
            Outbox::queuePaymentNotices(['kind' => 'ae_stripe_receipt_return:' . $said, 'source' => $source], [$notice]);
            if (in_array($a['state'], ['refunded', 'credited'], true)) {
                if ($whole !== null && ($said === 'credited' || $order === null)) $notice['body'] = substr($notice['body'], 0, -1) . ' for ' . $whole . '.';
                self::queueReturnMail($a['state'], $source, $current, $notice);
            }
        }
        if ($a['state'] === 'review' || $needsAction) {
            $identity = ['kind' => $kind . ':detail:' . hash('sha256', $a['reason'] ?? ''), 'source' => $source];
            $title = 'Payment return needs review';
            // Detailed Stripe evidence belongs in the invoice audit, never in a bell.
            $body = in_array($a['reason'], [self::UNVERIFIED, self::UNKNOWN, self::ACTION], true) ? $a['reason'] : Ledger::REVIEW_REFUND;
        } elseif (Ledger::isStaffReturn($key) && in_array($a['state'], ['credited', 'void'], true)) {
            $identity = ['kind' => $kind, 'source' => $a['key']];
            $title = $a['state'] === 'credited' ? 'Refund added as account credit' : 'Refund stopped';
            $body = $a['state'] === 'credited'
                ? "The refund failed, so the customer received $amount in account credit. Do not send another refund or credit."
                : $a['reason'];
        } else return;
        Outbox::queuePaymentNotices($identity, Staff::staffPaymentNotices('invoice', [
            'title' => $title, 'url' => Staff::adminInvoiceUrl($current),
            'body' => 'Invoice ' . Staff::invoiceLabel($current) . '. ' . $body]));
    }
}
