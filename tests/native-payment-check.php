<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// The invoice page reloaded around one card payment: while Stripe answers, after it answered, and with the answer lost.
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Rules;

app('router')->getRoutes()->refreshNameLookups(); // The gateway added its routes after boot.
// This harness starts without the discovered listener that marks a funded invoice paid.
foreach ([App\Events\InvoiceTransaction\Created::class, App\Events\InvoiceTransaction\Updated::class] as $event) {
    if (!app('events')->hasListeners($event)) app('events')->listen($event, App\Listeners\InvoiceSettlementListener::class);
}
$intents = $sent = []; $reads = 0;
$answer = 'succeeded'; $lost = $down = false; $during = $creating = $reading = $missing = null;
$apply = function (string $id, string $status) use (&$intents) {
    $intents[$id] = ['status' => $status === 'declined' ? 'requires_payment_method' : $status, 'amount_received' => $status === 'succeeded' ? 2000 : 0,
        'last_payment_error' => $status === 'declined' ? ['type' => 'card_error', 'code' => 'card_declined'] : null,
        'payment_method' => 'pm_pay', 'latest_charge' => (object) []] + $intents[$id];
    if ($status === 'succeeded') $intents[$id] = (array) StripeHttp::withCharge((object) $intents[$id]);
};
Http::swap(new Factory); Http::preventStrayRequests();
Http::fake(function ($request) use (&$intents, &$sent, &$reads, &$answer, &$lost, &$down, &$during, &$creating, &$reading, &$missing, $apply) {
    $path = parse_url($request->url(), PHP_URL_PATH);
    parse_str($request->body(), $data);
    $error = fn (int $status) => Http::response(['error' => ['type' => 'api_error']], $status);
    if ($request->method() === 'POST') $sent[] = $path; else $reads++;
    if ($down) return $error(503);
    if (str_starts_with($path, '/v1/customers/')) return Http::response(['id' => 'cus_fixture', 'metadata' => []]);
    if ($path === '/v1/charges/ch_returned') return Http::response(['id' => 'ch_returned', 'payment_intent' => array_key_last($intents),
        'amount_captured' => 500, 'amount_refunded' => 500, 'paid' => true, 'disputed' => false, 'currency' => 'usd']);
    if ($path === '/v1/refunds') return Http::response(['data' => [['id' => 're_fixture', 'payment_intent' => array_key_last($intents),
        'charge' => 'ch_returned', 'amount' => 500, 'currency' => 'usd', 'status' => 'succeeded']], 'has_more' => false]);
    if ($path === '/v1/disputes') return Http::response(['data' => [], 'has_more' => false]);
    if ($path === '/v1/customer_sessions') return Http::response(['client_secret' => 'cuss_fixture']);
    if ($path === '/v1/payment_intents') {
        $id = 'pi_reload' . (count($intents) + 1);
        $intents[$id] = ['id' => $id, 'status' => 'requires_payment_method', 'client_secret' => $id . '_secret', 'confirmation_method' => 'automatic',
            'payment_method_types' => ['card', 'link'], 'amount' => (int) $data['amount'], 'amount_received' => 0, 'currency' => strtolower($data['currency']),
            'customer' => $data['customer'], 'metadata' => $data['metadata'], 'last_payment_error' => null, 'created' => time()];
        if ($creating) $creating();
        return Http::response($intents[$id]);
    }
    if ($path === '/v1/payment_intents/' . $missing) return Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing']], 404);
    if (!preg_match('#\A/v1/payment_intents/(\w+?)(?:/(confirm|cancel))?\z#', $path, $match)) throw new RuntimeException('Unexpected reload request: ' . $path);
    [, $id, $action] = $match + [2 => null];
    if ($action === null && $reading) { [$meanwhile, $reading] = [$reading, null]; $meanwhile(); }
    if ($action === 'cancel') $apply($id, 'canceled');
    if ($action === 'confirm') {
        if ($during) $during();
        if ($answer !== null) $apply($id, $answer);
        if ($lost) return $error(500);
        if ($answer === 'declined') return Http::response(['error' => $intents[$id]['last_payment_error'] + ['payment_intent' => $intents[$id]]], 402);
    }
    return Http::response($intents[$id]);
});
$bill = function () use ($user) {
    $invoice = App\Models\Invoice::create(['user_id' => $user->id, 'currency_code' => 'USD', 'due_at' => now()->addWeek(), 'status' => 'pending']);
    $invoice->items()->create(['quantity' => 1, 'price' => 20, 'description' => 'Fixture']);
    return $invoice->fresh();
};
// The address keeps ?pay after the customer opened the payment window, so a reload asks for that window again.
$load = fn ($invoice) => Livewire::withQueryParams(['pay' => 'true'])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
$confirms = function () use (&$sent) { return count(array_filter($sent, fn ($path) => str_ends_with($path, '/confirm'))); };
$words = fn ($page) => array_map(fn ($event) => $event['params'][0]['message'], $delivered($page));
$payments = fn ($invoice) => $invoice->transactions()->where('status', 'succeeded')->count();
$payShown = fn ($page) => str_contains($page->html(), __('invoices.pay_now'));
// Core's own flag stays off: the wait is drawn from the stored payment.
$waits = fn ($page, $as = 'Checking payment') => !$page->get('checkPayment') && str_contains($page->html(), $as) && str_contains($page->html(), 'checkPaymentStatus') && !$payShown($page);
$still = fn ($page, $words) => str_contains($page->html(), e($words)) && !str_contains($page->html(), 'checkPaymentStatus') && !$payShown($page)
    && !preg_match('~' . preg_quote(e($words), '~') . '\s*<svg~', $page->html());
