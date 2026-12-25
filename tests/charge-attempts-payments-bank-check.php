<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Charge attempts: a saved card's bank check, on Pay, on turn on and pay, and when the payment it checks changes.
// Loaded by tests/charge-attempts-payments-checkout.php.
use App\Helpers\ExtensionHelper;
use App\Models\{Audit, BillingAgreement, Invoice, Notification, User};
use Illuminate\Http\Request;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Rules};

/** A Livewire page that records the scripts a Pay's response runs in it. */
function payPage(): object
{
    return \Livewire\Livewire::$component = new class { public array $js = []; public function js($expression) { $this->js[] = $expression; } };
}

$run('saved-card-authentication-retry', function ($invoice, $stripe) use ($gateway) {
    $page = payPage();
    $card = new BillingAgreement(['ulid' => '01CARD']);
    try {
        $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, $card));
        $refusal = paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, $card));
        check(count($stripe->intents) === 1 && count($stripe->confirms) === 1 && count($page->js) === 2
            && str_contains($page->js[1], '"secret":"pi_test1_secret"') && str_contains($page->js[1], '"intent":"pi_test1"') && str_contains($page->js[1], '"card":"01CARD"'),
            'The page that sent each Pay gets the bank check of the one payment, which is sent once, beside the card that paid');
        // Core turns the refusal into a toast. The bank's prompt asks instead, so the page hook drops it from that Pay only.
        $toast = fn ($message) => new \Livewire\Features\SupportEvents\Event('notify', [['message' => $message, 'type' => 'error']]);
        $toasts = [];
        foreach (['bank check' => $page, 'other page' => new \stdClass] as $name => $component) {
            \Livewire\store($component)->set('dispatched', [$toast($refusal), $toast('Other')]);
            \Paymenter\Extensions\Gateways\AeStripe\Payments\Checkout::withoutBankCheckToast($component);
            $toasts[$name] = array_map(fn ($event) => $event->serialize()['params'][0]['message'], \Livewire\store($component)->get('dispatched'));
        }
        same('The Pay that opens the bank check sends no toast of it', ['bank check' => ['Other'],
            'other page' => [$refusal, 'Other']], $toasts);
    } finally { \Livewire\Livewire::$component = null; }
    $stripe->status = 'succeeded';
    $result = submitElements($gateway, $invoice);
    check($result['data']['status'] === 'succeeded' && $stripe->intents['pi_test1']->status === 'canceled'
        && $stripe->charges === [[$result['data']['intent'], 2000, null]] && $stripe->intents[$result['data']['intent']]->payment_method === 'pm_paid',
        'The card form cancels the saved card waiting on its bank and charges the card typed into it');
});

$run('saved-card-authentication-staff', function ($invoice, $stripe) use ($gateway) {
    $page = payPage();
    try {
        $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
        \Illuminate\Support\Facades\Auth::$id = 99;
        foreach ([new BillingAgreement, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other'])] as $card) {
            same('Staff paying with a saved card wait for the customer\'s open bank check',
                Rules::CHECKING_EARLIER, paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, $card)));
        }
        check(count($page->js) === 1 && count($stripe->intents) === 1 && $stripe->intents['pi_test1']->status === 'requires_action' && count($stripe->confirms) === 1,
            'Staff never receive the customer\'s bank check, and never cancel it');
    } finally { \Illuminate\Support\Facades\Auth::$id = 7; \Livewire\Livewire::$component = null; }
});

$run('saved-card-authentication-auto-pay', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action';
    // Pay and turn on Auto Pay answers in JSON, so its refusal opens no bank check.
    paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement, false,
        \Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account::autoPayIntentConsent($invoice->user, true)));
    $page = payPage();
    try { paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement)); }
    finally { \Livewire\Livewire::$component = null; }
    $plain = $stripe->intents['pi_test2'] ?? null;
    check($stripe->intents['pi_test1']->status === 'canceled' && $plain && ($plain->metadata->ae_stripe_auto_pay ?? '') === '' && count($page->js) === 1
        && str_contains($page->js[0], '"intent":"pi_test2"') && str_contains($page->js[0], '"auto_pay":false'),
        'A plain Pay after a refused Pay and turn on Auto Pay is its own payment, and its bank check sends no Auto Pay opt-in');
});

