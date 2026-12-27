<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.

/** The invoice's stored debit by column name, with its frozen request decoded, or null. When the scan last tried it is left out. */
function checkoutCommand($invoice): ?array
{
    $row = (array) \Illuminate\Support\Facades\DB::table('ae_stripe_attempts')->where('invoice_id', $invoice->id)->first();
    if (!$row) return null;

    return ['request' => json_decode($row['request'], true)]
        + array_diff_key($row, array_flip(['invoice_id', 'user_id', 'tried_at']));
}

/** Sets the named debit columns. An invoice without a debit gets an unsent command of its customer first. */
function seedCheckoutCommand($invoice, array $row): void
{
    if (isset($row['request'])) $row['request'] = json_encode($row['request']);
    seedInvoiceRow('ae_stripe_attempts', $invoice, $row + (checkoutCommand($invoice) ? [] : [
        'key' => 'checkout_' . $invoice->id, 'state' => 'prepared', 'created_at' => time(), 'request' => '{"create":[]}',
        'customer' => $invoice->user->properties()->where('key', 'stripe_id')->first()?->value]));
}

/** The stored debit's claimed Confirm, as its idempotency key and send time, or null before any claim. */
function checkoutClaim($invoice): ?array
{
    $row = checkoutCommand($invoice);

    return isset($row['step']) ? ['key' => \Paymenter\Extensions\Gateways\AeStripe\Payments\Attempt::confirmKey((object) $row), 'sent_at' => $row['sent_at']] : null;
}

/** Moves the stored send back past recovery's cutoff, as when its answer never came. */
function ageCheckoutSend($invoice): void
{
    seedCheckoutCommand($invoice, ['sent_at' => checkoutCommand($invoice)['sent_at'] - 601]);
}

/** The invoice's renewal schedule columns with the authority decoded, or null. When the scan last tried it is left out. */
function renewalSchedule($invoice): ?array
{
    $row = (array) \Illuminate\Support\Facades\DB::table('ae_stripe_renewals')->where('invoice_id', $invoice->id)->first();
    if (!$row) return null;
    $row['state'] = \Paymenter\Extensions\Gateways\AeStripe\Payments\RenewalState::from($row['state']);
    $row['authority'] = json_decode($row['authority'], true);
    unset($row['tried_at']);
    return $row;
}

/** Creates the invoice's schedule row, or changes the named columns of the one it has. */
function seedRenewalSchedule($invoice, array $values): void
{
    if (isset($values['state'])) $values['state'] = $values['state']->value;
    if (isset($values['authority'])) $values['authority'] = json_encode($values['authority']);
    seedInvoiceRow('ae_stripe_renewals', $invoice, $values, ['agreement_id' => 4, 'cutoff' => '2026-11-07', 'authority' => '[]']);
}

function seedInvoiceRow(string $table, $invoice, array $values, array $defaults = []): void
{
    $rows = fn () => \Illuminate\Support\Facades\DB::table($table);
    $rows()->where('invoice_id', $invoice->id)->first() ? $rows()->where('invoice_id', $invoice->id)->update($values)
        : $rows()->insert($values + $defaults + ['invoice_id' => $invoice->id, 'user_id' => $invoice->user->id]);
}

/**
 * Sets the user's Auto Pay row as the switch leaves it: on with consent to charge $card, or with $on false only the card
 * choice. $columns replace any of its columns.
 */
function seedAutoPay($user, ?int $card, bool $on = true, array $columns = []): void
{
    $consent = ['consent_version' => \Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account::AUTO_PAY_CONSENT, 'consented_at' => 1794071700, 'consent_generation' => 0];
    \Illuminate\Support\Facades\DB::table('ae_stripe_auto_pay')->updateOrInsert(['user_id' => $user->id], $columns + ['card_id' => $card]
        + ($on ? $consent : array_fill_keys(array_keys($consent), null)) + ['consent_staff_id' => null, 'card_set_by' => null, 'card_set_at' => null]);
}

/** The user's Auto Pay row as stored, or null. */
function autoPayRow($user): ?array
{
    return (array) \Illuminate\Support\Facades\DB::table('ae_stripe_auto_pay')->where('user_id', $user->id)->first() ?: null;
}

/** A form created before checkout began reserving commands on submit. */
function legacyElementsIntent($gateway, $invoice)
{
    $command = invoke($gateway, 'newCommand', $invoice, new \Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentRequest(
        \Paymenter\Extensions\Gateways\AeStripe\Payments\Payer::Form), $invoice->user->properties()->where('key', 'stripe_id')->first()->value,
        invoke($gateway, 'withPaymentLock', $invoice, fn ($user, $current) => invoke($gateway, 'paymentBalance', $current)));
    $intent = invoke($gateway, 'request', 'post', '/payment_intents', $command['request'], $command['key']);
    seedCheckoutCommand($invoice, ['intent_id' => $intent->id, 'request' => ['create' => $command['request']]] + $command);
    return $intent;
}

function submitElements($gateway, $invoice, array $input = [])
{
    return $gateway->confirmPayment(new \Illuminate\Http\Request($input + [
        'invoice' => $invoice->id, 'currency' => $invoice->currency_code, 'amount' => 2000,
        'confirmation_token' => 'ctoken_test', 'save' => false,
    ]));
}

function clearCardRecords($user): void
{
    foreach (['ae_stripe_card_removals', 'ae_stripe_card_reservations', 'ae_stripe_card_methods', 'ae_stripe_card_saves',
        'ae_stripe_setup_claims', 'ae_stripe_customer_claims'] as $table) {
        \Illuminate\Support\Facades\DB::table($table)->where('user_id', $user->id)->delete();
    }
}

function seedCustomerClaim($user, array $claim): void
{
    $claim['payload'] = json_encode($claim['payload'], JSON_THROW_ON_ERROR);
    \Illuminate\Support\Facades\DB::table('ae_stripe_customer_claims')->insert(['user_id' => $user->id] + $claim);
}

function seedReservation($user, string $reference, string $customer, int $gateway, string $kept): void
{
    \Illuminate\Support\Facades\DB::table('ae_stripe_card_reservations')->insert([
        'user_id' => $user->id, 'reference' => $reference, 'customer' => $customer, 'gateway_id' => $gateway, 'kept' => $kept,
    ]);
}

function seedCardSave($user, string $incoming, array $columns = []): int
{
    return \Illuminate\Support\Facades\DB::table('ae_stripe_card_saves')->insertGetId($columns + [
        'user_id' => $user->id, 'source' => $incoming, 'incoming' => $incoming, 'accepted_at' => 1794071700,
    ]);
}

function seedCardMethod($user, string $reference, string $customer, int $gateway, array $columns): void
{
    \Illuminate\Support\Facades\DB::table('ae_stripe_card_methods')->updateOrInsert(['user_id' => $user->id, 'reference' => $reference],
        $columns + ['customer' => $customer, 'gateway_id' => $gateway, 'version' => bin2hex(random_bytes(16))]);
}
