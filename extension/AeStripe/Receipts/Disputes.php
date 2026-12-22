<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\{Account, Enrollment};
use Paymenter\Extensions\Gateways\AeStripe\Notices\{Outbox, Staff};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{PaymentLock, Settlement};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{DisputeRead, Money};

use App\Jobs\Server\{SuspendJob, UnsuspendJob};
use App\Models\{Credit, Invoice, Service};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A dispute is its ledger row: Stripe's id in dispute_id, the evidence due date when it opened (epoch seconds) in
 * evidence_due_at, the fee Stripe took for it, which a win does not return, in fee_minor, and once lost, its bill's
 * invoice id in bill_invoice_id.
 * What a dispute does to the account. It runs once per new dispute state or amount, inside the locked recording, so a replay
 * changes nothing. Open, or lost when open was never recorded, suspends what the payment bought and holds its paid
 * term, turns Auto Pay off and emails the customer once. The hold is the account's: see settle(); Auto Pay stays off.
 * Prevention that refunded the cardholder suspends what the payment bought for good: the hold on it ends with the
 * service still suspended at its saved paid-through date. It turns Auto Pay off and emails the customer once.
 * Lost bills what Stripe kept once; unused credit that a lost top-up bought pays that bill first.
 */
final class Disputes
{
    /** A row per service the account's disputes hold; only this class reads or writes it. */
    private const HOLDS = 'ae_stripe_service_holds';
    /** True only while settle() sets the expiry of held services. */
    private static bool $settling = false;

    /** @return array<string, string> labelled facts for the staff audit */
    public static function recorded($user, Invoice $current, object $dispute, string $key, ?string $previous, string $state, array $loss, ?Credit $credit): array
    {
        $prevented = $state === 'cleared' && DisputeRead::refunded($dispute);
        $facts = [];
        // The money is back, so the service stops with no bill. It keeps its paid-through date, so core terminates it by the
        // host's setting; Auto Pay goes off so the card is not charged again. What is held stays suspended as it is.
        if ($prevented) $facts = self::stop($user, $current, $dispute, $key, false, 'prevented',
            'Disputed payment refunded', 'We refunded your payment of %s after you disputed it.', self::release($current));
        if ($state === 'open') self::storeEvidenceDue($current, $dispute, $key);
        if (in_array($state, ['open', 'lost'], true) && !in_array($previous, ['open', 'lost'], true)) $facts = self::stop($user, $current, $dispute, $key, true, 'open',
            'Payment disputed', 'You disputed your payment of %s with your bank.');
        if ($loss['amount_minor']) $facts += self::bill($current, $key, $loss['amount_minor'], $credit);
        if (($fee = DisputeRead::fee($dispute, $current->currency_code)) !== null) {
            self::entry($current, $key)->update(['fee_minor' => $fee]);
            if ($loss['amount_minor']) Settlement::fee($current, $loss['key'], Money::fromMinorUnits($fee, $current->currency_code));
            $facts['dispute_fee'] = Money::display($fee, $current->currency_code, $current);
        }
        return $facts + self::settle((int) $user->id);
    }

    /** Also on a replay of an open dispute. Once evidence is submitted (under_review), none is due. */
    public static function storeEvidenceDue(Invoice $current, object $dispute, string $key): void
    {
        if (($dispute->status ?? null) === 'under_review') self::entry($current, $key)->update(['evidence_due_at' => null]);
        // Stripe sends 0 when the issuer takes no response, which is no deadline.
        elseif (is_int($due = $dispute->evidence_details->due_by ?? null) && $due > 0) {
            self::entry($current, $key)->update(['evidence_due_at' => $due]);
        }
    }

