<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: runs on tests/native-app.php (real Paymenter models, listeners and SQLite).
use App\Models\{Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use App\Listeners\InvoiceSettlementListener;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{ChargeReview, RenewalState};
use Paymenter\Extensions\Gateways\AeStripe\ReceiptPresence;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Enrollment;
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Contracts\ReceiptOwner;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;

// Each native payment write, as ExtensionHelper::addPayment saves one transaction per call.
$applications = 0;
InvoiceTransaction::saved(function () use (&$applications) { ++$applications; });
// Invoices that native listeners mark paid.
$activations = 0;
Invoice::updated(function ($invoice) use (&$activations) { if ($invoice->wasChanged('status') && $invoice->status === 'paid') ++$activations; });
$reset = function () use ($owner) {
    foreach (['ae_stripe_outbox', 'ae_stripe_receipt_entries', 'ae_stripe_receipts', 'invoice_transactions', 'audits', 'notifications', 'credits', 'adjustment_notes', 'invoice_items', 'invoices', 'services'] as $table) DB::table($table)->delete();
    $owner->properties()->where('key', '!=', 'stripe_id')->delete();
};

(function () use ($gateway, $reset) {
    $reset();
    $invoice = nativeInvoice(112, 20, 'USD');
    $intent = (object) ['id' => 'pi_received', 'status' => 'succeeded', 'amount' => 2000,
        'amount_received' => 1250, 'currency' => 'usd', 'customer' => 'cus_owner',
        'metadata' => (object) ['invoice_id' => $invoice->id, 'ae_stripe_gateway' => '1']];
    $GLOBALS['stripeHandler'] = function ($verb, $path) use ($intent) {
        if ($verb === 'get' && $path === '/payment_intents/' . $intent->id) {
            check(DB::transactionLevel() === 0 || holdsLock('ae_stripe_locks'), 'Return verification also serializes on the receipt owner');
            return $intent;
        }
        throw new RuntimeException('Unexpected settlement request: ' . $path);
    };

    $gateway->webhook(eventRequest($intent));
    check(payments()['112:pi_received']['amount'] === 12.5,
        'Successful payment records received amount instead of intended amount');
    $intent->id = 'pi_processing_received';
    $intent->amount_received = 0;
    $gateway->webhook(eventRequest($intent, type: 'payment_intent.processing'));
    check(payments()['112:pi_processing_received']['amount'] === 20.0,
        'Processing payment keeps its intended amount before settlement');
    $gateway->webhook(eventRequest($intent, type: 'payment_intent.payment_failed'));
    check(payments()['112:pi_processing_received']['amount'] === 20.0,
        'Failed payment keeps its intended amount before settlement');
    $intent->amount_received = 1250;
    $gateway->webhook(eventRequest($intent));
    check(payments()['112:pi_processing_received']['amount'] === 12.5,
        'Processing payment updates to the actual received amount on success');
    $intent->id = 'pi_zero_received';
    $intent->amount_received = 0;
    $gateway->webhook(eventRequest($intent));
    check(payments()['112:pi_zero_received']['amount'] === 0.0,
        'A zero received amount never falls back to the intended amount');
})();

// A settlement chosen as a deadlock victim runs again. MariaDB rolls back the whole transaction with SQLSTATE 40001 when
// the payment insert waits on a neighbouring invoice's balance lock in a cycle; the rerun pays once and retires the attempt.
(function () use ($gateway, $reset, $owner, &$applications) {
    $reset();
    $victims = 0;
    beforeWrite('invoice_transactions', function ($values, $sql) use (&$victims) {
        if ($victims <= 0 || !str_starts_with($sql, 'insert')) return;
        --$victims;
        throw new Illuminate\Database\QueryException('mysql', $sql, [],
            new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
    });
    $settle = function (callable $deliver) {
        try { $deliver(); return true; } catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); }
    };
    try {
        $invoice = nativeInvoice(431, 20, 'USD');
        $intent = (object) ['id' => 'pi_deadlock_victim', 'status' => 'succeeded', 'amount' => 2000, 'amount_received' => 2000,
            'currency' => 'usd', 'customer' => 'cus_owner', 'metadata' => (object) ['invoice_id' => '431', 'ae_stripe_gateway' => '1']];
        seedCheckoutCommand($invoice, ['key' => 'checkout_victim', 'intent_id' => $intent->id]);
        $before = $applications;
        $victims = 1;
        $result = $settle(fn () => invoke($gateway, 'recordIntentPayment', StripeHttp::withCharge($intent), 'succeeded', false));
        check($result === true && $victims === 0 && $applications === $before + 1
            && moneyRows()['payments'] === ['431:' . $intent->id => 1] && checkoutCommand($invoice) === null,
            'A deadlocked PaymentIntent settlement runs again, pays once and retires its attempt: ' . var_export($result, true));
        invoke($gateway, 'recordIntentPayment', StripeHttp::withCharge($intent), 'succeeded', false);
        check($applications === $before + 1 && moneyRows()['payments'] === ['431:' . $intent->id => 1], 'A repeated delivery after the rerun records nothing more');
    } finally {
        beforeWrite('invoice_transactions', null);
    }
})();

