<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Transport contract: webhook signature, secret rotation, timestamp tolerance, event shape and Stripe release.
// Run alone with PAY_OFFLINE_SUITE=transport; the full offline run reuses $valid, $invalid and $invalidTime after it.
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

$valid = eventRequest($intent);
check($gateway->webhook(new Request(body: $valid->body))['status'] === 400, 'Missing signature rejected');
check($gateway->webhook(new Request(body: $valid->body . ' ', signature: $valid->signature))['status'] === 400, 'Tampering rejected');
check($gateway->webhook(eventRequest($intent, time() - 301))['status'] === 400, 'Old replay rejected');
check($gateway->webhook(eventRequest($intent, time() + 301))['status'] === 400, 'Future timestamp rejected');
check(invoke($gateway, 'isValidSignature', $valid->body, $valid->signature . ',v1=invalid', 'whsec_test'), 'Any matching rotated signature accepted');
check(!invoke($gateway, 'isValidSignature', $valid->body, $valid->signature, ''), 'Empty secret rejected');
$invalid = eventRequest($intent);
$invalid->body = '{}';
$invalidTime = time();
$invalid->signature = 't=' . $invalidTime . ',v1=' . hash_hmac('sha256', $invalidTime . '.{}', 'whsec_test');
check($gateway->webhook($invalid)['status'] === 400, 'Signed invalid event shape rejected');
$warningCount = count(Log::$warnings);
$mismatchedVersion = eventRequest((object) [], type: 'customer.updated', apiVersion: '2019-10-08');
check($gateway->webhook($mismatchedVersion)['status'] === 503 && count(Log::$warnings) === $warningCount + 1,
    'A signed event from another Stripe release is refused with a warning so Stripe retries');
array_pop(Log::$warnings);
$earlierMonth = eventRequest((object) [], type: 'customer.updated', apiVersion: '2000-01-01' . strrchr(StripeRequest::API_VERSION, '.'));
check($gateway->webhook($earlierMonth)['status'] === 200, 'A signed event from an earlier version of the same Stripe release is accepted');

