<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Notices;

use App\Enums\InvoiceTransactionStatus;
use App\Models\{Audit, Invoice, InvoiceTransaction, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\{CardLimits, ExtensionLocks};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Refusals, Reviews};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\{Disputes, EntryKind, Ledger, Reversals};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Money, RefusedAccess, Settings};

/**
 * What needs staff now, for a page or an email of the host: facts, never words. A row is there while its problem is, and its
 * key stays the same. It reads saved records only, never Stripe, so it may run every minute. Refunds to review are apart,
 * in `Reversals::refundReviews()`.
 */
final class NeedsStaff
{
    /** A dispute or bank inquiry waits for a reply, due at `due`. `at_stripe`: it has no receipt here, so staff can answer it only there. */
    public const DISPUTE = 'dispute_reply_due';
    /** Stripe refuses the key, or only the `requests` its permissions leave out. */
    public const ACCESS = 'access_refused';
    /** Nobody knows whether this charge took money, so its invoice cannot be charged. */
    public const CHARGE = 'charge_unknown';
    /** The card issuer reported a payment as likely fraud. It ends with a full refund or a dispute, and after a week staff have decided to keep it. */
    public const FRAUD = 'fraud_warning';

    /** A renewal's first automatic payment never happened, and Auto Pay won't try it again. */
    public const RENEWAL_MISSED = 'renewal_missed';
    /** A later look at a renewal's failed payment ended the tries that were left. */
    public const RENEWAL_STOPPED = 'renewal_stopped';
    /** A dispute was won after its invoice was cancelled or its loss was paid again, so staff decide what goes back. */
    public const DISPUTE_WON = 'dispute_won_review';
    /** So many cards failed that customers who never paid can't use a new one until `until`. */
    public const NEW_CARDS = 'new_cards_paused';

    /** Money at Stripe that isn't recorded here, or came back from a dispute. One row for all of an invoice's, until staff mark each resolved. */
    public const REVIEWS = 'open_reviews';

    public const FRAUD_DAYS = 7;
    private const ORPHAN_DAYS = 7;
    /** No reply is due this long after its dispute, so older reports need no read. */
    private const DISPUTE_DAYS = 180;

    /** What Stripe reported on a payment without a record of its own to keep it on. */
    public const OTHER_DISPUTE = 'ae_stripe_other_dispute';
    public const FRAUD_WARNING = 'ae_stripe_fraud_warning';

    /**
     * Keeps the latest facts of one report, on the gateway's audit, and runs $notify with them. No facts: it needs nobody any
     * more, which is kept too. An answer Stripe was asked for before the kept one ($asked, epoch microseconds) does neither.
     */
    public static function keep(string $event, string $id, array $facts, int $asked, callable $notify): void
    {
        // The caller can hold a payment's locks, and one transaction takes one scope.
        DB::afterCommit(fn () => ExtensionLocks::transaction('gateway', function () use ($event, $id, $facts, $asked, $notify): void {
            $latest = self::latest($event)[$id] ?? null;
            if ($latest && ($latest->new_values['asked'] ?? 0) > $asked) return;
            $values = ['stripe_id' => $id, 'asked' => $asked] + $facts;
            // The same facts again are no new event.
            if ($latest && self::facts($latest) === $facts) $latest->update(['new_values' => $values]);
            else {
                $gateway = Settings::gatewayQuery()->firstOrFail();
                Audit::create(['event' => $event, 'auditable_type' => $gateway->getMorphClass(), 'auditable_id' => $gateway->id,
                    'old_values' => [], 'new_values' => $values]);
            }
            $notify();
        }));
    }

    /** @return array<string, Audit> the latest report by Stripe id */
    private static function latest(string $event, ?int $days = null): array
    {
        $gateway = Settings::gatewayQuery()->first();
        if (!$gateway) return [];
        return Audit::where('auditable_type', $gateway->getMorphClass())->where('auditable_id', $gateway->id)->where('event', $event)
            ->when($days, fn ($query) => $query->where('created_at', '>', now()->subDays($days)))->orderBy('id')->get(['id', 'new_values'])
            ->keyBy(fn (Audit $audit): string => $audit->new_values['stripe_id'])->all();
    }

    private static function facts(Audit $audit): array
    {
        return array_diff_key($audit->new_values, ['stripe_id' => 0, 'asked' => 0]);
    }

    /** @return array<string, array<string, mixed>> the reports that still need somebody */
    private static function kept(string $event, int $days): array
    {
        return array_filter(array_map(self::facts(...), self::latest($event, $days)));
    }

