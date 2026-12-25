<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Checkout locks: a deadlock victim runs again or stops cleanly, and a declined renewal is never confirmed twice.
// Loaded by tests/checkout-locks.php.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\{DB, Event};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Payer, PaymentRequest, RenewalState};

// Pay chosen as a deadlock victim runs again from the locked balance check, so the customer gets a working page.
$victims = 0;
$loseWrites = function (string $table) use (&$victims) {
    beforeWrite($table, function ($values, $sql) use (&$victims) {
        if ($victims <= 0 || !str_starts_with($sql, 'insert')) return;
        --$victims;
        throw new Illuminate\Database\QueryException('mysql', $sql, [],
            new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
    });
};
$loseWrites('ae_stripe_attempts');
$created = 0;
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use (&$created) {
    if ($verb === 'get' && $path === '/customers/cus_11') return ['id' => 'cus_11'];
    if ($verb === 'post' && $path === '/customer_sessions') return ['client_secret' => 'cuss_11'];
    if ($verb === 'post' && $path === '/payment_intents') {
        ++$created;
        return ['id' => 'pi_victim_371', 'status' => 'requires_payment_method', 'amount' => $data['amount'], 'amount_received' => 0,
            'currency' => strtolower($data['currency']), 'customer' => $data['customer'], 'confirmation_method' => 'automatic',
            'payment_method_types' => $data['allowed_payment_method_types'], 'latest_charge' => null, 'client_secret' => 'pi_victim_secret',
            'metadata' => (object) $data['metadata']];
    }
    throw new RuntimeException('Unexpected Pay request: ' . $verb . ' ' . $path);
};
$victims = 1;
try {
    try { [$view] = $open($gateway, $invoiceFor(371, 11), true); } catch (Throwable $e) { $view = get_class($e) . ': ' . $e->getMessage(); }
} finally {
    beforeWrite('ae_stripe_attempts', null);
}
$attempt = checkoutCommand((object) ['id' => 371, 'user' => User::find(11)]);
check(is_object($view) && $victims === 0 && $view->id === 'pi_victim_371' && $created === 1
    && ($attempt['intent_id'] ?? null) === 'pi_victim_371',
    'A Pay chosen as a deadlock victim runs again and reserves one intent: ' . (is_string($view) ? $view : ''));
// A deadlock while recording a declined renewal never resends its Confirm; the decline is recorded in new transactions.
$invoice = nativeInvoice(381, 20, 'USD');
$due = now()->addDays(7)->format('Y-m-d');
$invoice->update(['due_at' => $due]);
$agreement = nativeAgreement(381, 'pm_renewal381');
$service = nativeService([$invoice]);
$service->update(['billing_agreement_id' => $agreement->id, 'expires_at' => $due]);
$intent = (object) ['id' => 'pi_renewal381', 'status' => 'requires_payment_method', 'amount' => 2000, 'amount_received' => 0, 'currency' => 'usd',
    'customer' => 'cus_owner', 'confirmation_method' => 'manual', 'payment_method_types' => ['card'], 'latest_charge' => 'ch_previous381',
    'metadata' => (object) ['invoice_id' => '381', 'ae_stripe_gateway' => '1'], 'payment_method' => 'pm_renewal381'];
$params = ['payment_method' => 'pm_renewal381', 'off_session' => 'true'];
seedCheckoutCommand($invoice, ['key' => 'checkout_renewal381', 'intent_id' => $intent->id,
    'agreement_id' => $agreement->id, 'amount_minor' => 2000, 'card' => 'pm_renewal381']);
$schedule = ['state' => RenewalState::Active, 'agreement_id' => $agreement->id, 'cutoff' => $due, 'retries' => 0, 'due_at' => null,
    'authority' => ['services' => [(int) $service->id], 'generation' => 0]];
seedRenewalSchedule($invoice, $schedule);
$claimed = checkoutCommand($invoice);
$earlierRefusal = function () use ($gateway, $invoice) {
    $row = $gateway->withReceiptScope((int) $invoice->user_id, fn () => App\Helpers\ExtensionHelper::addFailedPayment($invoice, 'AeStripe', 20, null, 'pi_previous381')); // The previous intent's refusal.
    DB::table('ae_stripe_transaction_methods')->insert(['invoice_transaction_id' => $row->id,
        'label' => 'Visa ending in 1111', 'failure_reason' => 'This card has expired.']);
    return $row->id;
};
$earlierId = $earlierRefusal();
$posts = [];
$GLOBALS['stripeHandler'] = function ($verb, $path) use (&$intent, &$posts) {
    if ($verb === 'get' && preg_match('~^/payment_intents/pi_bank(\d+)$~', $path, $match)) {
        return ['id' => basename($path), 'status' => 'requires_action', 'amount' => 2000, 'amount_received' => 0,
            'currency' => 'usd', 'customer' => 'cus_owner', 'metadata' => ['invoice_id' => $match[1], 'ae_stripe_gateway' => '1']];
    }
    if ($verb === 'get' && $path === '/payment_intents/pi_renewal381') return $intent;
    if ($verb === 'get' && $path === '/payment_methods/pm_renewal381') return nativeCard('pm_renewal381');
    if ($verb === 'get' && $path === '/charges/ch_declined381') return ['id' => 'ch_declined381', 'payment_intent' => $intent->id, 'status' => 'failed'];
    if ($verb !== 'post' || !str_starts_with($path, '/payment_intents/pi_renewal381')) throw new RuntimeException('Unexpected renewal request: ' . $verb . ' ' . $path);
    $posts[] = $path;
    if ($path === '/payment_intents/pi_renewal381') return $intent;
    $intent->last_payment_error = (object) ['code' => 'card_declined', 'decline_code' => 'insufficient_funds'];
    $intent->latest_charge = 'ch_declined381'; // Stripe keeps the declined charge on the intent.
    throw new StripeFixtureError(402, ['error' => ['code' => 'card_declined', 'decline_code' => 'insufficient_funds']]);
};
$victims = 1;
$loseWrites('invoice_transactions');
// Core tells the customer about a failed payment; discovery misses its listener under this fixture's linked app folder.
(new Database\Seeders\EmailTemplateSeeder)->run();
Event::listen(App\Events\InvoiceTransaction\Created::class, App\Listeners\SendMailListener::class);
// A host builds the failed payment mail once the payment commits, in its own transaction.
[$atMail, $told] = [[], count(notices())];
Event::listen(App\Events\InvoiceTransaction\Created::class, function ($event) use ($gateway, &$atMail) {
    $payment = $event->invoiceTransaction;
    if ($payment->transaction_id === 'pi_renewal381') DB::afterCommit(function () use ($gateway, $payment, &$atMail) {
        $atMail[] = DB::transaction(fn () => $gateway->autoPayRetryAt(Invoice::find($payment->invoice_id)));
    });
});
try {
    try { invoke($gateway, 'confirmAttempt', $invoice, $intent->id, $params, 'checkout_renewal381', 2000, 'usd'); $declined = 'not declined'; }
    catch (Throwable $e) { $declined = get_class($e) . ': ' . $e->getMessage(); }
} finally {
    beforeWrite('invoice_transactions', null);
}
$stored = checkoutCommand($invoice);
check($victims === 0 && $posts === ['/payment_intents/pi_renewal381/confirm']
    && str_ends_with($declined, 'PaymentDeclinedException: Insufficient funds. Try a different card, or contact your bank.')
    && App\Models\InvoiceTransaction::where('invoice_id', 381)->where('status', 'failed')->count() === 2 && !isset($stored['step'])
    && App\Models\InvoiceTransaction::find($earlierId)->transaction_id === 'pi_previous381'
    && DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $earlierId)->value('label') === 'Visa ending in 1111',
    'A deadlock recording a declined renewal sends one confirmation and keeps both refusals and the earlier method label: '
        . json_encode(['posts' => $posts, 'result' => $declined]));
