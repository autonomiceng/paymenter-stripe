<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

use Paymenter\Extensions\Gateways\AeStripe\{DisplayBatch, ExtensionLocks};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Money;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;

use App\Models\{Audit, Credit, Invoice, InvoiceTransaction};
use Illuminate\Support\{Collection, Facades\Auth};

/** Refunds and disputes recorded on a receipt as staff see them: history, cash summary, review decisions and their resolution. */
final class Reversals
{
    public const REFUND_FAILED = 'Refund failed';

    /** Display history for already authorized invoices, by invoice ID in the order given. */
    public static function invoiceReversalHistoryFor(iterable $invoices): array
    {
        return DisplayBatch::read($invoices, fn ($batch) =>
            array_map(fn ($rows) => self::reversalHistory($rows)[0], self::historyEntriesFor($batch)));
    }

    /** Each authorized invoice and its entries share the invoice ID as their key. Check the binding before interpreting any entry. */
    private static function historyEntriesFor(Collection $invoices): array
    {
        $entries = $invoices->map(fn () => [])->all();
        $ids = $invoices->filter(fn ($invoice) => $invoice->exists)->keys();
        if ($ids->isEmpty()) return $entries;
        foreach (Ledger::receiptRows()->whereIntegerInRaw('invoice_id', $ids)->orderBy('updated_at')->get() as $row) {
            $invoice = $invoices[$row->invoice_id];
            if ((int) $row->user_id !== (int) $invoice->user_id || $row->currency_code !== $invoice->currency_code) continue;
            $entries[$row->invoice_id][] = Ledger::receiptRow($row);
        }
        return $entries;
    }

    /** One invoice's history and the posting plan for each payment. */
    private static function reversalHistory(array $entries): array
    {
        $groups = $plans = $result = [];
        foreach ($entries as $row) $groups[$row->payment_intent_id][] = $row;
        foreach ($groups as $id => $rows) $plans[$id] = Ledger::receiptPostingPlan($id, (int) $rows[0]->received_minor, $rows);
        foreach ($entries as $row) {
            $kind = EntryKind::from($row->kind);
            $observation = $kind !== EntryKind::Allocation;
            if (!$observation) $kind = EntryKind::Refund;
            $id = Ledger::stripeId($row);
            $status = $row->state;
            if ($id) $key = $kind->value . ':' . $id;
            elseif ($status === 'credited') $key = 'credit:' . $row->return_key;
            elseif (!$observation && Ledger::isStaffReturn($row->allocation_key) && in_array($status, ['reserved', 'pending', 'review'], true)) {
                $key = 'return:' . $row->return_key;
                if ($status === 'reserved') $status = 'pending';
            } else continue;
            $existing = $result[$key] ?? null;
            // Either row can name the credit note of its refund. Only our own return can be in review.
            $shared = ['note_id' => $existing['note_id'] ?? (isset($row->note_id) ? (int) $row->note_id : null),
                'review' => ($existing['review'] ?? false) || !$observation && $row->state === 'review'];
            // An owned account credit describes the completed return, even against a later or failed observation.
            if ((!$observation && $row->state !== 'credited' || ($existing['status'] ?? null) === 'credited') && $existing) {
                $result[$key] = $shared + $existing;
                $result[$key]['provider_created_at'] ??= $row->provider_created_at;
                continue;
            }
            $created = $row->provider_created_at ?? $existing['provider_created_at'] ?? null;
            $result[$key] = $shared + ['kind' => $kind->value, 'id' => $id, 'status' => $status, 'entry_key' => $key,
                'payment_intent_id' => $row->payment_intent_id, 'received_minor' => (int) $row->received_minor,
                'amount_minor' => (int) $row->amount_minor, 'currency' => $row->currency,
                'amount' => Money::fromMinorUnits((int) $row->amount_minor, $row->currency),
                'provider_created_at' => $created === null ? null : (int) $created,
                'recorded_at' => (int) $row->updated_at,
                'cash_confirmed' => isset($plans[$row->payment_intent_id]['confirmed_refunds'][$key])];
            if ($status === 'credited') $result[$key]['return_key'] = $row->return_key;
            if ($kind === EntryKind::Dispute) $result[$key] += ['fee_minor' => isset($row->fee_minor) ? (int) $row->fee_minor : null,
                'dispute_reason' => $row->dispute_reason, 'reply_sent_at' => isset($row->sent_at) ? (int) $row->sent_at : null,
                'evidence_due' => in_array($status, Disputes::UNDECIDED, true) && isset($row->evidence_due_at) ? (int) $row->evidence_due_at : null];
        }
        uasort($result, fn ($a, $b) => [$a['provider_created_at'] ?? $a['recorded_at'], $a['entry_key']]
            <=> [$b['provider_created_at'] ?? $b['recorded_at'], $b['entry_key']]);
        return [array_values($result), $plans];
    }

