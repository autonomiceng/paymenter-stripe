<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, Invoice, Notification, User};
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$run('accepted-sending-opt-out', function ($invoice, $stripe) use ($gateway) {
    foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
    unset($row);
    User::$row->props->values['ae_stripe_auto_pay_default'] = json_encode([
        'version' => $gateway::AUTO_PAY_CONSENT, 'user_id' => 7, 'accepted_at' => time(), 'agreement_id' => 4,
    ]);
    $stripe->beforeConfirm = fn () => throw new ConnectionException('Confirm never reached Stripe');
    paymentStops(fn () => $gateway->chargeAutoPayAccepted($invoice, 20, new BillingAgreement));
    unset(User::$row->props->values['ae_stripe_auto_pay_default']);
    $stripe->beforeConfirm = null;
    ageCheckoutSend($invoice); $gateway->retryChargeAttempts();
    check(!$stripe->charges && !$stripe->confirms && $stripe->intents['pi_test1']->status === 'canceled' && !checkoutCommand($invoice),
        'Recovery cancels a claimed automatic debit after opt-out, so it ends on its own intent');
});

$run('one-time-pay-consent', function ($invoice, $stripe) use ($gateway) {
    $stripe->loseCreate = true;
    paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement, false, 'apc_fixture'));
    $gateway->charge($invoice, 20, new BillingAgreement);
    $intent = $stripe->intents[$stripe->charges[0][0] ?? ''] ?? null;
    check(count($stripe->charges) === 1 && $intent && !isset($intent->metadata->ae_stripe_auto_pay_consent) && $stripe->intents['pi_test1']->status === 'canceled',
        'A one-time Pay never carries an earlier unsent turn-on and pay consent');
});

require __DIR__ . '/renewal-retries.php';

$run('renewal-domains-sending-balance-covered', function ($invoice, $stripe) use ($gateway, $cutoverFixture) {
    $service = App\Models\Service::$row;
    $GLOBALS['fakeStripeTime'] = strtotime('2026-10-31');
    try {
        $cutoverFixture($invoice, $stripe);
        $stripe->failure = function ($verb, $path) {
            if ($verb === 'post' && str_ends_with($path, '/confirm')) throw new ConnectionException('Confirm interrupted');
        };
        $gateway->chargeDomainsRenewal($invoice);
        $before = checkoutCommand($invoice);
        check($before['state'] === 'sent', 'The interrupted Domains confirmation is scheduled for recovery');
        $stripe->failure = null;
        ExtensionHelper::addPayment($invoice, 'BankTransfer', 20, null, 'bank-transfer');
        check($invoice->status === 'pending', 'The covered invoice is still pending during the recovery scan');
        $gateway->retryChargeAttempts();
        $after = checkoutCommand($invoice);
        check($after['state'] === 'sent' && $after['step'] === $before['step']
            && !DB::$tables['ae_stripe_outbox'] && !Notification::$rows,
            'A covered balance leaves the sending Domains confirmation queued for recovery without a refusal notice');
    } finally {
        TestDomainsAutoPay::$context = null;
        App\Models\Service::$row = $service;
        unset($GLOBALS['fakeStripeTime']);
    }
});