/**
 * Turn on and pay whose first payment the bank asks to confirm: returns its bank check, then runs $then with a resend
 * that names the checked payment (the theme's continuation), over the invoice and a second open invoice.
 */
function turnOnBankCheck($gateway, $invoice, $stripe, callable $then): void
{
    foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = \App\Models\Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
    unset($row);
    $service = \App\Models\Service::$row; \App\Models\Service::$row = null; // Auto Pay is off, with no service paying by card.
    $second = new Invoice(User::$row); $second->id = 922; Invoice::$rows[922] = $second;
    $turnOn = fn (?string $intent = null) => $gateway->turnOnAutoPayAndPay($invoice->user, new BillingAgreement(['ulid' => '01CARD']),
        [[$invoice, '20.00'], [$second, '20.00']], \Paymenter\Extensions\Gateways\AeStripe\AeStripe::AUTO_PAY_CONSENT, $intent);
    $stripe->status = 'requires_action';
    $check = $turnOn()['invoices'][0]['bank_check'] ?? [];
    same('Pay and turn on Auto Pay gives its customer the bank check of its payment, with its Auto Pay choice',
        ['pi_test1_secret', '01CARD', 'pi_test1', true], [$check['secret'] ?? null, $check['card'] ?? null, $check['body']['intent'] ?? null, $check['body']['auto_pay'] ?? null]);
    try { $then($turnOn, $second); }
    finally { \App\Models\Service::$row = $service; unset(Invoice::$rows[922]); }
}

$run('turn-on-and-pay-bank-check', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn, $second) use ($gateway, $stripe) {
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'succeeded';
    $again = $turnOn('pi_test1');
    check($again['enabled'] && $stripe->charges === [['pi_test1', 2000, 'pm_test'], ['pi_test2', 2000, 'pm_test']]
        && ($gateway->autoPayDefault(User::$row)['agreement_id'] ?? null) === 4,
        'After the check passes, its continuation pays that payment once, turns Auto Pay on and pays the next invoice: ' . json_encode($again));
}));

foreach (['passed' => ['requires_confirmation', 'succeeded'], 'left open' => ['requires_action', 'requires_action']] as $case => [$checked, $status]) {
    $run('turn-on-and-pay-later-bank-check', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn, $second) use ($gateway, $stripe, $case, $checked, $status) {
        $stripe->intents['pi_test1']->status = 'requires_confirmation';
        $stripe->beforeConfirm = fn ($intent) => $stripe->status = $intent->id === 'pi_test1' ? 'succeeded' : 'requires_action';
        $again = $turnOn('pi_test1');
        $consent = autoPayRow(User::$row);
        $check = $again['invoices'][1]['bank_check']['body'] ?? [];
        same('A later invoice gives its customer its own bank check, with no Auto Pay choice',
            [true, 922, 'pi_test2', false, false], [$again['enabled'], $check['invoice'] ?? null, $check['intent'] ?? null, $check['save'] ?? null, $check['auto_pay'] ?? null]);
        $stripe->beforeConfirm = null; $stripe->intents['pi_test2']->status = $checked; $stripe->status = 'succeeded';
        $answer = $gateway->confirmPayment(new Request($check));
        $first = ['pi_test1', 2000, 'pm_test'];
        same("A later bank check $case moves that payment alone", [$status, $status === 'succeeded' ? [$first, ['pi_test2', 2000, 'pm_test']] : [$first]], [$answer['data']['status'] ?? null, $stripe->charges]);
        same("A later bank check $case leaves the saved Auto Pay consent as it is", $consent, autoPayRow(User::$row));
        if ($status === 'succeeded') return;
        $gateway->charge($second, 20, new BillingAgreement);
        same('An invoice whose bank check was left open can still be paid, once', ['canceled', [$first, ['pi_test3', 2000, 'pm_test']]], [$stripe->intents['pi_test2']->status, $stripe->charges]);
    }));
}

