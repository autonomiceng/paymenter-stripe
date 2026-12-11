<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Money;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Reviews;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;

use App\Models\{Audit, Credit, Invoice};
use Illuminate\Support\Facades\{Auth, Schema};

/** Refunds and disputes recorded on a receipt as staff see them: history, cash summary, review decisions and their resolution. */
final class Reversals
{
    /** Display-only history for an already authorized invoice. No provider calls, migrations or locks. */
    public static function invoiceReversalHistory(Invoice $invoice): array
    {
        return self::reversalHistory($invoice)[0];
    }

    /** History rows and each payment's posting plan, read from the same ledger rows. */
    private static function reversalHistory(Invoice $invoice): array
    {
        if (!$invoice->exists) return [[], []];
        $entries = $groups = $plans = $result = [];
        foreach (Ledger::receiptRows()->where('invoice_id', $invoice->id)->where('user_id', $invoice->user_id)
            ->where('currency_code', $invoice->currency_code)->orderBy('updated_at')->get() as $row) {
            $entries[] = $row = Ledger::receiptRow($row);
            $groups[$row->payment_intent_id][] = $row;
        }
        foreach ($groups as $id => $rows) $plans[$id] = Ledger::receiptPostingPlan($id, (int) $rows[0]->received_minor, $rows);
        foreach ($entries as $row) {
            $observation = $row->kind !== 'allocation';
            $kind = $observation ? $row->kind : 'refund';
            $id = $kind === 'dispute' ? substr($row->allocation_key, strlen('stripe:dispute:')) : $row->refund_id;
            if (!$id && $row->state !== 'credited') continue;
            $key = $id ? $kind . ':' . $id : 'credit:' . Ledger::returnKey($row->payment_intent_id, $row->allocation_key, (int) $row->amount_minor);
            $existing = $result[$key] ?? null;
            // An owned account credit describes the completed return, even against a later or failed observation.
            if ((!$observation && $row->state !== 'credited' || ($existing['status'] ?? null) === 'credited') && $existing) {
                $result[$key]['provider_created_at'] ??= $row->provider_created_at;
                continue;
            }
            $created = $row->provider_created_at ?? $existing['provider_created_at'] ?? null;
            $result[$key] = ['kind' => $kind, 'id' => $id, 'status' => $row->state, 'entry_key' => $key,
                'payment_intent_id' => $row->payment_intent_id, 'received_minor' => (int) $row->received_minor,
                'amount_minor' => (int) $row->amount_minor, 'currency' => $row->currency,
                'amount' => Money::fromMinorUnits((int) $row->amount_minor, $row->currency),
                'provider_created_at' => $created === null ? null : (int) $created,
                'recorded_at' => (int) $row->updated_at,
                'cash_confirmed' => isset($plans[$row->payment_intent_id]['confirmed_refunds'][$key])];
        }
        uasort($result, fn ($a, $b) => [$a['provider_created_at'] ?? $a['recorded_at'], $a['entry_key']]
            <=> [$b['provider_created_at'] ?? $b['recorded_at'], $b['entry_key']]);
        return [array_values($result), $plans];
    }