foreach (['unconfirmed', 'failed', 'canceled', 'processing', 'partial', 'unread', 'cancel-unread', 'unknown'] as $outcome) {
    $run('one-time-after-off-'.$outcome, function ($invoice, $stripe) use ($gateway, $outcome) {
        foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
        unset($row);
        User::$row->props->values['ae_stripe_auto_pay_default'] = json_encode([
            'version' => $gateway::AUTO_PAY_CONSENT, 'user_id' => 7, 'accepted_at' => time(), 'agreement_id' => 4,
        ]);
        $stripe->loseCreate = true;
        paymentStops(fn () => $gateway->chargeAutoPayAccepted($invoice, 20, new BillingAgreement));
        check(isset($stripe->intents['pi_test1']), 'The old creation reached Stripe before its response was lost');
        $old = $stripe->intents['pi_test1'];
        if ($outcome === 'failed') $old->last_payment_error = (object) ['code' => 'card_declined'];
        if (in_array($outcome, ['canceled', 'processing', 'unknown'], true)) $old->status = $outcome;
        if ($outcome === 'partial') $old->amount_received = 100;
        if ($outcome === 'unread') $stripe->failure = function ($verb, $path) {
            if ($verb === 'get' && $path === '/payment_intents/pi_test1') throw new ConnectionException('Unknown payment outcome');
        };
        if ($outcome === 'cancel-unread') $stripe->failure = function ($verb, $path) {
            if (str_ends_with($path, '/cancel')) throw new ConnectionException('Cancellation outcome unknown');
        };
        $gateway->saveAutoPayDefault(new Request(['enabled' => false]));
        check($gateway->autoPayDefault(User::$row) === null, 'Off revokes the old account instruction');
        $gateway->pay($invoice, 20);
        check(!$stripe->confirms && !$stripe->charges, 'Opening one-time Pay cannot confirm the revoked instruction');
        $result = submitElements($gateway, $invoice);
        if (in_array($outcome, ['unconfirmed', 'failed', 'canceled'], true)) {
            check(($outcome === 'failed' ? failedPaymentRow($invoice->id, 'pi_test1') : $old->status === 'canceled')
                && ($result['data']['status'] ?? null) === 'succeeded' && count($stripe->charges) === 1,
                'One-time submit retires a known unfunded reservation before paying once');
        } else {
            check(count($stripe->intents) === 1 && $old->status !== 'canceled',
                'Processing, partial and unknown outcomes cannot be replaced by one-time checkout');
            $held = checkoutCommand($invoice);
            check($held['needs_auto_pay'] && $held['agreement_id'] === 4 && $held['amount_minor'] === 2000,
                'Uncertain outcomes retain the old payment constraints');
        }
    });
}

$run('revoked-native-confirmation', function ($invoice, $stripe) use ($gateway) {
    foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
    unset($row);
    User::$row->props->values['ae_stripe_auto_pay_default'] = json_encode([
        'version' => $gateway::AUTO_PAY_CONSENT, 'user_id' => 7, 'accepted_at' => time(), 'agreement_id' => 4,
    ]);
    $stripe->status = 'requires_action';
    paymentStops(fn () => $gateway->chargeAutoPayAccepted($invoice, 20, new BillingAgreement));
    $gateway->saveAutoPayDefault(new Request(['enabled' => false]));
    $stripe->intents['pi_test1']->status = 'requires_confirmation';
    $result = $gateway->confirmPayment(new Request(['intent' => 'pi_test1', 'amount' => 2000, 'save' => false]));
    check($result['status'] === 409 && str_contains($result['data']['message'], 'Auto Pay card changed')
        && count($stripe->confirms) === 1 && !$stripe->charges,
        'Allowing one-time inspection never permits confirmation against revoked account authority');
});

