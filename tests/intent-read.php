<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// What each PaymentIntent status means, and the one rule that decides what a read means for an invoice.
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Outcome};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{IntentFact, IntentRead};

// A closure keeps these names out of the shared offline scope, where $intent feeds the HTTP fake.
(function () {
    // status => [case, fundsPending, paidOrPending, the outcome of a read with nothing received and no error]
    $table = [
        'succeeded' => [IntentRead::Succeeded, false, true, Outcome::Paid],
        'processing' => [IntentRead::Processing, true, true, Outcome::Funds],
        'requires_capture' => [IntentRead::NeedsCapture, true, true, Outcome::Funds],
        'requires_action' => [IntentRead::NeedsAction, false, false, Outcome::Action],
        'requires_confirmation' => [IntentRead::NeedsConfirmation, false, false, Outcome::Pending],
        'requires_payment_method' => [IntentRead::NeedsPaymentMethod, false, false, Outcome::Pending],
        'canceled' => [IntentRead::Canceled, false, false, Outcome::Released],
        'requires_source' => [IntentRead::Unknown, false, false, Outcome::Pending],
    ];
    $read = fn (array $intent, ...$with) => Attempt::rule(IntentFact::of((object) ($intent + ['id' => 'pi_rule', 'amount_received' => 0]), ...$with));
    foreach ($table as $status => [$case, $funds, $paidOrPending, $outcome]) {
        $class = IntentRead::classify((object) ['status' => $status]);
        check($class === $case && $class->fundsPending() === $funds && $class->paidOrPending() === $paidOrPending
            && $read(['status' => $status]) === $outcome, 'Intent status ' . $status . ' reads as ' . $case->name . ' and decides ' . $outcome->name);
    }
    $declined = ['status' => 'requires_payment_method'];
    check($read($declined + ['last_payment_error' => (object) ['code' => 'card_declined']]) === Outcome::Declined
        && $read($declined, refused: true) === Outcome::Declined, "Only Stripe's error or the send's own refusal makes a decline");
    check($read($declined + ['amount_received' => 100]) === Outcome::Hold && $read(['status' => 'canceled', 'amount_received' => 100]) === Outcome::Hold,
        'Funds received without success go to staff');
    check(Attempt::rule(IntentFact::of((object) ['id' => 'pi_rule', 'status' => 'succeeded'])) === Outcome::Pending, 'A read with no received amount decides nothing');
    check($read(['status' => 'succeeded'], asked: 'pi_other') === Outcome::Hold && Attempt::rule(IntentFact::missing('pi_rule')) === Outcome::Hold,
        'Another intent, or none, in place of the one asked for goes to staff');
    foreach (['no intent' => null, 'no status' => (object) [], 'empty status' => (object) ['status' => ''], 'not an object' => ['status' => 'succeeded']] as $label => $intent) {
        check(IntentRead::classify($intent) === IntentRead::Unknown, 'An intent with ' . $label . ' reads as Unknown');
    }
})();
