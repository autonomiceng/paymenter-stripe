<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\BillingAgreement;

$run('charge-read-timeout', function ($invoice, $stripe) use ($gateway) {
    $stripe->failure = function ($verb, $path) {
        if (str_starts_with($path, '/charges/')) throw new Illuminate\Http\Client\ConnectionException('No answer');
    };
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    check(checkoutClaim($invoice) && !ExtensionHelper::$payments && count($stripe->charges) === 1,
        'A missing charge read leaves the successful debit claimed, with no payment posted');
    $stripe->failure = null;
    ageCheckoutSend($invoice);
    $gateway->retryChargeAttempts();
    $gateway->retryChargeAttempts();
    check(checkoutCommand($invoice) === null && count(ExtensionHelper::$payments) === 1
        && count($stripe->confirms) === 1 && count($stripe->charges) === 1, 'Recovery reads the charge and never confirms it again');
});

$run('no-redebit', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'processing';
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $intent = $stripe->intents['pi_test1']; $intent->status = 'requires_payment_method';
    $intent->last_payment_error = (object) ['code' => 'payment_method_provider_decline'];
    $gateway->webhook(eventRequest($intent, type: 'payment_intent.payment_failed'));
    $stale = clone $intent; $stale->status = 'processing';
    $gateway->webhook(eventRequest($stale, type: 'payment_intent.processing'));
    check(failedPaymentRow($invoice->id, $intent->id), 'A late Processing event cannot replace the Failed row');
    $stripe->status = 'succeeded';
    $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    check(count($stripe->confirms) === 1 && !$stripe->charges, 'A failed saved debit is never retried by recovery after its failure webhook');
    check($gateway->charge($invoice, 20, new BillingAgreement) === true, 'A customer can explicitly pay after a failed debit');
});

$run('upgrade-processing', function ($invoice, $stripe) use ($gateway) {
    $stripe->intents['pi_old'] = (object) ['id' => 'pi_old', 'status' => 'processing', 'customer' => 'cus_owner', 'currency' => 'usd', 'amount' => 2000, 'amount_received' => 0, 'metadata' => (object) ['invoice_id' => 920, 'ae_stripe_gateway' => '1']];
    ExtensionHelper::$payments['920:pi_old'] = ['status' => 'processing', 'amount' => 20, 'gateway' => 'AeStripe'];
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    $stripe->intents['pi_old']->status = 'requires_payment_method'; $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
    paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
    check(count($stripe->intents) === 1 && !$stripe->confirms && !$stripe->charges, 'A processing row without a command holds Pay and is not debited again by recovery');
    invoke($gateway, 'recordIntentPayment', $stripe->intents['pi_old'], 'failed');
    check($gateway->charge($invoice, 20, new BillingAgreement) && count($stripe->charges) === 1, 'A pre-upgrade debit holds Pay until its failure settles, which permits payment');
});

foreach ([20, 30] as $total) {
    $run('settle-earlier-' . $total, function ($invoice, $stripe) use ($gateway, $total) {
        $stripe->loseConfirm = true;
        paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement));
        $old = $stripe->intents[array_key_last($stripe->intents)];
        $invoice->total = $total;
        $attempt = checkoutCommand($invoice);

        // A duplicate delivery also closes a matching row left behind by older settlement code.
        $gateway->webhook(eventRequest($old));
        $ended = checkoutCommand($invoice) === null;
        seedCheckoutCommand($invoice, $attempt);
        $applications = ExtensionHelper::$applications;
        $gateway->webhook(eventRequest($old));
        check($ended && checkoutCommand($invoice) === null && ExtensionHelper::$applications === $applications
            && (float) ExtensionHelper::$payments[$invoice->id . ':' . $old->id]['amount'] === 20.0,
            'The earlier success books once and ends its attempt including on replay');
        if ($total === 20) return;

        $stripe->status = 'requires_action';
        $result = submitElements($gateway, $invoice, ['amount' => 1000]);
        $intent = $stripe->intents[$result['data']['intent']];
        $replacement = checkoutCommand($invoice);
        $gateway->webhook(eventRequest($old));
        check($intent->amount === 1000 && checkoutCommand($invoice) === $replacement,
            'Replaying the earlier success preserves the new form for the remainder');
        $intent->status = 'succeeded'; $intent->amount_received = 1000;
        $gateway->webhook(eventRequest($intent));
        check((float) ExtensionHelper::$payments['920:' . $intent->id]['amount'] === 10.0, 'A remaining balance can actually be paid');
    });
}

$run('cleanup', function ($invoice, $stripe) use ($gateway) {
    legacyElementsIntent($gateway, $invoice);
    $gateway->charge($invoice, 20, new BillingAgreement);
    check(checkoutCommand($invoice) === null, 'A fully recorded payment removes its finished attempt property');
});