$reviewed = fn ($page) => $still($page, Rules::UNDER_REVIEW);
$pay = function ($invoice, ?callable $meanwhile = null) use ($gateway, &$during) {
    $during = $meanwhile;
    try { return submitElements($gateway, $invoice)->getData(true); } finally { $during = null; }
};

// Pay opens the card form, stays open and takes the payment.
$opens = function ($page, $invoice, string $when) use ($native, $pay, $payments, $confirms, $assert, &$answer) {
    $before = $confirms();
    $page->set('showPayModal', true)->set('selectedMethod', 'gateway-' . $native->id)->call('processPayment');
    $assert(str_contains($page->html(), 'id="payment-form"') && $page->get('showPayModal') && !str_contains($page->html(), 'checkPaymentStatus'), "Pay opens and stays open $when.");
    $answer = 'succeeded';
    $pay($invoice);
    $assert($payments($invoice) === 1 && $confirms() === $before + 1, "The new payment is sent once $when.");
};

// Reloaded before Stripe answered. The wait ends with the answer, and Pay comes back only with a payment that took nothing.
foreach (['succeeded' => __('invoices.invoice_paid'), 'requires_action' => Rules::BANK_CHECK_OPEN, 'declined' => Rules::NOT_CHARGED] as $answer => $expected) {
    [$invoice, $page, $before] = [$bill(), null, $confirms()];
    $pay($invoice, function () use (&$page, $load, $invoice, $waits, $assert, $native) {
        $page = $load($invoice);
        $assert($waits($page), 'A page loaded during the send waits for its answer and offers no Pay.');
        $page->call('checkPaymentStatus');
        $assert($waits($page), 'The wait goes on while Stripe has not answered.');
    });
    $page->call('checkPaymentStatus');
    $assert($words($page) === [$expected], "Answer $answer is told once: " . json_encode($words($page)));
    $assert(!str_contains($page->html(), 'checkPaymentStatus') && $payShown($page) === ($answer !== 'succeeded'), "Answer $answer ends the wait.");
    $assert($payments($invoice) === (int) ($answer === 'succeeded') && $confirms() === $before + 1, "Answer $answer: checking sends nothing.");
    if ($answer === 'succeeded') continue;
    $form = $page->set('selectedMethod', 'gateway-' . $native->id)->call('processPayment')->html();
    $assert(str_contains($form, 'id="payment-form"') && str_contains($form, $expected), "Answer $answer: the next card form says how the last payment stands.");
}

