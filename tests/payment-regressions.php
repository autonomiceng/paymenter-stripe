<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, Gateway, Invoice, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\{DB, Http, Log};

(function () use ($gateway) {
    $oldRows = Invoice::$rows;
    $oldEnabled = Gateway::$enabled;
    $oldAudits = Audit::$rows;
    Gateway::$enabled = true;
    $first = clone Invoice::$row;
    $first->id = 212;
    $second = clone $first;
    $second->id = 213;
    Invoice::$rows[$first->id] = $first;
    Invoice::$rows[$second->id] = $second;
    $settled = (object) ['id' => 'pi_review_invoice_identity', 'status' => 'succeeded', 'customer' => 'cus_foreign',
        'amount' => 2000, 'amount_received' => 1250, 'currency' => 'usd',
        'metadata' => (object) ['invoice_id' => $first->id, 'ae_stripe_gateway' => '1']];
    $before = ExtensionHelper::$applications;
    $records = count(Audit::$rows);
    foreach ([$first, $second] as $invoice) {
        $settled->metadata->invoice_id = $invoice->id;
        $gateway->webhook(eventRequest($settled));
        $gateway->webhook(eventRequest($settled));
    }
    $reviews = array_slice(Audit::$rows, $records);
    check(DB::$tables['ae_stripe_payment_reviews'][$settled->id]['invoice_id'] === $first->id,
        'A changed invoice cannot take over the payment review');
    check(count($reviews) === 2 && array_column($reviews, 'auditable_id') === [$first->id, $second->id],
        'The same refused PaymentIntent retains one review on each invoice');
    check(ExtensionHelper::$applications === $before,
        'Invoice-specific refusal records cannot apply the charge');

    $mapped = new class($first->user) extends Invoice {
        public function getMorphClass() { return 'invoice'; }
    };
    $mapped->id = 214;
    Invoice::$rows[$mapped->id] = $mapped;
    $settled->id = 'pi_review_morph_identity';
    $settled->metadata->invoice_id = $mapped->id;
    $records = count(Audit::$rows);
    $gateway->webhook(eventRequest($settled));
    $gateway->webhook(eventRequest($settled));
    $review = end(Audit::$rows);
    check(count(Audit::$rows) === $records + 1 && $review['auditable_type'] === $mapped->getMorphClass()
        && $review['auditable_id'] === $mapped->id && $review['new_values']['payment_intent_id'] === $settled->id,
        'The staff review records the mapped invoice type');
    Invoice::$rows = $oldRows;
    Audit::$rows = $oldAudits;
    Gateway::$enabled = $oldEnabled;
})();

