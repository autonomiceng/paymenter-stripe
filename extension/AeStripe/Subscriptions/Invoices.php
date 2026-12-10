<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Subscriptions;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentRead;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Reviews, Settlement};
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Consent;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Returns;

use App\Models\{InvoiceTransaction, Service, User};
use Illuminate\Support\Facades\{DB, Log};

/** Stripe subscription invoices: each bound to its Paymenter invoice, finalized and paid while the service can collect, and its payment recorded. */
final class Invoices
{
    public function __construct(private Client $client, private Returns $returns) {}

    private function subscriptionInvoices(Service $service, bool $pendingOnly = true): array
    {
        $invoices = [];
        $items = $service->invoiceItems();
        if ($pendingOnly) $items->whereHas('invoice', fn ($query) => $query->where('status', 'pending'));
        foreach ($items->get() as $item) {
            $invoices[$item->invoice->id] = $item->invoice;
        }
        return $invoices;
    }

    public function finalizeSubscriptionInvoice($stripeInvoice, Service $service): void
    {
        ExtensionLocks::provider('subscription:' . $service->user_id, function () use ($stripeInvoice, $service) {
            if (!$this->bindSubscriptionInvoice($stripeInvoice, $service)) return;
            if (!$this->subscriptionCanCollect($service)) return;
            $this->client->request('post', '/invoices/' . $stripeInvoice->id . '/finalize', [], 'finalize_' . $stripeInvoice->id);
            if (!$this->subscriptionCanCollect($service)) return;
            $this->client->request('post', '/invoices/' . $stripeInvoice->id . '/pay', [], 'pay_' . $stripeInvoice->id);
        });
    }

    private function subscriptionCanCollect(Service $service): bool
    {
        return ExtensionLocks::transaction('user:' . $service->user_id, function () use ($service) {
            $fresh = Service::where('id', $service->id)->lockForUpdate()->firstOrFail();
            return $fresh->user_id === $service->user_id && $fresh->subscription_id === $service->subscription_id
                && $fresh->subscription_id !== null && $fresh->status !== Service::STATUS_CANCELLED
                && !$fresh->cancellation()->exists();
        });
    }

    private function bindSubscriptionInvoice($stripeInvoice, Service $service): bool
    {
        $current = $this->client->request('get', '/invoices/' . $stripeInvoice->id);
        $property = 'ae_stripe_invoice_binding_' . $stripeInvoice->id;
        $claim = ExtensionLocks::transaction('user:' . $service->user_id, function () use ($stripeInvoice, $service, $current, $property) {
            $fresh = Service::where('id', $service->id)->lockForUpdate()->firstOrFail();
            abort_unless($fresh->user_id === $service->user_id && $fresh->subscription_id === $service->subscription_id, 409);
            if (!$fresh->subscription_id || $fresh->status === Service::STATUS_CANCELLED || $fresh->cancellation()->exists()) return null;
            $user = User::findOrFail($service->user_id);
            $stored = $user->properties()->where('key', $property)->first();
            $claim = $stored ? json_decode($stored->value, true, flags: JSON_THROW_ON_ERROR) : null;
            $invoices = $this->subscriptionInvoices($fresh);
            $bound = $current->metadata->ae_stripe_invoice_id ?? $claim['invoice_id'] ?? null;
            $invoice = $bound ? ($invoices[$bound] ?? null) : (count($invoices) === 1 ? reset($invoices) : null);
            if (!$invoice || strtolower($invoice->currency_code) !== strtolower($stripeInvoice->currency ?? '')) {
                Log::warning('AeStripe subscription invoice needs reconciliation', ['service_id' => $service->id]);
                return null;
            }
            if ($claim) abort_unless($claim['invoice_id'] === $invoice->id && $claim['service_id'] === $service->id, 409);
            else {
                $claim = ['key' => 'binding_' . bin2hex(random_bytes(16)), 'invoice_id' => $invoice->id, 'service_id' => $service->id];
                $user->properties()->updateOrCreate(['key' => $property], ['value' => json_encode($claim, JSON_THROW_ON_ERROR)]);
            }
            return $claim;
        });
        if (!$claim) return false;
        if (empty($current->metadata->ae_stripe_invoice_id)) $this->client->request('post', '/invoices/' . $stripeInvoice->id,
            ['metadata' => ['ae_stripe_invoice_id' => $claim['invoice_id']]], $claim['key']);
        return true;
    }

