<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Properties, User};
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Http};
use Paymenter\Extensions\Gateways\AeStripe\Cards\SavedCardCheck;
use Paymenter\Extensions\Gateways\AeStripe\SavedCardDetachedException;

$run('customer-claim-list-history', function () use ($gateway) {
    $owner = User::$row;
    $claim = ['previous' => null, 'created' => time() - 26 * 3600, 'payload' => ['metadata' => ['ae_stripe_customer_claim' => 'window']]];
    $pages = 0;
    Http::$handler = function ($verb, $path, $params) use ($owner, &$pages) {
        check(!DB::$locked && $verb === 'get' && $path === '/customers', 'Claim recovery only lists outside transactions');
        check(!isset($params['created']), 'Claim recovery enumerates full history on every page');
        ++$pages;
        if ($pages === 1) return ['data' => [(object) ['id' => 'cus_windowpage', 'metadata' => (object) ['user_id' => 8]]], 'has_more' => true];
        check(($params['starting_after'] ?? null) === 'cus_windowpage', 'Historical recovery retains pagination');
        return ['data' => [(object) ['id' => 'cus_windowmatch', 'metadata' => (object) ['user_id' => $owner->id,
            'ae_stripe_customer_claim' => 'window']]], 'has_more' => false];
    };
    $found = invoke($gateway, 'recoverCustomerCreation', $owner, $claim);
    check($pages === 2 && $found->id === 'cus_windowmatch', 'Recovery finds one exact claim across pages');
});

$run('customer-claim-clock-independent', function () use ($gateway) {
    $owner = User::$row;
    // Include the reported ninety-minute offset and large offsets in both directions.
    foreach ([90 * 60, 365 * 86400, -365 * 86400] as $offset) {
        $owner->props = new Properties('');
        $created = time() - 26 * 3600;
        $claim = ['key' => 'customer_clock', 'previous' => null, 'created' => $created,
            'payload' => ['metadata' => ['user_id' => $owner->id, 'ae_stripe_customer_claim' => 'customer_clock']]];
        seedCustomerClaim($owner, $claim);
        $customer = (object) ['id' => 'cus_clockmatch', 'created' => $created - $offset,
            'metadata' => (object) $claim['payload']['metadata']];
        $lists = $posts = 0;
        Http::$handler = function ($verb, $path, $data) use ($customer, &$lists, &$posts) {
            check(!DB::$locked, 'Customer recovery keeps HTTP outside owner transactions');
            if ($verb === 'get' && $path === '/customers') {
                ++$lists;
                // Honor provider timestamps so a local-time filter really excludes the claimed customer.
                $included = $customer->created >= ($data['created']['gte'] ?? 0)
                    && $customer->created <= ($data['created']['lte'] ?? PHP_INT_MAX);
                return ['data' => $included ? [$customer] : [], 'has_more' => false];
            }
            if ($verb === 'post' && $path === '/customers') {
                ++$posts;
                return ['id' => 'cus_clockduplicate'];
            }
            throw new RuntimeException('Unexpected clock-independent recovery request');
        };
        $found = invoke($gateway, 'createOrGetStripeCustomer', $owner, false);
        check($lists === 1 && $posts === 0 && $found->id === $customer->id && $owner->props->customer === $customer->id
            && !DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->first(),
            'Recovery finds the exact marked customer without a duplicate regardless of local clock offset');
    }
});

