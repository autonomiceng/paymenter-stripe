<?php
use App\Helpers\ExtensionHelper;
use App\Models\{Gateway, Invoice, Properties, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\{DB, Http, Log};

$oldHandler = Http::$handler;
$methodPayments = ExtensionHelper::$payments;
$receiptKeys = array_flip(['ae_stripe_receipts', 'ae_stripe_receipt_entries']);
$methodReceipts = array_intersect_key(DB::$tables, $receiptKeys);
ExtensionHelper::$payments = [];
DB::$tables['ae_stripe_receipts'] = DB::$tables['ae_stripe_receipt_entries'] = [];
Gateway::$enabled = true;
Gateway::$rows = null;
Gateway::$bundled = false;
$user = User::$row = new User(new Properties('cus_owner'));
$invoice = Invoice::$row = new Invoice($user);
$invoice->total = 1000; // Independent label receipts stay below the invoice balance; return behavior has its own fixtures.
Invoice::$rows = [];
// A failed charge keeps its own card and a safe reason, including webhook redelivery.
$declined = (object) ['id' => 'pi_declinedlabel', 'currency' => 'usd', 'amount' => 2000, 'amount_received' => 0,
    'customer' => 'cus_owner', 'metadata' => (object) ['invoice_id' => 12, 'ae_stripe_gateway' => '1'],
    'last_payment_error' => (object) ['code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'message' => 'never-store',
        'payment_method' => (object) ['type' => 'card', 'card' => (object) ['brand' => 'visa', 'last4' => '0002']]]];
$incompleteDecline = clone $declined;
$incompleteDecline->last_payment_error = (object) ['code' => 'card_declined'];
$gateway->webhook(eventRequest($incompleteDecline, type: 'payment_intent.payment_failed'));
$genericReason = DB::$tables['ae_stripe_transaction_methods'][crc32('12:pi_declinedlabel')]['failure_reason'];
$gateway->webhook(eventRequest($declined, type: 'payment_intent.payment_failed'));
$gateway->webhook(eventRequest($declined, type: 'payment_intent.payment_failed'));
$failure = DB::$tables['ae_stripe_transaction_methods'][crc32('12:pi_declinedlabel')] ?? null;
check(($failure['label'] ?? null) === 'Visa **** 0002', 'Failed payment retains the declined card');
check(($failure['failure_reason'] ?? null) === 'Insufficient funds.', 'Failed payment retains a plain decline reason');
check(!str_contains(json_encode($failure), 'never-store'), 'Raw provider errors are not stored');
$fixtures = [
    'card' => ['type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'fingerprint' => 'never-store']],
    'link' => ['type' => 'link', 'link' => ['email' => 'payer@example.com']],
    'bank' => ['type' => 'us_bank_account', 'us_bank_account' => ['last4' => '6789', 'fingerprint' => 'never-store']],
    'unknown' => ['type' => 'future_wallet'],
    'missing' => null,
    'missingtype' => ['card' => []],
    'emptytype' => ['type' => ''],
    'invalidtype' => ['type' => []],
    'incomplete' => ['type' => 'card', 'card' => ['brand' => 'visa']],
    'invalidlast4' => ['type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '12345']],
    'missingbank' => ['type' => 'us_bank_account'],
    'missingideal' => ['type' => 'ideal'],
    'missingbancontact' => ['type' => 'bancontact'],
    'missingsofort' => ['type' => 'sofort'],
    'invalidemail' => ['type' => 'link', 'link' => ['email' => 'invalid']],
    'oversized' => ['type' => str_repeat('w', 256)],
];
$expected = ['card' => 'Visa **** 4242', 'link' => 'Link (p***@example.com)',
    'bank' => 'US Bank Account **** 6789', 'unknown' => 'Future wallet', 'missing' => null, 'missingtype' => null, 'emptytype' => null, 'invalidtype' => null, 'incomplete' => null,
    'invalidlast4' => null, 'missingbank' => null, 'missingideal' => null, 'missingbancontact' => null,
    'missingsofort' => null, 'invalidemail' => 'Link', 'oversized' => null];
foreach (['payment_intent.succeeded', 'payment_intent.processing'] as $eventType) {
    foreach ($fixtures as $name => $details) {
        $id = 'pi_label' . $name . ($eventType === 'payment_intent.processing' ? 'processing' : 'success');
        $methodIntent = (object) ['id' => $id, 'currency' => 'usd', 'amount' => 2000, 'amount_received' => 2000,
            'customer' => 'cus_owner', 'metadata' => (object) ['invoice_id' => 12, 'ae_stripe_gateway' => '1'],
            'latest_charge' => (object) ['payment_method_details' => json_decode(json_encode($details))]];
        $before = count(Http::$calls);
        $gateway->webhook(eventRequest($methodIntent, type: $eventType));
        $gateway->webhook(eventRequest($methodIntent, type: $eventType));
        $rows = DB::$tables['ae_stripe_transaction_methods'] ?? [];
        $row = $rows[crc32('12:' . $id)] ?? null;
        check(($row['label'] ?? null) === $expected[$name], "$name label on $eventType");
        check($row === null || array_keys($row) === ['invoice_transaction_id', 'label'], 'Only display label and local ID stored');
        check(count(Http::$calls) === $before, 'Label extraction needs no other requests');
        check(!str_contains(json_encode($rows), 'never-store') && !str_contains(json_encode($rows), 'payer@'), 'No fingerprint or full Link email stored');
    }
}
$methodIntent->id = 'pi_retrieved';
$methodIntent->latest_charge = 'py_fixture';
Http::$handler = function ($verb, $path) use ($fixtures) {
    check($verb === 'get' && $path === '/charges/py_fixture', 'Only one charge retrieve');
    check(!DB::$locked, 'Optional method retrieval must not hold settlement locks');
    return ['id' => 'py_fixture', 'payment_method_details' => $fixtures['card'], 'outcome' => ['type' => 'blocked', 'reason' => 'highest_risk_level']];
};
$before = count(Http::$calls);
$gateway->webhook(eventRequest($methodIntent, type: 'payment_intent.processing'));
$gateway->webhook(eventRequest($methodIntent, type: 'payment_intent.processing'));
check(count(Http::$calls) === $before + 1, 'Processing replay with a stored label does not retrieve again');
$methodIntent->latest_charge = (object) ['payment_method_details' => (object) $fixtures['link']];
$gateway->webhook(eventRequest($methodIntent));
$gateway->webhook(eventRequest($methodIntent));
check(count(Http::$calls) === $before + 1, 'Unexpanded charge retrieves once across processing and success');
check(DB::$tables['ae_stripe_transaction_methods'][crc32('12:pi_retrieved')]['label'] === $expected['link'], 'The successful charge replaces its processing label and survives replay');
$methodIntent->id = 'pi_failedlabel';
$deliverFailure = fn ($intent) => $gateway->webhook(eventRequest($intent, type: 'payment_intent.payment_failed'));
$staffFailure = fn () => DB::$tables['ae_stripe_transaction_methods'][crc32('12:pi_failedlabel')]['staff_failure'];
$methodIntent->latest_charge = 'py_fixture';
$methodIntent->last_payment_error = (object) ['code' => 'card_declined', 'decline_code' => 'insufficient_funds'];
$before = count(Http::$calls);
$deliverFailure($methodIntent);
check(count(Http::$calls) === $before + 1 && DB::$tables['ae_stripe_transaction_methods'][crc32('12:pi_failedlabel')]['label'] === 'Visa **** 4242', 'Failed payment retrieves and retains its card');
$before = count(Http::$calls);
$deliverFailure($methodIntent);
check(count(Http::$calls) === $before && DB::$tables['ae_stripe_transaction_methods'][crc32('12:pi_failedlabel')]['label'] === 'Visa **** 4242', 'Failure redelivery retains its known card without optional I/O');
unset($methodIntent->last_payment_error);
$deliverFailure($methodIntent);
$replay = DB::$tables['ae_stripe_transaction_methods'][crc32('12:pi_failedlabel')];
$methodIntent->last_payment_error = (object) ['code' => 'card_declined', 'advice_code' => 'do_not_try_again'];
$deliverFailure($methodIntent);
same('A sparse stop on the same Charge keeps the confirmed block reason', 'high_risk', $staffFailure());
unset($methodIntent->last_payment_error);
$otherCharge = clone $methodIntent;
$otherCharge->latest_charge = (object) ['id' => 'ch_other'];
$deliverFailure($otherCharge);
$otherRow = DB::$tables['ae_stripe_transaction_methods'][crc32('12:pi_failedlabel')];
same('Another failed Charge without details cannot borrow the previous card or reason',
    ['', $genericReason], [$otherRow['label'], $otherRow['failure_reason']]);
same('A sparse replay keeps the checked Charge and both reasons',
    ['high_risk', hash('sha256', 'py_fixture'), $failure['failure_reason']],
    [$replay['staff_failure'], $replay['checked_charge_sha256'], $replay['failure_reason']]);
$methodIntent->latest_charge = 'ch_race';
Http::$handler = function () use ($deliverFailure, $methodIntent) {
    $confirmed = clone $methodIntent;
    $confirmed->latest_charge = (object) ['id' => 'ch_race', 'outcome' => (object) ['type' => 'blocked']];
    $deliverFailure($confirmed);
    throw new ConnectionException('No answer');
};
$deliverFailure($methodIntent);
check($staffFailure() === 'blocked', 'A failed lookup preserves the block recorded by a concurrent delivery');
$before = count(Http::$calls);
$methodIntent->latest_charge = 'ch_noanswer';
Http::$handler = fn () => throw new ConnectionException('No answer');
same('A failed Charge lookup still acknowledges the decline', 200, $deliverFailure($methodIntent)['status']);
check(count(Http::$calls) === $before + 1 && $staffFailure() === 'generic_decline',
    'A different Charge gets its own lookup and never inherits the previous block');
Http::$handler = fn () => ['id' => 'ch_noanswer', 'outcome' => ['type' => 'blocked']];
$deliverFailure($methodIntent);
check($staffFailure() === 'blocked', 'Redelivery recovers the block after the first lookup failed');
// A legacy PaymentIntent can fail and then reuse its transaction for another card.
$retryIntent = clone $methodIntent;
$retryIntent->id = 'pi_labelretry';
$retryIntent->latest_charge = (object) ['payment_method_details' => json_decode(json_encode($fixtures['card']))];
$retryId = crc32('12:pi_labelretry');
$gateway->webhook(eventRequest($retryIntent, type: 'payment_intent.processing'));
check(DB::$tables['ae_stripe_transaction_methods'][$retryId]['label'] === 'Visa **** 4242', 'Processing records the first attempt card');
$gateway->webhook(eventRequest($retryIntent, type: 'payment_intent.payment_failed'));
$gateway->webhook(eventRequest($retryIntent, type: 'payment_intent.payment_failed'));
check(DB::$tables['ae_stripe_transaction_methods'][$retryId]['label'] === 'Visa **** 4242' && isset(DB::$tables['ae_stripe_transaction_methods'][$retryId]['failure_reason']), 'Failure and its replay retain the failed card and reason');
$retryIntent->latest_charge = 'ch_retrycard';
$currentRetry = $retryIntent;
Http::$handler = function ($verb, $path) use (&$currentRetry) {
    check($verb === 'get' && $path === '/charges/ch_retrycard' && !DB::$locked, 'Retry retrieves its new charge before locking');
    return ['payment_method_details' => ['type' => 'card', 'card' => ['brand' => 'mastercard', 'last4' => '4444']]] + StripeHttp::charge($currentRetry);
};
$gateway->webhook(eventRequest($retryIntent));
check(DB::$tables['ae_stripe_transaction_methods'][$retryId]['label'] === 'Mastercard **** 4444', 'Successful retry records its own card on the reused transaction');
$retryIntent->latest_charge = (object) ['payment_method_details' => json_decode(json_encode($fixtures['card']))];
$before = ExtensionHelper::$applications;
$gateway->webhook(eventRequest($retryIntent));
$gateway->webhook(eventRequest($retryIntent, type: 'payment_intent.payment_failed'));
check(DB::$tables['ae_stripe_transaction_methods'][$retryId]['label'] === 'Mastercard **** 4444', 'Success replay and late failure keep the first successful label');
check(ExtensionHelper::$applications === $before && ExtensionHelper::$payments['12:pi_labelretry']['status'] === 'succeeded', 'Replayed success and late failure never rewrite a settled transaction');
// Failure can clear the processing label after success prepares, before it locks.
$raceIntent = clone $retryIntent;
$raceIntent->id = 'pi_labelretryrace';
$raceId = crc32('12:pi_labelretryrace');
$gateway->webhook(eventRequest($raceIntent, type: 'payment_intent.processing'));
$raceIntent->latest_charge = 'ch_retrycard';
$currentRetry = $raceIntent;
DB::$beforeUserLock = function () use ($gateway, $raceIntent) {
    $gateway->webhook(eventRequest($raceIntent, type: 'payment_intent.payment_failed'));
};
$gateway->webhook(eventRequest($raceIntent));
check((DB::$tables['ae_stripe_transaction_methods'][$raceId]['label'] ?? null) === 'Mastercard **** 4444', 'Success prepares its new card even when failure clears the old label while waiting for locks');
$gateway->webhook(eventRequest($raceIntent));
check((DB::$tables['ae_stripe_transaction_methods'][$raceId]['label'] ?? null) === 'Mastercard **** 4444', 'Concurrent retry retains its successful label on replay');
// The failed attempt's webhook can arrive after a retry has already succeeded.
$lateFailureIntent = clone $retryIntent;
$lateFailureIntent->id = 'pi_latefailurelabel';
$lateFailureId = crc32('12:pi_latefailurelabel');
$gateway->webhook(eventRequest($lateFailureIntent, type: 'payment_intent.processing'));
$successfulRetry = clone $lateFailureIntent;
$successfulRetry->latest_charge = 'ch_retrycard';
$currentRetry = $successfulRetry;
$gateway->webhook(eventRequest($successfulRetry));
$gateway->webhook(eventRequest($lateFailureIntent, type: 'payment_intent.payment_failed'));
check((DB::$tables['ae_stripe_transaction_methods'][$lateFailureId]['label'] ?? null) === 'Mastercard **** 4444', 'The successful charge replaces a processing label even when the old failure arrives later');
$gateway->webhook(eventRequest($lateFailureIntent));
check((DB::$tables['ae_stripe_transaction_methods'][$lateFailureId]['label'] ?? null) === 'Mastercard **** 4444', 'A replay cannot replace the first successful label with another method');
foreach ([new ConnectionException('offline'), new RequestException(404)] as $index => $error) {
    $methodIntent->id = 'pi_lookupfailure' . $index;
    Http::$handler = fn () => throw $error;
    $warnings = count(Log::$warnings);
    $response = $gateway->webhook(eventRequest($methodIntent));
    check(count(Log::$warnings) === $warnings + 1 && array_keys(end(Log::$warnings)[1]) === ['http_status', 'code']
        && !str_contains(json_encode(end(Log::$warnings)), $methodIntent->id) && !str_contains(json_encode(end(Log::$warnings)), $methodIntent->customer),
        'A failed settlement read logs only the safe Stripe error context');
    check($response['status'] === 503, 'An unavailable charge leaves settlement for redelivery');
    check(!isset(ExtensionHelper::$payments['12:' . $methodIntent->id]), 'No money is posted without charge evidence');
    check(!isset(DB::$tables['ae_stripe_transaction_methods'][crc32('12:' . $methodIntent->id)]), 'Lookup failure stores no invented label');
}
$methodIntent->id = 'pi_methodrace';
Http::$handler = fn () => ['payment_method_details' => $fixtures['card']] + StripeHttp::charge($methodIntent);
$before = count(Http::$calls);
DB::$beforeUserLock = function () use ($invoice) { $invoice->currency_code = 'eur'; };
$gateway->webhook(eventRequest($methodIntent));
check(count(Http::$calls) === $before + 1 && !isset(ExtensionHelper::$payments['12:pi_methodrace'])
    && !isset(DB::$tables['ae_stripe_transaction_methods'][crc32('12:pi_methodrace')]), 'Locked currency guard refuses changes after optional lookup');
$invoice->currency_code = 'usd';
foreach (['customer' => 'cus_other', 'currency' => 'eur'] as $field => $badValue) {
    $refused = clone $methodIntent;
    $refused->id = 'pi_refused' . $field;
    $refused->$field = $badValue;
    $before = count(Http::$calls);
    $gateway->webhook(eventRequest($refused));
    check(count(Http::$calls) === $before && !isset(DB::$tables['ae_stripe_transaction_methods'][crc32('12:' . $refused->id)]), 'Refused ' . $field . ' cannot capture a label');
}
$missingCharge = clone $methodIntent;
$missingCharge->id = 'pi_missingcharge';
$missingCharge->latest_charge = null;
$before = count(Http::$calls);
rejects(fn () => $gateway->webhook(eventRequest($missingCharge)), 'HTTP 503');
check(count(Http::$calls) === $before && !isset(DB::$tables['ae_stripe_transaction_methods'][crc32('12:pi_missingcharge')]), 'Missing charge shows no label and performs no lookup');
$missingCharge->id = 'pi_invalidcharge';
$missingCharge->latest_charge = '../ch_untrusted';
rejects(fn () => $gateway->webhook(eventRequest($missingCharge)), 'HTTP 503');
check(count(Http::$calls) === $before && !isset(DB::$tables['ae_stripe_transaction_methods'][crc32('12:pi_invalidcharge')]), 'Invalid charge identifier never becomes an API path');
Http::$handler = $oldHandler;
ExtensionHelper::$payments = $methodPayments;
DB::$tables = array_replace(array_diff_key(DB::$tables, $receiptKeys), $methodReceipts);
