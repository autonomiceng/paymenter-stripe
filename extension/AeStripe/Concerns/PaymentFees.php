<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Money;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;

use App\Helpers\ExtensionHelper;
use App\Models\{Audit, InvoiceTransaction};
use Illuminate\Support\Facades\DB;

trait PaymentFees
{
    public function installed()
    {
        $this->upgraded();
    }

    public function upgraded($oldVersion = null)
    {
        app(\Illuminate\Database\Migrations\Migrator::class)->run(base_path('extensions/Gateways/AeStripe/database/migrations'));
    }

    private function feeRows()
    {
        return DB::table('ae_stripe_payment_fees');
    }

    public function retryPaymentFees(): void
    {
        if (!Bundled::gatewayEnabled()) return;
        foreach ($this->feeRows()->orderBy('created_at')->limit(100)->get() as $row) {
            try {
                $transaction = InvoiceTransaction::where('transaction_id', $row->payment_intent_id)->first();
                if (!$transaction?->invoice || ($transaction->gateway->extension ?? null) !== 'AeStripe') {
                    // Staff removed the payment, so there is no transaction to hold its fee.
                    $this->feeRows()->where('payment_intent_id', $row->payment_intent_id)->delete();
                    continue;
                }
                $this->recordChargeFee((object) ['payment_intent' => $row->payment_intent_id, 'paid' => true, 'status' => 'succeeded']);
            } catch (\Throwable $e) {
                report($e);
                if (time() - $row->created_at < 72 * 3600) continue;
                // The failed transaction rolled back. Past the deadline, staff record the fee.
                try {
                    ExtensionLocks::transaction('gateway', function () use ($row) {
                        $current = $this->feeRows()->where('payment_intent_id', $row->payment_intent_id)->lockForUpdate()->first();
                        $invoice = InvoiceTransaction::where('transaction_id', $row->payment_intent_id)->first()?->invoice;
                        if ($current && $invoice) $this->stopPaymentFee($row->payment_intent_id, $invoice);
                    });
                } catch (\Throwable $failure) { report($failure); }
            }
        }
    }

    private function feeSettlementExpected($charge, string $paymentId): bool
    {
        $intent = $this->client->request('get', '/payment_intents/' . $paymentId);
        abort_unless(($intent->id ?? null) === $paymentId, 409);
        if (Audit::where('event', 'ae_stripe_payment_review')->where('new_values->payment_intent_id', $paymentId)->first()) return false;
        $invoiceId = $charge->invoice ?? $intent->invoice ?? null;
        if (is_object($invoiceId)) $invoiceId = $invoiceId->id ?? null;
        if (!$invoiceId && !isset($intent->metadata->invoice_id)) {
            $payments = $this->client->request('get', '/invoice_payments', [
                'payment' => ['type' => 'payment_intent', 'payment_intent' => $paymentId],
                'status' => 'paid', 'limit' => 2,
            ]);
            if (($payments->has_more ?? false) || !is_array($payments->data ?? null) || count($payments->data) !== 1) return false;
            $payment = $payments->data[0];
            if (($payment->status ?? null) !== 'paid' || ($payment->payment->type ?? null) !== 'payment_intent'
                || ($payment->payment->payment_intent ?? null) !== $paymentId) return false;
            $invoiceId = $payment->invoice ?? null;
            if (is_object($invoiceId)) $invoiceId = $invoiceId->id ?? null;
        }
        if ($invoiceId && Audit::where('event', 'ae_stripe_subscription_review')
            ->where('new_values->stripe_invoice_id', $invoiceId)->first()) return false;
        if (isset($intent->metadata->invoice_id) && Bundled::ownsWebhookObject($intent, 'charge.succeeded')) return true;
        if (!$invoiceId) return false;
        $invoice = $this->client->request('get', '/invoices/' . $invoiceId);
        return ($invoice->parent->type ?? null) === 'subscription_details'
            && isset($invoice->metadata->ae_stripe_invoice_id) && Bundled::ownsWebhookObject($invoice, 'charge.succeeded');
    }