(function () {
    $marker = 'provider-only-fixture';
    $key = 'fixture-recovery-key';
    $sent = [];
    $error = ['type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds',
        'advice_code' => 'do_not_try_again', 'message' => 'The currency provided: ' . $marker];
    $replies = [
        null,
        ['{"latest_charge":{"balance_transaction":{"fee":30}}}', 200],
        ['{}', 200],
        [json_encode(['error' => $error]), 402],
        ['{"error":{"type":"invalid_request_error","code":"resource_missing"}}', 404],
        [json_encode(['error' => $error]), 409],
        [json_encode(['error' => $error]), 429],
        [json_encode(['error' => $error]), 503],
        [$marker, 404],
        ['{"error":{"message":["invalid"]}}', 404],
        [$marker, 200],
    ];
    $GLOBALS['stripeWireReply'] = function ($verb, $url, $headers, $data, $retries) use (&$replies, &$sent, &$replyHeaders, $marker) {
        $sent[] = [$verb, $url, $headers, \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Util\Util::encodeParameters($data), $retries];
        $reply = array_shift($replies);
        if ($reply === null) {
            throw new \Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\Exception\ApiConnectionException($marker . ' ' . $url);
        }
        return [...$reply, ['Stripe-Notice' => $marker, 'Request-Id' => $marker] + $replyHeaders];
    };
    $replyHeaders = $providerWarnings = [];
    set_error_handler(function ($level, $message) use (&$providerWarnings) { $providerWarnings[] = $message; return true; }, E_USER_WARNING);
    try {
        $send = fn ($verb, $path, $data = [], $idempotencyKey = null, $secret = 'checkout-fixture') =>
            \Paymenter\Extensions\Gateways\AeStripe\StripeRequest::send($secret, $verb, $path, $data, $idempotencyKey);
        $failure = function ($send) use ($marker) {
            try { $send(); } catch (\Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException $e) {
                \Paymenter\Extensions\Gateways\AeStripe\Stripe\ErrorRead::report($e, 'transport fixture');
                check($e->getPrevious() === null && !str_contains((string) $e, $marker) && !str_contains((string) $e, 'https://api.stripe.com'),
                    'Transport errors do not carry the provider body or URL into the exception log');
                return $e->error;
            }
            throw new RuntimeException('Expected a Stripe request failure');
        };
        $post = fn () => $send('post', '/payment_intents', ['automatic_payment_methods' => ['enabled' => true],
            'payment_method_types' => ['card', 'link']], $key);
        check($failure($post)->unknown && count($sent) === 1, 'A lost reply stays unknown without an SDK retry');
        check($post()->latest_charge->balance_transaction->fee === 30 && $sent[0] === $sent[1]
            && $sent[1][2]['Idempotency-Key'] === $key && $sent[1][4] === 0,
            'Recovery sends the same request and persisted key and reads nested objects');
        same('POST encodes nested fields, booleans and indexed lists', 'automatic_payment_methods[enabled]=true&payment_method_types[0]=card&payment_method_types[1]=link', $sent[1][3]);
        $send('get', '/refunds', ['expand' => ['data.balance_transaction'], 'starting_after' => 'cursor+1'], secret: 'settings-fixture');
        same('GET carries expand and cursor in the query with no body',
            ['https://api.stripe.com/v1/refunds?expand[0]=data.balance_transaction&starting_after=cursor%2B1', ''], [$sent[2][1], $sent[2][3]]);
        check($sent[1][2]['Authorization'] === 'Bearer checkout-fixture' && $sent[2][2]['Authorization'] === 'Bearer settings-fixture'
            && $sent[2][2]['Stripe-Version'] === \Paymenter\Extensions\Gateways\AeStripe\StripeRequest::API_VERSION
            && !isset($sent[2][2]['X-Stripe-Client-Telemetry']), 'Runtime and settings requests use their own key with the pinned API and telemetry disabled');
        $read = fn () => $send('get', '/payment_intents/' . $marker);
        $refusal = $failure($read);
        same('402 retains refusal facts and the message without its request ID',
            [402, false, 'card_declined', 'insufficient_funds', 'do_not_try_again', true, $error['message']],
            [$refusal->status, $refusal->unknown, $refusal->code, $refusal->decline, $refusal->advice, $refusal->currency, $refusal->cardMessage()]);
        $missing = $failure($read);
        same('A valid 404 retains missing-resource evidence', [404, false, 'resource_missing'], [$missing->status, $missing->unknown, $missing->code]);
        foreach ([409, 429, 503] as $status) {
            $reply = $failure($read);
            check($reply->status === $status && $reply->unknown, 'An HTTP ' . $status . ' reply leaves the outcome unknown');
        }
        for ($malformed = 0; $malformed < 3; ++$malformed) {
            $reply = $failure($read);
            check($reply->status === null && $reply->unknown, 'A malformed reply never proves payment state or absence');
        }
        $logged = array_splice(Log::$warnings, -9);
        // What each reply ends: the whole scheduled run, only the step that asked, or neither. A stored one ends neither.
        $body = fn ($type, $code = null) => json_encode(['error' => ['type' => $type, 'code' => $code]]);
        foreach ([
            'no reply' => [null, null, true, true, true],
            'unreadable success' => [$marker, 200, true, true, true],
            'unreadable server error' => [$marker, 502, true, true, true],
            'server error' => [$body('api_error'), 500, true, true, true],
            'overload' => [$body('api_error'), 503, true, true, true],
            'rate limit' => [$body('invalid_request_error', 'rate_limit'), 429, true, true, false],
            'busy object' => [$body('invalid_request_error', 'lock_timeout'), 429, true, false, false],
            'refused key' => [$body('invalid_request_error'), 401, false, true, false],
            'missing permission' => [$body('invalid_request_error', 'more_permissions_required'), 403, false, true, false],
            'same key in use' => [$body('idempotency_error', 'idempotency_key_in_use'), 409, true, false, false],
            'bad request' => [$body('invalid_request_error', 'parameter_invalid_integer'), 400, false, false, false],
            'declined card' => [$body('card_error', 'card_declined'), 402, false, false, false],
            'missing object' => [$body('invalid_request_error', 'resource_missing'), 404, false, false, false],
        ] as $case => [$content, $status, $unknown, $step, $run]) {
            foreach ($status ? [false, true] : [false] as $stored) {
                $replies = [$status ? [$content, $status] : null];
                $replyHeaders = $stored ? ['idempotent-replayed' => 'true'] : [];
                $reply = $failure($read);
                same(($stored ? 'Stored ' : '') . $case, [$unknown, $step && !$stored, $run && !$stored], [$reply->unknown, $reply->stopsRun(), $reply->outage()]);
            }
        }
        Log::$warnings = array_slice(Log::$warnings, 0, -25);
        check($providerWarnings === [] && !str_contains(json_encode($logged), $marker)
            && !str_contains(json_encode($logged), 'https://api.stripe.com'), 'Provider message, URL and Stripe-Notice stay out of logs');
    } finally {
        restore_error_handler();
        unset($GLOBALS['stripeWireReply']);
    }
})();
