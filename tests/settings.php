<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
(function () use ($gateway) {
    $config = array_column($gateway->getConfig(), null, 'name');
    $address = $config['stripe_create_customers'];
    check(!($address['default'] ?? false) && !$address['required'], 'Sending address and phone remains optional and off by default');
})();
