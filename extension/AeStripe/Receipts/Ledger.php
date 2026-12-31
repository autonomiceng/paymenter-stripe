<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Money;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use App\Models\{AdjustmentNote, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;

/** The receipt ledger: receipts and their entries as other extensions read them, the posting plan they prove, and the funding and balance of an invoice. */
final class Ledger
{
    public const DISAGREE = 'Payment records on this invoice do not agree. Compare Transactions and the Audit Log with Stripe, then try again.';
    public const REVIEW_REFUND = 'A refund needs review. Compare Stripe with Transactions, account credit and the invoice Audit Log. Do not send another refund or credit.';
    public const LOSS = 'ae-loss-'; // Starts the transaction id of the row for what a lost dispute took.
    private const PENDING_REFUND = 'A refund is pending. Wait for it to finish, then refresh Transactions.';
    /** No amount: account credit given outside this ledger is not in it, so only staff can tell what is still owed. */
    private const OUTSIDE_REFUND = 'A refund of this payment was started in Stripe, so it cannot be refunded here. Subtract any account credit under Transactions, then refund what is still owed in Stripe.';
    private const NEEDS_LOCK = 'Receipt facts need an invoice transaction. Lock the invoice before reading current payment records.';

    /** Minor units kept from the payments the caller selected. */
    public static function netPaid(iterable $payments, string $currency): int
    {
        $paid = 0;
        foreach ($payments as $payment) {
            $paid += Money::toMinorUnits($payment->amount, $currency) - Money::toMinorUnits($payment->refunded_amount ?? 0, $currency);
        }
        return $paid;
    }

    public static function receiptHeaders()
    {
        return DB::table('ae_stripe_receipts');
    }

    public static function receiptEntries()
    {
        return DB::table('ae_stripe_receipt_entries');
    }

    public static function receiptEntry(string $id, EntryKind $kind, string $key)
    {
        return self::receiptEntries()->where('payment_intent_id', $id)->where('kind', $kind->value)->where('allocation_key', $key);
    }

    public static function receiptRows()
    {
        return self::receiptEntries()->join('ae_stripe_receipts', 'intent_id', '=', 'payment_intent_id');
    }

    /** Every ledger row read: the lowercase Stripe currency and an allocation's return key are derived, never stored. */
    public static function receiptRow(object $row): object
    {
        if (isset($row->currency_code)) $row->currency = strtolower($row->currency_code);
        if (isset($row->kind)) $row->return_key = EntryKind::from($row->kind) === EntryKind::Allocation
            ? self::returnKey($row->payment_intent_id, $row->allocation_key, (int) $row->amount_minor) : null;
        return $row;
    }

    /** The Stripe id a row records: a dispute's, or a refund observation's or matched return's refund. */
    public static function stripeId(object $row): ?string
    {
        return EntryKind::from($row->kind) === EntryKind::Dispute ? $row->dispute_id : $row->refund_id;
    }

    /** A return's refund idempotency key and metadata tag, fixed by its payment, allocation and immutable amount. */
    public static function returnKey(string $id, string $key, int $minor): string
    {
        return 'ae-return-' . hash('sha256', $id . ':' . $key . ':' . $minor);
    }

    /** Take the gateway scope before the caller takes any native money locks. */
    public static function withReceiptScope(int $ownerId, callable $callback): mixed
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        return ExtensionLocks::user($ownerId, $callback);
    }

    /** Current ledger rows inside the caller's invoice transaction, without gateway scope locks or DDL. */
    public static function receiptLedger(Invoice $invoice): array
    {
        $ledger = [];
        foreach (self::receiptGroups($invoice) as [$header, $entries]) {
            foreach ($entries as $entry) $ledger[] = (array) self::receiptRow((object) ((array) $entry + (array) $header));
        }
        return $ledger;
    }

    /** Advisory joined ledger rows by invoice id in the order given, from one read, including inside an enclosing transaction. */
    public static function receiptLedgerProjectionFor(iterable $invoices): array
    {
        $ids = collect($invoices)->pluck('id');
        $rows = self::receiptRows()->whereIntegerInRaw('invoice_id', $ids)->orderBy('intent_id')->orderBy('allocation_key')->get()->groupBy('invoice_id');
        return $ids->mapWithKeys(fn ($id) => [$id => $rows->get($id, collect())->map(fn ($row) => (array) self::receiptRow($row))->all()])->all();
    }

    /** The invoices with an entry of one of these kinds in one of these states, in one read. $undecided: only while Stripe has not said how its cash ended. @return list<int> */
    public static function invoicesWith(array $kinds, array $states, bool $undecided = false): array
    {
        return self::receiptRows()->whereIn('kind', array_column($kinds, 'value'))->whereIn('state', $states)
            ->when($undecided, fn ($rows) => $rows->whereNull('cash_status'))
            ->distinct()->pluck('ae_stripe_receipts.invoice_id')->map(intval(...))->all();
    }

    public static function receiptReturnStatus(Invoice $invoice, string $paymentIntentId, string $allocationKey): ?array
    {
        if (DB::transactionLevel() > 0) {
            // Close already owns native locks. Read its current ledger without entering the gateway scope.
            $current = Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->user_id === $invoice->user_id, 403);
            $header = self::receiptHeaders()->where('intent_id', $paymentIntentId)->where('invoice_id', $current->id)->lockForUpdate()->first();
            $receipt = self::receiptWithAllocations((int) $current->user_id, $header, locked: true);
            return $receipt['allocations'][$allocationKey] ?? null;
        }
        return PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($paymentIntentId, $allocationKey) {
            $receipt = self::readReceipt($user, $paymentIntentId);
            abort_unless(!$receipt || $receipt['invoice_id'] === $current->id, 409);
            return $receipt['allocations'][$allocationKey] ?? null;
        });
    }

    /** Each receipt with its entries, locked one receipt at a time as the caller reaches it. */
    private static function receiptGroups(Invoice $invoice): iterable
    {
        abort_if(DB::transactionLevel() === 0, 409, self::NEEDS_LOCK);
        foreach (self::receiptHeaders()->where('invoice_id', $invoice->id)->orderBy('intent_id')->lockForUpdate()->get() as $header) {
            yield [$header, self::receiptEntries()->where('payment_intent_id', $header->intent_id)->orderBy('allocation_key')->lockForUpdate()->get()];
        }
    }

    /** Verified local posting facts. Pass locked: true only with the caller's invoice lock held. */
    public static function receiptPostingFacts(Invoice $invoice, bool $locked = false): array
    {
        if (!$locked) return self::receiptPostingFactsFor([$invoice])[$invoice->id];
        abort_if(DB::transactionLevel() === 0, 409, self::NEEDS_LOCK);
        $noteAmounts = $invoice->adjustmentNotes()->where('type', 'credit')->where('status', 'active')->orderBy('id')->lockForUpdate()->pluck('amount', 'id');
        $native = !ExtensionLocks::holdsUser($invoice->user_id);
        $transactions = PaymentLock::lockedTransactions($invoice->transactions(), 'succeeded', $native);
        $invoice->setRelation('transactions', collect($transactions));
        return self::postingFacts($invoice, $noteAmounts, $transactions, self::receiptGroups($invoice), true,
            fn (string $key, ?string $status) => PaymentLock::lockedTransactions(InvoiceTransaction::where('transaction_id', $key), $status, $native));
    }

    /** The unlocked facts of many invoices, by invoice id in the order given. The number of reads does not grow with the list. */
    public static function receiptPostingFactsFor(iterable $invoices): array
    {
        $invoices = collect($invoices)->keyBy('id');
        if ($invoices->isEmpty()) return [];
        $receipts = self::receiptHeaders()->leftJoin('ae_stripe_receipt_entries', 'payment_intent_id', '=', 'intent_id')
            ->whereIntegerInRaw('invoice_id', $invoices->keys())->orderBy('intent_id')->orderBy('allocation_key')->get()->groupBy(['invoice_id', 'intent_id']);
        $notes = $rows = collect();
        if ($receipts->isNotEmpty()) {
            $ids = $receipts->keys();
            $notes = AdjustmentNote::whereIntegerInRaw('invoice_id', $ids)->where('type', 'credit')->where('status', 'active')
                ->get(['invoice_id', 'id', 'amount'])->groupBy('invoice_id');
            $rows = InvoiceTransaction::with('gateway')->join('invoice_transactions as own', 'own.transaction_id', '=', 'invoice_transactions.transaction_id')
                ->whereIntegerInRaw('own.invoice_id', $ids)->get(['invoice_transactions.*', 'own.transaction_id as asked']);
        }
        $payments = $rows->where('status.value', 'succeeded')->groupBy('invoice_id');
        $matches = $rows->groupBy('asked')->map->unique('id'); // Two listed rows under one id each match the same payment.
        return $invoices->map(fn ($invoice, $id) => self::postingFacts($invoice, $notes->get($id, collect())->pluck('amount', 'id'), $payments->get($id, collect())->all(),
            $receipts->get($id, collect())->map(fn ($rows) => [$rows->first(), $rows->whereNotNull('kind')]), false,
            fn (string $key, ?string $status) => $matches->get($key, collect())->when($status, fn ($rows) => $rows->where('status.value', $status))->values()->all()))->all();
    }

    /** The one rule for posting facts. $find gives every row the database matches to an id, on any invoice, in one status or in any: only a lone row proves a posting. */
    private static function postingFacts(Invoice $invoice, $noteAmounts, array $transactions, iterable $groups, bool $locked, callable $find): array
    {
        $payments = array_column($transactions, null, 'transaction_id');
        $receipts = []; $hold = false; $invalid = false;
        foreach ($groups as [$header, $entries]) {
            $id = $header->intent_id; $gross = (int) $header->received_minor;
            $cashNotes = 0;
            foreach ($entries as $entry) {
                if (isset($entry->note_id, $noteAmounts[$entry->note_id])) {
                    $cashNotes -= Money::toMinorUnits($noteAmounts[$entry->note_id], $invoice->currency_code);
                }
            }
            $payment = self::receiptPayment($invoice, $id, $gross, $find($id, 'succeeded'));
            if (!$payment || strtolower($header->currency_code) !== strtolower($invoice->currency_code) || (int) $header->user_id !== (int) $invoice->user_id) {
                $receipts[$id] = ['receipt_id' => null, 'cash_notes_minor' => $cashNotes, 'invalid' => true, 'hold' => true,
                    'reason' => 'The original payment is missing or does not match the invoice. Check the transaction against Stripe before recording another payment or return.'];
                $invalid = true; continue;
            }
            $plan = self::receiptPostingPlan($id, $gross, $entries);
            $plan['invalid'] = $plan['invalid'] || Money::toMinorUnits($payment->refunded_amount ?? 0, $invoice->currency_code) !== $plan['refunded'];
            foreach ($plan['movements'] as $key => [$minor, $credit]) {
                $row = isset($payments[$key]) ? self::receiptMovement($invoice, $key, $credit, $find($key, null)) : null;
                $plan['invalid'] = $plan['invalid'] || $row === false || ($minor === null ? $row !== null
                    : Money::toMinorUnits($row->amount ?? 0, $invoice->currency_code) !== $minor);
            }
            $plan['hold'] = $plan['hold'] || $plan['invalid'];
            $plan['final'] = $plan['final'] && !$plan['hold'];
            $reason = $plan['invalid'] ? 'Payment records do not agree. Check Transactions and the Audit Log on the invoice against Stripe before recording another payment or return.'
                : ($plan['hold'] ? 'A payment return, refund or dispute is unresolved. Check Transactions and the Audit Log on the invoice against Stripe.' : null);
            $receipts[$id] = ['receipt_id' => $payment->id, 'gross' => $gross, 'cash_notes_minor' => $cashNotes, 'reason' => $reason] + $plan;
            $invalid = $invalid || $plan['invalid'];
            $hold = $hold || $plan['hold'];
        }
        // One bad binding or native posting invalidates the invoice's funding proof.
        if ($invalid) foreach (array_keys($receipts) as $id) {
            $receipts[$id]['refundable_minor'] = 0;
            $receipts[$id]['refund_refusal'] = self::DISAGREE;
            $receipts[$id]['final'] = false;
        }
        return ['authoritative' => $locked, 'receipts' => $receipts, 'hold' => $hold || $invalid, 'invalid' => $invalid];
    }

    /** Available funding in invoice currency, under the current invoice lock unless a page only shows it. Invalid evidence is never spendable. */
    public static function invoiceFunding(Invoice $invoice, bool $locked = true): array
    {
        $facts = self::receiptPostingFacts($invoice, $locked);
        $held = array_sum(array_column($facts['receipts'], 'reservation'));
        $remaining = $invoice->remaining + Money::fromMinorUnits($held, $invoice->currency_code);
        return ['available' => $invoice->total - $remaining, 'remaining' => $remaining, 'hold' => $facts['hold'], 'invalid' => $facts['invalid']];
    }

    public static function refuseMissingReceipt(): never
    {
        abort(409, 'This payment has no AE Stripe record, so it cannot be returned here. Report the invoice to support. Do not refund it in Stripe by hand.');
    }

    public static function readReceipt($user, string $id): ?array
    {
        $row = ExtensionLocks::currentRead(self::receiptHeaders()->where('intent_id', $id))->first();
        return self::receiptWithAllocations((int) $user->id, $row);
    }

    /** Reserves a return on a receipt read under the payment lock: within what is left of it, and at one amount per key. */
    public static function reserveReceiptReturn(array &$receipt, string $key, int $amount): void
    {
        if (isset($receipt['allocations'][$key])) {
            abort_unless($receipt['allocations'][$key]['amount_minor'] === $amount, 409);
            return;
        }
        $allocated = array_sum(array_column(array_filter($receipt['allocations'], fn ($a) => $a['state'] !== 'void'), 'amount_minor'));
        abort_unless($amount > 0 && $amount <= $receipt['received_minor'] - $allocated, 409);
        $receipt['allocations'][$key] = ['amount_minor' => $amount, 'state' => 'reserved', 'refund_id' => null,
            'key' => self::returnKey($receipt['payment_intent_id'], $key, $amount), 'sent_at' => null];
    }

    /** Writes one return's row from the receipt. It records the return's state; the native rows are projected from it separately. */
    public static function writeAllocation($user, string $id, array $receipt, string $key): void
    {
        abort_unless((int) $user->id === (int) $receipt['user_id'], 409);
        $a = $receipt['allocations'][$key];
        self::receiptEntries()->upsert([
            'payment_intent_id' => $id, 'kind' => EntryKind::Allocation->value, 'allocation_key' => $key,
            'amount_minor' => $a['amount_minor'], 'state' => $a['state'],
            'refund_id' => $a['refund_id'], 'cash_status' => $a['cash_status'] ?? null, 'credit_id' => $a['credit_id'] ?? null, 'sent_at' => $a['sent_at'],
            'provider_created_at' => $a['provider_created_at'] ?? null, 'reason' => $a['reason'] ?? null,
            // Due means unfinished work: a reserved, pending or review return that has not stopped.
            'due_at' => in_array($a['state'], ['refunded', 'credited', 'void'], true) ? null : time(),
            'updated_at' => time(),
        ], ['payment_intent_id', 'kind', 'allocation_key']);
    }

    public static function receiptWithAllocations(int $ownerId, ?object $row, bool $locked = false): ?array
    {
        if (!$row) return null;
        abort_unless((int) $row->user_id === $ownerId, 409);
        $receipt = ['user_id' => (int) $row->user_id, 'invoice_id' => (int) $row->invoice_id, 'payment_intent_id' => $row->intent_id,
            'customer' => $row->customer, 'currency' => strtolower($row->currency_code), 'currency_code' => $row->currency_code,
            'received_minor' => (int) $row->received_minor, 'closed_invoice' => (bool) $row->closed_invoice, 'allocations' => []];
        $entries = self::receiptEntries()->where('payment_intent_id', $row->intent_id)
            ->where('kind', EntryKind::Allocation->value)->orderBy('allocation_key');
        foreach (($locked ? $entries->lockForUpdate() : ExtensionLocks::currentRead($entries))->get() as $entry) {
            $receipt['allocations'][$entry->allocation_key] = ['amount_minor' => (int) $entry->amount_minor,
                'state' => $entry->state, 'refund_id' => $entry->refund_id, 'credit_id' => $entry->credit_id,
                'cash_status' => $entry->cash_status ?? null,
                'provider_created_at' => $entry->provider_created_at, 'key' => self::returnKey($row->intent_id, $entry->allocation_key, (int) $entry->amount_minor),
                'sent_at' => $entry->sent_at === null ? null : (int) $entry->sent_at, 'reason' => $entry->reason];
        }
        return $receipt;
    }

    /** Require the receipt to match this invoice and exactly one locked native payment. */
    public static function lockedReceiptPayment(Invoice $invoice, array $receipt): object
    {
        abort_unless($receipt['invoice_id'] === (int) $invoice->id && $receipt['user_id'] === (int) $invoice->user_id
            && $receipt['currency'] === strtolower($invoice->currency_code), 409);
        $id = $receipt['payment_intent_id'];
        $payments = PaymentLock::lockedTransactions(InvoiceTransaction::where('transaction_id', $id), 'succeeded');
        return self::receiptPayment($invoice, $id, $receipt['received_minor'], $payments) ?? abort(409);
    }

    /** The receipt's own payment among every succeeded transaction with its id. */
    private static function receiptPayment(Invoice $invoice, string $id, int $gross, array $payments)
    {
        $payment = $payments[0] ?? null;
        return count($payments) === 1 && $payment->transaction_id === $id && (int) $payment->invoice_id === (int) $invoice->id
            && ($payment->gateway->extension ?? null) === 'AeStripe' && !$payment->is_credit_transaction
            && Money::toMinorUnits($payment->amount, $invoice->currency_code) === $gross ? $payment : null;
    }

    /** Actual native debits and worst additional exposure from the same receipt evidence. */
    public static function receiptPostingPlan(string $id, int $gross, iterable $entries): array
    {
        $confirmed = $failed = $amounts = $pendingAllocations = $pendingCash = $disputes = $movements = [];
        $creditAllocations = $disputeLosses = [];
        $credit = 0; $hold = $invalid = $outside = false;
        $refusal = null;
        foreach ($entries as $row) {
            $kind = EntryKind::from($row->kind); $state = $row->state; $minor = (int) $row->amount_minor;
            $key = $row->refund_id ? EntryKind::Refund->value . ':' . $row->refund_id : $kind->value . ':' . $row->allocation_key;
            // A dispute can exceed its payment, and a lost one of which Stripe kept nothing is zero.
            $invalid = $invalid || $kind !== EntryKind::Dispute && ($minor <= 0 || $minor > $gross || ($amounts[$key] ?? $minor) !== $minor);
            $amounts[$key] = $minor;
            if ($kind === EntryKind::Allocation) {
                $credited = $state === 'credited';
                $return = self::returnKey($id, $row->allocation_key, $minor);
                $movements[$return] = [$credited ? -$minor : null, true];
                $invalid = $invalid || $credited && !$row->credit_id;
                if ($credited) {
                    $credit += $minor;
                    $creditAllocations[$row->allocation_key] = ['key' => $return, 'credit_id' => $row->credit_id, 'amount_minor' => $minor];
                }
                if (CashStatus::tryFrom($row->cash_status ?? '') === CashStatus::Confirmed) {
                    $invalid = $invalid || !$row->refund_id;
                    if ($row->refund_id) $confirmed[$key] = $minor;
                }
                if ($state !== 'void' && !$credited) $pendingAllocations[$key] = $minor;
                // A return in review is unresolved even when its own refund's cash is confirmed.
                $hold = $hold || $state === 'review';
                if ($state === 'review') $refusal = self::REVIEW_REFUND;
                elseif (in_array($state, ['reserved', 'pending'], true)) {
                    $refusal ??= self::PENDING_REFUND;
                }
            } elseif ($kind === EntryKind::Refund) {
                $outside = true;
                $invalid = $invalid || !$row->refund_id;
                if ($state === 'refunded') $confirmed[$key] = $minor;
                elseif ($state === 'failed') $failed[$key] = true;
                else {
                    $pendingCash[$key] = $minor;
                    $refusal ??= self::PENDING_REFUND;
                }
            } else {
                $disputes[$key] = $row;
                if (!in_array($state, Disputes::CLOSED_WITHOUT_LOSS, true)) {
                    $refusal = $state === 'lost'
                        ? 'This payment lost a dispute, so it cannot be refunded. Stripe shows the amount the bank took back.'
                        : 'This payment is disputed. Check Stripe for a response deadline and submit any required evidence.';
                }
                if (in_array($state, Disputes::UNDECIDED, true)) $pendingCash[$key] = $minor;
            }
        }
        // Canonical failures supersede allocations with the same refund ID.
        $confirmed = array_diff_key($confirmed, $failed);
        $refunded = min($gross, array_sum($confirmed));
        $lost = $open = 0;
        // A lost row holds what Stripe kept, so a loss is never cut to what the refunds left.
        foreach ($disputes as $row) {
            if ($row->state === 'open') $open += (int) $row->amount_minor;
            $loss = $row->state === 'lost' ? (int) $row->amount_minor : 0;
            $lost += $loss;
            $key = self::LOSS . hash('sha256', $id . ':' . $row->allocation_key);
            $movements[$key] = [-$loss, false];
            $disputeLosses[$row->allocation_key] = ['key' => $key, 'amount_minor' => $loss];
        }
        $pendingAllocations = array_diff_key($pendingAllocations, $confirmed);
        $pendingCash = array_diff_key($pendingCash, $confirmed, $pendingAllocations);
        // An unresolved allocation can become cash OR credit, not both.
        $actual = $refunded + $lost + $credit;
        $reservation = array_sum($pendingCash) + array_sum($pendingAllocations);
        // Inquiries reserve funds but take no cash. Open disputes already count against net cash.
        $netReceived = $gross - $refunded - $lost - $open;
        $pendingReturns = array_sum(array_diff_key($pendingCash, $disputes)) + array_sum($pendingAllocations);
        $worst = $actual + $reservation;
        $hold = $hold || (bool) $pendingCash || (bool) $pendingAllocations;
        if ($hold) $refusal ??= self::REVIEW_REFUND;
        if ($worst >= $gross) $refusal ??= 'This payment has already been returned. Check Transactions for refunds and account credit.';
        if ($outside) $refusal ??= self::OUTSIDE_REFUND;
        return ['refunded' => $refunded, 'credit' => $credit, 'loss' => $lost, 'movements' => $movements,
            'open_disputes' => $open, 'net_received' => $netReceived, 'pending_returns' => $pendingReturns,
            'confirmed_refunds' => $confirmed, 'credit_allocations' => $creditAllocations, 'dispute_losses' => $disputeLosses,
            'refundable_minor' => $refusal ? 0 : $gross - $worst, 'refund_refusal' => $refusal,
            // Refused with nothing pending, in review or in disagreement, the refusal never lifts: a lost dispute or a fully
            // returned payment. Beside an outside refund staff can still refund the rest in Stripe, so they need to read it.
            'final' => $refusal !== null && $refusal !== self::OUTSIDE_REFUND && !$hold && !$invalid,
            'actual' => $actual, 'worst' => $worst, 'reservation' => $reservation,
            'hold' => $hold, 'invalid' => $invalid];
    }

    /** The movement among every transaction with its key. A missing movement differs from a conflicting identity. */
    public static function receiptMovement(Invoice $invoice, string $key, bool $credit, array $rows)
    {
        if (!$rows) return null;
        $row = $rows[0];
        return count($rows) === 1 && $row->transaction_id === $key && (int) $row->invoice_id === (int) $invoice->id && ($row->gateway->extension ?? null) === 'AeStripe'
            && ($row->status->value ?? $row->status) === 'succeeded' && (bool) $row->is_credit_transaction === $credit
            && $row->amount <= 0 && (float) ($row->refunded_amount ?? 0) === 0.0 ? $row : false;
    }

    public static function providerCreatedAt(object $object): ?int
    {
        return is_int($object->created ?? null) && $object->created > 0 ? $object->created : null;
    }

    public static function isStaffReturn(string $key): bool
    {
        return strncasecmp($key, 'staff:', 6) === 0;
    }

    // Reserved ledger keys distinguish observations from money-return allocations.
    public static function isReceiptObservation(string $key): bool
    {
        return str_starts_with($key, 'stripe:');
    }

    /** Recorded refund and dispute observations of one receipt, current under the payment lock. */
    public static function receiptObservations(string $paymentIntentId)
    {
        return ExtensionLocks::currentRead(self::receiptEntries()->where('payment_intent_id', $paymentIntentId)->whereIn('kind', [EntryKind::Refund->value, EntryKind::Dispute->value]))->get();
    }

    public static function paymentBalance($invoice, ?bool &$held = null, bool $locked = true): int
    {
        $funding = self::invoiceFunding($invoice, $locked);
        $held = $funding['hold'];
        return Money::toMinorUnits($funding['remaining'], $invoice->currency_code);
    }

    /** An open invoice with a balance still to pay. */
    public static function owed($invoice): bool
    {
        return $invoice->status === 'pending' && self::paymentBalance($invoice) > 0;
    }
}