    /** Summaries also count native payments that have no reversal entries. */
    public static function invoiceReversalSummaryFor(iterable $invoices): array
    {
        return DisplayBatch::read($invoices, function ($batch) {
            $entries = self::historyEntriesFor($batch);
            $transactions = InvoiceTransaction::with('gateway')->whereIntegerInRaw('invoice_id', $batch->keys())
                ->where('status', 'succeeded')->where('amount', '>', 0)->where('is_credit_transaction', false)->get()->groupBy('invoice_id');
            return $batch->map(fn ($invoice, $id) => self::reversalSummary($invoice, $entries[$id], $transactions->get($id, [])))->all();
        });
    }

    /**
     * Gross Stripe cash position, before fees, and the dispute fees Stripe took. A refund and a dispute can take a
     * payment twice, so net_received can be negative. evidence_due: the earliest date a dispute or inquiry needs a
     * reply, in epoch seconds, and evidence_case, the Stripe ID of that one; or null.
     */
    private static function reversalSummary(Invoice $invoice, array $entries, iterable $transactions): array
    {
        [$rows, $plans] = self::reversalHistory($entries);
        $payments = [];
        foreach ($transactions as $payment) {
            if ($payment->gateway?->extension !== 'AeStripe' || !str_starts_with($payment->transaction_id ?? '', 'pi_')) continue;
            $payments[$payment->transaction_id] = ['received_minor' => Money::toMinorUnits($payment->amount, $invoice->currency_code)];
        }
        foreach ($rows as $row) {
            $payment = &$payments[$row['payment_intent_id']];
            $payment['received_minor'] = $row['received_minor']; // Canonical gross receipt, including any fee recovery.
            if (EntryKind::from($row['kind']) === EntryKind::Refund) {
                if ($row['status'] !== 'credited') $payment['has_refund'] = true;
            } else {
                if (!in_array($row['status'], Disputes::CLOSED_WITHOUT_LOSS, true)) $payment['has_dispute'] = true;
            }
        }
        unset($payment);
        $totals = ['refunded' => 0, 'open_disputes' => 0, 'lost_disputes' => 0, 'net_received' => 0];
        $overlap = false;
        foreach ($payments as $id => $payment) {
            $plan = $plans[$id] ?? [];
            $totals['refunded'] += $plan['refunded'] ?? 0;
            $totals['lost_disputes'] += $plan['loss'] ?? 0;
            $totals['open_disputes'] += $plan['open_disputes'] ?? 0;
            $totals['net_received'] += $plan['net_received'] ?? $payment['received_minor'];
            $overlap = $overlap || !empty($payment['has_refund']) && !empty($payment['has_dispute']);
        }
        $due = collect($entries)->where('kind', EntryKind::Dispute->value)->whereIn('state', Disputes::UNDECIDED)
            ->whereNotNull('evidence_due_at')->sortBy('evidence_due_at')->first();
        return ['rows' => $rows, 'totals' => array_map(fn ($amount) => Money::fromMinorUnits($amount, $invoice->currency_code), $totals),
            'overlap' => $overlap, 'dispute_fees' => Money::fromMinorUnits((int) collect($entries)->sum('fee_minor'), $invoice->currency_code),
            'evidence_due' => $due ? (int) $due->evidence_due_at : null, 'evidence_case' => $due?->dispute_id];
    }