$run('auto-pay-consent-recovery', function ($invoice, $stripe) use ($gateway) {
    // A turn-on and pay whose create response is lost before confirmation: recovery still confirms with the consent.
    $consent = ['id' => 'apc_fixture', 'user_id' => 7, 'invoice_id' => 920, 'agreement_id' => 4, 'version' => 'auto_pay_account_v2',
        'accepted_at' => 1794071800, 'generation' => 0, 'state' => 'charging', 'intent' => null];
    User::$row->props->values['ae_stripe_auto_pay_consent_920'] = json_encode($consent);
    foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
    unset($row);
    $onMail = fn ($row) => $row['kind'] === 'ae_stripe_auto_pay_mail:on:customer';
    $mailsBefore = count(array_filter(DB::$tables['ae_stripe_outbox'] ?? [], $onMail));
    $stripe->loseCreate = true;
    paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement, false, 'apc_fixture'));
    check(!$stripe->charges && !$stripe->confirms, 'The lost create stopped before any confirmation');
    $gateway->retryChargeAttempts();
    $intent = $stripe->intents['pi_test1'] ?? null;
    check(count($stripe->charges) === 1 && ($intent->metadata->ae_stripe_auto_pay_consent ?? null) === 'apc_fixture',
        'Recovery confirms the payment with its turn-on and pay consent on it');
    $stored = json_decode(User::$row->props->values['ae_stripe_auto_pay_consent_920'] ?? 'null', true);
    check(($stored['state'] ?? null) === 'enrolled' && ($stored['intent'] ?? null) === 'pi_test1'
        && ($gateway->autoPayDefault(User::$row)['agreement_id'] ?? null) === 4
        && count(array_filter(DB::$tables['ae_stripe_outbox'] ?? [], $onMail)) === $mailsBefore + 1,
        'The recovered success is that consent\'s own payment, so Auto Pay turns on with one email');
    $stripe->status = 'succeeded'; $invoice->status = 'pending';
    $other = new Invoice(User::$row); $other->id = 922; Invoice::$rows[922] = $other;
    $gateway->charge($other, 20, new BillingAgreement);
    $plain = end($stripe->intents);
    check(!isset($plain->metadata->ae_stripe_auto_pay_consent), 'A plain charge carries no turn-on and pay consent');
});

$run('auto-pay-consent-recovery-busy', function ($invoice, $stripe) use ($gateway) {
    // Recovery settles the payment while another saved-card operation holds the lock: the sweep enrolls it later.
    $consent = ['id' => 'apc_fixture', 'user_id' => 7, 'invoice_id' => 920, 'agreement_id' => 4, 'version' => 'auto_pay_account_v2',
        'accepted_at' => 1794071800, 'generation' => 5, 'state' => 'charging', 'intent' => null];
    User::$row->props->values['ae_stripe_auto_pay_consent_920'] = json_encode($consent);
    User::$row->props->values['ae_stripe_auto_pay_gen'] = '5'; // Its own Off-to-On, so its email is not the earlier case's.
    if (\App\Models\Service::$row) \App\Models\Service::$row->billing_agreement_id = null; // Auto Pay starts off.
    foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
    unset($row);
    $stripe->loseCreate = true;
    paymentStops(fn () => $gateway->chargeAccepted($invoice, 20, new BillingAgreement, false, 'apc_fixture'));
    \Illuminate\Support\Facades\Cache::$locks['ae-stripe-save-method-7'] = true;
    $gateway->retryChargeAttempts();
    $stored = fn () => json_decode(User::$row->props->values['ae_stripe_auto_pay_consent_920'] ?? 'null', true);
    $mails = fn () => count(array_filter(DB::$tables['ae_stripe_outbox'] ?? [], fn ($row) => $row['kind'] === 'ae_stripe_auto_pay_mail:on:customer'));
    $mailsBefore = $mails();
    check(count($stripe->charges) === 1 && ($stored()['state'] ?? null) === 'paid' && $gateway->autoPayDefault(User::$row) === null,
        'A recovered success that meets a busy lock keeps its paid consent');
    unset(\Illuminate\Support\Facades\Cache::$locks['ae-stripe-save-method-7']);
    User::$row->props->values['ae_stripe_auto_pay_consent_920'] = json_encode(array_replace($stored(), ['next_at' => 0])); // Its backoff is over.
    invoke($gateway, 'retryAutoPayConsents');
    invoke($gateway, 'retryAutoPayConsents');
    check(($stored()['state'] ?? null) === 'enrolled' && ($gateway->autoPayDefault(User::$row)['agreement_id'] ?? null) === 4
        && $mails() === $mailsBefore + 1 && count($stripe->charges) === 1, 'Once the lock clears the sweep turns Auto Pay on with one email and no new charge');
});

