<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use App\Models\{Audit, Invoice};
use Illuminate\Support\Facades\{Auth, Schema};
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Money;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;

/** Review decisions only. Canonical reversals and money-return guards are never changed here. */
trait ReversalReview
{
    /** Read-only staff display; callers authorize the invoice. No provider calls or schema changes. */
    public function invoiceReversalReviews(Invoice $invoice): array
    {
        if (!$invoice->exists) return [];
        $reviews = [];
        foreach (Ledger::receiptRows()->where('invoice_id', $invoice->id)->where('user_id', $invoice->user_id)
            ->where('currency_code', $invoice->currency_code)->whereIn('kind', ['refund', 'dispute'])->get() as $row) {
            $row = Ledger::receiptRow($row);
            $reviews[substr($row->allocation_key, strlen('stripe:'))] = $this->reversalReview($invoice, $row, (array) $row, false);
        }
        return $reviews;
    }

    /** Lost disputes on any of the customer's invoices that staff have not resolved, oldest invoice first. Read-only.
     * @return list<array{amount: string, invoice: string, url: string}> */
    public function customerLostDisputes(int $userId): array
    {
        $lost = [];
        foreach (Ledger::receiptRows()->where('user_id', $userId)->where('kind', 'dispute')->where('state', 'lost')->orderBy('invoice_id')->orderBy('allocation_key')->get()->groupBy('invoice_id') as $invoiceId => $rows) {
            if (!$invoice = Invoice::find($invoiceId)) continue;
            $reviews = $this->invoiceReversalReviews($invoice);
            foreach ($rows as $row) if ($reviews[substr($row->allocation_key, strlen('stripe:'))]['needs_review'] ?? false) $lost[] = [
                'amount' => $invoice->formattedTotal->format(Money::fromMinorUnits((int) $row->amount_minor, Ledger::receiptRow($row)->currency)),
                'invoice' => Staff::invoiceLabel($invoice), 'url' => Staff::adminInvoiceUrl($invoice)];
        }
        return $lost;
    }

    public function resolveReceiptReversal(Invoice $invoice, string $paymentId, string $id, string $kind, string $reviewKey, string $note): void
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
            $review = $this->reversalReview($current, $row, $receipt);
            abort_unless(hash_equals($review['review_key'], $reviewKey), 409);
            if (!$review['needs_review']) return; // Includes a replay of the same resolution.
            Audit::create(['event' => 'ae_stripe_reversal_resolved', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
                'user_type' => $actor->getMorphClass(), 'user_id' => $actor->id, 'old_values' => [],
                'new_values' => ['stripe_id' => $id, 'kind' => $kind, 'payment_intent_id' => $paymentId,
                    'review_key' => $reviewKey, 'note' => $note]]);
        });
    }

    private function reversalReview(Invoice $invoice, object $row, array $receipt, bool $locked = true): array
    {
        $query = Ledger::receiptEntries()->where('payment_intent_id', $row->payment_intent_id);
        $rows = [];
        foreach (($locked ? ExtensionLocks::currentRead($query) : $query)->get() as $sibling) {
            $rows[$sibling->allocation_key] = $sibling;
        }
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
        $cleared = in_array($row->state, ['won', 'cleared'], true) || $safe || $row->state === 'failed' && !$failedReview;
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
