<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{IntentRead, RefundRead, Money, DisputeRead, Client, ErrorRead, Settings};
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Settlement, Fees};
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;

use App\Models\{Audit, Credit, Extension, Gateway, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\{DB, Log};

/** Records the refunds and disputes Stripe reports on a receipt; a refund that withdraws a return's completion holds it in `Returns`. */
final class Observations
{
    private const DISPUTES_CHECKED = 'ae_stripe_disputes_checked';
    private const UNMATCHED = 'Stripe reported a %s on invoice %s for a payment the bundled Stripe gateway took before the move. '
        . 'Its customer, currency or amount does not match the invoice, or a refund is already recorded on it, so nothing was recorded. '
        . 'Open the payment in Stripe. %s';
    private const UNMATCHED_STEP = [
        EntryKind::Refund->value => 'Record the refund on the invoice only if Stripe shows it completed and the invoice does not have it yet.',
        EntryKind::Dispute->value => 'Answer the dispute in Stripe before its evidence deadline.',
        DisputeRead::Lost->value => 'Match the payment to this invoice. Check how much the bank took and any earlier refunds before adjusting the invoice.',
    ];

    public function __construct(private Client $client, private Fees $fees, private Returns $returns, private Settings $settings) {}

    /** After verification or Move. A failed page leaves Save or Retry switch free to run the same check again. */
    public function checkOpenDisputes(Extension $gateway): bool
    {
        try {
            $state = $this->settings->savedContinuityState($gateway);
            $account = $state['mode'] . ':' . $state['account'];
            if ($gateway->settings()->where('key', self::DISPUTES_CHECKED)->first()?->value === $account) return true;

            // Stripe has no status filter. Expand through the charge for cases naming only a charge, too.
            foreach ($this->client->listed('/disputes', ['expand' => ['data.charge.payment_intent']]) as $dispute) {
                abort_unless(is_string($dispute->status ?? null), 409);
                if (DisputeRead::pending($dispute)) $this->observeReversal($dispute, EntryKind::Dispute, listed: true);
            }
            $gateway->settings()->updateOrCreate(['key' => self::DISPUTES_CHECKED], ['value' => $account, 'encrypted' => true]);
            return true;
        } catch (\Throwable $e) {
            ErrorRead::report($e, 'open dispute check');
            return false;
        }
    }

    public function recordReceiptReversalEvent($object, EntryKind $kind): void
    {
        $this->observeReversal($object, $kind, listed: false);
    }

    /** A signed event locates the current objects. The expanded list already supplies both. */
    private function observeReversal(object $object, EntryKind $kind, bool $listed): void
    {
        $id = $object->id ?? '';
        abort_unless(is_string($id) && preg_match('/^[a-zA-Z0-9_]+$/D', $id), 409);
        if ($listed) {
            $charge = $object->charge ?? null;
            $intent = $charge->payment_intent ?? null;
            $paymentId = $intent->id ?? null;
            abort_unless(is_string($charge->id ?? null) && ($intent === null || is_string($paymentId))
                && (!isset($object->payment_intent) || $object->payment_intent === $paymentId), 409);
            $chargeId = $charge->id;
        } else {
            $paymentId = $this->paymentIntentOf($object);
            $chargeId = $object->charge ?? null;
        }
        if (!$owned = $this->ownedPayment($paymentId, waitForSettlement: !$listed)) {
            if ($kind === EntryKind::Dispute) $this->noticeOtherDispute($id, array_filter([$paymentId, $chargeId]), $listed ? $object : null);
            return;
        }
        [$invoice, , $bundled] = $owned;
        if ($listed) {
            $latest = $object;
            $latestPayment = $paymentId;
        } else {
            $intent = $this->client->request('get', '/payment_intents/' . $paymentId);
            $latest = $this->client->request('get', ($kind === EntryKind::Refund ? '/refunds/' : '/disputes/') . $id);
            abort_unless(($latest->id ?? null) === $id, 409);
            $latestPayment = $this->paymentIntentOf($latest);
        }
        PaymentLock::withPaymentLock($invoice, function ($user, $current, ?Credit $credit) use ($kind, $paymentId, $intent, $latest, $latestPayment, $bundled) {
            if ($bundled && !$this->claimBundled($user, $current, $paymentId, $intent, $kind, $latest)) return;
            $receipt = Ledger::readReceipt($user, $paymentId) ?? Ledger::refuseMissingReceipt();
            $payment = PaymentLock::lockedTransactions(InvoiceTransaction::where('transaction_id', $paymentId), 'succeeded')[0] ?? null;
            if ($payment) abort_unless($payment->invoice->id === $current->id && ($payment->gateway->extension ?? null) === 'AeStripe', 409);
            abort_unless(($intent->id ?? null) === $paymentId && IntentRead::classify($intent) === IntentRead::Succeeded
                && !empty($intent->customer) && strtolower($intent->currency ?? '') === strtolower($current->currency_code)
                && is_int($intent->amount_received ?? null) && $intent->amount_received > 0, 409);
            abort_unless($receipt['invoice_id'] === $current->id && $receipt['customer'] === $intent->customer
                && $receipt['received_minor'] === $intent->amount_received && $receipt['currency'] === strtolower($intent->currency)
                && $payment && Money::toMinorUnits($payment->amount, $receipt['currency']) === $receipt['received_minor'], 409);
            if (self::recordReceiptReversal($this->returns, $user, $current, $credit, $receipt, $latest, $kind, $latestPayment, $this->settings->disputeFee())) {
                Settlement::release($current);
            }
        }, withCredit: true);
    }

    /** A shared Stripe account can take payments elsewhere. Tell staff without claiming the payment. */
    private function noticeOtherDispute(string $id, array $refs, ?object $dispute = null): void
    {
        // A bundled payment is already known even while the move prevents us from claiming it.
        if (InvoiceTransaction::whereIn('transaction_id', $refs)->whereNotNull('gateway_id')->exists()) return;
        $dispute ??= $this->client->request('get', '/disputes/' . $id, ['expand' => ['charge']]);
        abort_unless(($dispute->id ?? null) === $id, 409);
        $state = DisputeRead::classify($dispute);
        if (in_array($state->value, Disputes::CLOSED_WITHOUT_LOSS, true)) return;

        $identity = ['kind' => 'ae_stripe_other_dispute:' . $state->value, 'source' => $id];
        if (Outbox::queued($identity)) return;
        $invoice = is_object($dispute->charge ?? null) ? self::importedInvoice($dispute->charge) : null;
        $title = self::disputeTitle($state->value, $dispute);
        $amount = Money::display($dispute->amount, $dispute->currency, $invoice);
        // Without a receipt, staff have no live evidence deadline on the invoice.
        $due = DisputeRead::due($dispute);
        $body = self::disputeBody($state->value, $amount, $invoice ? Staff::invoiceLabel($invoice) : null,
            $due ? ' by ' . gmdate('M j, Y, H:i', $due) . ' UTC.' : null);
        $url = Staff::disputeUrl($dispute);
        $notices = Staff::staffPaymentNotices('invoice', compact('title', 'body', 'url'));
        DB::transaction(fn () => Outbox::queuePaymentNotices($identity, $notices));
    }

    /** A partial dispute still identifies the original payment by the full charge. A match only names the invoice. */
    private static function importedInvoice(object $charge): ?Invoice
    {
        $refs = array_filter([$charge->id, $charge->payment_intent->id ?? $charge->payment_intent ?? null]);
        $payments = InvoiceTransaction::whereNull('gateway_id')->where('status', 'succeeded')->where('is_credit_transaction', false)
            ->whereIn('transaction_id', $refs)->with('invoice')->get();
        $matches = $payments->filter(fn ($payment) => in_array($payment->transaction_id, $refs, true)
            && strtolower($payment->invoice->currency_code) === strtolower($charge->currency)
            && Money::toMinorUnits($payment->amount, $charge->currency) === ($charge->amount_captured ?? $charge->amount));
        return $matches->count() === 1 ? $matches->first()->invoice : null;
    }

    /** Tells staff once that the card issuer reported a payment as likely fraud. They refund it or keep it; nothing else changes. */
    public function noticeFraudWarning(object $warning): void
    {
        if (($warning->actionable ?? null) !== true) return;
        if (!$owned = $this->ownedPayment($this->paymentIntentOf($warning))) return;
        [$invoice, $payment] = $owned;
        abort_unless($payment && is_string($warning->id ?? null), 409);
        // The whole payment, even after a partial refund: a bank can still dispute the full amount.
        $amount = Money::display(Money::toMinorUnits($payment->amount, $invoice->currency_code), $invoice->currency_code, $invoice);
        Outbox::queuePaymentNotices(['kind' => 'ae_stripe_fraud_warning', 'source' => $warning->id], Staff::staffPaymentNotices('invoice', [
            'title' => 'Early fraud warning', 'url' => Staff::adminInvoiceUrl($invoice),
            'body' => 'The bank flagged the ' . $amount . ' payment on ' . Staff::invoiceLabel($invoice) . '. Review it, then refund or keep it.',
        ]));
    }

    /** The PaymentIntent a Stripe refund, dispute or fraud warning is about. Some name only its charge. */
    private function paymentIntentOf(object $object): ?string
    {
        $paymentId = $object->payment_intent ?? null;
        if ($paymentId || !is_string($object->charge ?? null)) return $paymentId;
        $charge = $this->client->request('get', '/charges/' . $object->charge);
        abort_unless(($charge->id ?? null) === $object->charge, 409);
        return $charge->payment_intent ?? null;
    }

    /**
     * Our payment behind a Stripe refund, dispute or fraud warning, or null when it is not ours.
     * @return ?array{Invoice, ?InvoiceTransaction, bool} Invoice, native payment, taken by the bundled gateway before the move
     */
    private function ownedPayment(?string $paymentId, bool $waitForSettlement = true): ?array
    {
        if (!$paymentId) return null; // Not a PaymentIntent receipt.
        abort_unless(preg_match('/^pi_[a-zA-Z0-9]+$/D', $paymentId), 409);
        $payment = InvoiceTransaction::where('transaction_id', $paymentId)->first();
        // A payment the bundled gateway took before the move is claimed under the payment lock; another gateway's is not ours.
        $bundled = $payment && ($payment->gateway->extension ?? null) !== 'AeStripe';
        if ($bundled && !(BundledGateway::takesPayments() && Gateway::withTrashed()->whereKey($payment->gateway_id)->value('extension') === 'Stripe')) return null;
        $row = Ledger::receiptHeaders()->where('intent_id', $paymentId)->first();
        if (!$payment && !$row) {
            // A webhook can arrive before settlement and Stripe will retry it. The one-time list reports
            // every unknown payment to staff without making a separate request to look up the intent.
            if ($waitForSettlement && $this->fees->feeSettlementExpected($paymentId)) abort(409);
            return null;
        }
        return [$payment?->invoice ?? Invoice::findOrFail($row->invoice_id), $payment, $bundled];
    }

    /**
     * Claims a payment the bundled gateway took before the move, or tells staff once per refund or dispute that nothing
     * was recorded, and once more when Stripe's copy of that dispute reads lost.
     */
    private function claimBundled($user, Invoice $invoice, string $paymentId, object $intent, EntryKind $kind, object $latest): bool
    {
        $payments = PaymentLock::lockedTransactions(InvoiceTransaction::where('transaction_id', $paymentId), 'succeeded');
        $payment = count($payments) === 1 ? $payments[0] : null;
        // Another event for the same payment may have claimed it since the unlocked read.
        if ($payment && (($payment->gateway->extension ?? null) === 'AeStripe'
            || Settlement::claimBundledReceipt($user, $invoice, $payment, $intent))) return true;
        Log::warning('AeStripe pre-move reversal not matched', ['invoice_id' => $invoice->id]);
        $lost = $kind === EntryKind::Dispute && DisputeRead::classify($latest) === DisputeRead::Lost;
        $what = $lost ? 'lost dispute' : $kind->value;
        Outbox::queuePaymentNotices(['kind' => 'ae_stripe_premove_reversal' . ($lost ? ':lost' : ''), 'source' => $latest->id],
            Staff::staffPaymentNotices('invoice', [
                'title' => 'Stripe ' . $what . ' not recorded', 'url' => Staff::adminInvoiceUrl($invoice),
                'body' => sprintf(self::UNMATCHED, $what, Staff::invoiceLabel($invoice), self::UNMATCHED_STEP[$lost ? DisputeRead::Lost->value : $kind->value]),
            ]));
        return false;
    }

    /** Webhooks and complete refund lists record the same observation under the payment lock; a terminal outcome never reverts. */
    public static function recordReceiptReversal(Returns $returns, $user, $current, ?Credit $credit, array $receipt, object $latest, EntryKind $kind, $latestPayment, ?float $disputeFee = null): bool
    {
        $id = $latest->id ?? ''; $paymentId = $receipt['payment_intent_id'];
        abort_unless(is_string($id) && preg_match('/^[a-zA-Z0-9_]+$/D', $id) && $latestPayment === $paymentId
            && strtolower($latest->currency ?? '') === $receipt['currency'] && is_int($latest->amount ?? null)
            && $latest->amount > 0 && ($kind === EntryKind::Dispute || $latest->amount <= $receipt['received_minor']), 409);
        [$state, $minor] = self::reversalOutcome($current, $receipt, $latest, $kind);
        $key = 'stripe:' . $kind->value . ':' . $id;
        $entry = Ledger::receiptEntry($paymentId, $kind, $key);
        $previous = ExtensionLocks::currentRead($entry)->first();
        $billId = $state === 'won' ? (int) ($previous->bill_invoice_id ?? 0) : 0;
        $created = !empty($previous->provider_created_at) ? (int) $previous->provider_created_at : Ledger::providerCreatedAt($latest);
        $returned = self::reversalMove($previous, $entry, $current, $latest, $kind, $state, $minor, $created, $billId, $key);
        if ($returned === false) return false;
        $values = ['payment_intent_id' => $paymentId, 'allocation_key' => $key, 'kind' => $kind->value,
            'amount_minor' => $minor, 'state' => $state, 'updated_at' => time(),
            'provider_created_at' => $created, 'refund_id' => $kind === EntryKind::Refund ? $id : null, 'dispute_id' => $kind === EntryKind::Dispute ? $id : null];
        [$bill, $plan] = [[], null];
        if ($billId) {
            $values['bill_invoice_id'] = $billId;
            $values['notice_key'] = hash('sha256', 'won_bill:' . $billId);
            [$bill, $plan] = self::reconcileWonBill($user, $current, $credit, $receipt, $entry, $state, $key, $billId);
        }
        $details = Reversals::receiptReversalDetails($user, $current, $receipt, (object) ($values + ['credit_id' => null]), $credit);
        $label = Staff::invoiceLabel($current);
        [$event, $auditStep, $bellText, $failedReview] = self::reversalWords($current, $receipt, $latest, $kind, $state, $minor, $details, $label, $billId, $bill, $returned, $previous);
        $values['reason'] = $auditStep;
        Ledger::receiptEntries()->upsert($values, ['payment_intent_id', 'kind', 'allocation_key']);
        $plan ??= Settlement::project($current, $receipt, $key);
        $facts = $kind === EntryKind::Dispute ? Disputes::recorded($user, $current, $latest, $key, $previous?->state, $state, $plan['dispute_losses'][$key], $disputeFee) : Disputes::settle((int) $user->id);
        // The original invoice can carry its own loss; only another invoice bills it again.
        if ($event === 'Dispute lost' && ($facts['bill'] ?? $label) !== $label) $bellText .= ' Billed again on ' . $facts['bill'] . '.';
        if (isset($facts['kept_because'])) $bellText .= ' Still suspended: ' . $facts['kept_suspended'] . '. The payment was returned in full.';
        if ($kind === EntryKind::Refund && $state === 'refunded') ReturnNotices::queueOutsideRefundMail($user, $current, $receipt, $id, $minor);
        // The failure of the refund a return matched, or another refund beside a completed return, withdraws that completion.
        foreach ($receipt['allocations'] as $return => $a) if ($kind === EntryKind::Refund && ($a['refund_id'] === $id ? $state === 'failed' : $a['state'] === 'refunded')) {
            $returns->holdReceiptReturn($user, $current, $receipt, $return, ReturnNotices::heldReturnReason($receipt, Ledger::receiptObservations($paymentId), []));
        }
        Audit::create(['event' => 'ae_stripe_receipt_reversal', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
            'old_values' => $previous ? ['status' => $previous->state, 'amount_minor' => (int) $previous->amount_minor] : [],
            'new_values' => array_diff_key($details, ['id' => true]) + ['stripe_id' => $id, 'next_step' => $auditStep] + $bill + $facts]);
        $notice = $billId ? 'won_bill' : ($failedReview ? 'failed_review' : ($returned ? 'returned' : $state));
        $identity = ['kind' => 'ae_stripe_receipt_reversal:' . $notice, 'source' => $id . ($returned ? ':' . $minor : '')];
        Outbox::queuePaymentNotices($identity, Staff::staffPaymentNotices('invoice', [
            'title' => match (true) {
                $failedReview => Reversals::REFUND_FAILED,
                $kind === EntryKind::Refund && $details['needs_review'] => 'Refund needs review',
                // The audit keeps "Dispute lost". Stripe can also keep nothing of a lost dispute.
                $event === 'Dispute lost' && $minor > 0 => 'Bank reversed payment',
                default => $event,
            },
            'url' => Staff::adminInvoiceUrl($current), 'body' => Staff::invoiceNoticeBody('reversal', $bellText, $auditStep)]));
        // The same state gets this far only with a lower or corrected amount, which can free reserved money.
        return $previous !== null && ($previous->state === $state || $state === 'failed' || in_array($state, Disputes::CLOSED_WITHOUT_LOSS, true));
    }

    /** What Stripe's object says now: the state to store and the amount it counts. */
    private static function reversalOutcome($current, array $receipt, object $latest, EntryKind $kind): array
    {
        $read = RefundRead::classify($latest);
        $state = match (true) {
            $kind === EntryKind::Dispute => DisputeRead::classify($latest)->value,
            $read === RefundRead::Succeeded => 'refunded', $read->failed() => 'failed', default => 'open',
        };
        // A lost dispute counts what Stripe kept, which can differ from the amount the bank disputed.
        $minor = $state === 'lost' ? DisputeRead::kept($latest, $receipt['currency']) : $latest->amount;
        if ($minor === null) {
            Log::warning('AeStripe lost dispute has no usable balance entry; Stripe will retry', ['invoice_id' => $current->id]);
            abort(409);
        }
        return [$state, $minor];
    }

    /** False when the stored outcome stays as it is (it may still gain facts), otherwise what Stripe gave back since an earlier loss. */
    private static function reversalMove(?object $previous, $entry, $current, object $latest, EntryKind $kind, string $state, int $minor, $created, int $billId, string $key): int|false
    {
        $returned = 0;
        if ($previous) {
            abort_unless($kind === EntryKind::Dispute || (int) $previous->amount_minor === $minor, 409);
            if (empty($previous->provider_created_at) && $created) $entry->update(['provider_created_at' => $created]);
            if ($kind === EntryKind::Dispute && $previous->state === 'open' && $state === 'inquiry') return false;
            // A delayed read of the loss must not undo the bank's subsequent win.
            if ($previous->state === 'won' && $state === 'lost') return false;
            if ($kind === EntryKind::Dispute && in_array($previous->state, Disputes::CLOSED, true) && in_array($state, Disputes::UNDECIDED, true)) return false;
            // A succeeded refund can later fail; neither outcome can become pending again.
            if ($kind === EntryKind::Refund && ($previous->state === 'failed'
                || $previous->state === 'refunded' && $state === 'open')) return false;
            // After a loss Stripe only gives money back, so a larger amount is an older read.
            if ($previous->state === 'lost' && $state === 'lost') $returned = max(0, (int) $previous->amount_minor - $minor);
            // Older wins kept the bill link but never reconciled the bill. Repair one on its next verified delivery.
            if ($previous->state === $state && ($state === 'lost' ? !$returned : (int) $previous->amount_minor === $minor) && (!$billId || $previous->notice_key)) {
                if ($kind === EntryKind::Dispute) Disputes::storeFacts($current, $latest, $key, $state);
                return false;
            }
        }
        return $returned;
    }

    /** A won dispute whose loss was billed: the original invoice reverses its own loss, another bill is retired. [bill facts, plan] */
    private static function reconcileWonBill($user, $current, ?Credit $credit, array $receipt, $entry, string $state, string $key, int $billId): array
    {
        if ($billId === (int) $current->id) {
            // The original invoice can still have a balance. Reverse its loss before measuring any surplus.
            $entry->update(['state' => $state]);
            return [[], Settlement::project($current, $receipt, $key)];
        }
        return [Disputes::retireBill($user, $billId, $receipt, $credit), null];
    }

    private static function disputeTitle(string $state, object $dispute): string
    {
        return match ($state) {
            'cleared' => ($dispute->status ?? null) === 'prevented' ? 'Dispute prevented' : 'Bank inquiry closed',
            'won' => 'Dispute won', 'lost' => 'Dispute lost', 'inquiry' => 'Bank inquiry', default => 'Payment disputed',
        };
    }

    private static function disputeBody(string $state, string $amount, ?string $label, ?string $before): string
    {
        $body = $label === null ? "$amount. No matching payment." : "$amount on $label.";
        if (!$before || $state === 'lost') return $body;
        return $body . ($state === 'inquiry' ? " Reply in Stripe$before" : " Submit evidence in Stripe$before");
    }

    /** The staff wording of this outcome: [event, audit step, bell text, whether a failed refund needs review]. */
    private static function reversalWords($current, array $receipt, object $latest, EntryKind $kind, string $state, int $minor, array $details, string $label, int $billId, array $bill, int $returned, ?object $previous): array
    {
        $amount = Money::display($minor, $receipt['currency'], $current);
        $event = $kind === EntryKind::Refund ? match ($state) {
            'refunded' => 'Refund sent', 'failed' => 'Refund failed', default => 'Refund pending',
        } : self::disputeTitle($state, $latest);
        // No date: a saved line would outlive a moved deadline. evidence_due carries the current one.
        $before = DisputeRead::due($latest) === null ? null : ' before the deadline.';
        // A pooled balance cannot prove which credit was spent or what can be debited.
        $auditStep = $event . ': ' . $amount . '.' . (!$details['needs_review'] ? ' Check any manual adjustment against Stripe.'
            : match (true) {
                $kind === EntryKind::Dispute && $state === 'open' => ' Submit evidence in Stripe' . ($before ?? '.'),
                $kind === EntryKind::Dispute && $state === 'inquiry' => ' Reply in Stripe' . ($before ?? '.'),
                default => ' Compare it with Stripe and the customer\'s credit, then mark it resolved.',
            });
        $bellText = $kind === EntryKind::Refund ? match ($state) {
            'refunded' => "$amount refunded on invoice $label.", 'failed' => "$amount refund failed on invoice $label.",
            default => "$amount refund pending on invoice $label.",
        } : match ($state) {
            'won' => "Dispute won on invoice $label.", 'cleared' => $label,
            default => self::disputeBody($state, $amount, $label, $before),
        };
        $failedReview = $state === 'failed' && $details['needs_review'];
        if ($failedReview) [$auditStep, $bellText] = Reversals::failedRefundWords($current, $receipt, $minor);
        if ($billId) {
            $auditStep = $bellText;
            if (isset($bill['restored_credit'])) $auditStep .= ' Restored ' . $bill['restored_credit'] . ' in account credit.';
            if ($details['needs_review']) {
                $paid = Money::display($details['bill_paid_minor'], $receipt['currency'], $current);
                $bellText = $paid . ' overpayment on invoice ' . ($bill['bill'] ?? Staff::invoiceLabel($current)) . '.';
                $auditStep .= isset($bill['bill']) ? " Check invoice {$bill['bill']} and refund up to $paid if still owed."
                    : " Check the $paid overpayment and refund any amount still owed.";
            }
        }
        if ($returned) {
            $event = 'Dispute money returned'; $amount = Money::display($returned, $receipt['currency'], $current);
            $billed = Invoice::where('status', '!=', Invoice::STATUS_CANCELLED)->find($previous->bill_invoice_id);
            // The issued bill never changes by itself. When it is the original invoice, its balance falls with the loss.
            $auditStep = $bellText = "Stripe gave back $amount of the dispute on invoice $label." . match ($billed?->id) {
                null => '', $current->id => " Check invoice $label for an overpayment.",
                default => ' Check invoice ' . Staff::invoiceLabel($billed) . ": credit what is still unpaid and return what was overpaid, $amount in all.",
            };
        }
        return [$event, $auditStep, $bellText, $failedReview];
    }
}
