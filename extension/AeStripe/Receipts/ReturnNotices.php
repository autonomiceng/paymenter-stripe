<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

use Paymenter\Extensions\Gateways\AeStripe\{DomainsRenewal, ExtensionLocks, TransactionMethods};
use Paymenter\Extensions\Gateways\AeStripe\Cards\Details;
use Paymenter\Extensions\Gateways\AeStripe\Notices\{Outbox, Staff};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Money;

use App\Models\{Audit, Invoice, InvoiceTransaction, Service};

/** What a recorded return says, once per outcome: its audit, the customer's notice and email, and the staff notice. `Returns` decides the outcome. */
final class ReturnNotices
{
    public const UNVERIFIED = 'Could not verify the return. Check Stripe access and this payment in the invoice Audit Log. Automatic checks continue. Do not send another refund or credit.';
    public const UNKNOWN = 'The refund outcome is unknown. Check this payment in Stripe and the invoice Audit Log. Do not send another refund or credit.';
    public const ACTION = 'Complete the refund instructions in Stripe. Do not issue account credit while this refund is open.';

    /** Staff evidence for a held return: our own refund, then each recorded Stripe refund and dispute. No manual refund step. */
    public static function heldReturnReason(array $receipt, iterable $reversals, array $own): string
    {
        $money = fn ($amount) => Money::display((int) $amount, $receipt['currency']);
        $found = array_map(fn ($r) => 'refund ' . $r->id . ' (' . $money($r->amount ?? 0) . ', ' . ($r->status ?? 'unknown') . ')', $own);
        foreach ($reversals as $row) {
            $found[] = $row->kind . ' ' . Ledger::stripeId($row) . ' (' . (EntryKind::from($row->kind) === EntryKind::Refund ? $money($row->amount_minor) . ', ' : '') . $row->state . ')';
        }
        return 'Stripe shows ' . ($found ? implode(', ', $found) : 'a disputed or changed charge') . ' on this payment. '
            . 'Checks continue automatically. Do not send another refund or credit.';
    }

    /**
     * What a whole-invoice return was for, from the invoice's charged items: "<first>[ and N other items]".
     * A return records no invoice lines, so a partial return, or any payment that differs from the items (debit note,
     * partial payment, overpayment), names nothing.
     */
    private static function wholeInvoice(Invoice $invoice, array $receipt, string $key): ?string
    {
        // Only a return of everything this payment received, when that payment was exactly the items, covers every item.
        if ($key === 'excess' || $receipt['allocations'][$key]['amount_minor'] !== $receipt['received_minor']) return null;
        // The items' total: the invoice total also counts the credit note this refund has already posted.
        if ($receipt['received_minor'] !== $invoice->items->sum(fn ($item) => Money::toMinorUnits($item->price, $receipt['currency']) * (int) $item->quantity)) return null;
        $named = $invoice->items->filter(fn ($item) => $item->price > 0)->map(fn ($item) => self::itemName($item, $invoice))->filter()->values();
        if ($named->isEmpty()) return null;
        $others = count($named) - 1;
        return $named[0]
            . match ($others) { 0 => '', 1 => ' and 1 other item', default => ' and ' . $others . ' other items' };
    }

    /**
     * "Gold Web Hosting (example.com)" for a service, which the line's own text repeats with its term; else that text. Also
     * once staff moved the service to another customer: its present name can be their domain.
     */
    private static function itemName($item, Invoice $invoice): string
    {
        $service = $item->reference;
        return $service instanceof Service && (int) $service->user_id === (int) $invoice->user_id
            ? Disputes::serviceName($service) : rtrim(trim((string) $item->description), '.');
    }

    /**
     * The customer's words for a refund Stripe confirmed: the amount in the title, and where it went and for what in the text.
     * $order: what the cancelled order it returns was for, when known. $items: what was billed, when all of it is returned.
     */
    private static function refundSent($user, $current, array $receipt, int $minor, ?string $order = null, ?string $items = null): array
    {
        $payment = InvoiceTransaction::where('transaction_id', $receipt['payment_intent_id'])->where('invoice_id', $current->id)->first();
        $card = Details::endingIn($payment ? TransactionMethods::recorded($payment)['label'] ?? null : null) ?? 'your payment method';
        $amount = Money::display($minor, $receipt['currency'], $current);
        $invoice = self::invoiceInWords($current);
        return ['user_id' => $user->id, 'invoice_id' => $current->id, 'url' => route('invoices.show', $current), 'title' => 'Refund sent: ' . $amount,
            'body' => 'Refunded to ' . $card . ' for ' . (($for = $order ?? $items) === null ? '' : $for . ', ') . $invoice . '.'
                . ($order === null ? '' : ' The order was cancelled.')];
    }

    /**
     * A refund made in Stripe sends the mail of a refund made here. Both name the Stripe refund as their source, so one that
     * a return is later matched to sends nothing more. Dispute prevention's own mail says what else it did, in either order.
     */
    public static function queueOutsideRefundMail($user, $current, array $receipt, string $refundId, int $minor): void
    {
        self::queueReturnMail('refunded', $refundId, self::refundSent($user, $current, $receipt, $minor));
    }