$run('turn-on-and-pay-bank-check-settled', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn) use ($gateway, $invoice, $stripe) {
    // The checked payment settles first, here through the confirm route, which turns Auto Pay on with its consent.
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'succeeded';
    $gateway->confirmPayment(new Request(['intent' => 'pi_test1', 'amount' => 2000, 'save' => false, 'auto_pay' => true]));
    $again = $turnOn('pi_test1');
    check($again['enabled'] && count($again['invoices']) === 2 && !isset($again['invoices'][1]['message'])
        && $stripe->charges === [['pi_test1', 2000, 'pm_test'], ['pi_test2', 2000, 'pm_test']],
        'A continuation after its payment settled still pays the other invoices: ' . json_encode($again));
}));

$run('turn-on-and-pay-bank-check-pending', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn) use ($gateway, $stripe) {
    // The owed Confirm comes back undecided: the payment is still in flight, not through.
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'requires_confirmation';
    $again = $turnOn('pi_test1');
    check(!$again['enabled'] && $again['invoices'] === [['id' => 920, 'status' => 'checking']] && $gateway->autoPayDefault(User::$row) === null
        && !$stripe->charges && !empty($again['message']),
        'A continuation whose Confirm is undecided reports the payment as being checked: ' . json_encode($again));
}));

$run('turn-on-and-pay-bank-check-processing', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn) use ($gateway, $stripe) {
    // The owed Confirm comes back processing: funds are on the way.
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'processing';
    $again = $turnOn('pi_test1');
    check(!$again['enabled'] && $again['invoices'] === [['id' => 920, 'status' => 'processing']] && $gateway->autoPayDefault(User::$row) === null
        && !$stripe->charges && !empty($again['message']),
        'A continuation whose Confirm is processing reports the payment as processing: ' . json_encode($again));
}));

$run('turn-on-and-pay-bank-check-off', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn) use ($gateway, $invoice, $stripe) {
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'succeeded';
    \Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account::nextAutoPayGeneration($invoice->user); // Off, after the consent.
    $again = $turnOn('pi_test1');
    check(!$again['enabled'] && $gateway->autoPayDefault(User::$row) === null && $stripe->charges === [['pi_test1', 2000, 'pm_test']]
        && str_contains($again['message'] ?? '', 'Auto Pay did not turn on'),
        'A continuation after Off pays only the checked payment and leaves Auto Pay off: ' . json_encode($again));
}));

$run('turn-on-and-pay-bank-check-settled-off', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn) use ($gateway, $invoice, $stripe) {
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'succeeded';
    $gateway->confirmPayment(new Request(['intent' => 'pi_test1', 'amount' => 2000, 'save' => false, 'auto_pay' => true]));
    $gateway->turnOffAutoPay($invoice->user); // Off after the checked payment turned it on.
    $again = $turnOn('pi_test1');
    check(!$again['enabled'] && $gateway->autoPayDefault(User::$row) === null && $stripe->charges === [['pi_test1', 2000, 'pm_test']]
        && str_contains($again['message'] ?? '', 'Auto Pay did not turn on'),
        'A continuation after its payment settled and Auto Pay was turned off keeps the payment and leaves Auto Pay off: ' . json_encode($again));
}));

$run('turn-on-and-pay-bank-check-replaced', fn ($invoice, $stripe) => turnOnBankCheck($gateway, $invoice, $stripe, function ($turnOn) use ($gateway, $invoice, $stripe) {
    $page = payPage(); // A plain Pay replaces the checked payment with its own bank check.
    try { paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement)); }
    finally { \Livewire\Livewire::$component = null; }
    $confirms = count($stripe->confirms);
    $again = $turnOn('pi_test1');
    check(($again['message'] ?? null) === Rules::NOT_COMPLETED && !$again['enabled']
        && count($stripe->intents) === 2 && $stripe->intents['pi_test2']->status === 'requires_action' && count($stripe->confirms) === $confirms,
        'A continuation of a replaced payment refuses and leaves the current payment alone: ' . json_encode($again));
}));