    /** @return list<array{code: string, key: string, invoice_id: ?int, amount: ?string, due: ?int, url: string, requests?: list<string>, at_stripe?: bool, until?: int, since?: ?int, count?: int, kind?: ?string, paid_again?: bool}> */
    public static function read(): array
    {
        return [...self::access(), ...self::disputes(), ...self::wonDisputes(), ...self::charges(), ...self::fraud(), ...self::renewals(), ...self::newCards(), ...self::reviews()];
    }

    private static function row(string $code, string $key, ?Invoice $invoice, ?string $amount, ?int $due = null, ?string $url = null): array
    {
        return ['code' => $code, 'key' => $key, 'invoice_id' => $invoice?->id, 'amount' => $amount, 'due' => $due, 'url' => $url ?? Staff::adminInvoiceUrl($invoice)];
    }

    private static function access(): array
    {
        $requests = RefusedAccess::now();
        if ($requests === null || !$gateway = Settings::gatewayQuery()->first()) return [];
        return [self::row(self::ACCESS, $requests ? 'permission' : 'key', null, null, url: url('/admin/gateways/' . $gateway->id . '/edit')) + ['requests' => $requests]];
    }

    private static function disputes(): array
    {
        $rows = [];
        $open = Disputes::unanswered()->get(['dispute_id', 'ae_stripe_receipts.invoice_id', 'amount_minor', 'currency_code', 'evidence_due_at']);
        $invoices = self::invoices($open->pluck('invoice_id'));
        foreach ($open as $case) {
            $invoice = $invoices[$case->invoice_id];
            $rows[] = self::row(self::DISPUTE, $case->dispute_id, $invoice, Money::display((int) $case->amount_minor, $case->currency_code, $invoice), (int) $case->evidence_due_at) + ['at_stripe' => false];
        }
        if ($other = self::kept(self::OTHER_DISPUTE, self::DISPUTE_DAYS)) {
            // A payment recorded since then has its own row for the dispute.
            $other = array_diff_key($other, Ledger::receiptEntries()->whereIn('dispute_id', array_keys($other))->pluck('dispute_id', 'dispute_id')->all());
        }
        $invoices = self::invoices(array_column($other, 'invoice_id'));
        foreach ($other as $id => $facts) $rows[] = self::row(self::DISPUTE, $id, $invoices[$facts['invoice_id']] ?? null, $facts['amount'], $facts['due'], $facts['url']) + ['at_stripe' => true];
        return $rows;
    }

    private static function wonDisputes(): array
    {
        $won = Reversals::wonReviews();
        $invoices = self::invoices(array_column($won, 'invoice_id'));
        return array_map(fn (object $case): array => self::row(self::DISPUTE_WON, $case->dispute_id, $invoice = $invoices[$case->invoice_id],
            Money::display((int) $case->amount_minor, $case->currency_code, $invoice)) + ['paid_again' => $case->paid_again], $won);
    }

    /** Until the invoice is paid or closed. A payment on its way may still pay it. `since` is when staff were first told, so a host can tell it from what they settled before. */
    private static function renewals(): array
    {
        $stopped = Attempt::stopped();
        if ($stopped->isEmpty()) return [];
        $missed = Outbox::staffTold(Refusals::MISSED, $stopped->keys());
        $failed = Outbox::staffTold(Refusals::REFUSED, $stopped->filter());
        $codes = $stopped->map(fn (?string $payment, int $id): ?string => match (true) {
            array_key_exists($id, $missed) => self::RENEWAL_MISSED, array_key_exists($payment ?? '', $failed) => self::RENEWAL_STOPPED, default => null,
        })->filter();
        $rows = [];
        foreach (Invoice::with('currency', 'items', 'adjustmentNotes', 'transactions')->findMany($codes->keys()) as $invoice) {
            if ($invoice->remaining <= 0 || $invoice->transactions->contains('status', InvoiceTransactionStatus::Processing)) continue;
            $rows[] = self::row($codes[$invoice->id], (string) $invoice->id, $invoice, Money::display(Money::toMinorUnits($invoice->remaining, $invoice->currency_code), $invoice->currency_code, $invoice))
                + ['since' => $codes[$invoice->id] === self::RENEWAL_MISSED ? $missed[$invoice->id] : $failed[$stopped[$invoice->id]]];
        }
        return $rows;
    }