(function () use ($gateway, $owner, $nativeGateway) {
    require __DIR__ . '/Support/receipt-return-fixture.php';
    foreach (['refund', 'allocation'] as $kind) {
        [$invoice, $stripe] = $setup(2000, 20);
        $deliver($stripe);
        if ($kind === 'allocation') {
            $stripe->status = 'failed';
            $gateway->allocateReceiptReturn($invoice, $stripe->intent->id, 'return', 500);
            $refund = current($stripe->refunds);
        } else {
            $refund = $stripe->refunds['outside'] = (object) ['id' => 're_outside', 'payment_intent' => $stripe->intent->id,
                'currency' => 'usd', 'amount' => 500, 'status' => 'succeeded'];
        }
        $request = eventRequest($refund, type: 'refund.updated');
        $gateway->webhook($request);
        $gateway->webhook($request);
        $note = $invoice->adjustmentNotes()->sole();
        $entry = DB::table('ae_stripe_receipt_entries')->where('payment_intent_id', $stripe->intent->id)->where('kind', $kind)->sole();
        check(($entry->note_id ?? null) === $note->id, 'A return links its one credit note to the posting entry across replay');
        $facts = fn () => $gateway->receiptPostingFacts($invoice)['receipts'][$stripe->intent->id];
        same('The receipt reports its active refund note in minor units', 500, $facts()['cash_notes_minor'] ?? null);
        $note->update(['status' => 'voided']);
        same('A voided refund note drops out of the receipt facts', 0, $facts()['cash_notes_minor']);
    }

    [$invoice, $stripe] = $setup(10000, 100);
    $deliver($stripe);
    $intentId = $stripe->intent->id;
    $gateway->allocateReceiptReturn($invoice, $intentId, 'first', 2000);
    $note = $invoice->adjustmentNotes()->sole();
    $stripe->status = 'pending';
    $gateway->allocateReceiptReturn($invoice, $intentId, 'second', 3000);
    [$first, $second] = array_values($stripe->refunds);
    $first->status = 'failed';
    $gateway->webhook(eventRequest($first, type: 'refund.failed'));
    $facts = $gateway->receiptPostingFacts($invoice)['receipts'][$intentId];
    same('Credit replaces the first refund without taking another note while the second is pending',
        [2000, 3000, 1, $note->id], [$facts['credit'], $facts['reservation'], $invoice->adjustmentNotes()->count(), $returns()[$intentId . ':first']['note_id']]);
    $second->status = 'succeeded';
    $gateway->webhook(eventRequest($second, type: 'refund.updated'));
    same('Both returns keep their full notes on the receipt', 5000, $gateway->receiptPostingFacts($invoice)['receipts'][$intentId]['cash_notes_minor']);

    // Staff waive the sole line and reserve a return, then refund directly in Stripe before the return sends.
    [$invoice, $stripe] = $setup(780, 7.80);
    $deliver($stripe);
    $intentId = $stripe->intent->id;
    invoke($gateway, 'withPaymentLock', $invoice, function ($user, $current) use ($intentId) {
        $current->adjustmentNotes()->create(['type' => 'credit', 'amount' => -7.80]);
        $receipt = Ledger::readReceipt($user, $intentId);
        Ledger::reserveReceiptReturn($receipt, 'return', 780);
        Ledger::writeAllocation($user, $intentId, $receipt, 'return');
    });
    $refund = $stripe->refunds['outside'] = (object) ['id' => 're_after_waiver', 'payment_intent' => $intentId,
        'currency' => 'usd', 'amount' => 680, 'status' => 'succeeded'];
    $gateway->webhook(eventRequest($refund, type: 'refund.updated'));
    same('The outside refund records the cash returned', 6.80, $refunded());
    same('A refund after the sole line was waived keeps the invoice total at zero', 0.0, $invoice->fresh()->total);
    check($invoice->adjustmentNotes()->count() === 1, 'A fully waived invoice needs no refund note');
})();

// Native settlement listens to fee-only transaction updates as well as gross receipts.
$settlementEvents = 0;
foreach ([App\Events\InvoiceTransaction\Created::class, App\Events\InvoiceTransaction\Updated::class] as $event) {
    if (!app('events')->hasListeners($event)) app('events')->listen($event, App\Listeners\InvoiceSettlementListener::class);
    app('events')->listen($event, function () use (&$settlementEvents) { ++$settlementEvents; });
}
class CustomInvoiceEditor extends App\Admin\Resources\InvoiceResource\Pages\EditInvoice {}