    /**
     * Gross Stripe cash position, before fees, and the dispute fees recorded on loss rows. Each payment has its own deduction
     * ceiling. evidence_due: the earliest evidence due date of an open dispute, in epoch seconds, or null.
     */
    public static function invoiceReversalSummary(Invoice $invoice): array
    {
        [$rows, $plans] = self::reversalHistory($invoice);
        $payments = $opened = [];
        foreach ($invoice->transactions()->with('gateway')->where('status', 'succeeded')->where('amount', '>', 0)
            ->where('is_credit_transaction', false)->get() as $payment) {
            if ($payment->gateway?->extension !== 'AeStripe' || !str_starts_with($payment->transaction_id ?? '', 'pi_')) continue;
            $payments[$payment->transaction_id] = ['received_minor' => Money::toMinorUnits($payment->amount, $invoice->currency_code)];
        }
        foreach ($rows as $row) {
            $payment = &$payments[$row['payment_intent_id']];
            $payment['received_minor'] = $row['received_minor']; // Canonical gross receipt, including any fee recovery.
            ['refunded' => $payment['refunded'], 'loss' => $payment['loss']] = $plans[$row['payment_intent_id']];
            if ($row['kind'] === 'refund') {
                if ($row['status'] !== 'credited') $payment['has_refund'] = true;
            } else {
                if ($row['status'] === 'open') {
                    $payment['open'] = ($payment['open'] ?? 0) + $row['amount_minor'];
                    $opened[] = 'stripe:dispute:' . $row['id'];
                }
                if (!in_array($row['status'], ['won', 'cleared'], true)) $payment['has_dispute'] = true;
            }
        }
        unset($payment);
        $totals = ['refunded' => 0, 'open_disputes' => 0, 'lost_disputes' => 0, 'net_received' => 0];
        $overlap = false;
        foreach ($payments as $payment) {
            // The plan deducts confirmed refunds, then lost disputes; open disputes can only take what remains.
            $refunded = $payment['refunded'] ?? 0; $lost = $payment['loss'] ?? 0;
            $open = min($payment['received_minor'] - $refunded - $lost, $payment['open'] ?? 0);
            $totals['refunded'] += $refunded; $totals['lost_disputes'] += $lost; $totals['open_disputes'] += $open;
            $totals['net_received'] += $payment['received_minor'] - $refunded - $lost - $open;
            $overlap = $overlap || !empty($payment['has_refund']) && !empty($payment['has_dispute']);
        }
        $losses = array_merge([], ...array_map(fn ($plan) => array_column($plan['dispute_losses'], 'key'), array_values($plans)));
        $fees = $losses ? $invoice->transactions()->whereIn('transaction_id', $losses)->get()
            ->sum(fn ($loss) => Money::toMinorUnits($loss->fee ?? 0, $invoice->currency_code)) : 0;
        return ['rows' => $rows, 'totals' => array_map(fn ($amount) => Money::fromMinorUnits($amount, $invoice->currency_code), $totals),
            'overlap' => $overlap, 'dispute_fees' => Money::fromMinorUnits($fees, $invoice->currency_code),
            'evidence_due' => Disputes::evidenceDue($invoice, $opened)];
    }

    /** Advisory reversal details from the local ledger, without entering the payment lock. */
    public static function receiptReversalProjection(Invoice $invoice, string $paymentIntentId): array
    {
        $rows = Ledger::receiptRows()->where('intent_id', $paymentIntentId)->get()->map(Ledger::receiptRow(...));
        if ($rows->isEmpty()) return [];
        $receipt = (array) $rows->first();
        abort_unless((int) $receipt['invoice_id'] === (int) $invoice->id && (int) $receipt['user_id'] === (int) $invoice->user_id
            && $receipt['currency'] === strtolower($invoice->currency_code), 409);
        $receipt['allocations'] = $rows->where('kind', 'allocation')->map(fn ($row) => (array) $row)->all();
        $credit = Credit::where('user_id', $invoice->user_id)->where('currency_code', $invoice->currency_code)->first();
        $result = [];
        foreach ($rows->whereIn('kind', ['refund', 'dispute']) as $row) {
            $result[] = self::receiptReversalDetails($invoice->user, $invoice, $receipt, $row, $credit, false) + ['next_step' => $row->reason];
        }
        return $result;
    }

    public static function receiptReversalDetails($user, $invoice, array $receipt, $row, ?Credit $credit, bool $locked = true): array
    {
        [, $kind, $id] = explode(':', $row->allocation_key, 3);
        return ['kind' => $kind, 'id' => $id, 'status' => $row->state,
            'invoice_id' => $invoice->id, 'user_id' => $user->id, 'customer' => $receipt['customer'],
            'payment_intent_id' => $receipt['payment_intent_id'], 'currency' => $receipt['currency'],
            'amount_minor' => (int) $row->amount_minor,
            'credited_minor' => array_sum(array_map(fn ($a) => $a['state'] === 'credited' ? $a['amount_minor'] : 0, $receipt['allocations'])),
            'credit_balance_minor' => $credit ? Money::toMinorUnits($credit->amount, $receipt['currency']) : 0]
            + self::reversalReview($invoice, $row, $receipt, $locked);
    }

    /** Staff words for a failed outside refund on a payment with a voided return: its own amount, nothing derived. */
    public static function failedRefundWords($current, array $receipt, int $amountMinor): array
    {
        $amount = Money::display($amountMinor, $receipt['currency'], $current);
        $steps = ' The customer may not have their money. Check the refund in Stripe first. If it still failed, retry it there or add account credit. Then mark it resolved.';
        return ['Refund of ' . $amount . ' failed after its return was cancelled.' . $steps,
            $amount . ' refund failed on invoice ' . Staff::invoiceLabel($current) . '.' . $steps];
    }