// Reloaded after Stripe asked for the bank check, which passed in the browser: the stored answer is older than the charge.
[$answer, $invoice] = ['requires_action', $bill()];
$id = $pay($invoice)['intent'];
$page = $load($invoice);
$assert($waits($page), 'A recent bank check is read again before the page says how it ended.');
$apply($id, 'succeeded');
$page->call('checkPaymentStatus');
$assert($words($page) === [__('invoices.invoice_paid')] && $payments($invoice) === 1, 'A charge after the bank check is told as paid.');

// The first tab still has its bank check open. This page brings Pay back without claiming that nothing was or will be charged.
[$answer, $invoice, $before] = ['requires_action', $bill(), $confirms()];
$id = $pay($invoice)['intent'];
$page = $load($invoice);
$page->call('checkPaymentStatus');
$assert($words($page) === [Rules::BANK_CHECK_OPEN] && $payShown($page), 'An open bank check is told as unfinished.');
$form = $page->set('selectedMethod', 'gateway-' . $native->id)->call('processPayment')->html();
$assert(!str_contains($form, 'not charged'), 'The next card form does not say that an open bank check took nothing.');
$apply($id, 'succeeded');
$pay($invoice);
$assert($payments($invoice) === 1 && $confirms() === $before + 1, 'Pay after the other tab finished finds that payment and sends none.');
// Unfinished, the check is cancelled at Stripe before the new payment is sent, and a page still waiting for it follows the new one.
[$invoice, $before] = [$bill(), $confirms()];
$id = $pay($invoice)['intent'];
$page = $load($invoice);
$pay($invoice, function () use (&$intents, $id, $page, $waits, $assert, $words) {
    $assert($intents[$id]['status'] === 'canceled', 'A new Pay cancels the open bank check first.');
    $page->call('checkPaymentStatus');
    $assert($waits($page) && !$words($page), 'A page waiting for the replaced payment waits for the new one.');
});
$assert($confirms() === $before + 2, 'The replacement is sent once.');

// The page looks between the new payment's row and its send. As on a fresh page, a payment that was not sent keeps nothing away,
// and the old payment's end is no news of it.
[$invoice, $before] = [$bill(), $confirms()];
$pay($invoice);
$page = $load($invoice);
[$answer, $creating] = ['succeeded', function () use ($page, $load, $invoice, $payShown, $assert, $words) {
    $assert(array_key_exists('sent_at', $row = checkoutCommand($invoice)) && $row['sent_at'] === null, 'The new payment is not sent yet.');
    $page->call('checkPaymentStatus');
    $assert($payShown($page) && !str_contains($page->html(), 'checkPaymentStatus') && $payShown($load($invoice)), 'An older tab offers Pay beside an unsent payment, as a fresh page does.');
    $assert(!$words($page), 'A new payment is not told as the old one: ' . json_encode($words($page)));
}];
$pay($invoice);
$creating = null;
$assert($payments($invoice) === 1 && $confirms() === $before + 2, 'The new payment is sent once.');

// The new payment is already at its bank check. A fresh page looks once more before it offers Pay, and so does the older tab.
[$answer, $invoice] = ['requires_action', $bill()];
$pay($invoice);
$page = $load($invoice);
seedCheckoutCommand($invoice, ['key' => 'checkout_other_tab']);
$page->call('checkPaymentStatus');
$assert($waits($page) && !$words($page) && $waits($load($invoice)), 'An older tab waits for a recent bank check, as a fresh page does.');