$run('customer-claim-expiry', function () use ($gateway) {
    $owner = User::$row;
    $owner->props = new Properties('');
    $created = time();
    $claim = ['key' => 'customer_boundary', 'previous' => null, 'created' => $created,
        'payload' => ['metadata' => ['user_id' => $owner->id, 'ae_stripe_customer_claim' => 'customer_boundary']]];
    seedCustomerClaim($owner, $claim);
    $posts = $lists = $reads = 0; $remote = []; $pending = null; $blocked = [];
    $attempt = function () use ($gateway, $owner) {
        try { return invoke($gateway, 'createOrGetStripeCustomer', $owner, false); }
        catch (\Throwable $error) { return $error; }
    };
    Http::$handler = function ($verb, $path, $data) use ($created, &$posts, &$lists, &$reads, &$remote, &$pending) {
        check(DB::transactionLevel() === 0, 'Customer expiry HTTP holds no database transaction');
        if ($verb === 'get' && $path === '/customers') {
            ++$lists;
            return ['data' => array_values($remote), 'has_more' => false];
        }
        if ($verb === 'post' && $path === '/customers') {
            ++$posts;
            $id = 'cus_boundary_' . $posts;
            $customer = (object) ['id' => $id, 'metadata' => (object) $data['metadata']];
            if ($posts === 1) {
                // The client times out, but Stripe keeps processing this 22h59 POST until 24h.
                $pending = $customer;
                $GLOBALS['fakeCustomerTime'] = $created + 23 * 3600 - 55;
                throw new ConnectionException('Customer request timed out');
            }
            return $remote[$id] = $customer;
        }
        if ($verb === 'get' && isset($remote[basename($path)])) { ++$reads; return $remote[basename($path)]; }
        throw new RuntimeException('Unexpected customer expiry request');
    };
    try {
        $GLOBALS['fakeCustomerTime'] = $created + 23 * 3600 - 60;
        $first = $attempt();
        foreach ([23 * 3600, 23 * 3600 + 10, 24 * 3600, 25 * 3600 - 1] as $age) {
            $GLOBALS['fakeCustomerTime'] = $created + $age;
            if ($age === 24 * 3600) $remote[$pending->id] = $pending;
            $blocked[] = $attempt();
        }
        check($first instanceof \Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException && $first->error->unknown && $posts === 1 && $lists === 0 && $reads === 0
            && count(array_filter($blocked, fn ($result) => $result instanceof \Throwable)) === 4
            && DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->first()->key === $claim['key'],
            'A 22h59 POST finishing at 24h is not duplicated or looked up before 25h: ' . json_encode(['posts' => $posts, 'lists' => $lists, 'reads' => $reads]));
        $GLOBALS['fakeCustomerTime'] = $created + 25 * 3600;
        $recovered = $attempt();
        check(!($recovered instanceof \Throwable) && $posts === 1 && $lists === 1 && count($remote) === 1
            && $owner->props->customer === $recovered->id && !DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->first(),
            'At 25h recovery binds the delayed customer without another POST or a permanent block');
    } finally { unset($GLOBALS['fakeCustomerTime']); }
});

$run('customer-claim-recovery-gap', function () use ($gateway) {
    $owner = User::$row;
    $owner->props = new Properties('cus_previous');
    $created = time();
    $claim = ['key' => 'customer_bound_gap', 'previous' => 'cus_previous', 'created' => $created, 'payload' => []];
    seedCustomerClaim($owner, $claim);
    $calls = 0; $blocked = 0;
    Http::$handler = function () use (&$calls) { ++$calls; return ['id' => 'cus_previous']; };
    try {
        foreach ([23 * 3600, 24 * 3600, 25 * 3600 - 1] as $age) {
            $GLOBALS['fakeCustomerTime'] = $created + $age;
            try { invoke($gateway, 'createOrGetStripeCustomer', $owner, false); }
            catch (\Throwable $error) { ++$blocked; }
        }
        check($blocked === 3 && !$calls && DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->first(),
            'The recovery gap also forbids provider reads of a previous binding: calls=' . $calls);
    } finally { unset($GLOBALS['fakeCustomerTime']); }
});