    /** Advisory reversal details from the local ledger, without entering the payment lock. */
    public static function receiptReversalProjection(Invoice $invoice, string $paymentIntentId): array
    {
        $rows = Ledger::receiptRows()->where('intent_id', $paymentIntentId)->get()->map(Ledger::receiptRow(...));
        if ($rows->isEmpty()) return [];
        $receipt = (array) $rows->first();
        abort_unless((int) $receipt['invoice_id'] === (int) $invoice->id && (int) $receipt['user_id'] === (int) $invoice->user_id
            && $receipt['currency'] === strtolower($invoice->currency_code), 409);
        $receipt['allocations'] = $rows->where('kind', EntryKind::Allocation->value)->map(fn ($row) => (array) $row)->all();
        $credit = Credit::where('user_id', $invoice->user_id)->where('currency_code', $invoice->currency_code)->first();
        $reviews = self::invoiceReversalReviews($invoice);
        $result = [];
        foreach ($rows->whereIn('kind', [EntryKind::Refund->value, EntryKind::Dispute->value]) as $row) {
            $result[] = self::receiptReversalDetails($invoice->user, $invoice, $receipt, $row, $credit, $reviews[$row->kind . ':' . Ledger::stripeId($row)]) + ['next_step' => $row->reason];
        }
        return $result;
    }

    public static function receiptReversalDetails($user, $invoice, array $receipt, $row, ?Credit $credit, ?array $review = null): array
    {
        return ['kind' => $row->kind, 'id' => Ledger::stripeId($row), 'status' => $row->state,
            'invoice_id' => $invoice->id, 'user_id' => $user->id, 'customer' => $receipt['customer'],
            'payment_intent_id' => $receipt['payment_intent_id'], 'currency' => $receipt['currency'],
            'amount_minor' => (int) $row->amount_minor,
            'credited_minor' => array_sum(array_map(fn ($a) => $a['state'] === 'credited' ? $a['amount_minor'] : 0, $receipt['allocations'])),
            'credit_balance_minor' => $credit ? Money::toMinorUnits($credit->amount, $receipt['currency']) : 0]
            + ($review ?? self::reversalReview($invoice, $row, $receipt, recording: true));
    }

    /** Staff words for a failed outside refund on a payment with a voided return: its own amount, nothing derived. */
    public static function failedRefundWords($current, array $receipt, int $amountMinor): array
    {
        $amount = Money::display($amountMinor, $receipt['currency'], $current);
        $steps = ' The customer may not have their money. Compare Stripe with Transactions, account credit and the invoice Audit Log. Ask billing staff to resolve any shortfall, then mark it resolved.';
        return ['Refund of ' . $amount . ' failed after its return was cancelled.' . $steps,
            $amount . ' refund failed on invoice ' . Staff::invoiceLabel($current) . '.' . $steps];
    }

    /** A return voided after an outside refund failed: each such refund now needs review, with one notice. */
    public static function flagFailedRefunds($current, array $receipt): void
    {
        foreach (Ledger::receiptObservations($receipt['payment_intent_id']) as $row) {
            if (EntryKind::from($row->kind) !== EntryKind::Refund || $row->state !== 'failed') continue;
            $identity = ['kind' => 'ae_stripe_receipt_reversal:failed_review', 'source' => $row->refund_id];
            if (Outbox::queued($identity)) continue;
            $review = self::reversalReview($current, $row, $receipt);
            if (!$review['needs_review']) continue;
            [$reason, $bellText] = self::failedRefundWords($current, $receipt, (int) $row->amount_minor);
            // Only the reason changes: the refund's review evidence stays as recorded.
            Ledger::receiptEntry($row->payment_intent_id, EntryKind::Refund, $row->allocation_key)->update(['reason' => $reason]);
            Audit::create(['event' => 'ae_stripe_receipt_reversal', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
                'old_values' => ['status' => 'failed'], 'new_values' => $review + ['kind' => EntryKind::Refund->value, 'status' => 'failed',
                    'invoice_id' => $current->id, 'user_id' => $current->user_id, 'customer' => $receipt['customer'],
                    'payment_intent_id' => $row->payment_intent_id, 'amount_minor' => (int) $row->amount_minor, 'stripe_id' => $row->refund_id,
                    'next_step' => $reason]]);
            Outbox::queuePaymentNotices($identity, Staff::staffPaymentNotices('invoice', ['title' => self::REFUND_FAILED,
                'url' => Staff::adminInvoiceUrl($current), 'body' => $bellText]));
        }
    }

    /** Read-only staff display; callers authorize the invoice. No provider calls or schema changes. */
    public static function invoiceReversalReviews(Invoice $invoice): array
    {
        return $invoice->exists ? self::invoiceReversalReviewsFor([$invoice])[$invoice->id] : [];
    }