// Stripe cancelled the payment at its bank check, and removing it here breaks once. The page says nothing until it is gone.
[$answer, $invoice] = ['requires_action', $bill()];
$id = $pay($invoice)['intent'];
$page = $load($invoice);
$apply($id, 'canceled');
Illuminate\Support\Facades\DB::unprepared("CREATE TRIGGER fixture_keep BEFORE DELETE ON ae_stripe_attempts BEGIN SELECT RAISE(ABORT, 'fixture write failure'); END");
try { $page->call('checkPaymentStatus'); } finally { Illuminate\Support\Facades\DB::unprepared('DROP TRIGGER fixture_keep'); }
$assert(checkoutCommand($invoice) !== null && $waits($page) && !$words($page), 'A cancelled payment that is still stored keeps the page waiting: ' . json_encode($words($page)));
$page->call('checkPaymentStatus');
$assert(checkoutCommand($invoice) === null && $words($page) === [Rules::NOT_CHARGED] && $payShown($page), 'The next look ends it, says so and brings Pay back.');

// The money is on its way and no webhook has said so: Pay stays away, before and after Stripe's answer reaches the page.
[$answer, $invoice, $before, $page] = ['processing', $bill(), $confirms(), null];
$pay($invoice, function () use (&$page, $load, $invoice) { $page = $load($invoice); });
$page->call('checkPaymentStatus');
$assert($waits($page, __('invoices.payment_processing')) && !str_contains($page->html(), 'Checking payment'), 'A page that was checking says the payment is processing.');
$invoice->transactions()->where('status', 'processing')->delete();
$id = checkoutCommand($invoice)['intent_id'];
$page = $load($invoice);
$assert($waits($page, __('invoices.payment_processing')) && !str_contains($page->html(), 'Checking payment'), 'A page loaded while the money is on its way says so and offers no Pay.');
$page->call('checkPaymentStatus');
$assert($waits($page, __('invoices.payment_processing')) && !$words($page), 'The wait goes on while the money is on its way.');
$apply($id, 'succeeded');
$page->call('checkPaymentStatus');
$assert($words($page) === [__('invoices.invoice_paid')] && $payments($invoice) === 1 && $confirms() === $before + 1, 'Money that arrived is told as paid.');
// Money on its way can still fail.
$invoice = $bill();
$id = $pay($invoice)['intent'];
$invoice->transactions()->where('status', 'processing')->delete();
$page = $load($invoice);
$apply($id, 'declined');
$page->call('checkPaymentStatus');
$assert($words($page) === [Rules::NOT_CHARGED] && $payShown($page), 'A processing payment that failed brings Pay back.');
$opens($page, $invoice, 'after a processing payment failed');

// Stripe cancelled a processing payment, and marking it failed breaks once. The next look still finds the payment and ends it.
require_once __DIR__ . '/Support/ConsumerFixtures.php';
$webhook = new Paymenter\Extensions\Gateways\AeStripe\AeStripe(['stripe_secret_key' => 'rk_test_fixture', 'stripe_webhook_secret' => 'whsec_fixture']);
$held = fn ($invoice) => $invoice->transactions()->where('status', 'processing')->exists();
$breaks = false;
App\Models\InvoiceTransaction::updating(function () use (&$breaks) { if ($breaks) throw new RuntimeException('fixture write failure'); });
foreach (['page', 'recovery', 'credit'] as $look) {
    [$answer, $invoice] = ['processing', $bill()];
    $id = $pay($invoice)['intent'];
    $webhook->webhook(Paymenter\Extensions\Gateways\AeStripe\Tests\ConsumerFixtures::signedEvent('payment_intent.processing', $intents[$id], 'whsec_fixture'));
    $assert($held($invoice), 'Stripe told the shop that the payment is processing.');
    $page = $load($invoice)->call('checkPaymentStatus'); // Core waits for the processing row too, and its first look goes before ours.
    $apply($id, 'canceled');
    $run = fn () => match ($look) {
        'page' => $page->call('checkPaymentStatus'),
        'recovery' => $gateway->retryChargeAttempts(),
        'credit' => $gateway->cancelInvoicePayments($invoice), // As before account credit is applied: true once the invoice is free.
    };
    $breaks = true;
    try { $run(); } catch (RuntimeException $e) { $assert($e->getMessage() === 'fixture write failure', $e->getMessage()); } finally { $breaks = false; }
    $assert(checkoutCommand($invoice) !== null && $held($invoice), "A broken write in the $look keeps the payment for the next look.");
    $assert(!$payShown($page) && !$words($page), "The page offers no Pay after a broken write in the $look.");
    $assert($run() !== false, "The next look in the $look frees the invoice.");
    $assert(checkoutCommand($invoice) === null && !$held($invoice), "The next look in the $look ends the payment.");
    $opens($load($invoice), $invoice, "after a broken write in the $look");
}

