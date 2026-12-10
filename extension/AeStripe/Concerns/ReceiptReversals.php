<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use App\Models\{Audit, Credit, Invoice, InvoiceTransaction};
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{DisputeRead, IntentRead, RefundRead, Money};
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;

trait ReceiptReversals
{
    /** Display-only history for an already authorized invoice. No provider calls, migrations or locks. */
    public function invoiceReversalHistory(Invoice $invoice): array
    {
        return $this->reversalHistory($invoice)[0];
    }

    /** History rows and each payment's posting plan, read from the same ledger rows. */
    private function reversalHistory(Invoice $invoice): array
    {
        if (!$invoice->exists) return [[], []];
        $entries = $groups = $plans = $result = [];
        foreach ($this->receiptRows()->where('invoice_id', $invoice->id)->where('user_id', $invoice->user_id)
            ->where('currency_code', $invoice->currency_code)->orderBy('updated_at')->get() as $row) {
            $entries[] = $row = $this->receiptRow($row);
            $groups[$row->payment_intent_id][] = $row;
        }
        foreach ($groups as $id => $rows) $plans[$id] = $this->receiptPostingPlan($id, (int) $rows[0]->received_minor, $rows);
        foreach ($entries as $row) {
            $observation = $row->kind !== 'allocation';
            $kind = $observation ? $row->kind : 'refund';
            $id = $kind === 'dispute' ? substr($row->allocation_key, strlen('stripe:dispute:')) : $row->refund_id;
            if (!$id && $row->state !== 'credited') continue;
            $key = $id ? $kind . ':' . $id : 'credit:' . $this->returnKey($row->payment_intent_id, $row->allocation_key, (int) $row->amount_minor);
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

    /** Gross Stripe cash position, before fees. Each payment has its own deduction ceiling. */
    public function invoiceReversalSummary(Invoice $invoice): array
    {
        [$rows, $plans] = $this->reversalHistory($invoice);
        $payments = [];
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
                if ($row['status'] === 'open') $payment['open'] = ($payment['open'] ?? 0) + $row['amount_minor'];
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
        return ['rows' => $rows, 'totals' => array_map(fn ($amount) => Money::fromMinorUnits($amount, $invoice->currency_code), $totals),
            'overlap' => $overlap];
    }

    private function providerCreatedAt(object $object): ?int
    {
        return is_int($object->created ?? null) && $object->created > 0 ? $object->created : null;
    }

    // Reserved ledger keys distinguish observations from money-return allocations.
    private function isReceiptObservation(string $key): bool
    {
        return str_starts_with($key, 'stripe:');
    }

    /** Recorded refund and dispute observations of one receipt, current under the payment lock. */
    private function receiptObservations(string $paymentIntentId)
    {
        return ExtensionLocks::currentRead($this->receiptEntries()->where('payment_intent_id', $paymentIntentId)->whereIn('kind', ['refund', 'dispute']))->get();
    }

    /** Advisory reversal details from the local ledger, without entering the payment lock. */
    public function receiptReversalProjection(Invoice $invoice, string $paymentIntentId): array
    {
        $rows = $this->receiptRows()->where('intent_id', $paymentIntentId)->get()->map($this->receiptRow(...));
        if ($rows->isEmpty()) return [];
        $receipt = (array) $rows->first();
        abort_unless((int) $receipt['invoice_id'] === (int) $invoice->id && (int) $receipt['user_id'] === (int) $invoice->user_id
            && $receipt['currency'] === strtolower($invoice->currency_code), 409);
        $receipt['allocations'] = $rows->where('kind', 'allocation')->map(fn ($row) => (array) $row)->all();
        $credit = Credit::where('user_id', $invoice->user_id)->where('currency_code', $invoice->currency_code)->first();
        $result = [];
        foreach ($rows->whereIn('kind', ['refund', 'dispute']) as $row) {
            $result[] = $this->receiptReversalDetails($invoice->user, $invoice, $receipt, $row, $credit, false) + ['next_step' => $row->reason];
        }
        return $result;
    }

    private function receiptReversalDetails($user, $invoice, array $receipt, $row, ?Credit $credit, bool $locked = true): array
    {
        [, $kind, $id] = explode(':', $row->allocation_key, 3);
        return ['kind' => $kind, 'id' => $id, 'status' => $row->state,
            'invoice_id' => $invoice->id, 'user_id' => $user->id, 'customer' => $receipt['customer'],
            'payment_intent_id' => $receipt['payment_intent_id'], 'currency' => $receipt['currency'],
            'amount_minor' => (int) $row->amount_minor,
            'credited_minor' => array_sum(array_map(fn ($a) => $a['state'] === 'credited' ? $a['amount_minor'] : 0, $receipt['allocations'])),
            'credit_balance_minor' => $credit ? Money::toMinorUnits($credit->amount, $receipt['currency']) : 0]
            + $this->reversalReview($invoice, $row, $receipt, $locked);
    }

    private function recordReceiptReversalEvent($object, string $kind): void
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
        $row = $this->receiptHeaders()->where('intent_id', $paymentId)->first();
        if (!$payment && !$row) {
            // Reuse the gateway's checkout/subscription ownership checks. A reversal can
            // arrive before settlement; retry it rather than discarding owned money.
            if ($this->feeSettlementExpected((object) ['payment_intent' => $paymentId], $paymentId)) abort(409);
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
            $receipt = $this->readReceipt($user, $paymentId) ?? $this->refuseMissingReceipt();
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
                $this->settleReleasedFundingAfterCommit($current);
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
        $entry = $this->receiptEntries()->where('payment_intent_id', $paymentId)->where('kind', $kind)->where('allocation_key', $key);
        $previous = ExtensionLocks::currentRead($entry)->first();
        $created = !empty($previous->provider_created_at) ? (int) $previous->provider_created_at : $this->providerCreatedAt($latest);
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
        $details = $this->receiptReversalDetails($user, $current, $receipt, (object) ($values + ['credit_id' => null]), $credit);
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
        if ($failedReview) [$auditStep, $bellText] = $this->failedRefundWords($user, $current, $receipt, $id, $latest->amount);
        $values['reason'] = $auditStep;
        $this->receiptEntries()->upsert($values, ['payment_intent_id', 'kind', 'allocation_key']);
        $this->projectReceipt($current, $receipt);
        // The failure of the refund a return matched, or another refund beside a completed return, withdraws that completion.
        foreach ($receipt['allocations'] as $return => $a) if ($kind === 'refund' && ($a['refund_id'] === $id ? $state === 'failed' : $a['state'] === 'refunded')) {
            $this->holdReceiptReturn($user, $current, $receipt, $return, $this->heldReturnReason($receipt, $this->receiptObservations($paymentId), []));
        }
        $audit = Audit::create(['event' => 'ae_stripe_receipt_reversal', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
            'old_values' => $previous ? ['status' => $previous->state] : [],
            'new_values' => array_diff_key($details, ['id' => true]) + ['stripe_id' => $id, 'next_step' => $auditStep]]);
        Outbox::queuePaymentNotices($audit, Staff::staffPaymentNotices('invoice', [
            'title' => $failedReview ? 'Failed Stripe refund needs review' : ($details['needs_review'] ? 'Stripe reversal needs review' : 'Stripe reversal cleared'),
            'url' => Staff::adminInvoiceUrl($current), 'body' => Staff::invoiceNoticeBody('reversal', $bellText, $auditStep)]));
        return $previous !== null && in_array($state, ['won', 'cleared', 'failed'], true);
    }

    /** Staff words for a failed outside refund on a payment with a voided return: its own amount, nothing derived. */
    private function failedRefundWords($user, $current, array $receipt, string $refundId, int $amountMinor): array
    {
        $amount = Money::fromMinorUnits($amountMinor, $receipt['currency']);
        $steps = ' A payment return on this invoice was cancelled, so the customer may not have been paid back.'
            . ' Check this refund in Stripe, then retry the refund or add account credit, and resolve this review on the invoice with a note. Nothing is returned automatically.';
        return ['Invoice ' . $current->id . ', customer ' . $user->id . ' (' . $receipt['customer'] . '), payment ' . $receipt['payment_intent_id']
            . ': refund ' . $refundId . ' failed, ' . $amount . ' ' . strtoupper($receipt['currency']) . '.' . $steps,
            $current->formattedTotal->format($amount) . ' refund failed on invoice ' . Staff::invoiceLabel($current) . '.' . $steps];
    }

    /** A return voided after an outside refund failed: each such refund now needs review, with one notice. */
    private function flagFailedRefunds($user, $current, array $receipt): void
    {
        foreach ($this->receiptObservations($receipt['payment_intent_id']) as $row) {
            if ($row->kind !== 'refund' || $row->state !== 'failed') continue;
            [$reason, $bellText] = $this->failedRefundWords($user, $current, $receipt, $row->refund_id, (int) $row->amount_minor);
            $review = $this->reversalReview($current, $row, $receipt);
            // Staff are told once: an earlier audit of this failed refund under review already carries these steps.
            if (!$review['needs_review'] || $this->invoiceAuditExists($current, 'ae_stripe_receipt_reversal',
                ['stripe_id' => $row->refund_id, 'status' => 'failed', 'needs_review' => true])) continue;
            // Only the reason changes: the refund's review evidence stays as recorded.
            $this->receiptEntries()->where('payment_intent_id', $row->payment_intent_id)->where('kind', 'refund')
                ->where('allocation_key', $row->allocation_key)->update(['reason' => $reason]);
            $audit = Audit::create(['event' => 'ae_stripe_receipt_reversal', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
                'old_values' => ['status' => 'failed'], 'new_values' => $review + ['kind' => 'refund', 'status' => 'failed',
                    'payment_intent_id' => $row->payment_intent_id, 'amount_minor' => (int) $row->amount_minor, 'stripe_id' => $row->refund_id,
                    'next_step' => $reason, 'notice_identity' => ['kind' => 'ae_stripe_receipt_reversal:failed_review', 'source' => $row->refund_id]]]);
            Outbox::queuePaymentNotices($audit, Staff::staffPaymentNotices('invoice', ['title' => 'Failed Stripe refund needs review',
                'url' => Staff::adminInvoiceUrl($current), 'body' => Staff::invoiceNoticeBody('reversal', $bellText, $reason)]));
        }
    }
}
