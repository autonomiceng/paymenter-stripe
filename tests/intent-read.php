<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// What each PaymentIntent status means: the one table every payment path reads.
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentRead;

// A closure keeps these names out of the shared offline scope, where $intent feeds the HTTP fake.
(function () {
    // status => [case, [fundsPending, paidOrPending, confirmable, open, resumable, notCompleted]]
    $table = [
        'succeeded' => [IntentRead::Succeeded, [false, true, false, false, false, false]],
        'processing' => [IntentRead::Processing, [true, true, false, false, false, false]],
        'requires_capture' => [IntentRead::NeedsCapture, [true, true, false, false, false, false]],
        'requires_action' => [IntentRead::NeedsAction, [false, false, false, true, true, false]],
        'requires_confirmation' => [IntentRead::NeedsConfirmation, [false, false, true, true, true, false]],
        'requires_payment_method' => [IntentRead::NeedsPaymentMethod, [false, false, true, true, false, true]],
        'canceled' => [IntentRead::Canceled, [false, false, false, false, false, true]],
        'requires_source' => [IntentRead::Unknown, [false, false, false, false, false, false]],
    ];
    foreach ($table as $status => [$case, $answers]) {
        $read = IntentRead::classify((object) ['status' => $status]);
        check($read === $case && [$read->fundsPending(), $read->paidOrPending(), $read->confirmable(), $read->open(),
            $read->resumable(), $read->notCompleted()] === $answers, 'Intent status ' . $status . ' reads as ' . $case->name);
    }
    foreach (['no intent' => null, 'no status' => (object) [], 'empty status' => (object) ['status' => ''], 'not an object' => ['status' => 'succeeded']] as $label => $intent) {
        check(IntentRead::classify($intent) === IntentRead::Unknown, 'An intent with ' . $label . ' reads as Unknown');
    }
})();