// Pay with the same card while its bank check is open resumes it only as the same payment (Commands::samePay).
foreach (['amount' => [1000, 'usd'], 'currency' => [2000, 'eur']] as $mismatch => [$amount, $currency]) {
    $run('saved-card-authentication-stale-' . $mismatch, function ($invoice, $stripe) use ($gateway, $amount, $currency) {
        $page = payPage();
        try {
            $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
            paymentStops(fn () => $gateway->charge($invoice, 20, new BillingAgreement, $amount, false, $currency));
        } finally { \Livewire\Livewire::$component = null; }
        check(count($stripe->intents) === 1 && $stripe->intents['pi_test1']->status === 'requires_action' && count($page->js) === 1,
            'A stale quote neither opens the bank check nor cancels it');
    });
}

$run('saved-card-authentication-balance-changed', function ($invoice, $stripe) use ($gateway) {
    $page = payPage();
    try {
        $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
        $invoice->total = 25;
        paymentStops(fn () => $gateway->chargeAccepted($invoice, 25, new BillingAgreement));
    } finally { \Livewire\Livewire::$component = null; }
    check($stripe->intents['pi_test1']->status === 'canceled' && ($stripe->intents['pi_test2']->amount ?? null) === 2500
        && count($page->js) === 2 && str_contains($page->js[1], '"intent":"pi_test2"'),
        'After the balance changes, the same card replaces its bank check with one for the balance due');
});

$run('saved-card-authentication-consent-generation', function ($invoice, $stripe) use ($gateway) {
    $account = \Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account::class;
    $stripe->status = 'requires_action';
    paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement, false, $account::autoPayIntentConsent($invoice->user, true)));
    $account::nextAutoPayGeneration($invoice->user); // Auto Pay turned off after that consent.
    paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement, false, $account::autoPayIntentConsent($invoice->user, true)));
    check($stripe->intents['pi_test1']->status === 'canceled' && ($stripe->intents['pi_test2']->metadata->ae_stripe_auto_pay_gen ?? null) === '1',
        'Fresh Auto Pay consent replaces a payment whose consent an Off made stale');
});

$run('saved-card-authentication-retiring', function ($invoice, $stripe) use ($gateway) {
    $page = payPage();
    try {
        $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
        seedCheckoutCommand($invoice, ['state' => 'retiring']); // A cancel committed here before Stripe answered.
        paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
    } finally { \Livewire\Livewire::$component = null; }
    check($stripe->intents['pi_test1']->status === 'canceled' && count($page->js) === 2 && str_contains($page->js[1], '"intent":"pi_test2"'),
        'A retiring bank check finishes its cancel, and the Pay opens a check of its own');
});

/** A saved-card Pay whose bank check passed, while its request to the panel was lost: Stripe asks for the Confirm again. */
function passedBankCheck($gateway, $invoice, $stripe): void
{
    $stripe->status = 'requires_action'; paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
    $stripe->intents['pi_test1']->status = 'requires_confirmation'; $stripe->status = 'succeeded';
}

$run('saved-card-authentication-lost-confirm', function ($invoice, $stripe) use ($gateway) {
    passedBankCheck($gateway, $invoice, $stripe);
    same('Pay with the same card finishes a bank check that passed', true, $gateway->chargeAccepted($invoice, 20, new BillingAgreement));
    check(count($stripe->intents) === 1 && count($stripe->confirms) === 2 && $stripe->confirms[1][0] === $stripe->confirms[0][0] . '2'
        && $stripe->charges === [['pi_test1', 2000, 'pm_test']], 'Its second Confirm pays the authenticated payment once');
});

foreach (['form', 'other-card'] as $by) {
    $run('saved-card-authentication-lost-confirm-'.$by, function ($invoice, $stripe) use ($gateway, $by) {
        passedBankCheck($gateway, $invoice, $stripe);
        if ($by === 'form') {
            check(isset($gateway->pay($invoice, 20)['data']['quote']), 'The card form opens beside a bank check that passed');
            $paid = submitElements($gateway, $invoice)['data']['intent'] ?? null;
        } else {
            $gateway->chargeAccepted($invoice, 20, new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other']));
            $paid = 'pi_test2';
        }
        check($stripe->intents['pi_test1']->status === 'canceled' && $stripe->charges === [[$paid, 2000, $by === 'form' ? null : 'pm_other']],
            'Another Pay cancels a bank check that passed and charges its own card once');
    });
}
