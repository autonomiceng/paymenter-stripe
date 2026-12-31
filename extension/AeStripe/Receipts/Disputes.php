<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\{Account, Enrollment};
use Paymenter\Extensions\Gateways\AeStripe\Notices\{Outbox, Staff};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{PaymentLock, Settlement};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{DisputeRead, Money};

use App\Jobs\Server\{SuspendJob, UnsuspendJob};
use App\Models\{Credit, Invoice, Service, ServiceUpgrade};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A dispute is its ledger row: Stripe's id in dispute_id, the bank's reason as Stripe words it in dispute_reason (the
 * row's reason is our next step for staff), the date its reply is due in evidence_due_at and when that reply was first
 * seen sent in sent_at (epoch seconds), when Stripe was asked for all this in asked_at (epoch microseconds), the fee
 * Stripe took for it, which a win does not return, in fee_minor, and once lost, its bill's invoice id in
 * bill_invoice_id.
 * What a dispute does to the account. It runs once per new dispute state or amount, inside the locked recording, so a replay
 * changes nothing. Open, or lost when open was never recorded, suspends what the payment bought and holds its paid
 * term, turns Auto Pay off and emails the customer once. The hold is the account's: see settle(); Auto Pay stays off.
 * Prevention that refunded the cardholder suspends what the payment bought for good: the hold on it ends with the
 * service still suspended at its saved paid-through date. It turns Auto Pay off and emails the customer once.
 * Lost bills what Stripe kept once, and on a new invoice the host's dispute fee when Stripe charged one.
 */
final class Disputes
{
    /** A row per service the account's disputes hold; only this class reads or writes it. */
    private const HOLDS = 'ae_stripe_service_holds';
    /** Ledger states the bank has not closed: a dispute or an inquiry, which may still need a reply. */
    public const UNDECIDED = [DisputeRead::Open->value, DisputeRead::Inquiry->value];
    /** Prevention can include a refund, but the refund has its own row and the dispute counts no loss. */
    public const CLOSED_WITHOUT_LOSS = [DisputeRead::Won->value, DisputeRead::Cleared->value];
    public const CLOSED = [...self::CLOSED_WITHOUT_LOSS, DisputeRead::Lost->value];
    /** True only while settle() sets the expiry of held services. */
    private static bool $settling = false;

    /**
     * @param ?float $customerFee the host's setting, in the invoice's currency
     * @return array<string, string> labelled facts for the staff audit
     */
    public static function recorded($user, Invoice $current, object $dispute, string $key, ?string $previous, string $state, array $loss, ?float $customerFee): array
    {
        $prevented = $state === 'cleared' && DisputeRead::refunded($dispute);
        $facts = [];
        // The money is back, so the service stops with no bill. It keeps its paid-through date, so core terminates it by the
        // host's setting; Auto Pay goes off so the card is not charged again. What is held stays suspended as it is.
        if ($prevented) $facts = self::stop($user, $current, $dispute, $key, 'prevented', self::services($current));
        // An inquiry's reply does not answer the dispute it becomes, also one first seen decided.
        if ($previous === 'inquiry' && in_array($state, ['open', 'won', 'lost'], true)) self::entry($current, $key)->update(['sent_at' => null]);
        self::storeFacts($current, $dispute, $key, $state);
        if (in_array($state, ['open', 'lost'], true) && !in_array($previous, ['open', 'lost'], true)) {
            // A loss first seen with nothing kept still ends Auto Pay, but there is no bill to suspend hosting for.
            $services = $state === 'lost' && !$loss['amount_minor'] ? [] : self::services($current);
            $facts = self::stop($user, $current, $dispute, $key, $state, $services);
        }
        $fee = DisputeRead::fee($dispute, $current->currency_code);
        if ($loss['amount_minor']) $facts += self::bill($current, $key, $loss['amount_minor'], $fee ? Money::toMinorUnits($customerFee ?? 0, $current->currency_code) : 0);
        if ($fee !== null) {
            self::entry($current, $key)->update(['fee_minor' => $fee]);
            if ($loss['amount_minor']) Settlement::fee($current, $loss['key'], Money::fromMinorUnits($fee, $current->currency_code));
            $facts['stripe_fee'] = Money::display($fee, $current->currency_code, $current);
        }
        return $facts + self::settle((int) $user->id);
    }

    /**
     * What Stripe says of the dispute itself, also on a replay: the bank's reason once Stripe names one, and for an open
     * dispute or inquiry the date its reply is due (none once it is sent, or when Stripe names no date) and the time the
     * reply was first seen sent, which no later event of the same state moves.
     */
    public static function storeFacts(Invoice $current, object $dispute, string $key, string $state): void
    {
        $facts = is_string($dispute->reason ?? null) ? ['dispute_reason' => $dispute->reason] : [];
        if (in_array($state, self::UNDECIDED, true)) $facts['evidence_due_at'] = DisputeRead::due($dispute);
        if (DisputeRead::replied($dispute)) $facts['sent_at'] = DB::raw('coalesce(sent_at, ' . time() . ')');
        if ($facts) self::entry($current, $key)->update($facts);
    }

    /**
     * Suspends the selected active services, held unless prevention refunded the payment, then turns Auto Pay off and emails once.
     */
    private static function stop($user, Invoice $current, object $dispute, string $key, string $state, array $services): array
    {
        $hold = $state !== 'prevented';
        $kept = $hold ? [] : self::release($services);
        $suspended = $already = [];
        foreach ($services as $service) {
            // Suspending a domain does nothing at the registrar, and unsuspending one registers it again.
            if (DomainsRenewal::isService($service)) continue;
            // An earlier dispute, an unpaid bill or staff stopped it.
            if ($service->status === Service::STATUS_SUSPENDED) $already[] = self::serviceName($service);
            if ($service->status !== Service::STATUS_ACTIVE) continue;
            if ($hold) {
                // With no expiry, core's cron neither bills, suspends again nor terminates it while the dispute is open.
                // Core casts expires_at to a date. Read the stored timestamp to keep the paid hours.
                DB::table(self::HOLDS)->updateOrInsert(['service_id' => $service->id], ['held_at' => now(), 'paid_through' => $service->getRawOriginal('expires_at')]);
                $service->update(['status' => Service::STATUS_SUSPENDED, 'expires_at' => null]);
            } else {
                // Nothing ends this one: keeping the expiry lets core terminate it by the host's setting.
                $service->update(['status' => Service::STATUS_SUSPENDED]);
            }
            // Waits for the commit by the job's own flag, so a panel's queue hook can save the job in this transaction instead.
            // A rolled back recording suspends nothing either way. The dispute email replaces core's notice.
            SuspendJob::dispatch($service, false)->afterCommit();
            $suspended[] = self::serviceName($service);
        }
        $autoPay = Account::autoPayOn($user);
        Enrollment::disableAutoPay($user, null, Account::DISPUTED);
        $payment = Money::display((int) $dispute->amount, $current->currency_code, $current) . ' on ' . ReturnNotices::invoiceInWords($current);
        $words = [];
        // Only an open dispute says what the suspension waits for: one first seen lost is over, and none restarts a refunded service.
        $waits = $state === 'open' && !self::returnedInFull($current);
        if ($suspended) $words[] = implode(', ', $suspended) . (count($suspended) > 1 ? ' are' : ' is') . ' suspended' . ($waits ? ' while the payment is disputed.' : '.');
        if ($stays = array_values(array_unique([...$kept, ...$already]))) $words[] = implode(', ', $stays) . (count($stays) > 1 ? ' stay' : ' stays') . ' suspended.';
        if ($autoPay) $words[] = 'Auto Pay is off.';
        // Neither when only a domain was paid for and Auto Pay was off. Another cause may still hold a service this payment did not buy.
        if (!$words) $words[] = 'No service is suspended because of it.';
        $more = match (true) {
            $hold && $state === 'open' => "If this is a mistake, ask your bank to withdraw the dispute, then open a ticket.",
            !$hold && ($suspended || $kept) => "To keep the service, open a ticket and we'll send a new invoice.",
            default => '',
        };
        Outbox::queueNoticeAndMail(['kind' => 'ae_stripe_dispute_mail:' . ($hold ? 'open' : 'prevented'), 'source' => $key], [
            'user_id' => (int) $user->id, 'invoice_id' => (int) $current->id, 'title' => ($hold ? 'Payment disputed: ' : 'Disputed payment refunded: ') . $payment,
            'body' => implode(' ', $words), 'more' => $more, 'held' => $hold, 'url' => route('tickets.create'), 'link_label' => 'Open a ticket']);
        return ['suspended' => implode(', ', $suspended) ?: 'None', 'auto_pay' => $autoPay ? 'Turned off' : 'Already off']
            + ($kept ? ['kept_suspended' => implode(', ', $kept)] : []);
    }

    /** "Gold Web Hosting (example.com)": hosting by its domain, a domain by its name, anything else by its own label. */
    public static function serviceName(Service $service): string
    {
        $domain = DomainsRenewal::domain($service);
        return $domain === null || DomainsRenewal::isService($service) ? $domain ?? $service->label : $service->product?->name . ' (' . $domain . ')';
    }

    /**
     * Settles the account's holds from its disputes, after every dispute or refund recorded and when a dispute bill is paid
     * or cancelled. Any dispute open: held services stay suspended with no expiry, so core cannot terminate them. None open:
     * a service whose payment went back to the customer in full stays suspended at its paid-through date, and only its own
     * new invoice restarts it. The rest expire on the earliest unpaid loss bill's due date, so the host's overdue settings
     * apply, or with no such bill resume, and the update hook gives back the paid time they had left.
     */
    public static function settle(int $userId): array
    {
        // Usually no service is held at all, and a refund then locks none.
        if (!DB::table(self::HOLDS)->exists()) return [];
        $disputes = self::accountDisputesFor([$userId])[$userId];
        $open = in_array('open', array_column($disputes, 'state'), true);
        $bills = array_filter(array_map(fn ($dispute) => $dispute['state'] === 'lost' ? $dispute['bill_invoice_id'] : null, $disputes));
        $held = self::heldServices($userId)->lockForUpdate()->get();
        [$returned, $held] = $open ? [[], $held] : $held->partition(self::paymentReturned(...));
        $kept = self::release($returned);
        $facts = $kept ? ['kept_suspended' => implode(', ', $kept), 'kept_because' => 'Payment returned in full'] : [];
        if ($open || $bills) {
            $expiry = $open ? null : Invoice::whereIn('id', $bills)->min('due_at');
            self::$settling = true;
            try {
                foreach ($held as $service) $service->update(['expires_at' => $expiry]);
            } finally {
                self::$settling = false;
            }
            return $facts;
        }
        // The host's own update hook can keep a service off, as when staff suspended it.
        [$resumed, $off] = $held->partition(fn ($service) => $service->update(['status' => Service::STATUS_ACTIVE]) && $service->status === Service::STATUS_ACTIVE);
        foreach ($resumed as $service) UnsuspendJob::dispatch($service)->afterCommit();
        if ($resumed->isNotEmpty()) $facts['unsuspended'] = $resumed->map(self::serviceName(...))->implode(', ');
        if ($off->isNotEmpty()) $facts['not_resumed'] = $off->map(self::serviceName(...))->implode(', ');
        return $facts;
    }

    /** Whether the money for the service's current term went back in full, so only its own new invoice restarts it. */
    public static function paymentReturned(Service $service): bool
    {
        return ($paid = self::newestPaid($service)) && self::returnedInFull($paid);
    }

    /** The invoice that pays for the service now: a later renewal the customer paid outranks an older payment that went back. */
    private static function newestPaid(Service $service): ?Invoice
    {
        return Invoice::where('status', Invoice::STATUS_PAID)->whereRelation('items', ['reference_type' => $service->getMorphClass(), 'reference_id' => $service->id])->latest('id')->first();
    }

    /**
     * Whether everything paid on the invoice went back to the customer by refund or account credit. What a lost dispute took
     * counts as kept, because its bill covers it, unless that bill's own payment went back in full.
     */
    private static function returnedInFull(Invoice $invoice): bool
    {
        $rows = $invoice->transactions()->where('status', 'succeeded')->get()->reject(fn ($row) => str_starts_with($row->transaction_id ?? '', Ledger::LOSS));
        $kept = Ledger::netPaid($rows, $invoice->currency_code);
        // A bill is always newer than the invoice it replaces, so this ends.
        foreach (Ledger::receiptRows()->where('invoice_id', $invoice->id)->where('state', 'lost')->where('bill_invoice_id', '>', $invoice->id)->get(['bill_invoice_id', 'amount_minor']) as $loss) {
            $bill = Invoice::where('status', Invoice::STATUS_PAID)->where('user_id', $invoice->user_id)->find($loss->bill_invoice_id);
            if ($bill && self::returnedInFull($bill)) $kept -= $loss->amount_minor;
        }
        return $rows->contains('amount', '>', 0) && $kept <= 0;
    }

    /** Ends the hold on those services that are held, which stay suspended with their saved paid-through date: no provider job. */
    private static function release(iterable $services): array
    {
        $released = [];
        foreach ($services as $service) {
            if (!$hold = self::hold($service)) continue;
            // The row first: the update hook keeps a held service's expiry empty.
            self::endHold($service);
            $service->update(['expires_at' => $hold->paidThrough]);
            $released[] = self::serviceName($service);
        }
        return $released;
    }

    /** Once per lost dispute: its bill. settle() then applies it to what is held. */
    private static function bill(Invoice $current, string $key, int $minor, int $fee): array
    {
        if (self::entry($current, $key)->whereNotNull('bill_invoice_id')->exists()) return [];
        // The loss already raised what a pending invoice owes. It takes no dispute fee, which a late win could not cancel with it.
        $own = $current->status === Invoice::STATUS_PENDING;
        $bill = $own ? $current : self::newBill($current, $minor, $fee);
        self::entry($current, $key)->update(['bill_invoice_id' => (int) $bill->id]);
        return ['bill' => Staff::invoiceLabel($bill)] + ($fee && !$own ? ['dispute_fee' => Money::display($fee, $current->currency_code, $current)] : []);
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

    /** A plain invoice for the lost amount and any dispute fee, due after the configured invoice notice. No service line, so paying it renews nothing. */
    private static function newBill(Invoice $current, int $minor, int $fee): Invoice
    {
        $bill = Invoice::create(['user_id' => $current->user_id, 'currency_code' => $current->currency_code,
            'status' => Invoice::STATUS_PENDING, 'due_at' => now()->addDays((int) config('settings.cronjob_invoice'))]);
        $services = implode(', ', array_map(self::serviceName(...), self::services($current)));
        $reason = 'Bank reversed payment on ' . Staff::invoiceLabel($current);
        $bill->items()->create(['quantity' => 1, 'price' => Money::fromMinorUnits($minor, $current->currency_code),
            'description' => mb_strimwidth($reason . ($services === '' ? '' : ': ' . $services), 0, 255, '…')]);
        if ($fee) $bill->items()->create(['quantity' => 1, 'price' => Money::fromMinorUnits($fee, $current->currency_code), 'description' => 'Dispute fee']);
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
     * Each dispute on these accounts that took or holds money, oldest invoice first, by user id in the order given, from one
     * read. A loss is closed once its bill is paid, cancelled or deleted. No provider call, safe inside the caller's transaction.
     * @return array<int, list<array{invoice_id: int, dispute: string, amount_minor: int, state: 'open'|'won'|'lost'|'closed', bill_invoice_id: ?int}>>
     */
    public static function accountDisputesFor(iterable $userIds): array
    {
        $disputes = collect($userIds)->mapWithKeys(fn ($id) => [$id => []])->all();
        foreach (Ledger::receiptRows()->leftJoin('invoices as bill', 'bill.id', '=', 'bill_invoice_id')->whereIntegerInRaw('ae_stripe_receipts.user_id', array_keys($disputes))
            ->where('kind', EntryKind::Dispute->value)->whereIn('state', ['open', 'won', 'lost'])->orderBy('ae_stripe_receipts.invoice_id')->orderBy('allocation_key')
            ->get(['ae_stripe_receipts.user_id', 'ae_stripe_receipts.invoice_id', 'allocation_key', 'amount_minor', 'state', 'bill_invoice_id', 'bill.status as bill_status']) as $row) {
            // A bill staff deleted no longer asks for anything, so its loss is closed.
            $closed = $row->state === 'lost'
                && in_array($row->bill_status, [null, Invoice::STATUS_PAID, Invoice::STATUS_CANCELLED], true);
            $disputes[$row->user_id][] = ['invoice_id' => (int) $row->invoice_id, 'dispute' => $row->allocation_key, 'amount_minor' => (int) $row->amount_minor,
                'state' => $closed ? 'closed' : $row->state, 'bill_invoice_id' => $row->bill_invoice_id ? (int) $row->bill_invoice_id : null];
        }
        return $disputes;
    }

    /** Stable discovery pages; recent observations remain behind the five-minute cutoff. */
    public static function lostDisputes(int $afterAt, string $afterKey, int $limit): array
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        abort_unless($limit > 0, 409);
        $key = DB::connection()->getDriverName() === 'sqlite'
            ? "(payment_intent_id || ':' || allocation_key) COLLATE BINARY" : "BINARY CONCAT(payment_intent_id, ':', allocation_key)";
        return Ledger::receiptRows()->where('kind', EntryKind::Dispute->value)->where('state', 'lost')
            ->where('updated_at', '<=', time() - 300)
            ->where(fn ($q) => $q->where('updated_at', '>', $afterAt)
                ->orWhere(fn ($q) => $q->where('updated_at', $afterAt)->whereRaw("$key > ?", [$afterKey])))
            ->orderBy('updated_at')->orderByRaw($key)->limit($limit)
            ->get()->map(fn ($row) => (array) Ledger::receiptRow($row))->all();
    }

    /** Read-only: each invoice with an open dispute or inquiry that still needs a reply => its earliest due date (epoch seconds). */
    public static function evidenceDue(): array
    {
        return self::unanswered()->groupBy('ae_stripe_receipts.invoice_id')->selectRaw('ae_stripe_receipts.invoice_id, min(evidence_due_at) as due')
            ->pluck('due', 'invoice_id')->map(fn ($due): int => (int) $due)->all();
    }

    /** The open disputes and inquiries that still need a reply, one row each. */
    public static function unanswered()
    {
        return Ledger::receiptRows()->where('kind', EntryKind::Dispute->value)->whereIn('state', self::UNDECIDED)->whereNotNull('evidence_due_at');
    }

    /** Read-only: the invoices with a dispute or a bank inquiry still open, so a list can tell them from paid ones in one read. @return list<int> */
    public static function openDisputes(): array
    {
        return Ledger::invoicesWith([EntryKind::Dispute], self::UNDECIDED);
    }

    /** Read-only: the invoices with a lost dispute, for the same lists. @return list<int> */
    public static function lostDisputeInvoices(): array
    {
        return Ledger::invoicesWith([EntryKind::Dispute], ['lost']);
    }

    /** The dispute's ledger row, by its key among the disputed invoice's receipts. */
    private static function entry(Invoice $current, string $key)
    {
        return Ledger::receiptEntries()->where('kind', EntryKind::Dispute->value)->where('allocation_key', $key)
            ->whereIn('payment_intent_id', Ledger::receiptHeaders()->where('invoice_id', $current->id)->select('intent_id'));
    }

    /**
     * The services the disputed invoice paid for that its customer still owns, locked: those on its lines, directly or by a
     * paid upgrade, or for a dispute's own bill those of the invoice it replaced. A service staff moved to another customer
     * stays theirs.
     */
    private static function services(Invoice $current): array
    {
        // Back to the invoice it replaced, while that is the same customer's: staff can move an unpaid bill to someone else.
        while ($replaced = Ledger::receiptRows()->where('bill_invoice_id', $current->id)->where('invoice_id', '<', $current->id)->where('user_id', $current->user_id)->value('invoice_id')) {
            $current = Invoice::findOrFail($replaced);
        }
        $ids = [];
        foreach ($current->items as $item) {
            $id = match ($item->reference_type) {
                (new Service)->getMorphClass() => $item->reference_id,
                (new ServiceUpgrade)->getMorphClass() => $item->reference?->service_id,
                default => null,
            };
            if ($id) $ids[(int) $id] = (int) $id;
        }
        return array_filter(PaymentLock::lockPaymentServices(array_values($ids)), fn ($service) => (int) $service->user_id === (int) $current->user_id);
    }
}