    /**
     * Suspends the invoice's active services, held while the dispute is open when $hold, then turns Auto Pay off and emails
     * once. $kept: services already suspended that stay so, named apart from what this suspends.
     */
    private static function stop($user, Invoice $current, object $dispute, string $key, bool $hold, string $kind, string $title, string $what, array $kept = []): array
    {
        $suspended = [];
        foreach (self::services($current) as $service) {
            // Suspending a domain does nothing at the registrar, and unsuspending one registers it again.
            if ($service->status !== Service::STATUS_ACTIVE || DomainsRenewal::isService($service)) continue;
            if ($hold) {
                // With no expiry, core's cron neither bills, suspends again nor terminates it while the dispute is open.
                // Core casts expires_at to a date. Read the stored timestamp to keep the paid hours.
                DB::table(self::HOLDS)->updateOrInsert(['service_id' => $service->id], ['held_at' => now(), 'paid_through' => $service->getRawOriginal('expires_at')]);
                $service->update(['status' => Service::STATUS_SUSPENDED, 'expires_at' => null]);
            } else {
                // Nothing ends this one: keeping the expiry lets core terminate it by the host's setting.
                $service->update(['status' => Service::STATUS_SUSPENDED]);
            }
            // After commit, so a rolled back recording suspends nothing. The dispute email replaces core's notice.
            DB::afterCommit(fn () => SuspendJob::dispatch($service, false));
            $suspended[] = $service->label;
        }
        $stopped = array_values(array_filter([$suspended ? 'suspended ' . implode(', ', $suspended) : null, $kept ? 'kept ' . implode(', ', $kept) . ' suspended' : null]));
        $autoPay = self::notify($user, $current, $dispute, $key, $kind, $title, $what, $stopped);
        return ['suspended' => implode(', ', $suspended) ?: 'None', 'auto_pay' => $autoPay] + ($kept ? ['kept_suspended' => implode(', ', $kept)] : []);
    }

    /** Turns Auto Pay off and emails the customer once for this dispute and kind: what happened and what we stopped. */
    private static function notify($user, Invoice $current, object $dispute, string $key, string $kind, string $title, string $what, array $stopped): string
    {
        $autoPay = Account::autoPayOn($user);
        Enrollment::disableAutoPay($user);
        if ($autoPay) $stopped[] = 'turned off Auto Pay';
        $amount = Money::display((int) $dispute->amount, $current->currency_code, $current);
        Outbox::queueNoticeAndMail(['kind' => 'ae_stripe_dispute_mail:' . $kind, 'source' => $key], [
            'user_id' => (int) $user->id, 'invoice_id' => (int) $current->id, 'title' => $title,
            'body' => sprintf($what, $amount) . ($stopped ? ' We ' . implode(' and ', $stopped) . '.' : '') . ' If this was a mistake, open a ticket.',
            'url' => route('tickets.create'), 'link_label' => 'Open a ticket']);
        return $autoPay ? 'Turned off' : 'Already off';
    }

    /**
     * Settles the account's holds from its disputes, after every dispute event and when a dispute bill is paid or
     * cancelled. Any dispute open: held services stay suspended with no expiry, so core cannot terminate them. None open
     * but a loss bill unpaid: they expire on the earliest such bill's due date, so the host's overdue settings apply.
     * Neither: they resume, and the update hook gives back the paid time they had left.
     */
    private static function settle(int $userId): array
    {
        $disputes = self::accountDisputes($userId);
        $open = in_array('open', array_column($disputes, 'state'), true);
        $bills = array_filter(array_map(fn ($dispute) => $dispute['state'] === 'lost' ? $dispute['bill_invoice_id'] : null, $disputes));
        $held = self::heldServices($userId)->lockForUpdate()->get();
        if ($open || $bills) {
            $expiry = $open ? null : Invoice::whereIn('id', $bills)->min('due_at');
            self::$settling = true;
            try {
                foreach ($held as $service) $service->update(['expires_at' => $expiry]);
            } finally {
                self::$settling = false;
            }
            return [];
        }
        foreach ($held as $service) {
            $service->update(['status' => Service::STATUS_ACTIVE]);
            DB::afterCommit(fn () => UnsuspendJob::dispatch($service));
        }
        return $held->isEmpty() ? [] : ['unsuspended' => $held->map(fn ($service) => $service->label)->implode(', ')];
    }

    /** Ends the hold on the invoice's held services, which stay suspended with their saved paid-through date: no provider job. */
    private static function release(Invoice $current): array
    {
        $released = [];
        foreach (self::services($current) as $service) {
            if (!$hold = self::hold($service)) continue;
            // The row first: the update hook keeps a held service's expiry empty.
            self::endHold($service);
            $service->update(['expires_at' => $hold->paidThrough]);
            $released[] = $service->label;
        }
        return $released;
    }

