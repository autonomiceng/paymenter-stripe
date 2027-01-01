<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{IntentRead, RefundRead, Money, DisputeRead, Client, ErrorRead, RequestException, Settings, Turn};
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Settlement, Fees, Reviews};
use Paymenter\Extensions\Gateways\AeStripe\Notices\{NeedsStaff, Staff};
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;

use App\Models\{Audit, Credit, Gateway, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\{DB, Log};

/** Records the refunds and disputes Stripe reports on a receipt; a refund that withdraws a return's completion holds it in `Returns`. */
final class Observations
{
    private const UNMATCHED = 'Stripe reported a %s on invoice %s for a payment the bundled Stripe gateway took before the move. '
        . 'Its customer, currency or amount does not match the invoice, or a refund is already recorded on it, so nothing was recorded. '
        . 'Open the payment in Stripe. %s';
    /** By what Stripe reported, as staff read it. */
    private const UNMATCHED_STEP = [
        'pending refund' => 'Wait until Stripe shows it completed. Then record it on the invoice if the invoice does not have it yet.',
        EntryKind::Refund->value => 'Record the refund on the invoice only if Stripe shows it completed and the invoice does not have it yet.',
        'failed refund' => 'The customer may not have their money. If the invoice shows this refund, correct it. Then check whether to refund them again.',
        EntryKind::Dispute->value => 'Answer the dispute in Stripe before its evidence deadline.',
        DisputeRead::Lost->value => 'Match the payment to this invoice. Check how much the bank took and any earlier refunds before adjusting the invoice.',
    ];

    /** What a finished check has kept. 2: also the reply dates NeedsStaff lists. A shop that finished an earlier one checks once more. */
    private const SCAN = 2;

    public function __construct(private Client $client, private Fees $fees, private Returns $returns, private Settings $settings) {}

    /** One page per scheduled run. A case waiting for local settlement must not hold up later pages. */
    public function checkOpenDisputes(): void
    {
        $gateway = Settings::gatewayQuery()->first();
        $state = $this->settings->storedContinuityState($gateway);
        if (!isset($state['account'], $state['mode'])) return;
        $scope = $state['mode'] . ':' . $state['account'];
        $stored = self::disputeScan($gateway);
        $scan = json_decode($stored ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $current = ($scan['version'] ?? null) === self::SCAN;
        if ($current && ($scan['done'] ?? null) === $scope || !BundledGateway::takesPayments()) return;
        if (!$current || ($scan['scope'] ?? null) !== $scope || !isset($scan['since'])) {
            $scan = ['version' => self::SCAN, 'scope' => $scope, 'since' => now()->subMonthsNoOverflow(12)->getTimestamp(), 'after' => null, 'more' => true,
                'waiting' => ($scan['scope'] ?? null) === $scope ? $scan['waiting'] : []];
        }

        $until = time() + Turn::SECONDS;
        // List first so a case that always fails cannot hide older disputes. Reserve at least one of ten slots for discovery.
        $cases = array_slice($scan['waiting'], 0, $scan['more'] ? 9 : 10, true);
        if ($scan['more']) {
            try {
                $params = ['limit' => 10 - count($cases), 'created' => ['gte' => $scan['since']]];
                if ($scan['after']) $params['starting_after'] = $scan['after'];
                $page = $this->client->request('get', '/disputes', $params);
                abort_unless(is_array($page->data ?? null) && is_bool($page->has_more ?? null), 409);
                $last = end($page->data)->id ?? null;
                abort_unless(!$page->has_more || ($last && $last !== $scan['after']), 409);
                foreach ($page->data as $case) {
                    abort_unless(is_string($case->status ?? null) && is_string($case->id ?? null), 409);
                    if (DisputeRead::pending($case)) $cases[$case->id] = true;
                }
                $scan['after'] = $last;
                $scan['more'] = $page->has_more;
                $scan['waiting'] += $cases;
            } catch (\Throwable $e) {
                ErrorRead::report($e, 'open dispute list');
                return;
            }
        }
        $this->checkDisputeIds($scan['waiting'], array_keys($cases), $until);
        if (!$scan['more'] && !$scan['waiting']) $scan = ['version' => self::SCAN, 'done' => $scope];
        // A Move may have restarted the check while Stripe answered. Its marker wins.
        ExtensionLocks::transaction('gateway', fn () => self::disputeScan($gateway) === $stored ? self::saveDisputeScan($gateway, $scan) : null);
    }

    /** For a Move, in its transaction: list disputes again from the start. Cases still waiting may be closed by now, so they stay. */
    public static function restartDisputeScan(Gateway $gateway): void
    {
        $scan = json_decode(self::disputeScan($gateway) ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        self::saveDisputeScan($gateway, array_intersect_key($scan, ['scope' => true, 'waiting' => true]) + ['restarted' => time()]);
    }

    private static function disputeScan(Gateway $gateway): ?string
    {
        return $gateway->settings()->where('key', Settings::DISPUTE_SCAN)->first()?->value;
    }

    private static function saveDisputeScan(Gateway $gateway, array $scan): void
    {
        $gateway->settings()->updateOrCreate(['key' => Settings::DISPUTE_SCAN], ['value' => json_encode($scan, JSON_THROW_ON_ERROR), 'encrypted' => true]);
    }

    /** A case that failed or must wait goes to the back. */
    private function checkDisputeIds(array &$waiting, array $ids, int $until): void
    {
        foreach ($ids as $id) {
            if (time() >= $until) return;
            try {
                $this->recordReceiptReversalEvent((object) ['id' => $id], EntryKind::Dispute, scanning: true);
                unset($waiting[$id]);
            } catch (\Throwable $e) {
                ErrorRead::report($e, 'open dispute check');
                unset($waiting[$id]);
                $waiting[$id] = true;
                if ($e instanceof RequestException && $e->error->stopsRun()) return;
            }
        }
    }

    /**
     * Two answers from Stripe can be saved in the other order. Every event is read again after its change, so the answer
     * asked for last knows all of them: a dispute keeps that time, and an answer asked for earlier changes and tells nothing.
     */
    public static function askedNow(): int
    {
        return (int) now()->getPreciseTimestamp();
    }

    /** Only the first claim of the receipt reaches here. Replays use the same keys and outcome rules. */
    public function atSettlement($user, Invoice $invoice, ?Credit $credit, array $receipt, array $funds): void
    {
        foreach ($funds['refunds'] as $refund) {
            self::recordReceiptReversal($this->returns, $user, $invoice, $credit, $receipt, $refund, EntryKind::Refund, $refund->payment_intent);
        }
        // A win on a cancelled invoice reports what remains after every refund, loss and hold in this read.
        [$wins, $others] = collect($funds['cases'])->partition(fn ($case) => DisputeRead::classify($case) === DisputeRead::Won);
        foreach ($others->concat($wins) as $case) {
            self::recordReceiptReversal($this->returns, $user, $invoice, $credit, $receipt, $case, EntryKind::Dispute, $case->payment_intent,
                $this->settings->disputeFee(), $funds['asked']);
        }
    }

    public function recordReceiptReversalEvent($object, EntryKind $kind, bool $scanning = false): void
    {
        $id = $object->id ?? '';
        // The event type selects the resource; its opaque ID must be a safe path segment.
        abort_unless(is_string($id) && preg_match('/^[a-zA-Z0-9_]+$/D', $id), 409);
        $asked = self::askedNow();
        // Neither a list page nor a webhook can tell us whether staff have since submitted evidence.
        if ($kind === EntryKind::Dispute) {
            try {
                $object = $this->client->request('get', '/disputes/' . $id, ['expand' => ['charge']]);
            } catch (RequestException $e) {
                if (!$scanning || !$e->error->missing()) throw $e;
                Log::info('AeStripe open dispute no longer exists', $e->error->context());
                return;
            }
            abort_unless(($object->id ?? null) === $id, 409);
        }
        $paymentId = $this->paymentIntentOf($object);
        if (!$owned = $this->ownedPayment($paymentId)) {
            if ($kind === EntryKind::Dispute) $this->noticeOtherDispute($object, $paymentId, $asked);
            return;
        }
        [$invoice, , $bundled] = $owned;
        $intent = $this->client->request('get', '/payment_intents/' . $paymentId);
        $latest = $kind === EntryKind::Refund ? $this->client->request('get', '/refunds/' . $id) : $object;
        $latestPayment = $kind === EntryKind::Refund ? $this->paymentIntentOf($latest) : $paymentId;
        PaymentLock::withPaymentLock($invoice, function ($user, $current, ?Credit $credit) use ($id, $kind, $paymentId, $intent, $latest, $latestPayment, $bundled, $asked) {
            abort_unless(($latest->id ?? null) === $id, 409);
            if ($bundled && !$this->claimBundled($user, $current, $paymentId, $intent, $kind, $latest, $asked)) return;
            $receipt = Ledger::readReceipt($user, $paymentId) ?? Ledger::refuseMissingReceipt();
            Ledger::lockedReceiptPayment($current, $receipt);
            abort_unless(($intent->id ?? null) === $paymentId && IntentRead::classify($intent) === IntentRead::Succeeded
                && !empty($intent->customer) && $receipt['customer'] === $intent->customer
                && $receipt['currency'] === strtolower($intent->currency ?? '')
                && $receipt['received_minor'] === ($intent->amount_received ?? null) && $intent->amount_received > 0, 409);
            if (self::recordReceiptReversal($this->returns, $user, $current, $credit, $receipt, $latest, $kind, $latestPayment, $this->settings->disputeFee(), $asked)) {
                Settlement::release($current);
            }
        }, withCredit: true);
    }

    /** A shared Stripe account can take payments elsewhere. Tell staff without claiming the payment. */
    private function noticeOtherDispute(object $dispute, ?string $paymentId, int $asked): void
    {
        $id = $dispute->id;
        $refs = array_filter([$paymentId, $dispute->charge->id ?? $dispute->charge ?? null]);
        // A bundled payment is already known even while the move prevents us from claiming it.
        if (InvoiceTransaction::whereIn('transaction_id', $refs)->whereNotNull('gateway_id')->exists()) return;
        $state = DisputeRead::classify($dispute);
        $invoice = is_object($dispute->charge ?? null) ? self::importedInvoice($dispute->charge) : null;
        self::keepReplyDue($dispute, $invoice, $asked, function (?int $due) use ($dispute, $invoice, $state, $id): void {
            if (in_array($state->value, Disputes::CLOSED_WITHOUT_LOSS, true)) return;
            $identity = ['kind' => 'ae_stripe_other_dispute:' . $state->value, 'source' => $id];
            if (Outbox::queued($identity)) return;
            $title = self::disputeTitle($state->value, $dispute);
            // Without a receipt, staff have no live evidence deadline on the invoice.
            $body = self::disputeBody($state->value, Money::display($dispute->amount, $dispute->currency, $invoice), $invoice ? Staff::invoiceLabel($invoice) : null,
                $due ? ' by ' . gmdate('M j, Y, H:i', $due) . ' UTC.' : null);
            $url = Staff::disputeUrl($dispute);
            Outbox::queuePaymentNotices($identity, Staff::staffPaymentNotices('invoice', compact('title', 'body', 'url')));
        });
    }

    /**
     * A dispute without a receipt here has no entry of its own that says a reply is due, and is answered at Stripe. $notify
     * gets the date, or null when none is due, unless a newer answer is already kept.
     */
    private static function keepReplyDue(object $dispute, ?Invoice $invoice, int $asked, callable $notify): void
    {
        $due = in_array(DisputeRead::classify($dispute)->value, Disputes::UNDECIDED, true) ? DisputeRead::due($dispute) : null;
        NeedsStaff::keep(NeedsStaff::OTHER_DISPUTE, $dispute->id, $due ? ['due' => $due, 'amount' => Money::display($dispute->amount, $dispute->currency, $invoice),
            'invoice_id' => $invoice?->id, 'url' => Staff::disputeUrl($dispute)] : [], $asked, fn () => $notify($due));
    }

    /** A partial dispute still identifies the original payment by the full charge. A match only names the invoice. */
    private static function importedInvoice(object $charge): ?Invoice
    {
        $refs = array_filter([$charge->id, $charge->payment_intent ?? null]);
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
        NeedsStaff::keep(NeedsStaff::FRAUD_WARNING, $warning->id, ['payment_id' => $payment->transaction_id, 'amount' => $amount, 'invoice_id' => $invoice->id], self::askedNow(), fn () => Outbox::queuePaymentNotices(['kind' => 'ae_stripe_fraud_warning', 'source' => $warning->id], Staff::staffPaymentNotices('invoice', [
            'title' => 'Early fraud warning', 'url' => Staff::adminInvoiceUrl($invoice),
            'body' => 'The bank flagged the ' . $amount . ' payment on ' . Staff::invoiceLabel($invoice) . '. Review it, then refund or keep it.',
        ])));
    }

    /** The PaymentIntent a Stripe refund, dispute or fraud warning is about. Some name only its charge. */
    public function paymentIntentOf(object $object): ?string
    {
        $paymentId = $object->payment_intent ?? $object->charge->payment_intent ?? null;
        if ($paymentId || !is_string($object->charge ?? null)) return $paymentId;
        $charge = $this->client->request('get', '/charges/' . $object->charge);
        abort_unless(($charge->id ?? null) === $object->charge, 409);
        return $charge->payment_intent ?? null;
    }

    /**
     * Our payment behind a Stripe refund, dispute or fraud warning, or null when it is not ours.
     * @return ?array{Invoice, ?InvoiceTransaction, bool} Invoice, native payment, taken by the bundled gateway before the move
     */
    private function ownedPayment(?string $paymentId): ?array
    {
        if (!$paymentId) return null; // Not a PaymentIntent receipt.
        abort_unless(preg_match('/^pi_[a-zA-Z0-9]+$/D', $paymentId), 409);
        $payment = InvoiceTransaction::where('transaction_id', $paymentId)->first();
        // A payment the bundled gateway took before the move is claimed under the payment lock; another gateway's is not ours.
        $bundled = $payment && ($payment->gateway->extension ?? null) !== 'AeStripe';
        if ($bundled && !(BundledGateway::takesPayments() && Gateway::withTrashed()->whereKey($payment->gateway_id)->value('extension') === 'Stripe')) return null;
        $row = Ledger::receiptHeaders()->where('intent_id', $paymentId)->first();
        if (!$payment && !$row) {
            // Reuse the gateway's checkout ownership checks. The event can
            // arrive before settlement; retry it rather than discarding owned money.
            if ($this->fees->feeSettlementExpected($paymentId)) abort(409);
            return null;
        }
        return [$payment?->invoice ?? Invoice::findOrFail($row->invoice_id), $payment, $bundled];
    }

    /**
     * Claims a payment the bundled gateway took before the move, or tells staff that nothing was recorded: once for each state
     * of a refund, once for a dispute, and once more when Stripe's copy of that dispute reads lost.
     */
    private function claimBundled($user, Invoice $invoice, string $paymentId, object $intent, EntryKind $kind, object $latest, int $asked): bool
    {
        $payments = PaymentLock::lockedTransactions(InvoiceTransaction::where('transaction_id', $paymentId), 'succeeded');
        $payment = count($payments) === 1 ? $payments[0] : null;
        // Another event for the same payment may have claimed it since the unlocked read.
        if ($payment && (($payment->gateway->extension ?? null) === 'AeStripe'
            || Settlement::claimBundledReceipt($user, $invoice, $payment, $intent))) return true;
        Log::warning('AeStripe pre-move reversal not matched', ['invoice_id' => $invoice->id]);
        $lost = $kind === EntryKind::Dispute && DisputeRead::classify($latest) === DisputeRead::Lost;
        $refund = RefundRead::classify($latest);
        // How far a refund got. A dispute has no steps here.
        [$what, $step] = match (true) {
            $lost => ['lost dispute', 0], $kind === EntryKind::Dispute => [$kind->value, 0],
            $refund === RefundRead::Succeeded => [$kind->value, 1], $refund->failed() => ['failed refund', 2], default => ['pending refund', 0],
        };
        $next = self::UNMATCHED_STEP[$lost ? DisputeRead::Lost->value : $what];
        $reason = "Stripe reported a $what of " . Money::display($latest->amount, $latest->currency, $invoice) . " that is not recorded here. $next";
        if ($kind === EntryKind::Refund && !Reviews::openRefund($invoice, $latest->id, $step, $reason)) return false;
        $notify = function () use ($invoice, $kind, $latest, $lost, $step, $what, $next, $reason): void {
            // An undecided dispute has its reply to send, and its loss is an item of its own.
            if ($lost) Reviews::openItem($invoice, $kind->value . ':' . $latest->id, $reason);
            Outbox::queuePaymentNotices(['kind' => 'ae_stripe_premove_reversal' . ($lost ? ':lost' : ''), 'source' => $latest->id . ($step ? ":$step" : '')],
                Staff::staffPaymentNotices('invoice', [
                    'title' => 'Stripe ' . $what . ' not recorded', 'url' => Staff::adminInvoiceUrl($invoice),
                    'body' => sprintf(self::UNMATCHED, $what, Staff::invoiceLabel($invoice), $next),
                ]));
        };
        if ($kind === EntryKind::Dispute) self::keepReplyDue($latest, $invoice, $asked, $notify);
        else $notify();
        return false;
    }

    /** Webhooks and complete refund lists record the same observation under the payment lock; a terminal outcome never reverts. $asked: for a dispute, when Stripe was asked. */
    public static function recordReceiptReversal(Returns $returns, $user, $current, ?Credit $credit, array $receipt, object $latest, EntryKind $kind, $latestPayment, ?float $disputeFee = null, int $asked = 0): bool
    {
        $id = $latest->id ?? ''; $paymentId = $receipt['payment_intent_id'];
        abort_unless(is_string($id) && preg_match('/^[a-zA-Z0-9_]+$/D', $id) && $latestPayment === $paymentId
            && strtolower($latest->currency ?? '') === $receipt['currency'] && is_int($latest->amount ?? null)
            && $latest->amount > 0 && ($kind === EntryKind::Dispute || $latest->amount <= $receipt['received_minor']), 409);
        [$state, $minor] = self::reversalOutcome($current, $receipt, $latest, $kind);
        $key = 'stripe:' . $kind->value . ':' . $id;
        $entry = Ledger::receiptEntry($paymentId, $kind, $key);
        $previous = ExtensionLocks::currentRead($entry)->first();
        if ($kind === EntryKind::Dispute && ($previous->asked_at ?? 0) > $asked) return false;
        $billId = $state === 'won' ? (int) ($previous->bill_invoice_id ?? 0) : 0;
        $created = !empty($previous->provider_created_at) ? (int) $previous->provider_created_at : Ledger::providerCreatedAt($latest);
        $returned = self::reversalMove($previous, $entry, $current, $latest, $kind, $state, $minor, $created, $billId, $key, $asked);
        if ($returned === false) return false;
        $values = ['payment_intent_id' => $paymentId, 'allocation_key' => $key, 'kind' => $kind->value,
            'amount_minor' => $minor, 'state' => $state, 'updated_at' => time(),
            'provider_created_at' => $created, 'refund_id' => $kind === EntryKind::Refund ? $id : null, 'dispute_id' => $kind === EntryKind::Dispute ? $id : null,
            'asked_at' => $kind === EntryKind::Dispute ? $asked : null];
        [$bill, $plan] = [[], null];
        if ($billId) {
            $values['bill_invoice_id'] = $billId;
            $values['notice_key'] = hash('sha256', 'won_bill:' . $billId);
            [$bill, $plan] = self::reconcileWonBill($user, $current, $credit, $receipt, $entry, $state, $key, $billId);
        }
        $details = Reversals::receiptReversalDetails($user, $current, $receipt, (object) ($values + ['credit_id' => null]), $credit);
        $label = Staff::invoiceLabel($current);
        [$event, $auditStep, $bellText, $failedReview] = self::reversalWords($current, $receipt, $latest, $kind, $state, $minor, $details, $label, $billId, $bill, $returned, $previous);
        // Named by the loss that is left: Stripe can give more of it back later.
        if ($returned) Reviews::openItem($current, "returned:$id:$minor", $bellText);
        $values['reason'] = $auditStep;
        Ledger::receiptEntries()->upsert($values, ['payment_intent_id', 'kind', 'allocation_key']);
        $plan ??= Settlement::project($current, $receipt, $key);
        $facts = $kind === EntryKind::Dispute ? Disputes::recorded($user, $current, $latest, $key, $previous?->state, $state, $plan['dispute_losses'][$key], $disputeFee) : Disputes::settle((int) $user->id);
        if ($current->status === Invoice::STATUS_CANCELLED && $state === 'won') {
            $available = Money::display(max(0, $plan['net_received'] - $plan['credit'] - $plan['pending_returns']), $receipt['currency'], $current);
            $bellText = "Dispute won on cancelled invoice $label. After refunds and holds, $available remains. Check whether the customer received the service before deciding what to return.";
            $auditStep = $billId ? "$auditStep $bellText" : $bellText;
            $entry->update(['reason' => $auditStep]);
        }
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
            'url' => Staff::adminInvoiceUrl($current), 'body' => $bellText]));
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
    private static function reversalMove(?object $previous, $entry, $current, object $latest, EntryKind $kind, string $state, int $minor, $created, int $billId, string $key, int $asked): int|false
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
                if ($kind === EntryKind::Dispute) {
                    $entry->update(['asked_at' => $asked]);
                    Disputes::storeFacts($current, $latest, $key, $state);
                }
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
                $kind === EntryKind::Dispute && DisputeRead::replied($latest) => '',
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
            if (isset($details['bill_paid_minor'])) {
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
