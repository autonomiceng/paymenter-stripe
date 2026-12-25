<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Checkout locks: two customers who write at once never deadlock, from staff reviews and saved cards to returns and disputes.
// Loaded by tests/checkout-locks.php.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\{DB, Event};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\EntryKind;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Payer, PaymentRequest, RenewalState};

// Two payments from the wrong Stripe customer settle at once: each records a staff review alert for its invoice.
$GLOBALS['stripeHandler'] = fn ($verb, $path) => throw new RuntimeException('Unexpected review request: ' . $verb . ' ' . $path);
$review = fn (int $invoiceId, int $userId) => (object) ['id' => 'pi_review_' . $invoiceId, 'status' => 'succeeded', 'amount' => 2000,
    'amount_received' => 2000, 'currency' => 'usd', 'customer' => 'cus_wrong', 'metadata' => (object) ['invoice_id' => (string) $invoiceFor($invoiceId, $userId)->id, 'ae_stripe_gateway' => '1']];
$firstReview = $review(311, 11);
$secondReview = $review(312, 12);
$indexNow();
$firstTrace = traced(fn () => invoke($gateway, 'recordIntentPayment', $firstReview, 'succeeded', false));
$secondTrace = traced(fn () => invoke($gateway, 'recordIntentPayment', $secondReview, 'succeeded', false));
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two mismatched payments settling at once never deadlock on their review alerts');
check(App\Models\Audit::where('event', 'ae_stripe_payment_review')->whereIn('auditable_id', [311, 312])->count() === 2
    && DB::table('ae_stripe_payment_reviews')->whereIn('invoice_id', [311, 312])->count() === 2
    && !App\Models\InvoiceTransaction::whereIn('invoice_id', [311, 312])->exists(), 'Each mismatched payment gets one staff review and no payment');
// Two customers return from paying with "save card" at once: each reserves its saved card notice.
$GLOBALS['stripeHandler'] = function ($verb, $path) {
    if ($verb === 'get' && preg_match('#^/payment_methods/(pm_notice_[0-9]+)$#', $path, $id)) return ['id' => $id[1], 'type' => 'sepa_debit'];
    throw new RuntimeException('Unexpected notice request: ' . $verb . ' ' . $path);
};
$notice = fn (int $invoiceId, int $userId) => (object) ['id' => 'pi_notice_' . $invoiceId, 'status' => 'succeeded', 'customer' => 'cus_' . $userId,
    'payment_method' => 'pm_notice_' . $invoiceId, 'created' => time(), 'metadata' => (object) ['invoice_id' => (string) $invoiceFor($invoiceId, $userId)->id,
        'ae_stripe_gateway' => '1', 'ae_stripe_consent' => '1', 'ae_stripe_consent_version' => 'off_session_v3']];
