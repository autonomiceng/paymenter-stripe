<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Client, ErrorRead, Money, Settings, Turn};
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;

use App\Models\{Audit, InvoiceTransaction};
use Illuminate\Support\Facades\{Cache, DB, Log};

/** The Stripe fee of each payment: read from its balance transaction, recorded once on its native row. */
final class Fees
{
    public function __construct(private Client $client) {}

    private function feeRows()
    {
        return DB::table('ae_stripe_payment_fees');
    }

    /** Schedule even if the charge webhook already exhausted its retries before staff posted this payment. */
    public function schedule(string $id): void
    {
        $this->feeRows()->insertOrIgnore(['payment_intent_id' => $id, 'created_at' => time(), 'due_at' => time()]);
    }

    public function retryPaymentFees(): void
    {
        if (!Settings::gatewayQuery()->exists()) return;
        $started = time();
        while (time() - $started < Turn::SECONDS && $row = $this->feeRows()->where('due_at', '<=', $started)
            ->orderBy('due_at')->orderBy('created_at')->limit(1)->get()[0] ?? null) {
            // Moved before the read, so a fee Stripe never supplies, or one that ends the run, cannot keep a readable one waiting.
            $this->recheckAt($row, time() + 3600);
            try {
                $transaction = InvoiceTransaction::where('transaction_id', $row->payment_intent_id)->first();
                if (!$transaction?->invoice || ($transaction->gateway->extension ?? null) !== 'AeStripe') {
                    // Staff removed the payment, so there is no transaction to hold its fee.
                    $this->feeRows()->where('payment_intent_id', $row->payment_intent_id)->delete();
                    continue;
                }
                if ($this->recordPaymentFee($row->payment_intent_id, $transaction)?->stopsRun()) break;
            } catch (\Throwable $e) {
                ErrorRead::report($e, 'payment fee retry', ['invoice_id' => ($transaction ?? null)?->invoice?->id]);
                if (time() - $row->created_at < 72 * 3600) continue;
                // The failed transaction rolled back. Alert staff under the fee row lock.
                try {
                    ExtensionLocks::transaction('gateway', function () use ($row) {
                        $current = $this->feeRows()->where('payment_intent_id', $row->payment_intent_id)->lockForUpdate()->first();
                        $invoice = InvoiceTransaction::where('transaction_id', $row->payment_intent_id)->first()?->invoice;
                        if ($current && $invoice) $this->alertMissingFee($row->payment_intent_id, $invoice);
                    });
                } catch (\Throwable $failure) { report($failure); }
            }
        }
    }

    private function recheckAt(object $row, int $due): void
    {
        $this->feeRows()->where('payment_intent_id', $row->payment_intent_id)->update(['due_at' => $due]);
    }

    /** The fee row keeps the deadline. Only the previous delay lives in cache, longer than the longest wait. */
    private function schedulePendingFee(object $row, object $transaction, ?ErrorRead $error): void
    {
        $key = 'ae-stripe-fee-delay:' . $transaction->id;
        try {
            $previous = Cache::get($key);
            if ($error) {
                $delay = $previous ? min(86400, 2 * $previous) : 300;
                Cache::put($key, $delay, 2 * 86400);
            } else {
                if (!$previous) return;
                Cache::forget($key);
                $delay = 3600;
            }
        } catch (\Throwable) {
            // A cache outage must still leave an hourly check on the fee row.
            $delay = 3600;
        }
        $this->recheckAt($row, time() + $delay);
        if ($error && empty($previous)) {
            Log::warning('AeStripe payment fee read will retry', ['invoice_id' => $transaction->invoice_id] + $error->context());
        }
    }

    public function feeSettlementExpected(string $paymentId): bool
    {
        $intent = $this->client->request('get', '/payment_intents/' . $paymentId);
        abort_unless(($intent->id ?? null) === $paymentId, 409);
        if (Reviews::paymentReview($paymentId, $intent->metadata->invoice_id ?? null)) return false;
        // Only a payment this gateway created is ever settled here.
        return isset($intent->metadata->invoice_id, $intent->metadata->ae_stripe_gateway);
    }