    /** The same for many invoices, by invoice id in the order given. The number of reads does not grow with the list. */
    public static function invoiceReversalReviewsFor(iterable $invoices, array $kinds = [EntryKind::Refund, EntryKind::Dispute]): array
    {
        $invoices = collect($invoices)->keyBy('id');
        $entries = Ledger::receiptRows()->whereIntegerInRaw('invoice_id', $invoices->keys())->orderBy('allocation_key')->get();
        // Decode only the requested reversals. Even a damaged sibling is evidence for the review.
        $rows = $entries->whereIn('kind', array_column($kinds, 'value'))->map(Ledger::receiptRow(...))->groupBy('invoice_id');
        if ($rows->isEmpty()) return $invoices->map(fn () => [])->all();
        $siblings = $entries->groupBy('intent_id');
        $credits = InvoiceTransaction::whereIntegerInRaw('invoice_id', $rows->keys())->where('is_credit_transaction', true)->orderBy('id')
            ->get(['invoice_id', 'id', 'transaction_id', 'is_credit_transaction', 'amount', 'status'])->groupBy('invoice_id');
        $wins = $rows->flatten(1)->filter(self::billOf(...))->sortByDesc('updated_at');
        $bills = Invoice::with(['items', 'adjustmentNotes', 'transactions'])->findMany($wins->pluck('bill_invoice_id')->unique())->keyBy('id');
        $billPaid = fn ($invoice, $row) => match ($billId = self::billOf($row)) {
            0 => 0,
            (int) $invoice->id => self::surplus($bills[$billId], $row, $wins->where('invoice_id', $billId)->where('bill_invoice_id', $billId)),
            default => Ledger::netPaid($bills->where('user_id', $invoice->user_id)->where('currency_code', $invoice->currency_code)->get($billId)?->transactions->where('status.value', 'succeeded') ?? [], $row->currency),
        };
        return $invoices->map(fn ($invoice, $id) => $rows->get($id, collect())->mapWithKeys(fn ($row) => [$row->kind . ':' . Ledger::stripeId($row) =>
            self::judge($invoice, $row, (array) $row, $siblings[$row->intent_id], $credits->get($id, []), $billPaid($invoice, $row))])->all())->all();
    }

    /** Read-only: the invoices with a refund still on its way, ours or one started in Stripe, so a list can tell them from paid ones in one read. Ours in review counts until Stripe says how it ended. @return list<int> */
    public static function pendingRefundInvoices(): array
    {
        return Ledger::invoicesWith([EntryKind::Refund, EntryKind::Allocation], ['reserved', 'pending', 'open', 'review'], undecided: true);
    }

    /** Read-only: the invoices with a refund that needs review: ours in review, or pending on a step staff owe at Stripe, until it settles; an outside one until staff mark it resolved. @return list<int> */
    public static function refundReviews(): array
    {
        $refunded = Invoice::whereIn('id', Ledger::receiptRows()->where('kind', EntryKind::Refund->value)->select('ae_stripe_receipts.invoice_id'))
            ->get(['id', 'user_id', 'currency_code']);
        $outside = array_filter(self::invoiceReversalReviewsFor($refunded, [EntryKind::Refund]), fn (array $reviews): bool => in_array(true, array_column($reviews, 'needs_review'), true));
        $own = Ledger::receiptRows()->where('kind', EntryKind::Allocation->value)->whereIn('state', ['pending', 'review'])
            ->where(fn ($rows) => $rows->where('state', 'review')->orWhere('reason', ReturnNotices::ACTION))->pluck('ae_stripe_receipts.invoice_id')->map(intval(...))->all();
        return array_values(array_unique([...$own, ...array_keys($outside)]));
    }

    /**
     * Read-only: won disputes whose money staff must still settle, until they mark each resolved. The invoice was cancelled
     * meanwhile, or the customer had paid the loss again. @return list<object> dispute_id, invoice_id, currency_code, paid_again and amount_minor: what was paid again, else what the bank gave back
     */
    public static function wonReviews(): array
    {
        $won = Ledger::receiptRows()->where('kind', EntryKind::Dispute->value)->where('state', 'won')->orderBy('dispute_id')
            ->get(['dispute_id', 'ae_stripe_receipts.invoice_id', 'currency_code', 'amount_minor']);
        if ($won->isEmpty()) return [];
        $reviews = self::invoiceReversalReviewsFor(Invoice::findMany($won->pluck('invoice_id')->unique()), [EntryKind::Dispute]);
        return $won->filter(function (object $row) use ($reviews): bool {
            $review = $reviews[$row->invoice_id][EntryKind::Dispute->value . ':' . $row->dispute_id] ?? null;
            $row->paid_again = isset($review['bill_paid_minor']);
            if ($row->paid_again) $row->amount_minor = $review['bill_paid_minor'];
            return $review['needs_review'] ?? false;
        })->values()->all();
    }

