<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: an outbox send while a card is removed, staff lose access, webhook settings change or a saved card conflicts.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

// Removal may read provider identities, but cannot detach the sending method or any verified copy.
foreach (['card' => 'pm_401', 'duplicate-card' => 'pm_401_copy', 'unrelated-card' => 'pm_other'] as $kind => $reference) {
    $name = 'outbox-confirm-' . $kind . '-removal';
    $unrelated = $kind === 'unrelated-card';
    $cases[$name] = $cases['outbox-confirm-http'];
    $seed = $cases['outbox-confirm-http']['seed'];
    $cases[$name]['seed'] = function () use ($seed, $reference) {
        $seed();
        foreach (array_diff([$reference], ['pm_401']) as $method) App\Models\BillingAgreement::create([
            'user_id' => 7, 'gateway_id' => App\Models\Gateway::where('extension', 'AeStripe')->first()->id,
            'external_reference' => $method, 'name' => 'Fixture', 'type' => 'card']);
    };
    $cases[$name]['b'] = function ($gateway) use ($reference, $unrelated) {
        $detached = [];
        $GLOBALS['stripeHandler'] = function ($verb, $path) use ($reference, $unrelated, &$detached) {
            $method = basename($path);
            if ($verb === 'get' && in_array($path, ['/payment_methods/pm_401', '/payment_methods/' . $reference], true)) {
                return ['id' => $method, 'customer' => 'cus_7', 'type' => 'card',
                    'card' => ['fingerprint' => $unrelated && $method === $reference ? 'other_card' : 'active_card']];
            }
            if ($unrelated && $verb === 'post' && $path === '/payment_methods/' . $reference . '/detach') {
                $detached[] = $reference;
                return ['id' => $reference, 'customer' => null];
            }
            throw new RuntimeException('A pending confirmation must keep its card and copies attached');
        };
        $removed = invoke($gateway, 'removeSavedMethodCopies', App\Models\BillingAgreement::where('external_reference', $reference)->first());
        return ['removed' => $removed, 'detached' => $detached];
    };
    $cases[$name]['check'] = fn ($results) => $results['a']['ok']['levels'] === [0]
        && $results['a']['ok']['declined'] === 'Insufficient funds. Try a different card, or contact your bank.'
        && $results['b']['ok'] === ['removed' => $unrelated, 'detached' => $unrelated ? [$reference] : []]
        && App\Models\BillingAgreement::where('external_reference', 'pm_401')->where('user_id', 7)->count() === 1
        && $rows(401) === [[20.0, 'failed', false]] && Invoice::find(401)->status === 'pending';
}

