<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.

namespace Paymenter\Extensions\Gateways\AeStripe;

use Illuminate\Support\Facades\Http;

final class StripeRequest
{
    public const API_VERSION = '2026-11-18.endive';

    public static function send(
        ?string $key,
        string $method,
        string $path,
        array $data,
        ?string $idempotencyKey = null,
        int $timeout = 5,
        ?int $connectTimeout = 2,
    ) {
        $headers = [
            'Authorization' => 'Bearer ' . $key,
            'Stripe-Version' => self::API_VERSION,
        ];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $request = Http::withHeaders($headers)->asForm()->timeout($timeout);
        if ($connectTimeout !== null) {
            $request->connectTimeout($connectTimeout);
        }

        return $request->$method('https://api.stripe.com/v1' . $path, $data)->throw();
    }
}