    public static function resolveReceiptReversal(Invoice $invoice, string $paymentId, string $id, string $kind, string $reviewKey, string $note): void
    {
        $actor = Auth::user();
        abort_unless($actor?->role_id && $actor->hasPermission('admin.invoices.view') && $actor->hasPermission('admin.invoices.update'), 403);
        $note = trim($note);
        abort_unless($note !== '' && strlen($note) <= 1000, 422);
        $kind = EntryKind::tryFrom($kind);
        abort_unless(in_array($kind, [EntryKind::Refund, EntryKind::Dispute], true) && preg_match('/^[a-zA-Z0-9_]+$/D', $id), 409);
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($actor, $paymentId, $id, $kind, $reviewKey, $note) {
            $receipt = Ledger::readReceipt($user, $paymentId);
            abort_unless($receipt && $receipt['invoice_id'] === $current->id && $receipt['currency'] === strtolower($current->currency_code), 409);
            $entry = Ledger::receiptEntry($paymentId, $kind, 'stripe:' . $kind->value . ':' . $id);
            $row = ExtensionLocks::currentRead($entry)->first();
            abort_unless($row, 409);
            $review = self::reversalReview($current, $row, $receipt);
            abort_unless(hash_equals($review['review_key'], $reviewKey), 409);
            if (!$review['needs_review']) return; // Includes a replay of the same resolution.
            $entry->update(['resolved_key' => $reviewKey]);
            Audit::create(['event' => 'ae_stripe_reversal_resolved', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
                'user_type' => $actor->getMorphClass(), 'user_id' => $actor->id, 'old_values' => [],
                'new_values' => ['stripe_id' => $id, 'kind' => $kind->value, 'payment_intent_id' => $paymentId,
                    'review_key' => $reviewKey, 'note' => $note]]);
        });
    }

    /** The invoice that billed a won dispute's loss, or 0. On the original invoice only a surplus is due back. A separate bill was entirely for the loss and its dispute fee. */
    private static function billOf(object $row): int
    {
        return $row->state === 'won' ? (int) ($row->bill_invoice_id ?? 0) : 0;
    }

    /** Each win records the surplus at the time. Only the most recent win, the first in $wins, carries the live invoice review. */
    private static function surplus(Invoice $bill, object $row, $wins, bool $recording = false): int
    {
        if (!$recording && $wins->first()?->allocation_key !== $row->allocation_key) return 0;
        return max(0, min($wins->sum('amount_minor'), -Money::toMinorUnits($bill->remaining, $bill->currency_code)));
    }

    /** One reversal's review from current reads, under the payment lock. */
    private static function reversalReview(Invoice $invoice, object $row, array $receipt, bool $recording = false): array
    {
        $siblings = ExtensionLocks::currentRead(Ledger::receiptEntries()->where('payment_intent_id', $row->payment_intent_id))->get();
        $payments = PaymentLock::lockedTransactions($invoice->transactions());
        $wins = Ledger::receiptRows()->where('invoice_id', $invoice->id)->where('bill_invoice_id', $invoice->id)
            ->where('kind', EntryKind::Dispute->value)->where('state', 'won')->orderByDesc('updated_at')->orderBy('allocation_key');
        return self::judge($invoice, $row, $receipt, $siblings, $payments, match ($billId = self::billOf($row)) {
            0 => 0,
            (int) $invoice->id => self::surplus((clone $invoice)->setRelation('transactions', collect($payments)), $row,
                ExtensionLocks::currentRead($wins)->get(['allocation_key', 'amount_minor']), $recording),
            default => Ledger::netPaid(PaymentLock::lockedTransactions(InvoiceTransaction::where('invoice_id', $billId)->where('status', 'succeeded')
                ->whereHas('invoice', fn ($q) => $q->where('user_id', $invoice->user_id)->where('currency_code', $invoice->currency_code)), current: true), $receipt['currency']),
        });
    }

    /** The one rule for whether staff must review a reversal, from its payment's entries and the invoice's transactions. */
    private static function judge(Invoice $invoice, object $row, array $receipt, Collection $siblings, iterable $payments, int $billPaid): array
    {
        $rows = $siblings->keyBy('allocation_key')->put($row->allocation_key, $row)->sortKeys(); // Also supports a canonical event before its observation is written.
        $safe = str_starts_with($row->allocation_key, 'stripe:' . EntryKind::Refund->value . ':') && $row->state === 'refunded';
        $evidence = []; $refunds = []; $void = $own = false;
        foreach ($rows as $key => $sibling) {
            $evidence[$key] = array_intersect_key((array) $sibling, array_flip([
                'kind', 'amount_minor', 'state', 'cash_status', 'refund_id', 'credit_id', 'updated_at',
            ]));
            $evidence[$key]['cash_status'] = $sibling->cash_status ?? null;
            // Allocation retry/notification touches are not new financial evidence.
            if (!Ledger::isReceiptObservation($key)) unset($evidence[$key]['updated_at']);
            // A held staff request that sent nothing ends by itself once the recorded reversals allow it. That is not new evidence either.
            if (Ledger::isStaffReturn($key) && $sibling->state === 'review' && $sibling->sent_at === null && $sibling->refund_id === null) $evidence[$key]['state'] = 'void';
            ksort($evidence[$key]);
            // A dispute on a refunded payment is answered as a dispute. It asks nothing more about the refund.
            if (str_starts_with($key, 'stripe:' . EntryKind::Dispute->value . ':')) continue;
            if (Ledger::isReceiptObservation($key)) {
                if (isset($refunds[$sibling->refund_id]) && ($sibling->state !== 'refunded'
                    || $refunds[$sibling->refund_id] !== (int) $sibling->amount_minor)) $safe = false;
                if ($sibling->state === 'refunded') $refunds[$sibling->refund_id] = (int) $sibling->amount_minor;
                elseif ($sibling->state !== 'failed') $safe = false;
            } else {
                $void = $void || $sibling->state === 'void';
                $own = $own || $sibling->refund_id === $row->refund_id; // Our or matched refund: its return is held instead.
                // Even a spent credit with zero pooled balance still needs attribution by staff.
                if ($sibling->credit_id || $sibling->state !== 'refunded' || !$sibling->refund_id) $safe = false;
                elseif (isset($refunds[$sibling->refund_id]) && $refunds[$sibling->refund_id] !== (int) $sibling->amount_minor) $safe = false;
                else $refunds[$sibling->refund_id] = (int) $sibling->amount_minor;
            }
        }
        if (array_sum($refunds) > (int) $receipt['received_minor']) $safe = false;
        $creditEvidence = [];
        foreach ($payments as $payment) {
            if ($payment->is_credit_transaction ?? false) {
                $safe = false;
                $creditEvidence[$payment->transaction_id ?? $payment->id] = [$payment->amount, $payment->status];
            }
        }
        ksort($creditEvidence);
        // A failed outside refund on a payment with a voided return may have left the customer unpaid.
        // Its review covers only that refund, so later payment evidence never reopens a resolved review.
        $failedReview = $row->state === 'failed' && str_starts_with($row->allocation_key, 'stripe:' . EntryKind::Refund->value . ':') && $void && !$own;
        $scope = $failedReview ? [$evidence[$row->allocation_key]] : [$evidence, $creditEvidence];
        if ($billId = self::billOf($row)) $scope = [$evidence[$row->allocation_key], $billId, $billPaid];
        $reviewKey = hash('sha256', json_encode([$row->payment_intent_id, $row->allocation_key, $receipt['customer'], $receipt['currency'], (int) $receipt['received_minor'], ...$scope], JSON_THROW_ON_ERROR));
        $cleared = in_array($row->state, Disputes::CLOSED, true) || $safe || $row->state === 'failed' && !$failedReview;
        if ($billPaid > 0 || $row->state === 'won' && $invoice->status === Invoice::STATUS_CANCELLED) $cleared = false;
        $resolution = ($row->resolved_key ?? null) === $reviewKey;
        return ($billPaid > 0 ? ['bill_paid_minor' => $billPaid] : []) + ['needs_review' => !$cleared && !$resolution, 'review_key' => $reviewKey,
            'review_status' => $cleared ? 'cleared' : ($resolution ? 'resolved' : 'needs_review')];
    }
}