    /** "invoice INV-179", or "invoice #179" where the number is digits only. */
    public static function invoiceInWords($invoice): string
    {
        $number = (string) ($invoice->number ?: $invoice->id);
        return 'invoice ' . (preg_match('/^[0-9]+$/D', $number) ? '#' : '') . $number;
    }

    private static function queueReturnMail(string $state, string $source, array $notice): void
    {
        Outbox::queueMail(['kind' => 'ae_stripe_return_mail:' . $state, 'source' => $source], $notice);
    }

    /**
     * $unavailable: Stripe could not answer, so only staff are told. $needsAction: Stripe asks for a step on the refund, so
     * staff are told while the return is still pending. $facts: what the return did to dispute holds.
     */
    public static function queueReceiptReturn($user, $current, array $receipt, string $key, bool $unavailable, bool $needsAction = false, array $facts = []): void
    {
        $a = $receipt['allocations'][$key];
        $id = $receipt['payment_intent_id'];
        $outcome = ['payment_intent_id' => $id, 'allocation' => $key, 'state' => $a['state'],
            'reason' => $a['reason'] ?? '', 'staff_only' => (int) $unavailable];
        // Even a void return with no recipients has a recorded outcome.
        $entry = Ledger::receiptEntry($id, EntryKind::Allocation, $key);
        $noticeKey = hash('sha256', json_encode($outcome, JSON_THROW_ON_ERROR));
        if ((ExtensionLocks::currentRead($entry)->first()->notice_key ?? null) === $noticeKey) return;
        $entry->update(['notice_key' => $noticeKey]);
        Audit::create(['event' => 'ae_stripe_receipt_return', 'auditable_type' => $current->getMorphClass(), 'auditable_id' => $current->id,
            'old_values' => [], 'new_values' => $outcome + $a + $facts]);
        $kind = 'ae_stripe_receipt_return:' . $a['state'];
        $source = $a['refund_id'] ?? $a['key'];
        $amount = Money::display($a['amount_minor'], $receipt['currency'], $current);
        if (!$unavailable && $a['state'] !== 'void') {
            // Pending until Stripe confirms the refund. A review, or a step Stripe asks staff to take on a pending refund,
            // needs review: its own notice, so a refund already said to be pending still tells the customer.
            $said = $a['state'] === 'pending' && $needsAction ? 'review' : $a['state'];
            $whole = self::wholeInvoice($current, $receipt, $key);
            // The invoice's owner returns money only for an order it closed (docs/receipt-returns.md), so its return means the
            // order was cancelled. Excess and staff refunds have other reasons. A renewal line has no service to name it.
            $order = null;
            if ($key !== 'excess' && !Ledger::isStaffReturn($key)) {
                $line = DomainsRenewal::cancelledOrder($current, $a['amount_minor'], $receipt['currency']);
                $order = ($line ? self::itemName($line, $current) : '') ?: $whole;
            }
            $invoice = self::invoiceInWords($current);
            $notice = $said === 'refunded' ? self::refundSent($user, $current, $receipt, $a['amount_minor'], $order, $whole)
                : ['user_id' => $user->id, 'invoice_id' => $current->id, 'url' => route('invoices.show', $current)] + match ($said) {
                'credited' => ['title' => $amount . ' added to account credit', 'body' => 'Your payment method didn\'t accept the refund for ' . ($whole === null ? '' : $whole . ', ') . $invoice . '.'],
                'pending' => ['title' => 'Refund pending', 'body' => $amount . ' for ' . $invoice . ' should reach your payment method in 5 to 10 business days.'],
                default => ['title' => 'Refund needs review', 'body' => 'We\'re reviewing your ' . $amount . ' refund for ' . $invoice . '.'],
            };
            Outbox::queuePaymentNotices(['kind' => 'ae_stripe_receipt_return:' . $said, 'source' => $source], [$notice]);
            if (in_array($a['state'], ['refunded', 'credited'], true)) self::queueReturnMail($a['state'], $source, $notice);
        }
        if ($a['state'] === 'review' || $needsAction) {
            $identity = ['kind' => $kind . ':detail:' . hash('sha256', $a['reason'] ?? ''), 'source' => $source];
            $title = 'Payment return needs review';
            // Detailed Stripe evidence belongs in the invoice audit, never in a bell.
            $body = in_array($a['reason'], [self::UNVERIFIED, self::UNKNOWN, self::ACTION], true) ? $a['reason'] : Ledger::REVIEW_REFUND;
        } elseif (Ledger::isStaffReturn($key) && in_array($a['state'], ['credited', 'void'], true)) {
            $identity = ['kind' => $kind, 'source' => $a['key']];
            $title = $a['state'] === 'credited' ? 'Refund added as account credit' : 'Refund stopped';
            $body = $a['state'] === 'credited'
                ? "The refund failed, so the customer received $amount in account credit. Do not send another refund or credit."
                : $a['reason'];
        } else return;
        Outbox::queuePaymentNotices($identity, Staff::staffPaymentNotices('invoice', [
            'title' => $title, 'url' => Staff::adminInvoiceUrl($current),
            'body' => 'Invoice ' . Staff::invoiceLabel($current) . '. ' . $body]));
    }
}