$firstNotice = $notice(313, 11);
$secondNotice = $notice(314, 12);
$indexNow();
// A SEPA method is not saved, so each notice is discarded after its reservation.
$firstTrace = traced(function () use ($gateway, $firstNotice) { auth()->login(User::findOrFail(11)); invoke($gateway, 'saveConsentedMethod', $firstNotice, null); });
$secondTrace = traced(function () use ($gateway, $secondNotice) { auth()->login(User::findOrFail(12)); invoke($gateway, 'saveConsentedMethod', $secondNotice, null); });
check($insertedKey($firstTrace, 'notice:') && $insertedKey($secondTrace, 'notice:'), 'Each return reserves its saved card notice');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two customers reserving saved card notices at once never deadlock');
// Two customers remove a saved card at once: each records its removal journal before detaching.
$removing = $methods = [];
foreach ([11, 12] as $userId) {
    $removing[$userId] = nativeAgreement(500 + $userId, 'pm_remove_' . $userId, ['user_id' => $userId]);
    $methods['pm_remove_' . $userId] = (object) ['id' => 'pm_remove_' . $userId, 'customer' => 'cus_' . $userId, 'type' => 'card',
        'card' => (object) ['fingerprint' => 'fp_remove_' . $userId, 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 5, 'exp_year' => 2030]];
}
$GLOBALS['stripeHandler'] = nativeMethodHandler($methods);
$indexNow();
$firstTrace = traced(fn () => check(invoke($gateway, 'removeSavedMethodCopies', $removing[11]) === true, 'The first removal finishes'));
$secondTrace = traced(fn () => check(invoke($gateway, 'removeSavedMethodCopies', $removing[12]) === true, 'The second removal finishes'));
check($insertedKey($firstTrace, 'removal:11') && $insertedKey($secondTrace, 'removal:12'), 'Each removal inserts its journal');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two customers removing a saved card at once never deadlock on the removal journal');
// Card cleanup reserves a duplicate for a customer with no Auto Pay card. The reservation insert
// must hold no missing-row gap lock, which the Auto Pay card check would otherwise take.
foreach (['pm_keep_11' => 611, 'pm_dup_11' => 612] as $reference => $id) {
    nativeAgreement($id, $reference, ['user_id' => 11]);
    $methods[$reference] = (object) ['id' => $reference, 'customer' => 'cus_11', 'type' => 'card', 'allow_redisplay' => 'unspecified',
        'card' => (object) ['fingerprint' => 'fp_dup_11', 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 5, 'exp_year' => 2030]];
}
$indexNow();
$cleanupTrace = traced(fn () => invoke($gateway, 'cleanupCard', App\Models\BillingAgreement::findOrFail(612), $nativeGateway, true, fn () => null));
check($insertedKey($cleanupTrace, 'reservation:11') && App\Models\BillingAgreement::find(612) === null, 'Cleanup reserves and removes the duplicate card');
check(!gapWaits($cleanupTrace), 'The duplicate card reservation takes no missing-row gap lock before inserting');
// Two customers turn Auto Pay on at once, each with a renewal retry waiting on an open invoice. Stopping the retries
// must not lock the range of every customer's renewal schedules.
foreach ([11 => 341, 12 => 342] as $userId => $invoiceId) {
    nativeAgreement(700 + $userId, 'pm_auto_' . $userId, ['user_id' => $userId]);
    $invoiceFor($invoiceId, $userId);
    seedRenewalSchedule((object) ['id' => $invoiceId, 'user' => User::findOrFail($userId)], ['state' => RenewalState::Waiting]);
}
$enable = fn (int $userId) => traced(fn () => DB::transaction(function () use ($gateway, $userId) {
    invoke($gateway, 'enableAutoPay', User::where('id', $userId)->lockForUpdate()->firstOrFail(), 700 + $userId);
}));
$indexNow();
$firstTrace = $enable(11);
$secondTrace = $enable(12);
check($insertedKey($firstTrace, 'ae_stripe_auto_pay_') && $insertedKey($secondTrace, 'ae_stripe_auto_pay_'), 'Each customer stores its Auto Pay choice');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two customers turning Auto Pay on at once never deadlock on their waiting renewals');
foreach ([11 => 341, 12 => 342] as $userId => $invoiceId) {
    check((renewalSchedule((object) ['id' => $invoiceId])['state'] ?? null) === RenewalState::Stopped,
        'Turning Auto Pay on stops the customer\'s waiting renewal retry');
}

// Two first-time customers save a card at once: each numbers its first saved card.
$customer(13, 'cus_13');
$customer(14, 'cus_14');
foreach ([13, 14] as $userId) {
    $methods['pm_save_' . $userId] = (object) ['id' => 'pm_save_' . $userId, 'customer' => 'cus_' . $userId, 'type' => 'card', 'allow_redisplay' => 'unspecified',
        'card' => (object) ['fingerprint' => 'fp_save_' . $userId, 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 5, 'exp_year' => 2030]];
}
$GLOBALS['stripeHandler'] = nativeMethodHandler($methods);
$save = fn (int $userId) => traced(function () use ($gateway, $methods, $userId) {
    auth()->login(User::findOrFail($userId));
    invoke($gateway, 'persistSavedMethod', User::findOrFail($userId), $methods['pm_save_' . $userId], []);
});
$indexNow();
$firstTrace = $save(13);
$secondTrace = $save(14);
check($insertedKey($firstTrace, 'save:13') && $insertedKey($secondTrace, 'save:14')
    && App\Models\BillingAgreement::where('external_reference', 'pm_save_13')->where('user_id', 13)->exists()
    && App\Models\BillingAgreement::where('external_reference', 'pm_save_14')->where('user_id', 14)->exists(), 'Each first-time customer stores its save receipt and card');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two first-time customers saving a card at once never deadlock on their save receipts');