// Without any permitted role left, the fallback case also shows that a revoked permission stops the notice.
foreach (['role', 'fallback'] as $change) {
    $cases['outbox-staff-' . $change] = ['seed' => function () use ($gateway) {
        customerInvoice(7, 965); customerInvoice(8, 966); invoiceStaff();
        $role = App\Models\Role::create(['name' => 'Separate staff', 'permissions' => ['admin.invoices.viewAny', 'admin.invoices.view', 'admin.invoices.update']]);
        User::find(7)->update(['role_id' => $role->id]);
        $down = true;
        App\Models\Notification::created(function () use (&$down) { if ($down) throw new RuntimeException('Inbox unavailable'); });
        invoke($gateway, 'withPaymentLock', Invoice::find(965), function () use ($gateway) {
            invoke($gateway, 'queuePaymentNotices', ['kind' => 'ae_stripe_attempt_review', 'source' => 'checkout_audience'],
                invoke($gateway, 'staffPaymentNotices', 'invoice', [
                    'title' => 'Staff review', 'body' => 'Private fixture', 'url' => '/admin/invoices/965/edit']));
            invoke($gateway, 'queueRefusalNotice', Invoice::find(965), 'Customer refusal', 'confirm_audience');
        });
        $down = false; dueNotices();
    }, 'pause' => '/^audience-recheck$/', 'a' => function ($gateway) {
        pausePoint('audience-recheck'); invoke($gateway, 'retryPaymentNotices'); invoke($gateway, 'retryPaymentNotices'); return 'retried';
    }, 'b' => function () use ($change) {
        if ($change === 'role') User::find(7)->update(['role_id' => null]);
        else foreach (App\Models\Role::all() as $role) $role->update(['permissions' => []]);
        return 'changed';
    }, 'check' => fn () => DB::table('notifications')->where('title', 'Staff review')->orderBy('user_id')->pluck('user_id')->all() === ($change === 'fallback' ? [] : [8])
        && DB::table('notifications')->where('title', 'Payment not completed')->pluck('user_id')->all() === [7]
        && DB::table('invoice_transactions')->count() === 0 && Invoice::find(965)->status === 'pending'];
}
$cases['outbox-webhook-settings-http'] = [
    'seed' => function () {
        customerInvoice(7, 953);
        $gateway = App\Models\Gateway::where('extension', 'AeStripe')->first();
        $credentials = ['stripe_secret_key' => 'rk_test_fixture', 'stripe_publishable_key' => 'pk_test_fixture', 'stripe_webhook_secret' => 'whsec_test'];
        foreach ($credentials as $key => $value) $gateway->settings()->updateOrCreate(['key' => $key], ['value' => $value]);
        $gateway->settings()->updateOrCreate(['key' => 'ae_stripe_webhook_continuity'], ['value' => json_encode([
            'account' => 'acct_fixture', 'mode' => 'test', 'endpoint' => 'we_fixture', 'delivery' => 'endpoint',
            'credentials' => $credentials, 'previous' => [['secret' => 'whsec_older', 'until' => null]]])]);
    }, 'pause' => '#^POST /webhook_endpoints/we_fixture$#',
    'a' => function ($gateway) {
        Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
        $native = App\Models\Gateway::where('extension', 'AeStripe')->first();
        $GLOBALS['stripeHandler'] = function ($verb, $path) {
            if ($path === '/account') return ['id' => 'acct_fixture'];
            if ($verb === 'get') return ['data' => [['id' => 'we_fixture', 'url' => route('extensions.gateways.ae-stripe.webhook'),
                'status' => 'enabled', 'enabled_events' => ['payment_intent.succeeded'], 'api_version' => StripeRequest::API_VERSION]], 'has_more' => false];
            check(DB::transactionLevel() === 0, 'Webhook writes run outside every transaction');
            return ['id' => 'we_fixture'];
        };
        $native->settings()->updateOrCreate(['key' => 'stripe_webhook_secret'], ['value' => 'whsec_replacement']);
        invoke($gateway, 'updateWebhookContinuity', $native);
        return 'verified';
    }, 'b' => function ($gateway) {
        $time = time();
        return invoke($gateway, 'validWebhookSignature', '{}', 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.{}', 'whsec_test'));
    }, 'check' => function ($results) {
        $native = App\Models\Gateway::where('extension', 'AeStripe')->first();
        $state = json_decode($native->settings()->where('key', 'ae_stripe_webhook_continuity')->first()?->value, true);
        return $results['a']['ok'] === 'verified' && $results['b']['ok'] === true
            && $state['previous'][0]['until'] > time()
            && $state['credentials']['stripe_webhook_secret'] === 'whsec_replacement'
            && !$native->settings()->where('key', 'ae_stripe_webhook_claim')->exists() && DB::table('invoice_transactions')->count() === 0;
    },
];
foreach (['owner', 'gateway', 'deleted', 'same'] as $conflict) {
    $cases['outbox-agreement-conflict-' . $conflict] = [
        'seed' => function () { customerInvoice(7, 911); customerInvoice(8, 912); },
        'pause' => '/^insert into `billing_agreements`/',
        'a' => function ($gateway) {
            try { invoke($gateway, 'persistSavedMethod', User::find(7), (object) ['id' => 'pm_7'], ['source' => 'seti_7']); return 'saved'; }
            catch (App\Exceptions\DisplayException $e) { return 'refused'; }
        },
        'b' => function () use ($conflict) {
            $gateway = App\Models\Gateway::where('extension', $conflict === 'gateway' ? 'Other' : 'AeStripe')->firstOrFail();
            $row = App\Models\BillingAgreement::create(['user_id' => $conflict === 'owner' ? 8 : 7,
                'gateway_id' => $gateway->id, 'external_reference' => 'pm_7', 'name' => 'Original name', 'type' => 'original']);
            if ($conflict === 'deleted') $row->delete();
            return 'inserted';
        },
        'check' => function ($results) use ($conflict) {
            $row = App\Models\BillingAgreement::withTrashed()->where('external_reference', 'pm_7')->firstOrFail();
            return $results['a']['ok'] === ($conflict === 'same' ? 'saved' : 'refused')
                && App\Models\BillingAgreement::withTrashed()->count() === 1
                && ($conflict === 'same' || $row->name === 'Original name' && $row->type === 'original')
                && DB::table('ae_stripe_card_saves')->whereNotNull('kept')->count()
                    === ($conflict === 'same' ? 1 : 0);
        },
    ];
}