// Stripe's late processing event arrives just before one of the locks this work takes. Whichever it is, the payment and its
// processing row end together, or both stay for the next look.
$arrive = null;
Illuminate\Support\Facades\DB::listen(function ($query) use (&$arrive) {
    if ($arrive && str_contains($query->sql, 'ae_stripe_locks') && str_starts_with($query->sql, 'insert') && Illuminate\Support\Facades\DB::transactionLevel() === 0) $arrive();
});
foreach (['page', 'recovery', 'credit', 'confirm'] as $look) for ($lock = 1; ; ++$lock) {
    [$answer, $invoice] = ['processing', $bill()];
    $page = $id = null;
    $late = function () use (&$arrive, &$id, &$intents, $webhook, $lock) {
        static $seen = [];
        $seen[$lock] = ($seen[$lock] ?? 0) + 1;
        if ($seen[$lock] !== $lock) return;
        $arrive = null; // The webhook takes locks of its own.
        $webhook->webhook(Paymenter\Extensions\Gateways\AeStripe\Tests\ConsumerFixtures::signedEvent('payment_intent.processing', ['status' => 'processing'] + $intents[$id], 'whsec_fixture'));
    };
    if ($look === 'confirm') {
        // The Confirm itself is answered as cancelled.
        $answer = 'canceled';
        $pay($invoice, function () use (&$arrive, &$id, $late, $invoice) { $id = checkoutCommand($invoice)['intent_id']; $arrive = $late; });
    } else {
        $id = $pay($invoice)['intent'];
        if ($look === 'page') $page = $load($invoice);
        $apply($id, 'canceled');
        $arrive = $late;
        match ($look) {
            'page' => $page->call('checkPaymentStatus'),
            'recovery' => $gateway->retryChargeAttempts(),
            'credit' => $gateway->cancelInvoicePayments($invoice),
        };
    }
    [$arrived, $arrive] = [$arrive === null, null];
    if (!$arrived) { $assert($lock > 1, "The $look takes a lock."); break; }
    $assert(checkoutCommand($invoice) !== null || !$held($invoice), "A processing event before lock $lock of the $look leaves nothing stuck.");
    if (checkoutCommand($invoice)) $gateway->cancelInvoicePayments($invoice);
    $assert(checkoutCommand($invoice) === null && !$held($invoice), "The next look after lock $lock of the $look frees the invoice.");
}

// The answer is lost and Stripe charged the card.
[$answer, $lost, $invoice, $before] = ['succeeded', true, $bill(), $confirms()];
$pay($invoice);
$assert($invoice->fresh()->status === 'pending', 'The lost answer leaves the invoice unpaid.');
$page = $load($invoice);
$assert($waits($page), 'A lost answer keeps the page waiting.');
$down = true; $page->call('checkPaymentStatus'); $down = false;
$assert($waits($page) && !$words($page), 'With Stripe unreachable the page keeps looking and claims nothing.');
$page->call('checkPaymentStatus');
$assert($words($page) === [__('invoices.invoice_paid')] && $payments($invoice) === 1 && $confirms() === $before + 1, 'The charge is found and recorded once, with no second send.');

