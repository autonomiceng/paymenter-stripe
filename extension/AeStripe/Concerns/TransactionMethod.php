<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use App\Models\InvoiceTransaction;
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\{DB, Log};

trait TransactionMethod
{
    private function prepareTransactionMethod($invoice, $intent, string $status)
    {
        $charge = $intent->latest_charge ?? null;
        // This read only avoids optional I/O. Settlement repeats its checks under locks.
        if (!is_string($charge) || !in_array($status, ['succeeded', 'processing', 'failed'], true)
            || (!empty($intent->customer) && $intent->customer !== $invoice->user->properties()->where('key', 'stripe_id')->first()?->value)
            || strtolower($invoice->currency_code) !== strtolower($intent->currency ?? '')
            || ($status === 'succeeded' && !in_array($invoice->status, ['pending', 'paid'], true))
            || InvoiceTransaction::where('transaction_id', $intent->id)->where('status', 'succeeded')->exists()) return $intent;
        $existing = InvoiceTransaction::where('transaction_id', $intent->id)->first();
        // Failure can be recorded from confirmation while its locks are already held.
        // The error's embedded method is enough there; optional reads must not extend the lock.
        if ($status === 'failed') {
            $stored = $existing ? DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $existing->id)->first() : null;
            if (DB::transactionLevel() > 0 || !empty($stored->failure_reason) && !empty($stored->label)) return $intent;
        }
        // A failed attempt may replace this label before success acquires its locks.
        if ($status === 'processing' && $existing && DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $existing->id)->exists()) return $intent;
        if (is_string($charge) && preg_match('/^(?:ch|py)_[a-zA-Z0-9]+$/D', $charge)) {
            try {
                $charge = $this->client->request('get', '/charges/' . $charge);
            } catch (ConnectionException | RequestException $e) {
                Log::warning('AeStripe transaction method lookup failed', ['invoice_id' => $invoice->id]);
                return $intent;
            }
        }
        $prepared = clone $intent;
        $prepared->latest_charge = $charge;
        return $prepared;
    }
}
