<?php

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\AeStripe\{AeStripe, CardLimits};

Route::post(AeStripe::WEBHOOK_PATH, [AeStripe::class, 'webhook'])->withoutMiddleware([VerifyCsrfToken::class])->name('extensions.gateways.ae-stripe.webhook');
Route::get('/extensions/ae-stripe/setup-agreement', [AeStripe::class, 'setupAgreement'])
    ->middleware(['web', 'auth', 'throttle:' . CardLimits::NAME])
    ->name('extensions.gateways.ae-stripe.setup-agreement');

Route::post('/extensions/ae-stripe/setup-consent', [AeStripe::class, 'setupConsent'])
    ->middleware(['web', 'auth', 'throttle:' . CardLimits::NAME])
    ->name('extensions.gateways.ae-stripe.setup-consent');

Route::post('/extensions/ae-stripe/confirm', [AeStripe::class, 'confirmPayment'])
    ->middleware(['web', 'auth', 'throttle:' . CardLimits::NAME])
    ->name('extensions.gateways.ae-stripe.confirm');

Route::get('/extensions/ae-stripe/payment-return', [AeStripe::class, 'finishPayment'])
    ->middleware(['web', 'auth'])
    ->name('extensions.gateways.ae-stripe.payment-return');

Route::post('/extensions/ae-stripe/auto-pay-default', [AeStripe::class, 'saveAutoPayDefault'])
    ->middleware(['web', 'auth'])
    ->name('extensions.gateways.ae-stripe.auto-pay-default');

Route::post('/extensions/ae-stripe/move', [AeStripe::class, 'pressMove'])
    ->middleware(['web', 'auth'])
    ->name('extensions.gateways.ae-stripe.move');

Route::post('/extensions/ae-stripe/move/undo', [AeStripe::class, 'pressUndoMove'])
    ->middleware(['web', 'auth'])
    ->name('extensions.gateways.ae-stripe.move-undo');