// An invoice hold can be resolved by billing staff without sending the charge a second time.
(function () use ($staff, $staffRole, $gateway, $reset) {
    $reset();
    app('router')->getRoutes()->refreshNameLookups();
    Filament\Facades\Filament::setCurrentPanel('admin');
    $invoice = null;
    $editor = fn () => Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => 570])->html();
    $review = function () use (&$invoice) { return Livewire\Livewire::test(ChargeReview::class, ['invoice' => $invoice->fresh()]); };
    $grant = function (bool $allow) use ($staffRole, $staff) {
        $staffRole->update(['permissions' => ['admin.invoices.viewAny', 'admin.invoices.view', 'admin.invoices.update',
            ...($allow ? ['admin.invoice_transactions.update'] : [])]]);
        auth()->login($staff->fresh());
    };
    $grant(true);
    check(!str_contains($editor(), 'data-ae-stripe-review'), 'No review on an ordinary invoice');
    $hold = function ($invoice, bool $sent = true) {
        $id = 'pi_review' . $invoice->id;
        $key = 'checkout_' . $invoice->id;
        seedCheckoutCommand($invoice, ['state' => 'hold', 'reason' => 'Stripe payment needs review', 'key' => $key, 'intent_id' => $sent ? $id : null,
            'amount_minor' => 2000, 'sent_at' => $sent ? time() - 900 : null, 'step' => $sent ? 1 : null]);
        return (object) ['id' => $id, 'amount' => 2000, 'amount_received' => 2000, 'currency' => 'usd', 'customer' => 'cus_owner',
            'status' => 'succeeded', 'latest_charge' => 'ch_review', 'metadata' => (object) ['invoice_id' => $invoice->id, 'ae_stripe_attempt' => $key, 'ae_stripe_gateway' => '1']];
    };
    $during = $failure = null;
    $writes = []; $reads = 0; $hits = [];
    $refunds = $disputes = [];
    $cancelRace = null;
    $GLOBALS['stripeHandler'] = function ($verb, $path, $params, $request) use (&$intent, &$during, &$failure, &$writes, &$reads, &$hits, &$refunds, &$disputes, &$cancelRace) {
        if ($verb === 'post' && $path === '/refunds') {
            $writes[] = 'refund ' . $params['amount'];
            return ['id' => 're_' . $intent->id, 'status' => $intent->id === 'pi_review581' ? 'failed' : 'succeeded', 'currency' => 'usd'] + $params;
        }
        same('Staff lookup and cancellation run outside the payment lock', 0, DB::transactionLevel());
        if ($verb !== 'get') {
            $writes[] = $path;
            if ($path !== '/payment_intents/' . $intent->id . '/cancel') throw new RuntimeException('Unexpected payment send');
            same('Cancellation belongs to the attempt', $intent->metadata->ae_stripe_attempt . '_cancel', idempotencyKey($request));
            $claim = App\Models\Audit::where('auditable_id', $intent->metadata->invoice_id)->where('event', 'ae_stripe_attempt_cancel_requested')->sole();
            check($claim->user_id === auth()->id() && $claim->new_values['payment_intent_id'] === $intent->id,
                'The staff cancellation and actor commit before the request leaves');
            if ($cancelRace) { [$call, $cancelRace] = [$cancelRace, null]; $call(); }
            $intent->status = 'canceled';
            return $intent;
        }
        if ($path === '/charges/ch_review') return ['customer' => 'cus_owner', 'id' => 'ch_review', 'payment_intent' => $intent->id, 'amount_captured' => $intent->amount_received,
            'currency' => 'usd', 'paid' => true, 'disputed' => (bool) $disputes,
            'amount_refunded' => array_sum(array_column(array_filter($refunds, fn ($refund) => $refund['status'] !== 'failed'), 'amount')),
            'refunded' => false, 'refunds' => ['data' => $refunds, 'has_more' => false],
            'payment_method_details' => ['type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']]];
        if ($path === '/refunds' || $path === '/disputes') return ['data' => $path === '/refunds' ? $refunds : $disputes, 'has_more' => false];
        ++$reads;
        if ($path === '/payment_intents/search') {
            check(str_contains($params['query'], $intent->metadata->ae_stripe_attempt), 'Search names the original attempt');
            return ['data' => $hits];
        }
        same('Read the held payment', '/payment_intents/' . $intent->id, $path);
        if ($failure) throw $failure;
        if (isset($params['expand'])) return ['latest_charge' => ['id' => 'ch_review', 'disputed' => false]] + (array) $intent;
        if ($during) { [$call, $during] = [$during, null]; $call(); }
        return $intent;
    };
    // Every entry sees the same hold, even if delivery order disagrees with the current payment.
    $card = (new App\Models\BillingAgreement)->forceFill(['id' => 4]);
    $states = [[565, false, 60, 'active'], [566, false, 90000, 'active'], [567, true, 90000, 'active'], [568, true, 60, 'waiting']];
    $renewal = function ($id, $bound, $age, $state) use ($hold) {
        $invoice = nativeInvoice($id);
        $intent = $hold($invoice, $bound);
        seedCheckoutCommand($invoice, ['agreement_id' => 4, 'card' => 'pm_saved', 'created_at' => time() - $age]);
        seedRenewalSchedule($invoice, ['state' => RenewalState::from($state), 'due_at' => time() - 60, 'authority' => []]);
        return [$invoice, $intent];
    };
    foreach ($states as [$id, $bound, $age, $state]) {
        [$invoice, $intent] = $renewal($id, $bound, $age, $state);
        $success = clone $intent;
        $intent->status = 'processing';
        $intent->amount_received = 0;
        $failureEvent = (object) (['status' => 'requires_payment_method', 'last_payment_error' => (object) ['code' => 'card_declined']] + (array) $intent);
        foreach ([
            'worker' => fn () => $gateway->retryChargeAttempts(),
            'Auto Pay' => fn () => $gateway->chargeAutoPayAccepted($invoice, 20, $card),
            'invoice' => fn () => $review()->call('checkStripe'),
            'command' => fn () => $gateway->resolveChargeAttempt($invoice, $intent->id),
            'failure' => fn () => $gateway->webhook(eventRequest($failureEvent, type: 'payment_intent.payment_failed')),
            'success' => fn () => $gateway->webhook(eventRequest($success)),
        ] as $entry => $run) {
            $before = $reads;
            try { $run(); } catch (App\Exceptions\DisplayException) {}
            $current = checkoutCommand($invoice);
            check(!$writes && !$invoice->transactions()->exists() && $current['state'] === 'hold' && $current['key'] === 'checkout_' . $id
                && renewalSchedule($invoice)['state']->value === $state, "$entry preserves hold $id and never arms a retry");
            if (in_array($entry, ['failure', 'success'])) check($reads > $before && $current['intent_id'] === $intent->id,
                "$entry verifies the current payment before acting on hold $id");
        }
        $intent->status = 'canceled';
        $gateway->retryChargeAttempts();
        check(!checkoutCommand($invoice) && renewalSchedule($invoice)['state'] === RenewalState::Stopped && !$writes,
            'A verified zero-funds cancellation retires a held renewal without scheduling a debit');
    }
    // Each hold has a way out once Stripe gives a final answer, even after a processing webhook.
    $next = 6000;
    foreach ($states as [$id, $bound, $age, $state]) {
        foreach (['worker', 'webhook', 'invoice', 'command', 'paid', 'returned'] as $exit) {
            if ($exit === 'worker' && !$bound) continue; // No payment ID to read until discovered.
            foreach ([false, true] as $processing) {
                [$invoice, $intent] = $renewal(++$next, $bound, $age, $state);
                $hits = [['id' => $intent->id]];
                $refunds = $exit === 'returned' ? [['id' => 're_full', 'charge' => 'ch_review', 'amount' => 2000,
                    'currency' => 'usd', 'payment_intent' => $intent->id, 'status' => 'succeeded']] : [];
                if (!$refunds && $exit !== 'paid') { $intent->status = 'canceled'; $intent->amount_received = 0; }
                if ($processing) InvoiceTransaction::withoutEvents(fn () => App\Helpers\ExtensionHelper::addProcessingPayment($invoice, 'AeStripe', 20, null, $intent->id));
                if ($exit === 'command' && !$bound && $processing && $age > 86400) {
                    $hits = [];
                    try { $gateway->resolveChargeAttempt($invoice, null, 'No payment found in the original account'); }
                    catch (App\Exceptions\DisplayException) {}
                    check(checkoutCommand($invoice) && $invoice->transactions()->sole()->status->value === 'processing',
                        'Without a verified result, staff evidence cannot override a processing payment');
                    $hits = [['id' => $intent->id]];
                }
                match ($exit) {
                    'worker' => $gateway->retryChargeAttempts(),
                    'webhook' => $gateway->webhook(eventRequest($intent, type: 'payment_intent.payment_failed')),
                    'command' => $gateway->resolveChargeAttempt($invoice, null, 'Checked the original payment'),
                    default => $review()->call('checkStripe')->call('confirm'),
                };
                $status = $exit === 'paid' ? 'succeeded' : ($processing ? 'failed' : null);
                check(!$writes && !$gateway->invoicePaymentOpen($invoice) && !checkoutCommand($invoice)
                    && $invoice->transactions()->first()?->status?->value === $status
                    && ($exit === 'paid' ? $invoice->fresh()->status === 'paid' : renewalSchedule($invoice)['state'] === RenewalState::Stopped),
                    "$exit resolves state $id with processing=" . (int) $processing);
            }
        }
    }
    $reset();
    $hits = $refunds = [];
    // Whichever path posts a held payment, the customer's checkout choices survive the lost answer.
    nativeSharedCache();
    $paymentHandler = $GLOBALS['stripeHandler'];
    foreach (['removed', 'other card', 'off during read', 'off', 'expired', 'expired saved card', 'retry', 'webhook', 'worker',
        'invoice', 'command', 'no consent', 'save only', 'ordinary removal'] as $entry) {
        $invoice = nativeInvoice(++$next);
        $intent = $hold($invoice);
        $expired = str_starts_with($entry, 'expired');
        $intent->created = time() - ($expired ? 31 : 1) * 86400;
        $intent->payment_method = $entry === 'expired saved card' ? nativeAgreement(19, 'pm_old')->external_reference : 'pm_review';
        $intent->payment_method_options = (object) ['card' => (object) ['setup_future_usage' => 'off_session']];
        $consent = !in_array($entry, ['no consent', 'expired saved card'], true);
        $save = $consent && !$expired && !in_array($entry, ['removed', 'ordinary removal'], true);
        $auto = !in_array($entry, ['no consent', 'save only', 'ordinary removal', 'other card'], true);
        $enroll = $save && $auto && !in_array($entry, ['off', 'off during read'], true);
        $intent->metadata = (object) ((array) $intent->metadata + ['ae_stripe_consent' => $consent ? '1' : '0',
            'ae_stripe_consent_version' => 'off_session_v3', 'ae_stripe_consent_at' => (string) $intent->created]
            + invoke($gateway, 'autoPayIntentConsent', $invoice->user, $auto));
        // An older payment has no record of prior removals.
        if (!in_array($entry, ['removed', 'other card'])) $intent->metadata->ae_stripe_removals = '0';
        $methods = ['pm_review' => nativeCard('pm_review'), 'pm_old' => nativeCard('pm_old')];
        $cards = nativeMethodHandler($methods);
        if (in_array($entry, ['ordinary removal', 'other card'])) seedCheckoutCommand($invoice, ['state' => 'sent']);
        if ($entry === 'other card') {
            $methods['pm_old'] = nativeCard('pm_old', 'fp_other');
            $other = nativeAgreement(19, 'pm_old');
            ExtensionLocks::user($invoice->user_id, fn () => Enrollment::enableAutoPay($invoice->user, $other->id));
        }
        if (in_array($entry, ['removed', 'ordinary removal'])) {
            $GLOBALS['stripeHandler'] = $cards;
            $old = nativeAgreement(19, 'pm_old');
            check($gateway->cancelBillingAgreement($old), 'The customer removed the earlier agreement while Auto Pay was off');
            $old->delete();
        }
        if ($entry === 'off') $gateway->turnOffAutoPay($invoice->user);
        $updates = 0;
        $readsUntilOff = $entry === 'off during read' ? 2 : null;
        $unavailable = $entry === 'retry';
        $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($gateway, $invoice, $paymentHandler, $cards, &$updates, &$unavailable, &$readsUntilOff) {
            if (!str_starts_with($path, '/payment_methods/')) return $paymentHandler($verb, $path, $data, $request);
            check(DB::transactionLevel() === 0 && $invoice->fresh()->status === 'paid', 'The payment commits before card access');
            if ($readsUntilOff && $verb === 'get' && --$readsUntilOff === 0) $gateway->turnOffAutoPay($invoice->user);
            if ($unavailable) throw new StripeFixtureError(503);
            if ($verb === 'post') ++$updates;
            return $cards($verb, $path, $data);
        };
        $event = clone $intent;
        $event->metadata = clone $intent->metadata;
        if ($entry === 'webhook') $event->metadata->ae_stripe_consent = '0'; // Refresh finds the current choice.
        match ($entry) {
            'worker' => $gateway->retryChargeAttempts(),
            'invoice' => $review()->call('checkStripe')->call('confirm'),
            'command' => $gateway->resolveChargeAttempt($invoice, $intent->id),
            default => $gateway->webhook(eventRequest($event)),
        };
        $notice = fn () => DB::table('ae_stripe_card_notices')->where('intent_id', $intent->id)->value('state');
        if ($unavailable) {
            check($notice() === 'pending' && !$updates && !checkoutCommand($invoice), 'The paid invoice keeps a recoverable card save');
            $unavailable = false;
            invoke($gateway, 'retrySavedMethodNotices');
            same('Scheduled recovery finishes the original save', 'ready', $notice());
        }
        $expectedCard = $entry === 'other card' ? $other->id : ($enroll ? agreements()['pm_review']['id'] ?? 0 : null);
        $honored = fn () => $invoice->fresh()->status === 'paid' && isset(agreements()['pm_review']) === $save
            && ($gateway->autoPayDefault($invoice->user)['agreement_id'] ?? null) === $expectedCard;
        check($honored(), "$entry respects the current choices at settlement");
        $gateway->webhook(eventRequest($intent));
        check($honored() && $updates === (int) $save && DB::table('ae_stripe_card_saves')->count() === (int) $save
            && App\Models\Audit::where('event', 'ae_stripe_auto_pay_consent')->count() === (int) ($expectedCard !== null),
            "$entry and a late success apply each choice once");
        if (!$save) check(!$notice(), "$entry leaves no pending save");
        resetSavedMethods();
        $reset();
    }
    $GLOBALS['stripeHandler'] = $paymentHandler;
    $invoice = nativeInvoice(570);
    $intent = $hold($invoice);
    $reads = 0;
    $grant(false);
    check(!str_contains($editor(), 'data-ae-stripe-review'), 'Invoice access alone cannot correct payments');
    $grant(true);
    check(str_contains($editor(), 'data-ae-stripe-review') && !$reads, 'The invoice offers local review without a provider call');
    check(str_contains(Livewire\Livewire::test(CustomInvoiceEditor::class, ['record' => 570])->html(), 'data-ae-stripe-review'),
        'A shop can use its own invoice editor subclass');
    config(['settings.immutable_invoices_enabled' => true]);
    check(str_contains(Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\ViewInvoice::class, ['record' => 570])->html(), 'data-ae-stripe-review'),
        'Staff can also resolve a payment on immutable invoices');
    config(['settings.immutable_invoices_enabled' => false]);
    $page = $review()->call('checkStripe');
    same('Verified success offered for confirmation', 'paid', $page->get('checked')['result']);
    $grant(false);
    $page->call('confirm');
    $response = (new ReflectionProperty($page, 'lastState'))->getValue($page)->getResponse();
    check($response->status() === 403 && !payments() && checkoutCommand($invoice), 'Losing permission stops a mounted action');
    $grant(true);

    $resolved = fn () => App\Models\Audit::where('event', 'ae_stripe_attempt_resolved')->get();
    $first = $review()->call('checkStripe');
    $second = $review()->call('checkStripe');
    $first->call('confirm');
    $second->call('confirm');
    $gateway->webhook(eventRequest($intent));
    $audit = $resolved()->sole();
    check($audit->user_id === $staff->id && $audit->created_at && $audit->new_values['stripe_status'] === 'succeeded'
        && $audit->new_values['payment_intent_id'] === $intent->id, 'One resolution identifies the actor, time and Stripe evidence');
    check($invoice->fresh()->status === 'paid' && !checkoutCommand($invoice) && count(payments()) === 1 && !$writes,
        'Two submissions and a late webhook settle once without charging');

    check(DB::table('ae_stripe_payment_fees')->where('payment_intent_id', $intent->id)->exists()
        && str_contains(DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $invoice->transactions()->sole()->id)->value('label') ?? '', '4242'),
        'Staff settlement schedules the fee and records the card label');

    $invoice = nativeInvoice(571);
    $intent = $hold($invoice);
    $page = $review()->call('checkStripe');
    $during = fn () => $gateway->webhook(eventRequest($intent));
    $page->call('confirm');
    check(!$during && $invoice->fresh()->status === 'paid' && !checkoutCommand($invoice) && count(payments()) === 2
        && $resolved()->count() === 1, 'A webhook during the final read wins without a second decision');

    $invoice = nativeInvoice(572);
    $intent = $hold($invoice);
    foreach ([new StripeFixtureError(404), new Illuminate\Http\Client\ConnectionException('Lost reply')] as $failure) {
        $page = $review()->call('checkStripe');
        check(!$page->get('checked') && $page->instance()->getErrorBag()->has('review') && checkoutCommand($invoice),
            'No automatic release for a missing payment or an outage');
    }
    $failure = null;
    $intent->amount_received = 0;
    $intent->status = 'requires_payment_method';
    $intent->last_payment_error = (object) ['code' => 'card_declined'];
    $page = $review()->call('checkStripe');
    check($page->get('checked')['result'] === 'cancel' && !$writes, 'A failed form needs explicit cancellation');
    $intent->status = 'processing';
    $page->call('confirm');
    check(checkoutCommand($invoice) && !$writes, 'A changed answer leaves the hold in place');
    $intent->status = 'requires_payment_method';
    $stale = $review()->call('checkStripe');
    seedCheckoutCommand($invoice, ['key' => 'replacement']);
    $stale->call('confirm');
    check(!$writes && checkoutCommand($invoice)['key'] === 'replacement', 'A stale confirmation cannot cancel a replacement');
    seedCheckoutCommand($invoice, ['key' => $intent->metadata->ae_stripe_attempt]);
    $other = $review()->call('checkStripe');
    $cancelRace = function () use ($other, $gateway, $invoice) {
        $other->call('confirm');
        check(!$gateway->cancelInvoicePayments($invoice), 'A competing credit request cannot repeat a held cancellation');
    };
    $review()->call('checkStripe')->call('confirm');
    check(!$cancelRace && $other->instance()->getErrorBag()->has('review'), 'A second cancellation waits on the original claim');
    check(!checkoutCommand($invoice) && $invoice->fresh()->status === 'pending' && $writes === ['/payment_intents/pi_review572/cancel'],
        'Only a verified cancellation with no funds releases an unpaid invoice');

    $invoice = nativeInvoice(573);
    $intent = $hold($invoice, false);
    $page = $review()->call('checkStripe');
    check(!$gateway->cancelInvoicePayments($invoice) && checkoutCommand($invoice), 'An unbound hold also survives an automatic cancellation');
    $proof = 'Stripe support case 573 confirms no money received and no payment can complete';
    check($page->get('answer') === 'wait' && $page->get('checked')['recent'], 'A recent empty search defaults to waiting');
    $page->set('answer', 'unpaid')->set('proof', $proof)->call('confirm');
    try { $gateway->resolveChargeAttempt($invoice, null, $proof); }
    catch (App\Exceptions\DisplayException) {}
    check(checkoutCommand($invoice) && $page->instance()->getErrorBag()->has('review'), 'Neither interface can release during the creation replay window');
    seedCheckoutCommand($invoice, ['created_at' => time() - 86400]);
    $page = $review()->call('checkStripe')->set('answer', 'unpaid')->call('confirm');
    check(checkoutCommand($invoice) && $page->instance()->getErrorBag()->has('proof'), 'An empty search alone cannot release the hold');
    $hits = [['id' => $intent->id]];
    $page->set('proof', $proof)->call('confirm');
    check(checkoutCommand($invoice) && $page->instance()->getErrorBag()->has('review'), 'A newly found payment needs its own decision');
    $hits = [];
    $review()->call('checkStripe')->set('answer', 'unpaid')->set('proof', $proof)->call('confirm');
    check(!checkoutCommand($invoice) && $resolved()->last()->new_values['evidence'] === $proof, 'An unsent payment needs the staff evidence');

    $invoice = nativeInvoice(574);
    $intent = $hold($invoice, false);
    $page = $review()->call('checkStripe')->set('answer', 'paid')->set('paymentId', $intent->id)->set('proof', 'Stripe support found this payment');
    $intent->metadata->ae_stripe_attempt = 'other';
    $page->call('confirm');
    check(checkoutCommand($invoice) && !$invoice->transactions()->exists(), 'A typed payment from a different attempt cannot pay this invoice');
    $intent->metadata->ae_stripe_attempt = 'checkout_574';
    $review()->call('checkStripe')->set('answer', 'paid')->set('paymentId', $intent->id)->set('proof', 'Stripe support found this payment')->call('confirm')->call('confirm');
    check(!checkoutCommand($invoice) && $invoice->fresh()->status === 'paid' && count($writes) === 1,
        'An identified payment uses the normal settlement path without a new send');

    $invoice = nativeInvoice(575);
    $intent = $hold($invoice, false);
    $hits = [['id' => $intent->id]];
    $page = $review()->call('checkStripe');
    same('The attempt reference can find a lost payment ID without staff input', 'paid', $page->get('checked')['result']);
    $intent->currency = 'eur';
    $page->call('confirm');
    check(checkoutCommand($invoice) && !$invoice->transactions()->exists(), 'A currency mismatch in the final read cannot be recorded');
    $intent->currency = 'usd';
    $gateway->resolveChargeAttempt($invoice, $intent->id);
    check($invoice->fresh()->status === 'paid' && !checkoutCommand($invoice) && count($writes) === 1,
        'The console records the same verified success without returning it to recovery');

    $invoice = nativeInvoice(576);
    $intent = $hold($invoice);
    $intent->status = 'canceled';
    $intent->amount_received = 500;
    $page = $review()->call('checkStripe');
    same('A canceled payment with money still held cannot be released', 'waiting', $page->get('checked')['result']);
    try { $gateway->resolveChargeAttempt($invoice, null, accountedEvidence: 'Staff note without a real refund'); }
    catch (App\Exceptions\DisplayException) {}
    check(checkoutCommand($invoice), 'A console statement cannot stand in for a return');
    $refunds = [['id' => 're_partial', 'charge' => 'ch_review', 'amount' => 500, 'currency' => 'usd', 'payment_intent' => $intent->id, 'status' => 'succeeded']];
    $review()->call('checkStripe')->call('confirm');
    $intent->status = 'succeeded';
    $gateway->webhook(eventRequest($intent));
    check(!checkoutCommand($invoice) && !$invoice->transactions()->exists() && $resolved()->last()->new_values['funds_accounted'],
        'A delayed success cannot post funds already returned by staff');

    $invoice = nativeInvoice(577);
    $intent = $hold($invoice);
    $refunds = [];
    $page = $review()->call('checkStripe');
    $refunds = [['id' => 're_full', 'charge' => 'ch_review', 'amount' => 2000, 'currency' => 'usd', 'payment_intent' => $intent->id, 'status' => 'succeeded']];
    $page->call('confirm');
    $gateway->webhook(eventRequest($intent));
    check(checkoutCommand($invoice) && $invoice->fresh()->status === 'pending' && !$invoice->transactions()->exists(),
        'A full refund arriving before confirmation or the webhook prevents fulfilment');
    $page = $review()->call('checkStripe');
    same('Only the returned amount can be acknowledged', 2000, $page->get('checked')['refunded']);
    $refunds = [];
    $disputes = [['id' => 'dp_review', 'payment_intent' => $intent->id, 'charge' => 'ch_review', 'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response']];
    $page->call('confirm');
    $gateway->webhook(eventRequest($intent));
    check(checkoutCommand($invoice) && !$invoice->transactions()->exists() && $review()->call('checkStripe')->get('checked')['disputed'],
        'A dispute stops posting and invalidates a previous return decision');
    // Evidence we cannot trust keeps the hold. Staff still see that Stripe reports a dispute, but never part of a loss as all of it.
    $part = ['amount' => 500, 'status' => 'lost', 'balance_transactions' => [['amount' => -500, 'currency' => 'usd']]] + $disputes[0];
    $won = ['status' => 'won'] + $disputes[0];
    $seen = [];
    foreach (['readable loss' => [$part], 'loss without an amount' => [$part, ['id' => 'dp_blank', 'balance_transactions' => []] + $part],
        'listed twice' => [$won, $won], 'another charge' => [['charge' => 'ch_other'] + $won]] as $name => $disputes) {
        $page = $review()->call('checkStripe');
        $seen[$name] = [$page->get('checked')['result'], $page->get('checked')['disputed'] ?? null, $page->get('checked')['lost'] ?? null];
    }
    same('Staff see a dispute and only a loss that adds up', ['readable loss' => ['waiting', true, 500], 'loss without an amount' => ['waiting', true, null],
        'listed twice' => ['waiting', true, null], 'another charge' => ['waiting', true, null]], $seen);
    // Neither row took money and recovery records neither, so their odd fields must not keep the charge on hold for good.
    $refunds = [['id' => 're_failed', 'payment_intent' => $intent->id, 'charge' => null, 'amount' => 2000, 'currency' => null, 'status' => 'failed']];
    $disputes = [['currency' => 'eur', 'amount' => 1850] + $won];
    same('A failed refund and a dispute won in another currency leave the charge payable', 'paid', $review()->call('checkStripe')->get('checked')['result']);
    $refunds = $disputes = [];
    $page = $review()->call('checkStripe');
    $invoice->update(['status' => 'cancelled']);
    $page->call('confirm');
    check(checkoutCommand($invoice) && !$invoice->transactions()->exists() && $review()->call('checkStripe')->get('checked')['excess'] === 2000,
        'Closing the invoice requires confirmation of the full refund');

    $review()->call('checkStripe')->call('confirm');
    check(!checkoutCommand($invoice) && $invoice->fresh()->status === 'cancelled' && end($writes) === 'refund 2000',
        'Explicit confirmation starts exactly the quoted return and never fulfils the cancelled invoice');

    $invoice = nativeInvoice(578);
    $intent = $hold($invoice, false);
    $intent->status = 'requires_payment_method';
    $intent->amount_received = 0;
    $hits = [['id' => $intent->id]];
    $review()->call('checkStripe')->call('confirm');
    check(!checkoutCommand($invoice) && $writes === ['/payment_intents/pi_review572/cancel', 'refund 2000', '/payment_intents/pi_review578/cancel'],
        'Staff can cancel a verified open form found by its creation key');

    $invoice = nativeInvoice(579);
    $intent = $hold($invoice, false);
    $intent->status = 'requires_confirmation';
    $intent->amount_received = 0;
    $gateway->resolveChargeAttempt($invoice, $intent->id);
    check(checkoutCommand($invoice)['intent_id'] === $intent->id && checkoutCommand($invoice)['state'] === 'hold',
        'Linking an open payment from the console never gives recovery authority to confirm it');
    $link = App\Models\Audit::where('auditable_id', 579)->where('event', 'ae_stripe_attempt_linked')->sole();
    check($link->user_id === $staff->id && $link->new_values['payment_intent_id'] === $intent->id, 'Console binding names the actor and verified identity');
    $gateway->resolveChargeAttempt($invoice, null, 'Original payment verified');
    check(!checkoutCommand($invoice) && end($writes) === '/payment_intents/pi_review579/cancel', 'The console cancels the same recovered payment');
    $invoice = nativeInvoice(580, 15);
    $intent = $hold($invoice);
    $page = $review()->call('checkStripe');
    same('The refund quote uses the remaining balance', 500, $page->get('checked')['excess']);
    try { $gateway->resolveChargeAttempt($invoice, $intent->id); }
    catch (App\Exceptions\DisplayException) {}
    check(checkoutCommand($invoice) && !$invoice->transactions()->exists(), 'An unapproved excess cannot start a console refund');

    $invoice = nativeInvoice(581);
    $intent = $hold($invoice);
    $review()->call('checkStripe')->call('confirm');
    $gateway->allocateReceiptReturn($invoice->fresh(), $intent->id, 'credited', 2000);
    $hold($invoice);
    $page = $review()->call('checkStripe');
    check($page->get('checked')['result'] === 'accounted' && $page->get('checked')['credit'] === 2000,
        'Only the credit linked to this receipt and its posted movement proves a full return');
    $page->call('confirm');
    check(!checkoutCommand($invoice) && $resolved()->last()->new_values['credit_minor'] === 2000, 'The audit records verified credit');

    $invoice = nativeInvoice(582);
    $intent = $hold($invoice, false);
    $intent->status = 'canceled';
    $intent->amount_received = 0;
    $hits = [['id' => $intent->id]];
    $page = $review()->call('checkStripe');
    DB::table('ae_stripe_payment_reviews')->insert(['intent_id' => $intent->id, 'invoice_id' => $invoice->id,
        'reason' => 'Funds need review', 'created_at' => time()]);
    $page->call('confirm');
    check(checkoutCommand($invoice) && $page->instance()->getErrorBag()->has('review'), 'A discovered ID also checks local funding evidence before release');
})();