    /** A return voided after an outside refund failed: each such refund now needs review, with one notice. */
    public static function flagFailedRefunds($current, array $receipt): void
    {
        foreach (Ledger::receiptObservations($receipt['payment_intent_id']) as $row) {
            if ($row->kind !== 'refund' || $row->state !== 'failed') continue;
            [$reason, $bellText] = self::failedRefundWords($current, $receipt, (int) $row->amount_minor);
            $review = self::reversalReview($current, $row, $receipt);
            // Staff are told once: an earlier audit of this failed refund under review already carries these steps.
            if (!$review['needs_review'] || Reviews::invoiceAuditExists($current, 'ae_stripe_receipt_reversal',
                ['stripe_id' => $row->refund_id, 'status' => 'failed', 'needs_review' => true])) continue;
            // Only the reason changes: the refund's review evidence stays as recorded.
            Ledger::receiptEntries()->where('payment_intent_id', $row->payment_intent_id)->where('kind', 'refund')
                ->where('allocation_key', $row->allocation_key)->update(['reason' => $reason]);
            $audit = Audit::create(['event' => 'ae_stripe_receipt_reversal', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
                'old_values' => ['status' => 'failed'], 'new_values' => $review + ['kind' => 'refund', 'status' => 'failed',
                    'invoice_id' => $current->id, 'user_id' => $current->user_id, 'customer' => $receipt['customer'],
                    'payment_intent_id' => $row->payment_intent_id, 'amount_minor' => (int) $row->amount_minor, 'stripe_id' => $row->refund_id,
                    'next_step' => $reason, 'notice_identity' => ['kind' => 'ae_stripe_receipt_reversal:failed_review', 'source' => $row->refund_id]]]);
            Outbox::queuePaymentNotices($audit, Staff::staffPaymentNotices('invoice', ['title' => 'Refund failed',
                'url' => Staff::adminInvoiceUrl($current), 'body' => Staff::invoiceNoticeBody('reversal', $bellText, $reason)]));
        }
    }

    /** Read-only staff display; callers authorize the invoice. No provider calls or schema changes. */
    public static function invoiceReversalReviews(Invoice $invoice): array
    {
        if (!$invoice->exists) return [];
        $reviews = [];
        foreach (Ledger::receiptRows()->where('invoice_id', $invoice->id)->where('user_id', $invoice->user_id)
            ->where('currency_code', $invoice->currency_code)->whereIn('kind', ['refund', 'dispute'])->get() as $row) {
            $row = Ledger::receiptRow($row);
            $reviews[substr($row->allocation_key, strlen('stripe:'))] = self::reversalReview($invoice, $row, (array) $row, false);
        }
        return $reviews;
    }

    /** Lost disputes on any of the customer's invoices whose bill is unpaid or, with no bill, unresolved, oldest invoice first. Read-only.
     * @return list<array{amount: string, invoice: string, url: string}> */
    public static function customerLostDisputes(int $userId): array
    {
        $lost = [];
        foreach (Disputes::accountDisputes($userId) as $dispute) {
            if ($dispute['state'] !== 'lost' || !$invoice = Invoice::find($dispute['invoice_id'])) continue;
            // A loss recorded before bills has none to close it, so staff resolve it as before.
            if ($dispute['bill_invoice_id'] === null && !(self::invoiceReversalReviews($invoice)[substr($dispute['dispute'], strlen('stripe:'))]['needs_review'] ?? false)) continue;
            $lost[] = ['amount' => Money::display($dispute['amount_minor'], $invoice->currency_code, $invoice),
                'invoice' => Staff::invoiceLabel($invoice), 'url' => Staff::adminInvoiceUrl($invoice)];
        }
        return $lost;
    }

