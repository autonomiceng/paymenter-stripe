<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
(function () use ($gateway) {
    $config = array_column($gateway->getConfig(), null, 'name');
    $address = $config['stripe_create_customers'];
    check($address['label'] === 'Send address and phone to Stripe', 'Customer details toggle says what it sends');
    check($address['description'] === 'Sent once with the company name, when the customer is first created in Stripe. Stripe prints them on receipts.',
        'Customer details help describes the initial copy, receipts and no later profile updates');
    check(!($address['default'] ?? false) && !$address['required'], 'Sending address and phone remains optional and off by default');
})();