same('The failed payment mail reads the next try once, after a rolled back decline too', [now()->addDays(2)->format('Y-m-d')], array_map(fn ($at) => date('Y-m-d', $at), $atMail));
same('One declined charge gives the customer one notice, about its invoice', [route('invoices.show', $invoice)], array_column(array_slice(notices(), $told), 'url'));
App\Models\NotificationTemplate::query()->delete();
// Native transaction rollback must preserve the earlier refusal until recovery commits both rows.
// Run the same fixture for automatic renewal and an ordinary customer saved-card payment.
foreach ([true, false] as $automatic) {
    App\Models\InvoiceTransaction::where('invoice_id', 381)->delete();
    DB::table('ae_stripe_attempts')->delete();
    DB::table('ae_stripe_renewals')->delete();
    if ($automatic) seedRenewalSchedule($invoice, $schedule);
    seedCheckoutCommand($invoice, ['by_customer' => !$automatic] + $claimed);
    [$intent->latest_charge, $posts, $victims] = ['ch_previous381', [], 3];
    $earlierId = $earlierRefusal();
    unset($intent->last_payment_error);
    $loseWrites('invoice_transactions');
    try {
        try { invoke($gateway, 'confirmAttempt', $invoice, $intent->id, $params, 'checkout_renewal381', 2000, 'usd'); $declined = 'not declined'; }
        catch (Throwable $e) { $declined = get_class($e) . ': ' . $e->getMessage(); }
    } finally {
        beforeWrite('invoice_transactions', null);
    }
    $stored = checkoutCommand($invoice);
    check($victims === 0 && DB::transactionLevel() === 0 && $declined === 'Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException: '
        . 'We are checking this payment automatically. Refresh the invoice for its status.'
        && checkoutClaim($invoice)['key'] === 'checkout_renewal381_c'
        && (!$automatic || renewalSchedule($invoice)['state'] === RenewalState::Active) && App\Models\InvoiceTransaction::where('invoice_id', 381)->count() === 1,
        'A decline whose every recording is a deadlock victim keeps its claimed confirmation and records nothing alone: '
            . json_encode(['result' => $declined, 'attempt' => $stored]));
    if ($automatic) {
        $writes = 0;
        $countWrite = function () use (&$writes) { ++$writes; };
        beforeWrite('ae_stripe_attempts', $countWrite);
        beforeWrite('ae_stripe_renewals', $countWrite);
        beforeWrite('invoice_transactions', $countWrite);
        try { $pending = $gateway->charge($invoice->fresh(), 20, $agreement); }
        finally {
            beforeWrite('ae_stripe_attempts', null);
            beforeWrite('ae_stripe_renewals', null);
            beforeWrite('invoice_transactions', null);
        }
        check($pending === true && count($posts) === 1 && $writes === 0 && checkoutCommand($invoice) === $stored
            && App\Models\InvoiceTransaction::where('invoice_id', 381)->count() === 1,
            'Competing console dispatch returns pending without writing Stripe or recording a local payment');
    }
    // The interrupted customer send must be recovered in one scan even behind a full batch of bank checks.
    if (!$automatic) {
        for ($id = 12000; $id < 12100; ++$id) {
            seedCheckoutCommand(nativeInvoice($id), ['state' => 'action', 'intent_id' => 'pi_bank' . $id,
                'amount_minor' => 2000, 'step' => 1, 'sent_at' => time() - 600, 'created_at' => time() - 600]);
        }
    }
    try { $next = $gateway->retryChargeAttempts(); } catch (Throwable $e) { $next = get_class($e) . ': ' . $e->getMessage(); }
    $stored = checkoutCommand($invoice);
    check(count($posts) === 1 && !isset($stored['step']) && (!$automatic || renewalSchedule($invoice)['state'] === RenewalState::Waiting)
        && App\Models\InvoiceTransaction::where('invoice_id', 381)->where('status', 'failed')->count() === 2
        && App\Models\InvoiceTransaction::find($earlierId)->transaction_id === 'pi_previous381'
        && DB::table('ae_stripe_transaction_methods')->where('invoice_transaction_id', $earlierId)->value('label') === 'Visa ending in 1111',
        ($automatic ? 'The renewal worker' : 'Ordinary saved-card recovery') . ' records that decline once and never confirms it again: ' . json_encode(['posts' => $posts, 'result' => $next]));
}
// A key that can read but not charge refuses the Confirm, while the read after it still works. The renewal waits for the key.
seedRenewalSchedule($invoice, $schedule);
seedCheckoutCommand($invoice, $claimed);
$next = nativeInvoice(382, 20, 'USD');
seedCheckoutCommand($next, ['key' => 'checkout_next382', 'intent_id' => 'pi_next382', 'agreement_id' => $agreement->id, 'amount_minor' => 2000, 'card' => 'pm_renewal381', 'created_at' => time() + 60]);
unset($intent->last_payment_error);
$told = count(notices()); $normal = $GLOBALS['stripeHandler']; $calls = [];
$GLOBALS['stripeHandler'] = function ($verb, $path, ...$rest) use ($normal, &$calls) {
    $calls[] = $path;
    return $verb === 'post' ? throw new StripeFixtureError(403) : $normal($verb, $path, ...$rest);
};
$gateway->retryChargeAttempts();
same('A refused key at Confirm keeps the debit and its renewal, tells the customer nothing and stops the run',
    ['checkout_renewal381', RenewalState::Active, 0, '/payment_intents/pi_renewal381/confirm', false],
    [checkoutCommand($invoice)['key'] ?? null, renewalSchedule($invoice)['state'] ?? null, count(array_filter(array_slice(notices(), $told), fn ($notice) => $notice['user_id'] == $invoice->user_id)), end($calls),
        in_array('/payment_intents/pi_next382', $calls, true)]);
DB::table('ae_stripe_attempts')->delete(); DB::table('ae_stripe_renewals')->delete();
// A Pay that is a deadlock victim on every attempt is rolled back and asks the customer to try again.
$created = 0;
$GLOBALS['stripeHandler'] = function ($verb, $path) use (&$created) {
    if ($verb === 'get' && $path === '/customers/cus_11') return ['id' => 'cus_11'];
    if ($verb === 'post' && $path === '/customer_sessions') return ['client_secret' => 'cuss_11'];
    if ($verb === 'post' && $path === '/payment_intents') ++$created;
    throw new RuntimeException('Unexpected Pay request: ' . $verb . ' ' . $path);
};
$victims = 3;
$loseWrites('ae_stripe_attempts');
try {
    try { $open($gateway, $invoiceFor(372, 11), true); $view = 'no error'; } catch (Throwable $e) { $view = $e; }
} finally {
    beforeWrite('ae_stripe_attempts', null);
}
check($victims === 0 && $view instanceof Illuminate\Database\QueryException && $created === 0
    && DB::transactionLevel() === 0 && checkoutCommand((object) ['id' => 372, 'user' => User::find(11)]) === null,
    'A reservation that loses every attempt to a deadlock writes no intent or command');