    public function recordSubscriptionPayment($stripeInvoice)
    {
        if (($stripeInvoice->parent->type ?? null) !== 'subscription_details') return;
        $subscriptionId = $stripeInvoice->parent->subscription_details->subscription ?? null;
        if (!$subscriptionId) { Reviews::recordSubscriptionReview($stripeInvoice, 'Subscription missing'); return; }
        $payments = $this->client->request('get', '/invoice_payments', ['invoice' => $stripeInvoice->id]);
        $paymentIds = [];
        $paidAmount = null;
        foreach ($payments->data ?? [] as $entry) {
            if (($entry->payment->type ?? null) === 'payment_intent' && !empty($entry->payment->payment_intent)) {
                if (($entry->status ?? 'paid') !== 'paid') continue;
                $paymentIds[] = $entry->payment->payment_intent;
                $paidAmount = $entry->amount_paid ?? null;
            }
        }
        if (count($paymentIds) !== 1 || ($paidAmount !== null && $paidAmount !== $stripeInvoice->amount_paid)) {
            Reviews::recordSubscriptionReview($stripeInvoice, 'Payment list incomplete or split');
            return;
        }
        $paymentId = $paymentIds[0];
        // Expand before settlement locks; no optional charge request belongs inside them.
        $intent = $this->client->request('get', '/payment_intents/' . $paymentId, ['expand' => ['latest_charge']]);
        abort_unless($intent->id === $paymentId && IntentRead::classify($intent) === IntentRead::Succeeded, 409);
        $seed = Service::where('subscription_id', $subscriptionId)->first();
        if (!$seed) { Reviews::recordSubscriptionReview($stripeInvoice, 'Service missing'); return; }
        $settled = InvoiceTransaction::where('transaction_id', $paymentId)->where('status', 'succeeded')->first();
        $invoiceId = $stripeInvoice->metadata->ae_stripe_invoice_id ?? null;
        $invoice = $settled?->invoice ?? ($invoiceId ? $seed->invoiceItems()->where('invoice_id', $invoiceId)->first()?->invoice : null);
        if (!$invoice) { Reviews::recordSubscriptionReview($stripeInvoice, 'Invoice binding missing or unrelated'); return; }
        abort_unless($invoice->user_id === $seed->user_id, 409);

        PaymentLock::withPaymentLock($invoice, function ($user, $invoice) use ($stripeInvoice, $subscriptionId, $paymentId, $intent, $seed) {
            $service = PaymentLock::lockPaymentServices([$seed->id])[$seed->id] ?? null;
            if ($service?->subscription_id !== $subscriptionId) {
                Reviews::recordSubscriptionReview($stripeInvoice, 'Service missing');
                return;
            }
            abort_unless($service->user_id === $user->id, 409);
            if (PaymentLock::lockedTransactions($invoice->transactions()->where('transaction_id', $paymentId), 'succeeded')) {
                Reviews::schedulePaymentReviewAlert($invoice, $paymentId);
                return;
            }
            if (!$service->invoiceItems()->where('invoice_id', $invoice->id)->first()) {
                Reviews::recordSubscriptionReview($stripeInvoice, 'Invoice binding missing or unrelated');
                return;
            }
            // Subscription metadata owns the local binding.
            $intent->metadata = (object) ['invoice_id' => $invoice->id];
            if (strtolower($invoice->currency_code) !== strtolower($stripeInvoice->currency ?? '')) {
                Log::warning('AeStripe subscription payment currency mismatch', ['service_id' => $service->id]);
                Reviews::recordPaymentReview($invoice, $intent, 'currency mismatch');
                return;
            }
            Settlement::capture($user, $invoice, $intent, $stripeInvoice->id,
                fn (?string $key = null) => DB::afterCommit(fn () => $this->returns->processReceiptReturns($invoice, $paymentId, $key)));
            DB::afterCommit(fn () => Consent::enrollAfterPayment($intent));
        }, missingInvoice: fn () => Reviews::recordSubscriptionReview($stripeInvoice, 'Invoice missing'));
    }
}