$run('replacement-renewal', function ($invoice, $stripe) use ($gateway) {
    foreach (['canceled', 'automatic'] as $shape) {
        legacyElementsIntent($gateway, $invoice); $id = array_key_last($stripe->intents);
        $GLOBALS['fakeConsole'] = true; Gateway::$enabled = false;
        $gateway->charge($invoice, 20, new BillingAgreement); Gateway::$enabled = true;
        if ($shape === 'canceled') $stripe->intents[$id]->status = 'canceled';
        else $stripe->intents[$id]->confirmation_method = 'automatic';
        $gateway->retryChargeAttempts();
        check(count($stripe->charges) === ($shape === 'canceled' ? 1 : 2), 'Replacement preserves the unsent renewal on ' . $shape);
        $invoice->id++; Invoice::$rows[$invoice->id] = $invoice;
    }
});

foreach (['reservation', 'confirmation'] as $stage) {
    foreach (['switched', 'off'] as $change) {
        $run('accepted-card-'.$stage.'-'.$change, function ($invoice, $stripe) use ($gateway, $change, $stage) {
            foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
            unset($row);
            User::$row->props->values['ae_stripe_auto_pay_default'] = json_encode([
                'version' => $gateway::AUTO_PAY_CONSENT, 'user_id' => 7, 'accepted_at' => time(), 'agreement_id' => 4,
            ]);
            check($gateway->autoPayDefault(User::$row)['agreement_id'] === 4, 'The endpoint initially sees the accepted card');
            $changeCard = function () use ($change) {
                if ($change === 'off') unset(User::$row->props->values['ae_stripe_auto_pay_default']);
                else User::$row->props->values['ae_stripe_auto_pay_default'] = json_encode([
                    'version' => 'auto_pay_account_v1', 'user_id' => 7, 'accepted_at' => time(), 'agreement_id' => 5,
                ]);
            };
            // Another tab commits before the reservation lock, or after it commits but before confirmation.
            if ($stage === 'reservation') DB::$beforeUserLock = $changeCard;
            else $stripe->beforeCreate = $changeCard;
            $refused = false;
            try { $gateway->chargeAccepted($invoice, 20, new BillingAgreement, true); }
            catch (\App\Exceptions\DisplayException $e) { $refused = str_contains($e->getMessage(), 'Auto Pay card changed'); }
            check($refused && !$stripe->charges && !$stripe->confirms && !ExtensionHelper::$payments,
                'An Auto Pay card '.$change.' before '.$stage.' refuses without charging');
            if ($stage === 'reservation') check(checkoutCommand($invoice) === null, 'A refused card reserves no payment');
        });
    }
}

$run('accepted-auto-pay-recovery', function ($invoice, $stripe) use ($gateway) {
    foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
    unset($row);
    User::$row->props->values['ae_stripe_auto_pay_default'] = json_encode([
        'version' => $gateway::AUTO_PAY_CONSENT, 'user_id' => 7, 'accepted_at' => time(), 'agreement_id' => 4,
    ]);
    $stripe->beforeCreate = function () use ($invoice) {
        $attempt = checkoutCommand($invoice);
        check(!DB::$locked && $attempt['amount_minor'] === 2000 && $attempt['needs_auto_pay'] && $attempt['agreement_id'] === 4,
            'The accepted amount and Auto Pay card commit before Stripe creation');
    };
    $stripe->loseCreate = true;
    paymentStops(fn () => $gateway->chargeAutoPayAccepted($invoice, 20, new BillingAgreement));
    $gateway->retryChargeAttempts();
    check(count($stripe->charges) === 1 && $stripe->charges[0][1] === 2000 && count($stripe->confirms) === 1,
        'An unchanged accepted Auto Pay payment recovers once after lost creation');
});

$run('accepted-settled-recovery', function ($invoice, $stripe) use ($gateway) {
    foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
    unset($row);
    User::$row->props->values['ae_stripe_auto_pay_default'] = json_encode([
        'version' => $gateway::AUTO_PAY_CONSENT, 'user_id' => 7, 'accepted_at' => time(), 'agreement_id' => 4,
    ]);
    $stripe->loseConfirm = true;
    paymentStops(fn () => $gateway->chargeAutoPayAccepted($invoice, 20, new BillingAgreement));
    unset(User::$row->props->values['ae_stripe_auto_pay_default']);
    $invoice->total = 25;
    $gateway->retryChargeAttempts();
    check(count($stripe->charges) === 1 && count($stripe->confirms) === 1
        && (ExtensionHelper::$payments['920:pi_test1']['amount'] ?? null) === 20.0,
        'Recovery still records an already sent payment after Auto Pay is disabled and the balance changes');
});