foreach (['draft', 'cancelled', 'paid'] as $closedStatus) {
    $reset();
    $invoice = nativeInvoice(490, 10);
    $invoice->update(['status' => $closedStatus]);
    $intent = (object) ['id' => 'pi_fee_' . $closedStatus, 'status' => 'succeeded', 'amount' => 2000, 'amount_received' => 2000,
        'currency' => 'usd', 'customer' => 'cus_owner', 'latest_charge' => (object) ['id' => 'ch_fee', 'disputed' => false, 'balance_transaction' => (object) ['fee' => 60, 'currency' => 'usd']],
        'metadata' => (object) ['invoice_id' => 490, 'ae_stripe_gateway' => '1']];
    $refund = null; $posts = 0;
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($intent, &$refund, &$posts) {
        if ($path === '/payment_intents/' . $intent->id) return $intent;
        if ($path === '/charges/ch_fee') return StripeHttp::charge($intent);
        if ($path === '/refunds' && $verb === 'get') return ['data' => $refund ? [$refund] : [], 'has_more' => false];
        if ($path === '/refunds' && $verb === 'post') {
            ++$posts;
            return $refund = (object) ['id' => 're_fee', 'payment_intent' => $intent->id, 'amount' => $data['amount'],
                'currency' => 'usd', 'metadata' => (object) $data['metadata'], 'status' => 'pending'];
        }
        throw new RuntimeException('Unexpected fee fixture request');
    };
    $before = $activations; $events = $settlementEvents;
    $gateway->webhook(eventRequest($intent));
    $return = fn () => $gateway->receiptReturnStatus($invoice, $intent->id, 'excess');
    check($return()['state'] === 'pending' && $invoice->fresh()->status === $closedStatus && $settlementEvents === $events,
        'Late gross payment cannot fire settlement on a nonpending invoice');
    $gateway->webhook(eventRequest((object) ['payment_intent' => $intent->id, 'id' => 'ch_fee', 'balance_transaction' => 'bt_fee'], type: 'charge.updated'));
    check((float) InvoiceTransaction::where('transaction_id', $intent->id)->sole()->fee === 0.60
        && $invoice->fresh()->status === $closedStatus && $activations === $before && $settlementEvents === $events,
        'Fee-only update cannot settle a nonpending invoice with a held return');
    $refund->status = 'succeeded';
    invoke($gateway, 'retryReceiptReturns');
    check($return()['state'] === 'refunded' && $posts === 1 && $invoice->fresh()->status === $closedStatus
        && $activations === $before && $settlementEvents === $events, 'Whole return completes without triggering native settlement');
}

