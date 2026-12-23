<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Models\BillingAgreement;
use Illuminate\Support\Facades\Http;

$run('link-display-settings', function ($invoice, $stripe) use ($gateway) {
    $settings = array_column($gateway->getConfig(), null, 'name');
    $setting = $settings['stripe_link_display'] ?? [];
    check(($setting['type'] ?? null) === 'select' && array_keys($setting['options'] ?? []) === ['above_card', 'inside_card', 'inside_card_with_email']
        && ($setting['default'] ?? null) === 'above_card',
        'Link display has three choices and the above-card default');
    foreach ([null, '', 'unknown', 'above_card', 'inside_card', 'inside_card_with_email'] as $value) {
        $configured = new \Paymenter\Extensions\Gateways\AeStripe\AeStripe(array_replace($gateway->config,
            $value === null ? [] : ['stripe_link_display' => $value]));
        $setup = $configured->createBillingAgreement($invoice->user);
        check(($setup['data']['linkDisplay'] ?? null) === (in_array($value, ['inside_card', 'inside_card_with_email'], true) ? $value : 'above_card'),
            'Add card reads the saved choice and defaults old or empty gateways to Link above card');
    }
    check(!$stripe->charges, 'Choosing the Link display never charges on opening checkout');
});

$run('business-name', function ($invoice) use ($gateway) {
    $names = fn () => [$gateway->pay($invoice, 20)['data'], $gateway->createBillingAgreement($invoice->user)['data']];
    foreach (['Example Technologies' => 'Example Technologies', '  Example  ' => 'Example', '' => null, ' ' => null] as $value => $expected) {
        $GLOBALS['fakeConfig']['settings.company_name'] = (string) $value;
        foreach ($names() as $data) check(array_key_exists('businessName', $data) && $data['businessName'] === $expected,
            'Both Stripe forms name the site\'s Company Name, or nothing when it is empty');
    }
    unset($GLOBALS['fakeConfig']['settings.company_name']);
    foreach ($names() as $data) check(array_key_exists('businessName', $data) && $data['businessName'] === null,
        'An unset Company Name passes no business name');
});

$run('bounded-http', function ($invoice, $stripe) use ($gateway) {
    $gateway->charge($invoice, 20, new BillingAgreement);
    check(end(Http::$calls)[4] === 0, 'Stripe sends never retry while locks are held');
});
