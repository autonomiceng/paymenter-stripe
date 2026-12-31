<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\{ExtensionLocks, NativeMoneyGuard, TransactionMethods};
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\{Account, Enrollment};
use Paymenter\Extensions\Gateways\AeStripe\Cards\{Customers, Details, SavedNotices};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{DisputeRead, IntentRead, Money, Settings};
use App\Events\AdjustmentNote\Created as NoteCreated;
use App\Events\InvoiceTransaction\{Created, Updated};
use App\Helpers\ExtensionHelper;
use App\Models\{Credit, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\{DB, Event, Log};

/**
 * The one writer of native money: an intent's payment row and card label, the receipt claim, the rows a receipt's
 * returns and reversals project, account credit, the fee and the Paid change. Database only: it never calls Stripe or
 * the returns code. Every method but release() and funded() runs under the payment lock.
 */
final class Settlement
{
    /**
     * Posts a succeeded intent on its invoice: the guards, the receipt claim, the native payment with its label and
     * projection, any excess reserved for return, and the end of the attempt it settles. $returns is called where a
     * return step becomes due, with one return's key or with nothing for every return of the payment; the caller
     * registers that step to run after commit.
     */
    public static function capture($user, $invoice, $intent, callable $returns, ?array $funds, ?callable $observe): void
    {
        if (self::refused($user, $invoice, $intent, 'succeeded', $returns)) return;
        abort_unless(isset($funds['charge']) || $intent->amount_received === 0, 503);
        $closed = !in_array($invoice->status, ['pending', 'paid'], true);
        $funding = $invoice->status === 'pending' ? Ledger::invoiceFunding($invoice) : null;
        if (!($receipt = self::claimReceipt($invoice, $intent, $closed))) {
            if (self::posted($invoice, $intent->id)) {
                self::endSettledAttempt($user, $invoice, $intent->id);
                $returns();
            }
            return;
        }
        if ($closed) Log::warning('AeStripe payment received for nonpending invoice', ['invoice_id' => $invoice->id]);
        $excess = self::excess($invoice, $intent, $funding);
        if ($funding['invalid'] ?? false) {
            Reviews::recordPaymentReview($invoice, $intent, 'inconsistent payment return evidence');
            $excess = 0;
        } elseif (!$closed && ($invoice->status === 'paid' || $excess > 0)) {
            Log::warning('AeStripe payment received for paid invoice', ['invoice_id' => $invoice->id]);
        }
        // A refund already paid absorbs the overpayment first. An unresolved dispute still holds its own amount.
        $refunded = $funds['refunded'] ?? 0;
        // A win can first come to light here, after cancellation. Staff decide how much to return.
        if ($observe && $invoice->status === Invoice::STATUS_CANCELLED
            && array_filter($funds['cases'], fn ($case) => DisputeRead::classify($case) === DisputeRead::Won)) $excess = 0;
        self::reserveCapturedExcess($invoice, $receipt, $excess - $refunded, $returns);
        if ($observe && $funds['blocked']) {
            // Either native transaction event can start service. Wait for the whole refund or dispute first.
            // A partial refund beside a dispute still reduces the bill if the original payment covered it.
            $receipt['covered'] = $funding && !$funding['invalid'] && $refunded < $intent->amount_received
                && Money::toMinorUnits($funding['remaining'], $invoice->currency_code) <= $intent->amount_received;
            Event::defer(function () use ($user, $invoice, $intent, $receipt, $observe) {
                self::writeOutcome($user, $invoice, $intent, 'succeeded');
                $observe($invoice, $receipt);
            }, [Created::class, Updated::class, NoteCreated::class]);
            if (Attempt::schedule($user, $invoice)?->state === RenewalState::Waiting) Attempt::moveSchedule($invoice, RenewalState::Stopped);
        } else {
            self::writeOutcome($user, $invoice, $intent, 'succeeded');
            // The native listener may just have paid this invoice. A partial refund then gets its usual credit note.
            if ($observe) $observe(NativeMoneyGuard::lockedInvoice($invoice->id), $receipt);
            else self::project($invoice, $receipt);
        }
        self::endSettledAttempt($user, $invoice, $intent->id);
    }

    /**
     * Writes the processing or failed row of an intent. False when a guard left the invoice as it was; true hands the
     * attempt to the caller, which applies the outcome rule to it.
     */
    public static function mark($user, $invoice, $intent, ?array $failure, callable $returns): bool
    {
        $status = $failure ? 'failed' : 'processing';
        if (self::refused($user, $invoice, $intent, $status, $returns)) return false;
        if (ExtensionLocks::currentRead(Ledger::receiptHeaders()->where('intent_id', $intent->id)->where('closed_invoice', true))->exists()) return false;
        self::writeOutcome($user, $invoice, $intent, $status, $failure);
        return true;
    }

    /** Fails the row of a processing payment whose caller proved, under this lock, that it brings the invoice no money. */
    public static function failProcessing($user, $invoice, $intent): void
    {
        if (PaymentLock::lockedTransactions($invoice->transactions()->where('transaction_id', $intent->id), 'processing')) {
            self::writeOutcome($user, $invoice, $intent, 'failed', Rules::assessFailure($intent));
        }
    }

    /** The guards every outcome of an intent passes before its row is written. True: nothing more is written for it. */
    private static function refused($user, $invoice, $intent, string $status, callable $returns): bool
    {
        // Nothing here ties a payment this gateway did not start to an invoice: never recorded, a new success is listed for staff once.
        if (!isset($intent->metadata->ae_stripe_gateway)) {
            if ($status === 'succeeded' && !PaymentLock::lockedTransactions(InvoiceTransaction::where('transaction_id', $intent->id), 'succeeded')) {
                Reviews::recordPaymentReview($invoice, $intent, sprintf(Reviews::UNRECORDED, $intent->id, Money::display((int) $intent->amount_received,
                    (string) $intent->currency, $invoice), date('Y-m-d', (int) ($intent->created ?? 0))), Reviews::CHECK_UNRECORDED);
            }
            return true;
        }
        if ($status === 'processing' && PaymentLock::lockedTransactions($invoice->transactions()->where('transaction_id', $intent->id), 'failed')) return true;
        Attempt::bindNamedIntent($user, $invoice, $intent);
        // A delayed snapshot of a retired command must not reopen the invoice's payment slot.
        if ($status === 'processing' && isset($intent->metadata->ae_stripe_attempt)
            && Attempt::find($user, $invoice)?->intent_id !== $intent->id) return true;
        if (PaymentLock::lockedTransactions(InvoiceTransaction::where('transaction_id', $intent->id), 'succeeded')) {
            if ($status === 'succeeded' && self::posted($invoice, $intent->id)) self::endSettledAttempt($user, $invoice, $intent->id);
            $returns();
            return true;
        }
        if (Reviews::paymentReview($intent->id, $invoice->id)?->accounted_at !== null) return true;
        if (!empty($intent->customer) && !Customers::owns($invoice->user, $intent)) {
            Log::warning('AeStripe payment customer mismatch', ['invoice_id' => $invoice->id]);
            if ($status === 'succeeded') Reviews::recordPaymentReview($invoice, $intent, 'customer mismatch');
            return true;
        }
        if (strtolower($invoice->currency_code) !== strtolower($intent->currency ?? '')) {
            Log::warning('AeStripe payment currency mismatch', ['invoice_id' => $invoice->id]);
            if ($status === 'succeeded') Reviews::recordPaymentReview($invoice, $intent, 'currency mismatch');
            return true;
        }
        return false;
    }

    /** The intent's one native row, after a turn-on and pay's own success turned Auto Pay on, and before its card label. */
    private static function writeOutcome($user, $invoice, $intent, string $status, ?array $failure = null): void
    {
        $helper = match ($status) {
            'processing' => 'addProcessingPayment', 'failed' => 'addFailedPayment', default => 'addPayment',
        };
        $amount = $status === 'succeeded' ? $intent->amount_received : $intent->amount;
        // A saved card's consent turns Auto Pay on with its payment; a new card's waits for its card save. Core upgrades
        // lock a service before its owner, so the services are locked in PaymentLock's way before any is relinked.
        if ($status === 'succeeded' && in_array($invoice->status, ['pending', 'paid'], true) && !empty($intent->metadata->ae_stripe_auto_pay)
            && !SavedNotices::expired($intent) && ($intent->metadata->ae_stripe_consent ?? null) !== '1') {
            PaymentLock::lockPaymentServices(array_map(fn ($service) => (int) $service->id, Account::autoPayServices($user)));
            Enrollment::enableFromPayment($user, (string) ($intent->payment_method ?? ''), $intent->metadata);
        }
        // One send per intent, so its one outcome row is keyed by the intent.
        $transaction = self::write($invoice, fn () => ExtensionHelper::{$helper}(
            $invoice, 'AeStripe', Money::fromMinorUnits($amount, $intent->currency), null, $intent->id));
        self::recordTransactionMethod($transaction, $intent, $status === 'succeeded', $failure);
    }

    /** Native transaction events may settle the invoice. Only an open bill may enter paid processing, and never for a fee or a closed receipt's rows. */
    private static function write($invoice, callable $write, bool $silent = false): mixed
    {
        return $silent || $invoice->status !== 'pending' ? InvoiceTransaction::withoutEvents($write) : $write();
    }

    private static function recordTransactionMethod($transaction, $intent, bool $succeeded, ?array $failure = null): void
    {
        $table = DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $transaction->id);
        $stored = $failure ? $table->first() : null;
        // Settlement holds the invoice lock that every writer here holds, so a plain read finds the row. A delete of a
        // missing row would lock the index gap that this payment and a neighbouring one then insert into: a deadlock.
        $exists = $failure ? $stored !== null : $table->exists();
        // The locked success guard permits only the first successful settlement here.
        if ($succeeded || $failure) { if ($exists) $table->delete(); }
        elseif ($exists) return;
        $charge = $intent->latest_charge ?? null;
        $details = is_object($charge) ? ($charge->payment_method_details ?? null) : null;
        if ($failure) $details ??= $intent->last_payment_error->payment_method ?? null;
        $label = Details::transactionMethodLabel($details);
        if ($label === null && !$failure) return;
        $row = ['invoice_transaction_id' => $transaction->id];
        if ($failure) {
            $id = is_string($charge) ? $charge : ($charge->id ?? null);
            // Another delivery may have checked this Charge while our lookup was in flight.
            $same = is_string($id) && TransactionMethods::checkedCharge($stored, $id) ? $stored : null;
            $label ??= $same->label ?? null;
            $row['failure_reason'] = empty($intent->last_payment_error) && $same ? $same->failure_reason : $failure['reason'];
            $row['staff_failure'] = is_string($charge) && isset($same->staff_failure)
                && (!$failure['stop'] || in_array($same->staff_failure, ['high_risk', 'blocked', 'do_not_try_again', 'confirm_card_data'], true))
                ? $same->staff_failure : $failure['staff'];
            $row['checked_charge_sha256'] = is_string($charge->id ?? null) ? hash('sha256', $id) : ($same->checked_charge_sha256 ?? null);
        }
        DB::table('ae_stripe_transaction_methods')->insertOrIgnore($row + ['label' => $label ?? '']);
    }

    /**
     * Claims a payment the bundled Stripe gateway recorded before the move, so a refund or dispute made in Stripe is
     * recorded here. Only when Stripe's payment is this invoice's in customer, currency and amount, and none of it was
     * refunded by hand.
     */
    public static function claimBundledReceipt($user, Invoice $invoice, InvoiceTransaction $payment, object $intent): bool
    {
        if ((int) $payment->invoice_id !== (int) $invoice->id || (float) $payment->refunded_amount !== 0.0
            || IntentRead::classify($intent) !== IntentRead::Succeeded || !Customers::owns($user, $intent)
            || strtolower($intent->currency ?? '') !== strtolower($invoice->currency_code)
            || ($intent->amount_received ?? null) !== Money::toMinorUnits($payment->amount, $invoice->currency_code)
            || !self::claimReceipt($invoice, $intent)) return false;
        DB::table('invoice_transactions')->where('id', $payment->id)->update(['gateway_id' => Settings::gatewayQuery()->value('id')]);
        return true;
    }

    private static function claimReceipt($invoice, $intent, bool $closed = false): ?array
    {
        $header = ['intent_id' => $intent->id, 'invoice_id' => (int) $invoice->id, 'user_id' => (int) $invoice->user_id,
            'customer' => $intent->customer ?? null, 'currency_code' => $invoice->currency_code,
            'received_minor' => $intent->amount_received, 'closed_invoice' => $closed];
        if (Ledger::receiptHeaders()->insertOrIgnore($header) !== 1) return null;
        return ['payment_intent_id' => $intent->id, 'currency' => strtolower($invoice->currency_code), 'allocations' => []] + $header;
    }

    public static function excess($invoice, $intent, ?array $funding): int
    {
        return max(0, $intent->amount_received - max(0, Money::toMinorUnits($funding['remaining'] ?? 0, $invoice->currency_code)));
    }

    private static function reserveCapturedExcess($invoice, array $receipt, int $excess, callable $returns): void
    {
        if ($excess <= 0) return;
        Ledger::reserveReceiptReturn($receipt, 'excess', $excess);
        Ledger::writeAllocation($invoice->user, $receipt['payment_intent_id'], $receipt, 'excess');
        $returns('excess');
    }

    private static function endSettledAttempt($user, $invoice, string $intentId): void
    {
        if (Attempt::find($user, $invoice)?->intent_id !== $intentId) return;
        // The renewal schedule stays while a balance is still owed.
        Attempt::end($user, $invoice, Ledger::owed($invoice), verified: Outcome::Paid);
    }

    /**
     * Native record of one receipt, returning its posting plan. Allocation workflow state is not proof of cash movement.
     * $changed is the ledger entry just written; a refund it confirms, or a return posted as credit, may post a credit note (noteMinor).
     */
    public static function project(Invoice $invoice, array $receipt, ?string $changed = null): array
    {
        $payment = Ledger::lockedReceiptPayment($invoice, $receipt);
        $id = $receipt['payment_intent_id'];
        $receiptEntries = Ledger::receiptEntries()->where('payment_intent_id', $id);
        $entries = ExtensionLocks::currentRead((clone $receiptEntries)->orderBy('allocation_key'))->get();
        $plan = Ledger::receiptPostingPlan($id, $receipt['received_minor'], $entries);
        if ($plan['invalid']) abort(409, Ledger::DISAGREE);
        $refunded = $plan['refunded'];
        $posted = Money::toMinorUnits($payment->refunded_amount ?? 0, $receipt['currency']);
        if ($posted !== $refunded) {
            DB::table('invoice_transactions')->where('id', $payment->id)->update([
                'refunded_amount' => Money::fromMinorUnits($refunded, $receipt['currency']),
            ]);
        }
        $credited = 0;
        foreach ($plan['movements'] as $key => [$minor, $credit]) {
            if ($minor === null || !self::postReceiptMovement($invoice, $receipt, $key, $minor, $credit) || !$credit) continue;
            if ($key === ($plan['credit_allocations'][$changed]['key'] ?? null)) $credited = -$minor;
        }
        // Credit replacing a failed card refund leaves the amount returned unchanged, even with other returns pending.
        $increase = $refunded - $posted + $credited;
        $entry = $changed !== null && $changed !== 'excess' ? $entries->firstWhere('allocation_key', '===', $changed) : null;
        if ($credited && isset($entry->note_id)) {
            // The credit replaces the refund on the same note, without changing the bill.
            $invoice->adjustmentNotes->find($entry->note_id)?->fill([
                'description' => self::refundNoteDescription($payment->id, true),
            ])->saveQuietly();
        } elseif ($increase > 0 && self::needsNote($plan, $entry) && ($note = self::noteMinor($invoice, $increase, $receipt['covered'] ?? false))) {
            $noteId = self::refundNote($invoice, $payment->id, $note, $receipt['currency'], $credited !== 0);
            $receiptEntries->where('allocation_key', $changed)->update(['note_id' => $noteId]);
        }
        return $plan;
    }

    /**
     * Core's refundLocally writes the same row but saves the payment through model events that its other owners refuse.
     */
    private static function refundNote(Invoice $invoice, int $paymentId, int $minor, string $currency, bool $credit): int
    {
        $note = $invoice->adjustmentNotes()->create(['type' => 'credit', 'amount' => -Money::fromMinorUnits($minor, $currency),
            'description' => self::refundNoteDescription($paymentId, $credit)]);
        $invoice->setRelation('adjustmentNotes', $invoice->adjustmentNotes()->orderBy('id')->lockForUpdate()->get());
        return $note->id;
    }

    /** A confirmed refund or a credit for the changed allocation gets a note, unless its first outcome already did. */
    private static function needsNote(array $plan, ?object $entry): bool
    {
        return $entry && !isset($entry->note_id) && (isset($plan['credit_allocations'][$entry->allocation_key])
            || $entry->refund_id && isset($plan['confirmed_refunds']['refund:' . $entry->refund_id]));
    }

    /** Customers can see the description, so it names only the local payment. */
    private static function refundNoteDescription(int $paymentId, bool $credit): string
    {
        return 'Refund for transaction #' . $paymentId . ', ' . ($credit ? 'as account credit' : 'to the payment method');
    }

    /**
     * The credit note, in minor units, for $minor of a return that now leaves a paid invoice by card refund or account
     * credit: it takes those charges off the bill, as core's refunds do. The note covers only what the invoice would
     * otherwise owe after posting the return, so a cancellation, a waived line or an overpayment absorbs it first,
     * and returns still reserved count as gone.
     * The note is capped at the invoice total. An overpayment return, a payment returned on an open invoice and a
     * cancelled invoice post none.
     */
    private static function noteMinor(Invoice $invoice, int $minor, bool $covered): int
    {
        if ($invoice->status !== 'paid' && !$covered) return 0;
        $owed = Money::toMinorUnits(Ledger::invoiceFunding($invoice)['remaining'], $invoice->currency_code);
        $total = Money::toMinorUnits($invoice->total, $invoice->currency_code);
        return max(0, min($minor, $owed, $total));
    }

    /** True when this posts the movement's row for the first time. */
    private static function postReceiptMovement(Invoice $invoice, array $receipt, string $key, int $minor, bool $credit): bool
    {
        $row = Ledger::receiptMovement($invoice, $key, $credit, PaymentLock::lockedTransactions(InvoiceTransaction::where('transaction_id', $key)));
        abort_if($row === false, 409);
        if ($row) {
            if (Money::toMinorUnits($row->amount, $receipt['currency']) !== $minor) {
                abort_if($credit, 409); // Only a lost dispute's row may change: money given back lowers it, and a win takes it to zero.
                DB::table('invoice_transactions')->where('id', $row->id)->update(['amount' => Money::fromMinorUnits($minor, $receipt['currency'])]);
            }
        } elseif ($minor !== 0) {
            self::write($invoice, fn () => ExtensionHelper::addPayment($invoice, 'AeStripe',
                Money::fromMinorUnits($minor, $receipt['currency']), null, $key, isCreditTransaction: $credit), $receipt['closed_invoice']);
            return true;
        }
        return false;
    }

    /** Adds a return's amount to the customer's account credit in the receipt's currency; $credit is the locked row, if there is one. */
    public static function credit($user, array $receipt, int $minor, ?Credit $credit): Credit
    {
        $credit ??= Credit::create(['user_id' => $user->id, 'currency_code' => $receipt['currency_code'], 'amount' => 0]);
        $credit->update(['amount' => Money::fromMinorUnits(Money::toMinorUnits($credit->amount, $receipt['currency']) + $minor, $receipt['currency'])]);
        return $credit;
    }

    /** Reverse only the account credit applied to a lost dispute's own bill. Preserve each original payment as evidence. */
    public static function restoreBillCredit($user, Invoice $bill, array $receipt, ?Credit $credit): int
    {
        $currency = $bill->currency_code;
        $credits = $bill->transactions->filter(fn ($payment) => $payment->is_credit_transaction
            && !$payment->gateway_id && $payment->status->value === 'succeeded');
        $used = Ledger::netPaid($credits, $currency);
        if ($used <= 0 || !self::postReceiptMovement($bill, $receipt, 'ae-win-' . $bill->id, -$used, true)) return 0;
        $amount = Money::fromMinorUnits($used, $currency);
        self::credit($user, $receipt, $used, $credit);
        // Cancelling an unpaid bill already gives it a credit note for the full amount.
        if ($bill->status === Invoice::STATUS_PAID) $bill->adjustmentNotes()->create([
            'type' => 'credit', 'amount' => -$amount, 'description' => 'Account credit restored after a dispute win']);
        return $used;
    }

    /** Fees do not change the balance, including a reopened invoice with a held receipt. */
    public static function fee($invoice, string $payment, float $fee): void
    {
        self::write($invoice, fn () => ExtensionHelper::addPaymentFee($payment, $fee), true);
    }

    /** Commit the money evidence before attempting the native Paid transition under fresh payment locks. */
    public static function release($invoice): void
    {
        if ($invoice->status !== 'pending') return;
        DB::afterCommit(function () use ($invoice) {
            try {
                PaymentLock::withPaymentLock($invoice, function ($user, $held) {
                    // Recheck under the invoice lock after a ledger update frees previously reserved money.
                    // The lock already holds the invoice; a closed bill has no settlement work.
                    if ($held->status !== Invoice::STATUS_PENDING) return;
                    $current = NativeMoneyGuard::lockedInvoice($held->id);
                    if ($current->status === Invoice::STATUS_PENDING && self::funded($current)) {
                        // Use the native Paid transition, including its observer and after-commit processing.
                        $current->update(['status' => Invoice::STATUS_PAID]);
                    }
                });
            } catch (\Throwable $e) {
                // Payment-lock retries have finished. The invoice and its recorded payments remain available for staff.
                report($e);
            }
        });
    }

    /** Whether verified payments cover the invoice, read under its lock. Invalid or reserved evidence never does. */
    public static function funded(Invoice $current): bool
    {
        if ($current->remaining > 0) return false;
        $funding = Ledger::invoiceFunding($current);
        return !$funding['invalid'] && $funding['remaining'] <= 0;
    }

    /** Whether the payment is posted on this invoice: its succeeded native row, or its receipt. */
    public static function posted($invoice, string $payment): bool
    {
        return ExtensionLocks::currentRead($invoice->transactions()->where('transaction_id', $payment)->where('status', 'succeeded'))->exists()
            || ExtensionLocks::currentRead(Ledger::receiptHeaders()->where('intent_id', $payment)->where('invoice_id', $invoice->id))->exists();
    }
}
