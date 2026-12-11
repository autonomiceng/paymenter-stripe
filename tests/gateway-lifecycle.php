<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
use App\Models\{Extension, Gateway};
use Illuminate\Support\Facades\DB;

(function () use ($gateway) {
    $tables = DB::$tables; $enabled = Gateway::$enabled; $bundled = Gateway::$bundled;
    DB::$tables = ['billing_agreements' => [], 'services' => [], 'properties' => []];
    Gateway::$enabled = Gateway::$bundled = true;
    \App\Models\User::$staff = true;
    $gateway->boot();
    $warning = \Filament\Support\Facades\FilamentView::$hooks['panels::content.start'] ?? null;
    check($warning && $warning()['name'] === 'gateways.ae-stripe::gateway-warning', 'Boot installs the warning at the shared panel content hook for resource pages');
    DB::$tables['extensions'] = [
        ['id' => 28, 'deleted_at' => null], ['id' => 62, 'deleted_at' => null],
        ['id' => 63, 'deleted_at' => null], ['id' => 64, 'deleted_at' => '2026-01-01'], ['id' => 2, 'deleted_at' => null],
    ];
    Gateway::$rows = ['Stripe' => array_map(fn ($id) => new Extension(['id' => $id, 'extension' => 'Stripe', 'enabled' => $id !== 28]), [28, 62, 63, 64]),
        'AeStripe' => [new Extension(['id' => 2, 'extension' => 'AeStripe', 'enabled' => true])]];
    check(array_column($warning()['data']['gateways'], 'id') === [28, 62, 63], 'Warning covers every nondeleted core row, disabled ones too');
    Gateway::$rows = null;
    \Illuminate\Support\Facades\Auth::$id = null;
    check($warning() === '', 'Guests do not see the admin warning');
    \Illuminate\Support\Facades\Auth::$id = 7;
    \App\Models\User::$staff = false;
    check($warning() === '', 'Customers do not see the admin warning');
    \App\Models\User::$staff = true;
    DB::$tables['billing_agreements'] = [['id' => 10, 'gateway_id' => 1, 'deleted_at' => null]];
    check($warning()['data']['gateways'][0]['hasReferences'], 'Saved cards show the adoption command instead of the delete step');
    Gateway::$enabled = false;
    check($warning() === '', 'Disabled AeStripe shows no warning');
    Gateway::$enabled = true; Gateway::$bundled = false;
    check($warning() === '', 'Warning disappears once core Stripe is deleted');
    \App\Models\User::$staff = false;
    DB::$tables = $tables; Gateway::$enabled = $enabled; Gateway::$bundled = $bundled;
})();
