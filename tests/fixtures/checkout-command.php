<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.

function checkoutCommandKey(int|string $invoiceId = ''): string
{
    return 'ae_stripe_checkout_' . $invoiceId;
}

function checkoutCommand($invoice): ?array
{
    $property = $invoice->user->properties()->where('key', checkoutCommandKey($invoice->id))->first();

    return json_decode($property->value ?? 'null', true);
}

function seedCheckoutCommand($invoice, array $row, bool $replace = false)
{
    $properties = $invoice->user->properties();
    $key = checkoutCommandKey($invoice->id);
    $value = json_encode($row);
    if ($properties instanceof \App\Models\Properties) {
        // Fixture edits bypass production write hooks.
        $properties->values[$key] = $value;
        return;
    }

    return $replace
        ? $properties->where('key', $key)->update(['value' => $value])
        : $properties->create(['key' => $key, 'value' => $value]);
}

/** Moves the stored send back past recovery's cutoff, as when its answer never came. */
function ageCheckoutSend($invoice): void
{
    $row = checkoutCommand($invoice);
    $row['confirmation']['sent_at'] -= 601;
    seedCheckoutCommand($invoice, $row, true);
}

/** The invoice's renewal schedule row with its authority decoded, or null. */
function renewalSchedule($invoice): ?array
{
    $row = \Illuminate\Support\Facades\DB::table('ae_stripe_attempts')->where('invoice_id', $invoice->id)->first();

    return $row ? ['authority' => json_decode($row->authority ?? 'null', true)] + (array) $row : null;
}

/** Creates the invoice's schedule row, or changes the named columns of the one it has. */
function seedRenewalSchedule($invoice, array $values): void
{
    if (isset($values['authority'])) $values['authority'] = json_encode($values['authority']);
    $rows = fn () => \Illuminate\Support\Facades\DB::table('ae_stripe_attempts');
    $rows()->where('invoice_id', $invoice->id)->first() ? $rows()->where('invoice_id', $invoice->id)->update($values)
        : $rows()->insert($values + ['invoice_id' => $invoice->id, 'user_id' => $invoice->user->id]);
}

/** A form created before checkout began reserving commands on submit. */
function legacyElementsIntent($gateway, $invoice)
{
    $command = invoke($gateway, 'newPaymentAttempt', $invoice,
        ['customer' => $invoice->user->properties()->where('key', 'stripe_id')->first()->value],
        invoke($gateway, 'withPaymentLock', $invoice, fn ($user, $current) => invoke($gateway, 'paymentBalance', $current)), true);
    $intent = invoke($gateway, 'request', 'post', '/payment_intents', $command['params'], $command['key']);
    seedCheckoutCommand($invoice, ['intent' => $intent->id, 'retry' => false] + $command);
    return $intent;
}

function submitElements($gateway, $invoice, array $input = [])
{
    return $gateway->confirmPayment(new \Illuminate\Http\Request($input + [
        'invoice' => $invoice->id, 'currency' => $invoice->currency_code, 'amount' => 2000,
        'confirmation_token' => 'ctoken_test', 'save' => false,
    ]));
}