    /** Once per lost dispute: its bill. settle() then applies it to what is held. */
    private static function bill(Invoice $current, string $key, int $minor, ?Credit $credit): array
    {
        if (self::entry($current, $key)->whereNotNull('bill_invoice_id')->exists()) return [];
        // The loss already raised what a pending invoice owes.
        $bill = $current->status === Invoice::STATUS_PENDING ? $current : self::newBill($current, $minor);
        $facts = ['bill' => Staff::invoiceLabel($bill)];
        // Only credit this invoice sold, which it did once paid, and none bought since. Before the bill is linked, so settle() is the one that reports what resumes.
        if ($current->status === Invoice::STATUS_PAID && $current->items->contains(fn ($item) => $item->reference_type === Credit::class)
            && !Invoice::where('user_id', $current->user_id)->where('currency_code', $current->currency_code)->where('status', Invoice::STATUS_PAID)
                ->where('id', '>', $current->id)->whereHas('items', fn ($items) => $items->where('reference_type', Credit::class))->exists()
            && $used = Settlement::payFromCredit($bill, $minor, $credit)) $facts['used_credit'] = Money::display($used, $bill->currency_code, $bill);
        self::entry($current, $key)->update(['bill_invoice_id' => (int) $bill->id]);
        return $facts;
    }

    /** What staff do when Stripe gives back part of a loss already billed. The issued bill never changes by itself. */
    public static function returnedStep(Invoice $current, ?int $billId, string $amount): string
    {
        $bill = $billId ? Invoice::find($billId) : null;
        return match ($bill?->status) {
            Invoice::STATUS_PAID => "Refund $amount on invoice " . Staff::invoiceLabel($bill) . '.',
            // A loss on a pending invoice raised what that invoice owes, so the balance has already fallen.
            Invoice::STATUS_PENDING => $billId === (int) $current->id ? 'Its balance is already lower.'
                : "Add a credit note for $amount to invoice " . Staff::invoiceLabel($bill) . '.',
            default => 'No open bill asks for it.',
        };
    }

    /** A late win retires only the separate bill raised on loss. A paid bill stays paid so staff can refund its payment. */
    public static function retireBill($user, int $billId, array $receipt, ?Credit $credit): array
    {
        $bill = Invoice::whereKey($billId)->lockForUpdate()->first();
        if (!$bill) return [];
        abort_unless($bill->user_id === $user->id && $bill->currency_code === $receipt['currency_code'], 409);
        $facts = ['bill' => Staff::invoiceLabel($bill)];
        $bill->setRelation('transactions', $bill->transactions()->orderBy('id')->lockForUpdate()->get());
        $restored = Settlement::restoreBillCredit($user, $bill, $receipt, $credit);
        if ($restored) $facts['restored_credit'] = Money::display($restored, $bill->currency_code, $bill);
        if ($bill->status === Invoice::STATUS_PENDING) {
            abort_unless($bill->update(['status' => Invoice::STATUS_CANCELLED, 'cancellation_reason' => 'Dispute won']), 409);
        }
        return $facts;
    }

    /** A plain invoice for the lost amount, due after the configured invoice notice. No service line, so paying it renews nothing. */
    private static function newBill(Invoice $current, int $minor): Invoice
    {
        $bill = Invoice::create(['user_id' => $current->user_id, 'currency_code' => $current->currency_code,
            'status' => Invoice::STATUS_PENDING, 'due_at' => now()->addDays((int) config('settings.cronjob_invoice'))]);
        $bill->items()->create(['quantity' => 1, 'price' => Money::fromMinorUnits($minor, $current->currency_code),
            'description' => 'Bank reversed payment for invoice ' . Staff::invoiceLabel($current) . ' after a dispute']);
        return $bill;
    }

    /**
     * The one end of a hold, from the service update hook: a held service leaving Suspended by any path (settled, staff
     * unsuspend, an older renewal paid, cancelled) loses the mark and gets its expiry back. An edit that keeps it
     * Suspended while a dispute is open keeps the expiry empty.
     */
    public static function resumed(Service $service): void
    {
        if ($service->getOriginal('status') !== Service::STATUS_SUSPENDED || !$hold = self::hold($service)) return;
        if ($service->status === Service::STATUS_SUSPENDED) {
            // Core's edit form demands an expiry. While a dispute is open the hold keeps it empty, so core cannot terminate.
            if (!self::$settling && $service->getOriginal('expires_at') === null) $service->expires_at = null;
            return;
        }
        $paid = $hold->paidThrough;
        if (!$service->isDirty('expires_at')) {
            // Active again: the paid time left when the hold began, from today. Any other exit keeps its paid-through date,
            // and one with none before the hold has none again.
            $service->expires_at = match (true) {
                $paid === null => null,
                $service->status === Service::STATUS_ACTIVE => now()->addSeconds(max(0, $paid->getTimestamp() - $hold->heldAt->getTimestamp())),
                default => $paid,
            };
        }
        self::endHold($service);
    }