    private function recordChargeFee($charge): bool
    {
        $paymentId = $charge->payment_intent ?? null;
        if (!$paymentId || !($charge->paid ?? false) || ($charge->status ?? null) !== 'succeeded') return false;
        $transaction = InvoiceTransaction::where('transaction_id', $paymentId)->first();
        if (!$transaction) {
            // Retry only a payment whose local settlement is still expected.
            if ($this->feeSettlementExpected($charge, $paymentId)) abort(409);
            return false;
        }
        if (($transaction->gateway->extension ?? null) !== 'AeStripe') return false;
        // A recorded native fee, zero included, is final; a pending row is the only other fee state.
        if ($transaction->fee !== null) {
            $this->feeRows()->where('payment_intent_id', $paymentId)->delete();
            return true;
        }
        $pending = $this->feeRows()->where('payment_intent_id', $paymentId)->get()[0] ?? null;
        $balance = null;
        if (!$pending || time() - $pending->created_at < 72 * 3600) {
            try {
                $intent = $this->client->request('get', '/payment_intents/' . $paymentId, ['expand' => ['latest_charge.balance_transaction']]);
                abort_unless(($intent->id ?? null) === $paymentId, 409);
                $balance = is_object($intent->latest_charge->balance_transaction ?? null) ? $intent->latest_charge->balance_transaction : null;
            } catch (\Illuminate\Http\Client\RequestException | \Illuminate\Http\Client\ConnectionException $e) {
                report($e);
            }
        }
        PaymentLock::withPaymentLock($transaction->invoice, function ($user, $invoice) use ($paymentId, $balance) {
            $current = PaymentLock::lockedTransactions(InvoiceTransaction::where('transaction_id', $paymentId))[0] ?? null;
            abort_unless(($current->gateway->extension ?? null) === 'AeStripe'
                && $current->invoice->id === $invoice->id, 409);
            // Every insert of a fee row holds this owner lock, so a plain read finds it, and only an existing row is locked.
            // A locking read of a missing key locks the gap two payments then insert into, and they deadlock.
            $row = $this->feeRows()->where('payment_intent_id', $paymentId)->first()
                ? $this->feeRows()->where('payment_intent_id', $paymentId)->lockForUpdate()->first() : null;
            if ($current->fee !== null) {
                if ($row) $this->feeRows()->where('payment_intent_id', $paymentId)->delete();
                return;
            }
            if (!$row) {
                $row = (object) ['payment_intent_id' => $paymentId, 'created_at' => time()];
                $this->feeRows()->insert((array) $row);
            }
            if (time() - $row->created_at >= 72 * 3600) {
                $this->stopPaymentFee($paymentId, $invoice);
                return;
            }
            try {
                $fee = $balance ? $this->paymentFeeAmount($balance, $invoice->currency_code) : null;
            } catch (\InvalidArgumentException $e) {
                report($e);
                return;
            }
            if ($fee === null) return;
            // Fees do not change the balance, including a reopened invoice with a held receipt.
            $this->writeNativeTransaction($invoice, fn () => ExtensionHelper::addPaymentFee($paymentId, $fee), true);
            $this->feeRows()->where('payment_intent_id', $paymentId)->delete();
        });
        return true;
    }

    private function paymentFeeAmount($balance, string $currency): float
    {
        if (!is_int($balance->fee ?? null) || $balance->fee < 0
            || !is_string($balance->currency ?? null) || !preg_match('/^[a-z]{3}$/i', $balance->currency)) {
            throw new \InvalidArgumentException('Invalid balance transaction fee');
        }
        $fee = Money::fromMinorUnits($balance->fee, $balance->currency);
        if (strtolower($balance->currency) === strtolower($currency)) return $fee;
        $rate = $balance->exchange_rate ?? null;
        if (!is_numeric($rate) || !is_finite((float) $rate) || $rate <= 0) {
            throw new \InvalidArgumentException('Invalid exchange rate');
        }
        return Money::fromMinorUnits(Money::toMinorUnits($fee / $rate, $currency), $currency);
    }

    private function stopPaymentFee(string $paymentId, $invoice): void
    {
        $audit = Audit::create([
            'event' => 'ae_stripe_fee_review', 'auditable_type' => $invoice->getMorphClass(), 'auditable_id' => $invoice->id,
            'old_values' => [], 'new_values' => ['payment_intent_id' => $paymentId, 'invoice_id' => $invoice->id,
                'next_step' => 'Check the invoice Audit Log and the balance transaction in Stripe. Record the verified fee on the original transaction.'],
        ]);
        Outbox::queuePaymentNotices($audit, Staff::staffPaymentNotices('invoice', [
            'title' => 'Stripe payment fee needs review',
            'url' => Staff::adminInvoiceUrl($invoice),
            'body' => Staff::invoiceNoticeBody('fee', 'Fee missing on invoice ' . Staff::invoiceLabel($invoice) . '.',
                'Stripe fee missing for invoice ' . Staff::invoiceLabel($invoice) . ', PaymentIntent ' . $paymentId
                    . '. Check the invoice Audit Log and the balance transaction in Stripe.'),
        ]));
        $this->feeRows()->where('payment_intent_id', $paymentId)->delete();
    }
}