// The answer is lost and Stripe shows no outcome: no second payment until its cancel is verified.
[$answer, $invoice, $before] = [null, $bill(), $confirms()];
$pay($invoice);
$page = $load($invoice);
$page->call('checkPaymentStatus');
$assert($waits($page) && !$words($page), 'An unknown outcome keeps the page waiting.');
$lost = false;
$second = $load($invoice)->set('selectedMethod', 'gateway-' . $native->id)->call('processPayment');
$assert($waits($second) && $words($second) === [Rules::CHECKING_EARLIER], 'Pay is refused while the outcome is unknown.');
$assert(($pay($invoice)['message'] ?? null) === Rules::CHECKING_EARLIER && $confirms() === $before + 1, 'A form open in another tab sends no second payment.');
ageCheckoutSend($invoice);
$gateway->retryChargeAttempts();
$assert(checkoutCommand($invoice) === null, 'Recovery cancels the overdue send at Stripe.');
$page->call('checkPaymentStatus');
$assert($words($page) === [Rules::NOT_CHARGED] && $payShown($page) && $payments($invoice) === 0, 'The verified cancel ends the wait, and Pay is back.');

// Stripe cancelled the payment and recovery has not run: the page that waited, or a tab opened before the payment, ends it.
foreach ([true, false] as $waiting) {
    [$answer, $invoice, $page] = [null, $bill(), null];
    if (!$waiting) $page = $load($invoice);
    $lost = true; $pay($invoice); $lost = false;
    $page ??= $load($invoice);
    $apply(checkoutCommand($invoice)['intent_id'], 'canceled');
    if ($waiting) {
        $page->call('checkPaymentStatus');
        $assert($words($page) === [Rules::NOT_CHARGED] && $payShown($page), 'A payment Stripe cancelled brings Pay back.');
    }
    $opens($page, $invoice, $waiting ? 'after the wait for a cancelled payment' : 'in a tab older than the cancelled payment');
}

// Another tab replaces the payment while this page asks Stripe about it. The new one gets its own 20 minutes.
[$answer, $lost, $invoice, $clock] = [null, true, $bill(), Illuminate\Support\Carbon::getTestNow()];
$pay($invoice);
$page = $load($invoice);
try {
    Illuminate\Support\Carbon::setTestNow(now()->addMinutes(15));
    $old = checkoutCommand($invoice)['key'];
    $reading = function () use (&$lost, $gateway, $pay, $invoice) { $lost = false; $gateway->retryChargeAttempts(); $lost = true; $pay($invoice); };
    $page->call('checkPaymentStatus');
    $assert(checkoutCommand($invoice)['key'] !== $old && $waits($page) && !$words($page), 'The old payment\'s end is not told for the new one.');
    Illuminate\Support\Carbon::setTestNow(now()->addMinutes(10));
    $page->call('checkPaymentStatus');
    $assert($waits($page) && !$words($page), 'The new payment is still asked about when the old one would have timed out.');
    [$lost, $asked] = [false, $reads];
    Illuminate\Support\Carbon::setTestNow(now()->addMinutes(11));
    $page->call('checkPaymentStatus');
    $assert($still($page, Rules::CHECKING) && $reads === $asked, 'Its own 20 minutes end the asking.');
} finally { Illuminate\Support\Carbon::setTestNow($clock); $lost = false; }

// The payment that replaced another is on hold before its Confirm. Nothing was sent, so only the card waits for staff: account
// credit still pays the invoice.
[$answer, $lost, $invoice] = [null, true, $bill()];
$pay($invoice);
$lost = false;
$open = $load($invoice);
seedCheckoutCommand($invoice, ['key' => 'checkout_held', 'intent_id' => null, 'step' => null, 'sent_at' => null, 'state' => 'hold']);
[$asked, $before] = [$reads, $confirms()];
$open->call('checkPaymentStatus');
$assert($words($open) === [Rules::REVIEW] && $payShown($open) && $reads === $asked, 'An open page says that the card payment needs a review, and offers Pay.');
$assert($gateway->cardRefusals([$invoice->fresh()]) === [$invoice->id => Rules::REVIEW], 'A theme can show the review beside the card.');
$user->credits()->create(['currency_code' => 'USD', 'amount' => 20]);
foreach (['open' => $open, 'fresh' => $load($invoice)] as $name => $page) {
    $page->set('showPayModal', true)->set('selectedMethod', 'gateway-' . $native->id)->call('processPayment');
    $assert($words($page) === [Rules::REVIEW] && $payShown($page) && $page->get('showPayModal'), "The $name page refuses the card for the review and keeps the other ways to pay.");
}
$page->set('selectedMethod', 'credit')->call('processPayment');
$assert($invoice->fresh()->status === 'paid' && $payments($invoice) === 1 && $confirms() === $before, 'Account credit pays the invoice once, and the card is not charged.');