    public static function heldServices(int $userId): \Illuminate\Database\Eloquent\Builder
    {
        return Service::where('user_id', $userId)->whereIn('id', DB::table(self::HOLDS)->select('service_id'))->orderBy('id');
    }

    private static function hold(Service $service): ?HoldRow
    {
        $row = DB::table(self::HOLDS)->where('service_id', $service->id)->first();
        return $row ? new HoldRow(Carbon::parse($row->held_at), $row->paid_through === null ? null : Carbon::parse($row->paid_through)) : null;
    }

    private static function endHold(Service $service): void { DB::table(self::HOLDS)->where('service_id', $service->id)->delete(); }

    /** A dispute bill paid, cancelled or deleted settles its customer's holds, in the same transaction. */
    public static function billClosed(Invoice $invoice, bool $gone = false): void
    {
        // No dirty check: settling again changes nothing, so a later save of the closed bill does nothing.
        if (!$gone && !in_array($invoice->status, ['paid', 'cancelled'], true)) return;
        if (Ledger::receiptEntries()->where('bill_invoice_id', $invoice->id)->exists()) self::settle((int) $invoice->user_id);
    }

    /**
     * Each dispute on the account that took or holds money, oldest invoice first. A loss is closed once its bill is paid,
     * cancelled or deleted. Read-only, no provider call, safe inside the caller's transaction.
     * @return list<array{invoice_id: int, dispute: string, amount_minor: int, state: 'open'|'won'|'lost'|'closed', bill_invoice_id: ?int}>
     */
    public static function accountDisputes(int $userId): array
    {
        $disputes = [];
        foreach (Ledger::receiptRows()->leftJoin('invoices as bill', 'bill.id', '=', 'bill_invoice_id')->where('ae_stripe_receipts.user_id', $userId)
            ->where('kind', EntryKind::Dispute->value)->whereIn('state', ['open', 'won', 'lost'])->orderBy('ae_stripe_receipts.invoice_id')->orderBy('allocation_key')
            ->get(['ae_stripe_receipts.invoice_id', 'allocation_key', 'amount_minor', 'state', 'bill_invoice_id', 'bill.status as bill_status']) as $row) {
            // A bill staff deleted no longer asks for anything, so its loss is closed.
            $closed = $row->state === 'lost'
                && in_array($row->bill_status, [null, Invoice::STATUS_PAID, Invoice::STATUS_CANCELLED], true);
            $disputes[] = ['invoice_id' => (int) $row->invoice_id, 'dispute' => $row->allocation_key, 'amount_minor' => (int) $row->amount_minor,
                'state' => $closed ? 'closed' : $row->state, 'bill_invoice_id' => $row->bill_invoice_id ? (int) $row->bill_invoice_id : null];
        }
        return $disputes;
    }

    /** The earliest evidence due date, in epoch seconds, of these disputes on the invoice; null when Stripe gave none. */
    public static function evidenceDue(Invoice $invoice, array $disputeIds): ?int
    {
        $due = $disputeIds ? Ledger::receiptRows()->where('invoice_id', $invoice->id)->where('kind', EntryKind::Dispute->value)->whereIn('dispute_id', $disputeIds)->min('evidence_due_at') : null;
        return $due === null ? null : (int) $due;
    }

    /** The dispute's ledger row, by its key among the disputed invoice's receipts. */
    private static function entry(Invoice $current, string $key)
    {
        return Ledger::receiptEntries()->where('kind', EntryKind::Dispute->value)->where('allocation_key', $key)
            ->whereIn('payment_intent_id', Ledger::receiptHeaders()->where('invoice_id', $current->id)->select('intent_id'));
    }

    /**
     * The services the disputed invoice bills that its customer still owns, locked. An upgrade line names an upgrade, not a
     * service; a service staff moved to another customer stays theirs.
     */
    private static function services(Invoice $current): array
    {
        $ids = [];
        foreach ($current->items as $item) {
            if ($item->reference_type === (new Service)->getMorphClass() && $item->reference_id) $ids[(int) $item->reference_id] = (int) $item->reference_id;
        }
        return array_filter(PaymentLock::lockPaymentServices(array_values($ids)), fn ($service) => (int) $service->user_id === (int) $current->user_id);
    }
}