$run('customer-claim-expiry-send', function () use ($gateway) {
    $owner = User::$row;
    $owner->props = new Properties('');
    $expiry = time() + 100;
    $claim = ['key' => 'customer_delayed_send', 'previous' => null, 'created' => $expiry - 23 * 3600,
        'payload' => ['metadata' => ['user_id' => $owner->id]]];
    seedCustomerClaim($owner, $claim);
    $reads = $posts = 0;
    $GLOBALS['fakeCustomerTime'] = function () use ($expiry, &$reads) { return ++$reads <= 2 ? $expiry - 1 : $expiry; };
    Http::$handler = function () use (&$posts) { ++$posts; return ['id' => 'cus_delayed_send']; };
    try {
        try { $result = invoke($gateway, 'createOrGetStripeCustomer', $owner, false); }
        catch (\Throwable $error) { $result = $error; }
        check($result instanceof \Throwable && $reads === 3 && !$posts
            && DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->first() && $owner->props->customer === '',
            'A request crossing expiry after the recovery decision cannot start its old-key POST: posts=' . $posts);
    } finally { unset($GLOBALS['fakeCustomerTime']); }
});

foreach ([false, true] as $save) {
    $run('new-card-confirm-'.($save ? 'save' : 'once'), function ($invoice, $stripe) use ($gateway, $save) {
        $invoice->total = 10.99;
        $stripe->strictElements = true;
        $result = submitElements($gateway, $invoice, ['amount' => 1099, 'save' => $save]);
        $intent = $stripe->intents[$result['data']['intent']];
        check($result['status'] === 200 && ($result['data']['status'] ?? null) === 'succeeded',
            'A new-card invoice payment confirms instead of the generic 409: '.json_encode($result));
        check(count($stripe->charges) === 1 && $stripe->charges[0][1] === 1099
            && (ExtensionHelper::$payments['920:'.$intent->id]['status'] ?? null) === 'succeeded',
            'The accepted 10.99 is charged and recorded once');
        $method = $stripe->intents[$intent->id]->payment_method_options;
        check($method->card->setup_future_usage === ($save ? 'off_session' : 'none')
            && $method->link->setup_future_usage === ($save ? 'off_session' : 'none'),
            'Confirmation keeps the explicit saving choice for card and Link');
    });
}

$run('checkout-consent', function ($invoice, $stripe) use ($gateway) {
    $stripe->beforeConfirm = function ($intent, $params) {
        check(!isset($params['metadata']) && !isset($params['setup_future_usage'])
            && $intent->metadata->ae_stripe_gateway === '1' && $intent->metadata->ae_stripe_consent === '1',
            'Create records consent and sends only supported confirmation parameters');
    };
    $response = submitElements($gateway, $invoice, ['save' => true]);
    check($response['data']['status'] === 'succeeded' && $response['data']['client_secret'] === null && count($stripe->charges) === 1, 'Checkout token confirms once with explicit saving consent and no client secret on success');
    // Demo r28: paying with "Save this card for next time" saved nothing when the webhook did not save it.
    check((ExtensionHelper::$agreements['pm_paid']['name'] ?? null) === 'Visa **** 4242', 'Paying with Save ticked saves the card at once, without waiting for the webhook');
});

$run('checkout-notice-return', function ($invoice, $stripe) use ($gateway) {
    $stripe->status = 'requires_action';
    $token = str_repeat('c', 32);
    $response = submitElements($gateway, $invoice, ['save' => true, 'saved_notice' => $token]);
    check(($response['data']['saved_notice'] ?? null) === $token, 'Authentication keeps the checkout notice token');
    $intent = $stripe->intents['pi_test1']; $intent->status = 'succeeded'; $intent->amount_received = $intent->amount;
    $destination = $gateway->finishPayment(new Request(['payment_intent' => $intent->id,
        'payment_intent_client_secret' => $intent->client_secret, 'saved_notice' => $token]));
    check(is_string($destination) && str_contains($destination, 'saved_notice=' . $token), 'The authenticated bank return preserves the checkout-tab notice destination');
    $notice = DB::table('ae_stripe_card_notices')->where('user_id', User::$row->id)->where('token', $token)->first();
    check(($notice->invoice_id ?? null) === 920 && $notice->state !== 'shown', 'Bank return stores a claimable notice for the paid invoice');
});

$run('checkout-no-save', function ($invoice, $stripe) use ($gateway) {
    $response = submitElements($gateway, $invoice);
    check($response['data']['status'] === 'succeeded' && !isset(ExtensionHelper::$agreements['pm_paid']), 'Paying without Save ticked saves no card');
});