// Staff account for the funds of a held payment. The processing row an earlier webhook wrote ends with it.
[$answer, $invoice] = ['processing', $bill()];
$id = $pay($invoice)['intent'];
$webhook->webhook(Paymenter\Extensions\Gateways\AeStripe\Tests\ConsumerFixtures::signedEvent('payment_intent.processing', $intents[$id], 'whsec_fixture'));
seedCheckoutCommand($invoice, ['state' => 'hold', 'reason' => 'Stripe received part of this payment. Check the funds before replacing it.']);
$intents[$id] = ['status' => 'canceled', 'amount_received' => 500, 'latest_charge' => 'ch_returned'] + $intents[$id];
$assert($held($invoice), 'The held payment has a processing row.');
$gateway->resolveChargeAttempt($invoice, null, accountedEvidence: 'Refund re_fixture verified in Stripe');
$assert(checkoutCommand($invoice) === null && !$held($invoice), 'Accounting for the funds ends the payment and its processing row.');
$opens($load($invoice), $invoice, 'after staff accounted for the held payment');

// Stripe reports part of the money: staff look at it, and the page does not say that nothing was charged.
[$answer, $lost, $invoice] = [null, true, $bill()];
$pay($invoice);
$page = $load($invoice);
$held = checkoutCommand($invoice)['intent_id'];
$intents[$held]['amount_received'] = 500;
$page->call('checkPaymentStatus');
$assert($reviewed($page) && !$words($page), 'A held payment is told as under review.');

// Stripe does not know the payment. The page waits until recovery hands it to staff, then says so and asks Stripe no more.
[$answer, $lost, $invoice, $before] = [null, true, $bill(), $confirms()];
$pay($invoice);
[$lost, $missing] = [false, checkoutCommand($invoice)['intent_id']];
$page = $load($invoice);
$page->call('checkPaymentStatus');
$assert($waits($page), 'A payment Stripe cannot find is still being checked until recovery has ruled on it.');
$gateway->retryChargeAttempts();
$asked = $reads;
$page->call('checkPaymentStatus');
$assert($reviewed($page), 'An open page says the held payment is under review and stops polling.');
$page->call('checkPaymentStatus');
$assert($reviewed($load($invoice)) && $reads === $asked, 'A held payment is told on every load, and Stripe is not asked again.');
$assert(($pay($invoice)['message'] ?? null) === Rules::REVIEW && $confirms() === $before + 1, 'A form open in another tab sends nothing over a held payment.');
$missing = null;

// A tab left open while Stripe or recovery is down asks for 20 minutes, then says how to look again. Pay stays away.
foreach ([[null, 'Checking payment', Rules::CHECKING], ['processing', __('invoices.payment_processing'), Rules::PROCESSING]] as [$answer, $waiting, $stopped]) {
    [$lost, $invoice, $clock] = [$answer === null, $bill(), Illuminate\Support\Carbon::getTestNow()];
    $pay($invoice);
    $page = $load($invoice);
    [$lost, $down] = [false, true];
    try {
        Illuminate\Support\Carbon::setTestNow(now()->addMinutes(19));
        $page->call('checkPaymentStatus');
        $assert($waits($page, $waiting), "The wait outlasts recovery's cutoff: $waiting.");
        Illuminate\Support\Carbon::setTestNow(now()->addMinutes(2));
        $asked = $reads;
        $page->call('checkPaymentStatus');
        $assert($still($page, $stopped) && $reads === $asked, "An old wait stops asking and offers no Pay: $stopped");
        $page->call('$refresh');
        $assert($still($page, $stopped), 'It stays stopped when the page is drawn again.');
        $assert($waits($load($invoice), $waiting), 'A reload looks again.');
    } finally { Illuminate\Support\Carbon::setTestNow($clock); $down = false; }
}

