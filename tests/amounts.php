<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Models\{BillingAgreement, Gateway, Invoice};
use Illuminate\Support\Facades\Http;

foreach ([[0.29, 29], ['19.99', 1999], [0.1 + 0.2, 30], ['1.005', 101], ['-1.005', -101], ['0.0049', 0]] as [$value, $expected]) {
    check(invoke($gateway, 'toMinorUnits', $value, 'USD') === $expected, 'Exact integer minor units: ' . $value);
}
foreach (['BIF','CLP','DJF','GNF','JPY','KMF','KRW','MGA','PYG','RWF','VND','VUV','XAF','XOF','XPF'] as $currency) {
    check(invoke($gateway, 'toMinorUnits', '123.5', $currency) === 124, $currency . ' has no fractional minor units');
    check(invoke($gateway, 'fromMinorUnits', 124, $currency) === 124.0, $currency . ' reverse conversion');
}
check(invoke($gateway, 'fromMinorUnits', 1999, 'usd') === 19.99, 'Reverse cents conversion');
check(invoke($gateway, 'toMinorUnits', '19.99', 'isk') === 2000, 'ISK API keeps two-decimal representation');
check(invoke($gateway, 'toMinorUnits', '5.125', 'kwd') === 5130 && invoke($gateway, 'fromMinorUnits', 5120, 'kwd') === 5.12,
    'Three-decimal currencies round to the store scale before conversion to Stripe thousandths');
rejects(fn () => invoke($gateway, 'toMinorUnits', intdiv(PHP_INT_MAX, 1000) + 1, 'kwd'), 'Payment amount too large');
foreach (['isk', 'ugx'] as $currency) {
    check(invoke($gateway, 'toMinorUnits', 500, $currency) === 50000, $currency . ' API retains two-decimal compatibility');
    check(invoke($gateway, 'fromMinorUnits', 50000, $currency) === 500.0, $currency . ' reverses compatibility scale');
}
foreach (['malformed' => 'not-an-amount', 'NaN' => NAN, 'infinity' => INF, 'negative infinity' => -INF,
    'oversized decimal' => '9999999999999999999999999999', 'oversized float' => PHP_FLOAT_MAX] as $label => $invalid) {
    try {
        invoke($gateway, 'toMinorUnits', $invalid, 'usd');
        throw new RuntimeException('Accepted invalid amount: ' . $label);
    } catch (InvalidArgumentException $e) {
        check(true, 'InvalidArgumentException rejects ' . $label);
    }
}
// The pay button names the amount being authorised: the store's price style in the invoice currency, else its code.
$priced = (object) ['currency_code' => 'USD', 'currency' => (object) ['prefix' => '$', 'suffix' => '', 'format' => '1,000.00']];
check(invoke($gateway, 'display', 1200000, 'usd', $priced) === '$12,000.00', 'Pay amount uses the store price style');
check(invoke($gateway, 'display', 12000, 'eur', $priced) === '120.00 EUR', 'A charge in another currency names its code');

$refundInvoice = new class extends Invoice {
    public $currency;
};
$refundInvoice->currency = $priced->currency;
foreach ([['USD', '19.99', 1999, 2, '$19.99'], ['JPY', '1500', 1500, 0, '1500 JPY']]
    as [$currency, $input, $minor, $places, $display]) {
    same("$currency refund input precision", $places, $gateway->refundCurrencyDecimals($currency));
    same("$currency refund submission", $minor, $gateway->refundToMinorUnits($input, $currency));
    same("$currency refund input value", (float) $input, $gateway->refundFromMinorUnits($minor, $currency));
    same("$currency refund display", $display, $gateway->displayRefundAmount($minor, $currency, $refundInvoice));
}

$priced->currency = (object) ['prefix' => '', 'suffix' => ' kr', 'format' => '1.000,00'];
$priced->currency_code = 'jpy';
check(invoke($gateway, 'display', 1234567, 'jpy', $priced) === '1.234.567 kr', 'Zero-decimal charges keep their decimals and separators');
check(invoke($gateway, 'display', 500, 'usd', (object) ['currency_code' => 'usd']) === '5.00 USD', 'No currency style falls back to the code');
// Staff evidence names no invoice: whole units for zero-decimal currencies, including ISK's two-decimal API scale.
check(invoke($gateway, 'display', 1500, 'jpy') === '1500 JPY' && invoke($gateway, 'display', 50000, 'isk') === '500 ISK',
    'Without an invoice, an amount keeps its currency decimals and code');
$previousHandler = Http::$handler;
Gateway::$enabled = true;
Http::$handler = function ($verb, $path, $data) {
    return match (true) {
        $path === '/customers/cus_owner' => ['id' => 'cus_owner'],
        $path === '/payment_intents' => ['id' => 'pi_amount', 'payment_method_types' => $data['allowed_payment_method_types'], 'amount' => $data['amount'], 'status' => 'requires_payment_method', 'confirmation_method' => 'automatic', 'currency' => $data['currency'], 'customer' => $data['customer'], 'client_secret' => 'pi_secret'],
        $path === '/customer_sessions' => ['client_secret' => 'cuss_secret'],
        default => throw new RuntimeException('Unexpected amount test request: ' . $path),
    };
};
$user->props->values = [];
$amountInvoice = clone $invoice; $amountInvoice->id = 918; $amountInvoice->total = 0.29; Invoice::$rows[918] = $amountInvoice;
$quote = $gateway->pay($amountInvoice, 0.29)['data']['quote'];
check($quote->amount === 29, 'Checkout sends integer cents');
$user->props->values = [];
$amountInvoice->currency_code = 'JPY'; $amountInvoice->total = 123;
$quote = $gateway->pay($amountInvoice, 123)['data']['quote'];
check($quote->amount === 123, 'JPY checkout sends yen');
unset(Invoice::$rows[918]);
Http::$handler = $previousHandler;
Gateway::$enabled = false;