foreach (['card-off', 'card-switched', 'amount', 'declined', 'recovery-card', 'recovery-amount', 'retired', 'decline-unread'] as $refusal) {
    foreach (in_array($refusal, ['retired', 'decline-unread'], true) ? ['elements'] : ['elements', 'saved', 'accepted'] as $next) {
        $run('accepted-refusal-'.$refusal.'-'.$next, function ($invoice, $stripe) use ($gateway, $refusal, $next) {
            foreach (ExtensionHelper::$agreements as &$row) $row['gateway_id'] = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
            unset($row);
            User::$row->props->values['ae_stripe_auto_pay_default'] = json_encode([
                'version' => $gateway::AUTO_PAY_CONSENT, 'user_id' => 7, 'accepted_at' => time(), 'agreement_id' => 4,
            ]);
            $change = function () use ($invoice, $refusal) {
                if (in_array($refusal, ['amount', 'recovery-amount'], true)) $invoice->total = 25;
                elseif ($refusal === 'card-switched') User::$row->props->values['ae_stripe_auto_pay_default'] = json_encode([
                    'version' => 'auto_pay_account_v1', 'user_id' => 7, 'accepted_at' => time(), 'agreement_id' => 5,
                ]);
                else unset(User::$row->props->values['ae_stripe_auto_pay_default']);
            };
            if (str_starts_with($refusal, 'recovery-') || $refusal === 'retired') $stripe->loseCreate = true;
            elseif (in_array($refusal, ['declined', 'decline-unread'], true)) {
                $stripe->loseConfirm = $refusal === 'decline-unread';
                $stripe->status = 'requires_payment_method';
                $stripe->beforeConfirm = function ($intent) { $intent->last_payment_error = (object) ['code' => 'card_declined']; };
            } else $stripe->beforeCreate = $change;
            paymentStops(fn () => $gateway->chargeAutoPayAccepted($invoice, 20, new BillingAgreement));
            $stripe->beforeCreate = $stripe->beforeConfirm = null;
            if (str_starts_with($refusal, 'recovery-')) $change();
            if ($refusal === 'declined') unset(User::$row->props->values['ae_stripe_auto_pay_default']);
            $retiring = in_array($refusal, ['retired', 'decline-unread'], true);
            if ($retiring) $invoice->total = 25;
            else $gateway->retryChargeAttempts();
            $confirms = count($stripe->confirms);
            if (!$retiring) $gateway->retryChargeAttempts();
            check(!$stripe->charges && count($stripe->confirms) === $confirms, 'A refused offer cannot debit through recovery before a fresh payment');
            $stripe->status = 'succeeded';
            try {
                if ($next === 'elements') {
                    $response = submitElements($gateway, $invoice, ['amount' => (int) ($invoice->total * 100)]);
                    check(($response['data']['status'] ?? null) === 'succeeded', 'Fresh Pay now confirms the newly accepted total: '.json_encode($response));
                } else {
                    $agreement = new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other']);
                    check(($next === 'accepted' ? $gateway->chargeAccepted($invoice, $invoice->total, $agreement)
                        : $gateway->charge($invoice, $invoice->total, $agreement)) === true, 'Fresh saved-card payment succeeds after offer refusal');
                }
            } catch (\App\Exceptions\DisplayException $e) {
                check(false, 'A '.$refusal.' refusal must permit a fresh '.$next.' payment: '.$e->getMessage());
            }
            $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
            check(count($stripe->charges) === 1 && $stripe->charges[0][1] === (int) ($invoice->total * 100)
                && count($stripe->confirms) === $confirms + 1,
                'Only the fresh payment charges, once, at its current total after '.$refusal.' refusal');
        });
    }
}