// An invoice closed meanwhile ends the wait without asking Stripe.
[$answer, $lost, $invoice] = [null, true, $bill()];
$pay($invoice);
$page = $load($invoice);
$lost = false;
App\Models\Invoice::withoutEvents(fn () => $invoice->fresh()->update(['status' => 'cancelled']));
$asked = $reads;
$page->call('checkPaymentStatus');
$assert(!str_contains($page->html(), 'checkPaymentStatus') && !$words($page) && $reads === $asked, 'A cancelled invoice ends the wait.');

// The first try is declined, the second is sent and has no answer yet. Any news of the declined one leaves this wait alone.
[$answer, $invoice, $before] = ['declined', $bill(), $confirms()];
$pay($invoice);
$failed = $invoice->transactions()->where('status', 'failed')->sole();
[$answer, $lost] = [null, true];
$pay($invoice);
$id = checkoutCommand($invoice)['intent_id'];
$clock = Illuminate\Support\Carbon::getTestNow();
try {
    $page = $load($invoice);
    $assert($waits($page), 'A page loaded after the second try waits for it.');
    foreach ([5, 10] as $seconds) {
        Illuminate\Support\Carbon::setTestNow(now()->addSeconds(5));
        Illuminate\Support\Facades\DB::table('invoice_transactions')->where('id', $failed->id)->update(['updated_at' => now()]); // Stripe's late webhook.
        $page->call('checkPaymentStatus');
        $assert($waits($page) && !$words($page), "After $seconds seconds the declined try has not ended the wait for the second.");
    }
    $lost = false;
    $apply($id, 'succeeded');
    $page->call('checkPaymentStatus');
    $assert($words($page) === [__('invoices.invoice_paid')] && $payments($invoice) === 1 && $confirms() === $before + 2, 'The second try is told as paid, sent once.');
} finally { Illuminate\Support\Carbon::setTestNow($clock); }

// ?checkPayment is core's or another gateway's wait. It may end before ours or after it, and neither ends the other.
$other = fn ($invoice) => Livewire::withQueryParams(['checkPayment' => 'true'])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
$clock = Illuminate\Support\Carbon::getTestNow();
try {
    foreach (['requires_action', 'declined'] as $ends) {
        [$answer, $lost, $invoice] = [null, true, $bill()];
        $pay($invoice);
        $lost = false;
        $page = $other($invoice);
        $page->call('checkPaymentStatus');
        $apply(checkoutCommand($invoice)['intent_id'], $ends);
        $page->call('checkPaymentStatus');
        $assert($page->get('checkPayment') && !$words($page) && !$payShown($page) && str_contains($page->html(), 'checkPaymentStatus')
            && !isset($page->effects['xjs']), "Our payment ended with $ends and left the other wait and its address alone.");
    }
    [$answer, $lost, $invoice] = [null, true, $bill()];
    $pay($invoice);
    $lost = false;
    $page = $other($invoice);
    $page->call('checkPaymentStatus');
    Illuminate\Support\Carbon::setTestNow(now()->addSeconds(5));
    $invoice->transactions()->create(['transaction_id' => 'other_1', 'amount' => 20, 'status' => 'failed']);
    $page->call('checkPaymentStatus');
    $assert($waits($page), 'Core ended its own wait on a failure, and ours still keeps Pay away.');
} finally { Illuminate\Support\Carbon::setTestNow($clock); }

// Our own return opens the invoice with no ?checkPayment: the stored payment starts the wait.
[$answer, $invoice] = ['processing', $bill()];
$id = $pay($invoice)['intent'];
$return = $gateway->finishPayment(new Illuminate\Http\Request(['invoice' => $invoice->id, 'payment_intent' => $id, 'payment_intent_client_secret' => $id . '_secret']));
$assert($return->getTargetUrl() === route('invoices.show', $invoice), 'A return from the bank opens the plain invoice address.');
$assert($waits($load($invoice), __('invoices.payment_processing')), 'The invoice it opens waits for the money.');

echo "PASS: $checks payment check checks ($theme)\n";