// Settlement guard presence must describe the live registrations, not an old boot flag.
// A real install discovers the native listener for all four events.
foreach ([App\Events\AdjustmentNote\Created::class, App\Events\AdjustmentNote\Updated::class] as $event) {
    if (!app('events')->hasListeners($event)) app('events')->listen($event, InvoiceSettlementListener::class);
}
check($gateway instanceof ReceiptOwner && method_exists(ReceiptOwner::class, 'refundPayment'),
    'The configured gateway implements the receipt owner contract including staff refunds');
check(ReceiptPresence::settlementGuardActive(), 'Both native settlement guards are installed after boot');
check(!ReceiptPresence::hasForInvoice(nativeInvoice(491)) && ReceiptPresence::settlementGuardActive(),
    'A booted guard does not require an invoice to have a receipt');
$listener = InvoiceSettlementListener::class;
$binding = app()->getBindings()[$listener]['concrete'];
app()->bind($listener, fn () => new InvoiceSettlementListener);
check(!ReceiptPresence::settlementGuardActive(), 'Replacing the actual settlement listener disables the guard');
app()->bind($listener, $binding);
check(ReceiptPresence::settlementGuardActive(), 'Restoring the guarded listener restores the guard');
$noteUpdated = App\Events\AdjustmentNote\Updated::class;
$registered = app('events')->getRawListeners()[$noteUpdated];
app('events')->forget($noteUpdated);
check(!ReceiptPresence::settlementGuardActive(), 'A missing native settlement event registration disables the guard');
foreach ($registered as $entry) app('events')->listen($noteUpdated, $entry);
check(ReceiptPresence::settlementGuardActive(), 'Restoring the event registration restores the guard');
$event = 'eloquent.updating: ' . Invoice::class;
$dispatcher = Invoice::getEventDispatcher();
$dispatcher->forget($event);
$dispatcher->listen($event, fn (Invoice $invoice) => null);
check(!ReceiptPresence::settlementGuardActive(), 'An unrelated updating hook is not the settlement guard');
// A fresh request after gateway deletion no longer installs the AE guards, but the receipt remains.
DB::table('extensions')->where('id', $nativeGateway->id)->update(['deleted_at' => now()]);
app()->bind($listener, fn () => new InvoiceSettlementListener);
check(ReceiptPresence::hasForInvoice($invoice) && !ReceiptPresence::settlementGuardActive(),
    'Deleting the gateway leaves retained receipts but no active guard in an unbooted request');
