<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Checkout locks: a deadlock never confirms a declined charge twice, and a refused key keeps the debit.
// Loaded by tests/checkout-locks.php.
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Payments\RenewalState;

// A write chosen as a deadlock victim, as MariaDB reports it.
$victims = 0;
$loseWrites = function (string $table) use (&$victims) {
    beforeWrite($table, function ($values, $sql) use (&$victims) {
        if ($victims <= 0 || !str_starts_with($sql, 'insert')) return;
        --$victims;
        throw new Illuminate\Database\QueryException('mysql', $sql, [],
            new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
    });
};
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