    public function recordChargeFee($charge): bool
    {
        $paymentId = $charge->payment_intent ?? null;
        if (!$paymentId || !($charge->paid ?? false) || ($charge->status ?? null) !== 'succeeded') return false;
        $transaction = InvoiceTransaction::where('transaction_id', $paymentId)->first();
        if (!$transaction) {
            // Retry only a payment whose local settlement is still expected.
            if ($this->feeSettlementExpected($paymentId)) abort(409);
            return false;
        }
        if (($transaction->gateway->extension ?? null) !== 'AeStripe') return false;
        $this->recordPaymentFee($paymentId, $transaction);
        return true;
    }

    /** Returns the error when Stripe could not be read. The fee then stays pending. */
    private function recordPaymentFee(string $paymentId, InvoiceTransaction $transaction): ?ErrorRead
    {
        // A recorded native fee, zero included, is final; a pending row is the only other fee state.
        if ($transaction->fee !== null) {
            $this->feeRows()->where('payment_intent_id', $paymentId)->delete();
            return null;
        }
        $balance = $error = null;
        try {
            $intent = $this->client->request('get', '/payment_intents/' . $paymentId, ['expand' => ['latest_charge.balance_transaction']]);
            abort_unless(($intent->id ?? null) === $paymentId, 409);
            $balance = is_object($intent->latest_charge->balance_transaction ?? null) ? $intent->latest_charge->balance_transaction : null;
        } catch (\Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException $e) {
            $error = $e->error;
        }
        PaymentLock::withPaymentLock($transaction->invoice, function ($user, $invoice) use ($paymentId, $balance, $error) {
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
                $row = (object) ['payment_intent_id' => $paymentId, 'created_at' => time(), 'due_at' => time()];
                $this->feeRows()->insert((array) $row);
            }
            try {
                $fee = $balance ? self::paymentFeeAmount($balance, $invoice->currency_code) : null;
            } catch (\InvalidArgumentException $e) {
                report($e);
                $fee = null;
            }
            if ($fee === null) {
                $this->schedulePendingFee($row, $current, $error);
                if (time() - $row->created_at >= 72 * 3600) $this->alertMissingFee($paymentId, $invoice, $error);
                return;
            }
            Settlement::fee($invoice, $paymentId, $fee);
            $this->feeRows()->where('payment_intent_id', $paymentId)->delete();
        });
        return $error;
    }

    /** A balance transaction's fee in the invoice currency. Throws on a fee or rate Stripe should never send. */
    public static function paymentFeeAmount($balance, string $currency): float
    {
        if (($balance->fee ?? 0) < 0) throw new \InvalidArgumentException('Invalid balance transaction fee');
        return Money::fromBalance($balance, 'fee', $currency);
    }

    private function alertMissingFee(string $paymentId, $invoice, ?ErrorRead $error = null): void
    {
        $identity = ['kind' => 'ae_stripe_fee_review', 'source' => $paymentId];
        if (Outbox::queued($identity)) return;
        $step = $error?->accessRefused() ? Refusals::ACCESS_REFUSED : 'The panel keeps checking Stripe and records the fee automatically.';
        $notices = Staff::staffPaymentNotices('invoice', [
            'title' => 'Stripe fee pending',
            'url' => Staff::adminInvoiceUrl($invoice),
            'body' => 'Invoice ' . Staff::invoiceLabel($invoice) . '. The payment went through. ' . $step,
        ]);
        if (!$notices) return;
        Audit::create([
            'event' => $identity['kind'], 'auditable_type' => $invoice->getMorphClass(), 'auditable_id' => $invoice->id,
            'old_values' => [], 'new_values' => ['payment_intent_id' => $paymentId, 'invoice_id' => $invoice->id, 'next_step' => $step],
        ]);
        Outbox::queuePaymentNotices($identity, $notices);
    }
}
