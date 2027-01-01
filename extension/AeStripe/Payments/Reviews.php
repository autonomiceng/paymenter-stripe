<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use App\Exceptions\DisplayException;
use App\Models\{Audit, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\EntryKind;

/**
 * Payments that wait for staff: the attempt hold, the review records and their staff notices. A review stays open until staff mark it
 * resolved. It is keyed by its payment, or by `checkout:`, `refund:`, `dispute:` or `returned:` and what it is about, a refund also by its state.
 */
final class Reviews
{
    public const REFUND_OR_CREDIT = 'Check Stripe, then choose a refund or account credit.';
    /** A payment this gateway did not start, which only staff can tie to the invoice; recorded under its id, it is not listed again. */
    public const UNRECORDED = 'Stripe shows a successful payment %s of %s, started %s, that names this invoice but is not recorded here';
    public const CHECK_UNRECORDED = 'Before changing the invoice, check in Stripe that this payment was made to this store for this invoice, amount '
        . 'and currency, and was not refunded or disputed. If it is real and not already on the invoice, record it there with no gateway and '
        . 'that Stripe payment ID as its Transaction ID, so it is not listed again.';

    /** The one review of a payment that is recorded here. */
    public const RETURN_EVIDENCE = 'inconsistent payment return evidence';
    public const CHECK_CHECKOUT = 'Verify the customer, amount and currency in Stripe before cancelling or recording this payment.';

    /** The hold and its staff review notice commit together. */
    public static function storePaymentHold($invoice, object $attempt, string $reason): void
    {
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($attempt, $reason) {
            if (Attempt::find($user, $current)?->key !== $attempt->key) return;
            Attempt::hold($current, $reason);
            self::sendAttemptReview($current);
        });
    }

    public static function sendAttemptReview($invoice): void
    {
        PaymentLock::withPaymentLock($invoice, function ($user, $current) {
            $attempt = Attempt::find($user, $current);
            if ($attempt?->state !== AttemptState::Hold) return;
            $identity = ['kind' => 'ae_stripe_attempt_review', 'source' => $attempt->key];
            if (!Outbox::queued($identity)) Audit::create(['event' => 'ae_stripe_attempt_review', 'auditable_type' => $current->getMorphClass(),
                'auditable_id' => $current->id, 'old_values' => [], 'new_values' => [
                    'attempt_key' => $attempt->key, 'reason' => $attempt->reason,
                    'confirm_key' => Attempt::confirmKey($attempt),
                    'resolution' => 'Check Stripe on the invoice to resolve this payment.',
                ]]);
            Outbox::queuePaymentNotices($identity, Staff::staffPaymentNotices('invoice', [
                'title' => 'Stripe payment needs review',
                'body' => 'Invoice ' . Staff::invoiceLabel($current) . ': ' . $attempt->reason,
                'url' => Staff::adminInvoiceUrl($current),
            ]));
        });
    }

    /** A staff statement cannot release a claimed send or a payment still waiting for its result. */
    public static function requireNoFundsToRelease($invoice, object $attempt): void
    {
        $id = $attempt->intent_id;
        $blocked = $id
            ? self::paymentReview($id, $invoice->id) || InvoiceTransaction::where('transaction_id', $id)->whereIn('status', ['processing', 'succeeded'])->exists()
            : $attempt->step !== null || $invoice->transactions()->where('status', 'processing')->exists();
        if ($blocked) throw new DisplayException('This payment may still hold money. Restore access to its Stripe account and account for the funds first.');
    }

    /** What staff settle by hand and no receipt can show. Its key names one event, so a repeat adds nothing and a later event is a new item. */
    public static function openItem($invoice, string $key, string $reason): void
    {
        DB::table('ae_stripe_payment_reviews')->insertOrIgnore(['intent_id' => $key, 'invoice_id' => $invoice->id, 'reason' => $reason, 'created_at' => time()]);
    }

    /**
     * A refund that couldn't be recorded, as one item for the state it is in: 0 pending, 1 completed, 2 failed. A further state
     * replaces the item, resolved or not, and the same one again adds nothing. The caller holds the invoice lock.
     *
     * @return bool false when a further state is known, so this is a delayed read
     */
    public static function openRefund($invoice, string $id, int $step, string $reason): bool
    {
        $keys = array_map(fn (int $state): string => EntryKind::Refund->value . ":$id:$state", [0, 1, 2]);
        $known = ExtensionLocks::currentRead(DB::table('ae_stripe_payment_reviews')->whereIn('intent_id', $keys))->pluck('intent_id')->all();
        $reached = array_key_last(array_intersect($keys, $known)) ?? -1;
        if ($reached >= 0 && $reached < $step) DB::table('ae_stripe_payment_reviews')->where('intent_id', $keys[$reached])->delete();
        if ($reached < $step) self::openItem($invoice, $keys[$step], $reason);
        return $reached <= $step;
    }

    /**
     * Read-only: the reviews staff haven't marked resolved, oldest first. One of a payment that wasn't recorded ends once staff
     * record it, one of a checkout also once its payment has a review, and one whose payment is on hold is settled with Check Stripe.
     *
     * @return list<object> intent_id (its key), invoice_id, reason, created_at
     */
    public static function openItems(?int $invoiceId = null): array
    {
        $open = DB::table('ae_stripe_payment_reviews')->whereNull('accounted_at')->when($invoiceId, fn ($query) => $query->where('invoice_id', $invoiceId))
            ->orderBy('created_at')->orderBy('intent_id')->get(['intent_id', 'invoice_id', 'reason', 'created_at']);
        if ($open->isEmpty()) return [];
        $held = Attempt::held()->pluck('intent_id')->filter()->all();
        $payments = $open->pluck('intent_id')->map(self::paymentId(...));
        $recorded = InvoiceTransaction::whereIn('transaction_id', $payments)->where('status', 'succeeded')->pluck('transaction_id')->all();
        $reviewed = DB::table('ae_stripe_payment_reviews')->whereIn('intent_id', $payments)->pluck('intent_id')->all();
        return $open->reject(fn (object $item): bool => in_array($item->intent_id, $held, true)
            || $item->reason !== self::RETURN_EVIDENCE && in_array(self::paymentId($item->intent_id), $recorded, true)
            || self::ofCheckout($item->intent_id) && in_array(self::paymentId($item->intent_id), $reviewed, true))->values()->all();
    }

    /** What an item is about: `payment`, `refund` or `dispute`. */
    public static function kind(string $key): string
    {
        return match (strstr($key, ':', true)) {
            EntryKind::Refund->value => EntryKind::Refund->value, EntryKind::Dispute->value, 'returned' => EntryKind::Dispute->value, default => 'payment',
        };
    }

    /** An invoice's open items in words, each with its payment's page at Stripe if it is about one. @return list<array{key: string, words: string, url: ?string, since: int}> */
    public static function openOn(Invoice $invoice): array
    {
        return array_map(function (object $item): array {
            $checkout = self::ofCheckout($item->intent_id);
            $payment = $checkout || !str_contains($item->intent_id, ':');
            $next = match (true) {
                !$payment => '', $checkout => self::CHECK_CHECKOUT,
                str_starts_with($item->reason, strstr(self::UNRECORDED, '%', true)) => self::CHECK_UNRECORDED, default => self::REFUND_OR_CREDIT,
            };
            return ['key' => $item->intent_id, 'words' => $payment ? ucfirst($item->reason) . '. ' . $next : $item->reason,
                'url' => $payment ? Staff::paymentUrl(self::paymentId($item->intent_id)) : null, 'since' => (int) $item->created_at];
        }, self::openItems($invoice->id));
    }

    /** Staff settled it by hand. This moves no money, and a payment marked here is never recorded by itself later. A checkout that succeeds later is a new item. */
    public static function resolveItem(Invoice $invoice, string $key, string $note): void
    {
        $actor = Auth::user();
        abort_unless($actor?->role_id && $actor->hasPermission('admin.invoices.view') && $actor->hasPermission('admin.invoices.update'), 403);
        $note = trim($note);
        abort_unless($note !== '' && strlen($note) <= 1000, 422);
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($actor, $key, $note) {
            $item = self::paymentReview($key, $current->id);
            abort_unless($item && Attempt::find($user, $current)?->intent_id !== $key, 409);
            if ($item->accounted_at !== null) return; // A replay of the same resolution.
            DB::table('ae_stripe_payment_reviews')->where('intent_id', $key)->update(['accounted_at' => time()]);
            Audit::create(['event' => 'ae_stripe_review_resolved', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
                'user_type' => $actor->getMorphClass(), 'user_id' => $actor->id, 'old_values' => [],
                'new_values' => ['review' => $key, 'reason' => $item->reason, 'note' => $note]]);
        });
    }

    /** Under the invoice lock, a verified cancellation can retire its own processing row but never another payment. */
    public static function requireCancellationMatch($invoice, object $intent): void
    {
        if (self::paymentReview($intent->id, $invoice->id)) Rules::paymentReconcileMessage();
        $rows = InvoiceTransaction::where('transaction_id', $intent->id)->whereIn('status', ['processing', 'succeeded']);
        foreach (PaymentLock::lockedTransactions($rows) as $row) {
            if (($row->status->value ?? $row->status) !== 'processing' || (int) $row->invoice_id !== (int) $invoice->id
                || $row->gateway?->extension !== 'AeStripe') Rules::paymentReconcileMessage();
        }
    }

    public static function paymentReview(string $intentId, $invoiceId = null): ?object
    {
        $query = DB::table('ae_stripe_payment_reviews')->where('intent_id', $intentId);
        if ($invoiceId !== null) $query->where('invoice_id', $invoiceId);
        return ExtensionLocks::currentRead($query)->first();
    }

    // An open checkout can still succeed. Reserve the unprefixed review and alert for the payment itself.
    private static function checkoutKey(string $intentId): string
    {
        return 'checkout:' . $intentId;
    }

    private static function ofCheckout(string $key): bool
    {
        return str_starts_with($key, self::checkoutKey(''));
    }

    private static function paymentId(string $key): string
    {
        return self::ofCheckout($key) ? substr($key, strlen(self::checkoutKey(''))) : $key;
    }

    public static function checkoutReviewed(string $intentId, int $invoiceId): bool
    {
        $query = DB::table('ae_stripe_payment_reviews')->where('invoice_id', $invoiceId)
            ->whereIn('intent_id', [$intentId, self::checkoutKey($intentId)]);
        return ExtensionLocks::currentRead($query)->exists();
    }

    public static function accountFunds($invoice, object $attempt): void
    {
        // A partial payment can go straight from a hold to staff accounting, without a prior settlement review.
        DB::table('ae_stripe_payment_reviews')->upsert(['intent_id' => $attempt->intent_id, 'invoice_id' => $invoice->id,
            'reason' => $attempt->reason, 'created_at' => time(), 'accounted_at' => time()], ['intent_id'], ['accounted_at']);
    }

    public static function recordPaymentReview($invoice, $intent, string $reason, string $resolution = self::REFUND_OR_CREDIT,
        bool $unfinishedCheckout = false): void
    {
        // The caller holds the user and invoice locks. Keep one staff record and alert per invoice and review key.
        if (in_array($reason, ['customer mismatch', 'currency mismatch', 'invoice not pending'], true)) {
            if (Attempt::find($invoice->user, $invoice)?->intent_id === $intent->id) Attempt::hold($invoice, $reason);
        }
        $key = $unfinishedCheckout ? self::checkoutKey($intent->id) : $intent->id;
        $identity = ['kind' => 'ae_stripe_payment_review', 'source' => $key . ':' . $invoice->id];
        // A conflicting invoice gets its own alert but cannot take over this payment's review.
        if (!DB::table('ae_stripe_payment_reviews')->insertOrIgnore(['intent_id' => $key, 'invoice_id' => $invoice->id,
            'reason' => $reason, 'created_at' => time()]) && (self::paymentReview($key, $invoice->id) || Outbox::queued($identity))) return;
        Audit::create([
            'event' => 'ae_stripe_payment_review',
            'auditable_type' => $invoice->getMorphClass(), 'auditable_id' => $invoice->id,
            'old_values' => [],
            'new_values' => [
                'payment_intent_id' => $intent->id,
                'amount_minor' => $intent->amount_received,
                'currency' => $intent->currency ?? '', 'reason' => $reason,
                'resolution' => $resolution,
            ],
        ]);
        Outbox::queuePaymentNotices($identity, Staff::staffPaymentNotices('invoice', [
            'title' => 'Stripe payment needs review', 'url' => Staff::adminInvoiceUrl($invoice),
            'body' => 'Invoice ' . Staff::invoiceLabel($invoice) . ': ' . $reason . '. ' . $resolution,
        ]));
    }
}