// Two held payments on neighbouring invoices go to staff review at once. Neither invoice has audit rows (core audits
// nothing from the console, as for renewal invoices), so both review records go into one audits index gap.
foreach ([11 => 351, 12 => 352] as $userId => $invoiceId) {
    $invoiceFor($invoiceId, $userId);
    seedCheckoutCommand((object) ['id' => $invoiceId, 'user' => User::findOrFail($userId)], [
        'key' => 'held_' . $invoiceId, 'state' => 'hold', 'reason' => 'Stripe cannot find this payment.']);
}
$indexNow();
$firstTrace = traced(fn () => invoke($gateway, 'sendAttemptReview', Invoice::findOrFail(351)));
$secondTrace = traced(fn () => invoke($gateway, 'sendAttemptReview', Invoice::findOrFail(352)));
check(App\Models\Audit::where('event', 'ae_stripe_attempt_review')->whereIn('auditable_id', [351, 352])->count() === 2, 'Each held payment gets one staff review record');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two held payments going to staff review at once never deadlock on their review records');
invoke($gateway, 'sendAttemptReview', Invoice::findOrFail(351));
check(App\Models\Audit::where('event', 'ae_stripe_attempt_review')->where('auditable_id', 351)->count() === 1, 'A repeated review check records nothing more');
// Two customers overpay neighbouring invoices at once: each settlement reserves its excess as a receipt return. Both
// payments sort into one receipt returns index gap.
$nativeGateway->update(['enabled' => false]); // Returns are sent after commit; this case covers only the reservation.
$overpaid = fn (int $invoiceId, int $userId) => (object) ['id' => 'pi_over_' . $invoiceId, 'status' => 'succeeded', 'amount' => 2500,
    'amount_received' => 2500, 'currency' => 'usd', 'customer' => 'cus_' . $userId, 'latest_charge' => null,
    'metadata' => (object) ['invoice_id' => (string) $invoiceFor($invoiceId, $userId)->id, 'ae_stripe_gateway' => '1']];
$firstPayment = $overpaid(361, 11);
$secondPayment = $overpaid(362, 12);
$indexNow();
$firstTrace = traced(fn () => invoke($gateway, 'recordIntentPayment', $firstPayment, 'succeeded', false));
$secondTrace = traced(fn () => invoke($gateway, 'recordIntentPayment', $secondPayment, 'succeeded', false));
$nativeGateway->update(['enabled' => true]);
$returns = tableRows('ae_stripe_receipt_entries', ['payment_intent_id', 'allocation_key']);
check(($returns['pi_over_361:excess']['amount_minor'] ?? null) == 500 && ($returns['pi_over_362:excess']['amount_minor'] ?? null) == 500
    && (moneyRows()['payments']['361:pi_over_361'] ?? 0) === 1 && (moneyRows()['payments']['362:pi_over_362'] ?? 0) === 1, 'Each overpayment is recorded once and its excess reserved for return');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two overpayments settling at once never deadlock on their receipt returns');
// Stripe reports a dispute on two customers' neighbouring payments at once. Each event checks for a staff resolution,
// then records the dispute beside the receipt and a staff record on the invoice. Both payments sort into one receipt
// returns gap and both invoices into one audits gap.
$disputed = [];
foreach ([11 => 391, 12 => 392] as $userId => $invoiceId) {
    $disputed[$invoiceId] = (object) ['id' => 'pi_rev' . $invoiceId, 'status' => 'succeeded', 'amount' => 2000, 'amount_received' => 2000,
        'currency' => 'usd', 'customer' => 'cus_' . $userId, 'latest_charge' => null, 'metadata' => (object) ['invoice_id' => (string) $invoiceFor($invoiceId, $userId)->id, 'ae_stripe_gateway' => '1']];
    invoke($gateway, 'recordIntentPayment', $disputed[$invoiceId], 'succeeded', false);
}
$GLOBALS['stripeHandler'] = function ($verb, $path) use ($disputed) {
    if ($verb === 'get' && preg_match('#^/payment_intents/pi_rev([0-9]+)$#', $path, $id)) return $disputed[$id[1]];
    if ($verb === 'get' && preg_match('#^/disputes/dp_rev_([0-9]+)$#', $path, $id)) return ['id' => 'dp_rev_' . $id[1], 'payment_intent' => 'pi_rev' . $id[1],
        'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response', 'created' => time()];
    throw new RuntimeException('Unexpected dispute request: ' . $verb . ' ' . $path);
};
$indexNow();
$dispute = fn (int $invoiceId) => traced(fn () => invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 'dp_rev_' . $invoiceId, 'payment_intent' => 'pi_rev' . $invoiceId], EntryKind::Dispute));
$firstTrace = $dispute(391);
$secondTrace = $dispute(392);
$returns = tableRows('ae_stripe_receipt_entries', ['payment_intent_id', 'allocation_key']);
check(($returns['pi_rev391:stripe:dispute:dp_rev_391']['state'] ?? null) === 'open' && ($returns['pi_rev392:stripe:dispute:dp_rev_392']['state'] ?? null) === 'open'
    && App\Models\Audit::where('event', 'ae_stripe_receipt_reversal')->whereIn('auditable_id', [391, 392])->count() === 2, 'Each dispute is recorded once beside its receipt, with one staff record');
check(!gapDeadlock($firstTrace, $secondTrace) && !gapWaits($firstTrace) && !gapWaits($secondTrace), 'Two disputes reported at once never deadlock on their receipt rows or staff records');