    private static function newCards(): array
    {
        $until = CardLimits::pausedUntil();
        $gateway = $until === null ? null : Settings::gatewayQuery()->first();
        return $gateway ? [self::row(self::NEW_CARDS, 'paused', null, null, url: url('/admin/gateways/' . $gateway->id . '/edit')) + ['until' => $until]] : [];
    }

    /**
     * The key stands for every item of the newest second, so another one on the same invoice is a new row and not one staff
     * already set aside. Settling an older item keeps the row.
     */
    private static function reviews(): array
    {
        $items = collect(Reviews::openItems())->groupBy('invoice_id');
        $rows = [];
        foreach (self::invoices($items->keys()) as $id => $invoice) {
            $kinds = $items[$id]->map(fn (object $item): string => Reviews::kind($item->intent_id))->unique();
            $newest = $items[$id]->where('created_at', $items[$id]->max('created_at'));
            $rows[] = self::row(self::REVIEWS, "$id:" . sha1($newest->pluck('created_at', 'intent_id')->toJson()), $invoice, null)
                + ['count' => $items[$id]->count(), 'kind' => $kinds->count() === 1 ? $kinds->first() : null];
        }
        return $rows;
    }

    private static function charges(): array
    {
        $held = Attempt::held();
        $invoices = self::invoices($held->pluck('invoice_id'));
        $recent = self::recentlyDeleted($held->reject(fn ($attempt) => isset($invoices[$attempt->invoice_id])));
        $rows = [];
        foreach ($held as $attempt) {
            $invoice = $invoices[$attempt->invoice_id] ?? null;
            if (!$invoice && !in_array($attempt->key, $recent, true)) continue;
            // The amount is in the currency it was charged in. Staff can change the invoice's until it has a receipt.
            $currency = json_decode($attempt->request, true)['create']['currency'] ?? $invoice?->currency_code;
            $rows[] = self::row(self::CHARGE, $attempt->key, $invoice, $attempt->amount_minor === null || $currency === null ? null
                : Money::display((int) $attempt->amount_minor, $currency, $invoice), url: $invoice ? null : Staff::paymentUrl($attempt->intent_id));
        }
        return $rows;
    }

    /**
     * Staff can release a charge only on its invoice. Once that is deleted, alone or with its customer, Stripe is the place to
     * look, and a week long enough. A deletion without an audit counts from the start of the charge.
     *
     * @return list<string> the keys of the charges that still count
     */
    private static function recentlyDeleted(\Illuminate\Support\Collection $orphans): array
    {
        if ($orphans->isEmpty()) return [];
        $since = now()->subDays(self::ORPHAN_DAYS);
        $deleted = fn (string $model, string $column): array => Audit::where('auditable_type', (new $model)->getMorphClass())
            ->whereIn('auditable_id', $orphans->pluck($column))->where('event', 'deleted')->where('created_at', '>', $since)->pluck('auditable_id')->all();
        $invoices = $deleted(Invoice::class, 'invoice_id');
        $users = $deleted(User::class, 'user_id');
        return $orphans->filter(fn ($attempt) => $attempt->created_at > $since->getTimestamp()
            || in_array($attempt->invoice_id, $invoices) || in_array($attempt->user_id, $users))->pluck('key')->all();
    }

    private static function fraud(): array
    {
        if (!$warnings = self::kept(self::FRAUD_WARNING, self::FRAUD_DAYS)) return [];
        $payments = array_column($warnings, 'payment_id');
        // A refund that failed, or gave back only a part, leaves money at risk.
        $answered = [...Ledger::receiptEntries()->whereIn('payment_intent_id', $payments)->where('kind', EntryKind::Dispute->value)->pluck('payment_intent_id'),
            ...InvoiceTransaction::whereIn('transaction_id', $payments)->whereColumn('refunded_amount', '>=', 'amount')->pluck('transaction_id')];
        $warnings = array_filter($warnings, fn (array $facts): bool => !in_array($facts['payment_id'], $answered, true));
        $invoices = self::invoices(array_column($warnings, 'invoice_id'));
        $rows = [];
        foreach ($warnings as $id => $facts) $rows[] = self::row(self::FRAUD, $id, $invoice = $invoices[$facts['invoice_id']] ?? null, $facts['amount'],
            url: $invoice ? null : Staff::paymentUrl($facts['payment_id']));
        return $rows;
    }

    private static function invoices(iterable $ids)
    {
        return Invoice::with('currency')->findMany(collect($ids)->filter()->unique())->keyBy('id');
    }
}
