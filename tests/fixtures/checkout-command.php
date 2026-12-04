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