// Another extension pays with the first copy of a card that Stripe still has, one copy at a time.
$run('saved-card-detached-after-check', function ($invoice, $stripe) use ($gateway) {
    [$first, $second] = [new BillingAgreement(['id' => 4, 'external_reference' => 'pm_test', 'user_id' => 7, 'gateway_id' => 2]),
        new BillingAgreement(['id' => 5, 'external_reference' => 'pm_other', 'user_id' => 7, 'gateway_id' => 2])];
    $handler = Http::$handler; $reply = null;
    Http::$handler = function ($verb, $path, $data) use ($handler, &$reply) {
        if ($path !== '/payment_methods/pm_test' || !$reply) return $handler($verb, $path, $data);
        return $reply instanceof \Throwable ? throw $reply : (object) $reply;
    };
    $pay = function ($card) use ($gateway, $invoice) {
        try { return $gateway->charge($invoice, 20, $card); } catch (\App\Exceptions\DisplayException $e) { return $e::class; }
    };
    same('A card Stripe still has can be charged', SavedCardCheck::Usable, $gateway->checkSavedCard(User::$row, $first));
    $reply = ['id' => 'pm_test'];
    same('A confirmation Stripe answers without the customer is no proof that the card is gone', \App\Exceptions\DisplayException::class, $pay($first));
    $reply = ['id' => 'pm_test', 'customer' => null];
    same('A card detached between the check and the confirmation has its own refusal', SavedCardDetachedException::class, $pay($first));
    $reply = new RequestException(404, ['error' => ['code' => 'resource_missing']]);
    same('A card Stripe no longer has when the payment is confirmed has the same refusal', SavedCardDetachedException::class, $pay($first));
    check(!$stripe->confirms && array_unique(array_column($stripe->intents, 'status')) === ['canceled'], 'The refused payments end canceled with no confirmation sent');
    same('The next copy pays', true, $pay($second));
    check(count($stripe->confirms) === 1 && array_column($stripe->charges, 2) === ['pm_other'], 'One confirmation is sent in all, and one card is charged');
});

$run('saved-card-check', function () use ($gateway) {
    $row = ['id' => 4, 'external_reference' => 'pm_test', 'user_id' => 7, 'gateway_id' => 2];
    $answer = function ($reply, array $agreement = []) use ($gateway, $row) {
        Http::$handler = fn () => $reply instanceof \Throwable ? throw $reply : (object) $reply;
        return $gateway->checkSavedCard(User::$row, new BillingAgreement($agreement + $row));
    };
    $card = ['id' => 'pm_test', 'customer' => 'cus_owner'];
    foreach ([
        'A timeout' => new ConnectionException('Stripe did not answer'),
        'A 404 that does not name the card missing' => new RequestException(404),
        'Another card in the reply' => ['id' => 'pm_other'] + $card,
        'A reply without the customer' => ['id' => 'pm_test'],
    ] as $case => $reply) same($case . ' proves nothing', SavedCardCheck::Unknown, $answer($reply));
    same('A card Stripe says it does not have is gone', SavedCardCheck::Gone, $answer(new RequestException(404, ['error' => ['code' => 'resource_missing']])));
    foreach (['another customer' => 'cus_other', 'no customer' => null] as $case => $customer) {
        same('A card that belongs to ' . $case . ' is gone', SavedCardCheck::Gone, $answer(['customer' => $customer] + $card));
    }
    $calls = count(Http::$calls);
    foreach (['another user' => ['user_id' => 8], 'another gateway' => ['gateway_id' => 3], 'a removed card' => ['deleted_at' => '2026-10-23 12:00:00']] as $case => $agreement) {
        same('The agreement of ' . $case . ' is not known', SavedCardCheck::Unknown, $answer($card, $agreement));
    }
    User::$row->props = new Properties('');
    same('A user with no Stripe customer is not known', SavedCardCheck::Unknown, $answer($card));
    same('None of those asks Stripe', $calls, count(Http::$calls));
});
