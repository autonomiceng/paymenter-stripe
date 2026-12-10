<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Transport contract: webhook signature, secret rotation, timestamp tolerance, event shape and pinned API version.
// Run alone with PAY_OFFLINE_SUITE=transport; the full offline run reuses $valid, $invalid and $invalidTime after it.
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
    'A signed event with an unsupported API version is refused with a warning so Stripe retries');
array_pop(Log::$warnings);