    public static function resolveReceiptReversal(Invoice $invoice, string $paymentId, string $id, string $kind, string $reviewKey, string $note): void
    {
        $actor = Auth::user();
        abort_unless($actor?->role_id && $actor->hasPermission('admin.invoices.view') && $actor->hasPermission('admin.invoices.update'), 403);
        $note = trim($note);
        abort_unless($note !== '' && strlen($note) <= 1000, 422);
        abort_unless(in_array($kind, ['refund', 'dispute'], true) && preg_match('/^[a-zA-Z0-9_]+$/D', $id), 409);
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($actor, $paymentId, $id, $kind, $reviewKey, $note) {
            $receipt = Ledger::readReceipt($user, $paymentId);
            abort_unless($receipt && $receipt['invoice_id'] === $current->id && $receipt['currency'] === strtolower($current->currency_code), 409);
            $entry = Ledger::receiptEntries()->where('payment_intent_id', $paymentId)->where('kind', $kind)->where('allocation_key', 'stripe:' . $kind . ':' . $id);
            $row = ExtensionLocks::currentRead($entry)->first();
            abort_unless($row, 409);
            $review = self::reversalReview($current, $row, $receipt);
            abort_unless(hash_equals($review['review_key'], $reviewKey), 409);
            if (!$review['needs_review']) return; // Includes a replay of the same resolution.
            Audit::create(['event' => 'ae_stripe_reversal_resolved', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
                'user_type' => $actor->getMorphClass(), 'user_id' => $actor->id, 'old_values' => [],
                'new_values' => ['stripe_id' => $id, 'kind' => $kind, 'payment_intent_id' => $paymentId,
                    'review_key' => $reviewKey, 'note' => $note]]);
        });
    }

    private static function reversalReview(Invoice $invoice, object $row, array $receipt, bool $locked = true): array
    {
        $query = Ledger::receiptEntries()->where('payment_intent_id', $row->payment_intent_id);
        $rows = [];
        foreach (($locked ? ExtensionLocks::currentRead($query) : $query)->get() as $sibling) {
            $rows[$sibling->allocation_key] = $sibling;
        }
        $stored = $rows[$row->allocation_key]->state ?? null;
        $rows[$row->allocation_key] = $row; // Also supports a canonical event before its observation is written.
        ksort($rows);
        $safe = str_starts_with($row->allocation_key, 'stripe:refund:') && $row->state === 'refunded';
        $evidence = []; $refunds = []; $void = $own = false;
        foreach ($rows as $key => $sibling) {
            $evidence[$key] = array_intersect_key((array) $sibling, array_flip([
                'kind', 'amount_minor', 'state', 'cash_status', 'refund_id', 'credit_id', 'updated_at',
            ]));
            $evidence[$key]['cash_status'] = $sibling->cash_status ?? null;
            // Allocation retry/notification touches are not new financial evidence.
            if (!Ledger::isReceiptObservation($key)) unset($evidence[$key]['updated_at']);
            ksort($evidence[$key]);
            if (str_starts_with($key, 'stripe:dispute:')) {
                if (!in_array($sibling->state, ['won', 'cleared'], true)) $safe = false;
            } elseif (Ledger::isReceiptObservation($key)) {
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
        $payments = $invoice->transactions();
        $creditEvidence = [];
        foreach (($locked ? PaymentLock::lockedTransactions($payments) : $payments->get()) as $payment) {
            if ($payment->is_credit_transaction ?? false) {
                $safe = false;
                $creditEvidence[$payment->transaction_id ?? $payment->id] = [$payment->amount, $payment->status];
            }
        }
        ksort($creditEvidence);
        // A failed outside refund on a payment with a voided return may have left the customer unpaid.
        // Its review covers only that refund, so later payment evidence never reopens a resolved review.
        $failedReview = $row->state === 'failed' && str_starts_with($row->allocation_key, 'stripe:refund:') && $void && !$own;
        $scope = $failedReview ? [$evidence[$row->allocation_key]] : [$evidence, $creditEvidence];
        $reviewKey = hash('sha256', json_encode([$row->payment_intent_id, $row->allocation_key, $receipt['customer'], $receipt['currency'], (int) $receipt['received_minor'], ...$scope], JSON_THROW_ON_ERROR));
        // A loss closes through its bill, written once it is recorded, so it is never a review of its own. One recorded
        // before bills has none, and staff resolve it as before.
        $billed = $row->state === 'lost' && ($stored !== 'lost' || $invoice->properties()->where('key', Disputes::BILL . ':' . $row->allocation_key)->exists());
        $cleared = in_array($row->state, ['won', 'cleared'], true) || $billed || $safe || $row->state === 'failed' && !$failedReview;
        $resolution = null;
        if (!$cleared && ($locked || Schema::hasTable('audits'))) {
            $query = Audit::where('auditable_type', $invoice->getMorphClass())->where('auditable_id', $invoice->id)
                ->where('event', 'ae_stripe_reversal_resolved')->where('new_values->review_key', $reviewKey);
            // Locked callers hold the owner lock that every resolution writer holds (see invoiceAuditExists).
            $resolution = $query->first();
        }
        return ['needs_review' => !$cleared && !$resolution, 'review_key' => $reviewKey,
            'review_status' => $cleared ? 'cleared' : ($resolution ? 'resolved' : 'needs_review')];
    }
}