(function () use ($gateway) {
    $invoice = Invoice::$row;
    $user = $invoice->user;
    $oldStatus = $invoice->status;
    $oldCurrency = $invoice->currency_code;
    $oldCustomer = $user->props->customer;
    $oldHandler = Http::$handler;
    $oldEnabled = Gateway::$enabled;
    Gateway::$enabled = true;
    $user->props->customer = 'cus_owner';
    $invoice->currency_code = 'usd';
    $invoice->status = 'paid';
    $settled = (object) ['id' => 'pi_late_success', 'status' => 'succeeded', 'customer' => 'cus_owner',
        'amount' => 2000, 'amount_received' => 2000, 'currency' => 'usd',
        'metadata' => (object) ['invoice_id' => $invoice->id, 'ae_stripe_gateway' => '1']];
    $before = ExtensionHelper::$applications;
    $warnings = count(Log::$warnings);
    $calls = count(Http::$calls);
    $gateway->webhook(eventRequest($settled));
    $gateway->webhook(eventRequest($settled));
    $gateway->webhook(eventRequest($settled, type: 'payment_intent.processing'));
    $gateway->webhook(eventRequest($settled, type: 'payment_intent.payment_failed'));
    check((ExtensionHelper::$payments[$invoice->id . ':pi_late_success'] ?? null) === [
        'gateway' => 'AeStripe', 'amount' => 20.0, 'status' => 'succeeded', 'is_credit_transaction' => false,
    ], 'Late successful charge remains visible as a native transaction');
    check(ExtensionHelper::$applications === $before + 1 && $invoice->status === 'paid',
        'Late success and delayed events preserve one payment and the paid invoice');
    check(count(Log::$warnings) === $warnings + 1 && end(Log::$warnings) === [
        'AeStripe payment received for paid invoice', ['invoice_id' => $invoice->id],
    ], 'Late charge warns once without customer data');
    check(count(Http::$calls) > $calls && !array_filter(array_slice(Http::$calls, $calls), fn ($c) => $c[0] !== 'get'),
        'Late success tries to verify the excess return before any remote write');

    $invoice->status = 'pending';
    foreach (['customer mismatch', 'currency mismatch'] as $reason) {
        $settled->id = $reason === 'customer mismatch' ? 'pi_review_customer' : 'pi_review_currency';
        $settled->customer = $reason === 'customer mismatch' ? 'cus_foreign' : 'cus_owner';
        $settled->currency = $reason === 'currency mismatch' ? 'jpy' : 'usd';
        $settled->amount = 200;
        $settled->amount_received = 123;
        $before = ExtensionHelper::$applications;
        $records = count(Audit::$rows);
        $locks = count(DB::$modelLocks);
        $gateway->webhook(eventRequest($settled));
        $gateway->webhook(eventRequest($settled));
        $gateway->webhook(eventRequest($settled, type: 'payment_intent.processing'));
        $gateway->webhook(eventRequest($settled, type: 'payment_intent.payment_failed'));
        check(ExtensionHelper::$applications === $before && $invoice->status === 'pending',
            'Refused successful payment cannot settle the invoice: ' . $reason);
        check(count(Audit::$rows) === $records + 1, 'One durable staff record per refused success: ' . $reason);
        check(array_slice(DB::$modelLocks, $locks, 3) === ['ae_stripe_locks:user:7', User::class, Invoice::class],
            'Refused success uses the settlement lock order');
        $record = end(Audit::$rows);
        check($record['event'] === 'ae_stripe_payment_review' && $record['new_values']['payment_intent_id'] === $settled->id
            && $record['auditable_type'] === Invoice::class && $record['auditable_id'] === $invoice->id
            && $record['new_values']['amount_minor'] === 123
            && $record['new_values']['currency'] === $settled->currency
            && $record['new_values']['reason'] === $reason,
            'Staff record preserves the payment ID, owner reference and original units: ' . $reason);
        foreach ([$settled->id, '123', $settled->currency, $reason, 'refund', 'credit'] as $needle) {
            check(str_contains(json_encode($record['new_values']), $needle), 'Native invoice audit detail contains ' . $needle);
        }
        check(!str_contains(json_encode($record), 'cus_foreign') && !str_contains(json_encode($record), $user->email),
            'Staff record excludes customer details');
    }
    foreach (['processing', 'payment_failed'] as $event) {
        $settled->id = 'pi_unsettled_' . $event;
        $records = count(Audit::$rows);
        $before = ExtensionHelper::$applications;
        $gateway->webhook(eventRequest($settled, type: 'payment_intent.' . $event));
        check(count(Audit::$rows) === $records && ExtensionHelper::$applications === $before,
            'An unsettled currency mismatch cannot create a successful charge review');
        $settled->customer = 'cus_foreign';
        $gateway->webhook(eventRequest($settled, type: 'payment_intent.' . $event));
        check(count(Audit::$rows) === $records && ExtensionHelper::$applications === $before,
            'An unsettled customer mismatch cannot create a successful charge review');
        $settled->customer = 'cus_owner';
    }
    // A persistence failure must remain retryable instead of acknowledging lost money.
    $settled->id = 'pi_review_retry';
    Audit::$fail = true;
    rejects(fn () => $gateway->webhook(eventRequest($settled)), 'Review record unavailable');
    $records = count(Audit::$rows);
    $gateway->webhook(eventRequest($settled));
    $gateway->webhook(eventRequest($settled));
    check(count(Audit::$rows) === $records + 1, 'Staff record persistence recovers once on retry');
    // A later valid payment has its own cycle, even after another payment was refused.
    $settled->amount_received = 500;
    $settled->id = 'pi_after_review';
    $settled->currency = 'USD';
    $settled->amount = 500;
    $before = ExtensionHelper::$applications;
    $gateway->webhook(eventRequest($settled));
    $gateway->webhook(eventRequest($settled));
    check(ExtensionHelper::$applications === $before + 1
        && ExtensionHelper::$payments[$invoice->id . ':pi_after_review']['amount'] === 5.0,
        'A refused charge does not block the next valid payment');

    foreach ([new ConnectionException('connection'), new ConnectionException('timeout'), new RequestException(401),
        new RequestException(403), new RequestException(429), new RequestException(500), new RequestException(503),
        new RequestException(404), new RequestException(404, ['error' => ['code' => 'invalid_request']]),
        new RequestException(400, ['error' => ['code' => 'resource_missing']]), new RuntimeException('decode failure')] as $failure) {
        Http::$handler = function ($verb, $path) use ($failure) {
            if ($verb === 'get' && $path === '/customers/cus_owner') throw $failure;
            if ($verb === 'post' && $path === '/customers') return ['id' => 'cus_replacement'];
            throw new RuntimeException('Unexpected customer request');
        };
        $before = count(Http::$calls);
        $caught = null;
        try { invoke($gateway, 'createOrGetStripeCustomer', $user, false); } catch (Throwable $e) { $caught = $e; }
        if ($failure instanceof ConnectionException || $failure instanceof RequestException) {
            $expectedStatus = $failure instanceof RequestException ? $failure->status : null;
            check($caught instanceof \Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException
                && $caught->error->status === $expectedStatus, 'Customer lookup preserves the provider status for recovery');
        } else {
            check($caught === $failure, 'Customer lookup propagates a local failure');
        }
        check($user->props->customer === 'cus_owner' && count(Http::$calls) === $before + 1,
            'Failed lookup preserves customer binding and makes no creation request');
    }
    foreach (['deleted', 'missing', 'active', 'deleted_false'] as $state) {
        $user->props->customer = 'cus_owner';
        Http::$handler = function ($verb, $path) use ($state) {
            if ($verb === 'get' && $path === '/customers/cus_owner') {
                if ($state === 'missing') throw new RequestException(404, ['error' => ['code' => 'resource_missing']]);
                return $state === 'active' ? ['id' => 'cus_owner'] : ['id' => 'cus_owner', 'deleted' => $state === 'deleted'];
            }
            if ($verb === 'get' && $path === '/customers/cus_replacement') return ['id' => 'cus_replacement'];
            if ($verb === 'post' && $path === '/customers') return ['id' => 'cus_replacement'];
            throw new RuntimeException('Unexpected customer request');
        };
        $before = count(Http::$calls);
        $customer = invoke($gateway, 'createOrGetStripeCustomer', $user, false);
        $replace = in_array($state, ['deleted', 'missing']);
        check($customer->id === ($replace ? 'cus_replacement' : 'cus_owner')
            && $user->props->customer === $customer->id, 'Only definitive absence replaces the customer: ' . $state);
        invoke($gateway, 'createOrGetStripeCustomer', $user, false);
        check(count(Http::$calls) === $before + ($replace ? 3 : 2), 'Repeated lookup creates at most one customer: ' . $state);
    }
    $invoice->status = $oldStatus;
    $invoice->currency_code = $oldCurrency;
    $user->props->customer = $oldCustomer;
    Http::$handler = $oldHandler;
    Gateway::$enabled = $oldEnabled;
})();
