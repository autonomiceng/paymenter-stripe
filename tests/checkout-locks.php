<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: runs on tests/native-app.php (real Paymenter models, listeners and SQLite).
// Pay row locks across customers. SQLite has no row locks, so this models the MariaDB REPEATABLE READ rule on the
// properties unique index (key, model_id, model_type): a locking read that finds no row locks the gap before the next
// index entry, and an insert into a gap waits for every other transaction that locked it. Two transactions that each
// lock one gap and then insert into it wait on each other, which MariaDB reports as deadlock SQLSTATE 40001.
// A locking `like` read of a key prefix scans and locks every customer's keys in that range, with the gaps between them and the gap after the last. The same rule is modelled on two more indexes: audits (auditable_type, auditable_id), where a locking read always locks the gap after the invoice's records and a new record goes into it, and the receipt returns unique index (payment_intent_id, allocation_key). Their gaps are named "audits:N" and "receipts:N".
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\{DB, Event};
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Payer, PaymentRequest, RenewalState};

// Deferred retirement belongs to the attempt observed before the core transaction committed.
if (!getenv('PAY_OUTBOX_CASE') || getenv('PAY_OUTBOX_CASE') === 'cancel') (function () use ($gateway, $owner) {
    $invoice = nativeInvoice(9981);
    seedCheckoutCommand($invoice, ['key' => 'original', 'intent_id' => 'pi_original']);
    $replacement = ['key' => 'replacement', 'intent_id' => 'pi_replacement'];
    $calls = 0;
    $GLOBALS['stripeHandler'] = function ($verb, $path) use (&$calls) {
        ++$calls;
        return ['id' => 'pi_replacement', 'status' => str_ends_with($path, '/cancel') ? 'canceled' : 'requires_payment_method',
            'amount_received' => 0, 'customer' => 'cus_owner', 'currency' => 'usd'];
    };
    DB::transaction(function () use ($gateway, $invoice, $replacement) {
        DB::afterCommit(fn () => seedCheckoutCommand($invoice, $replacement));
        check(!$gateway->cancelInvoicePayments($invoice), 'Core transaction defers provider retirement');
    });
    check(array_intersect_key(checkoutCommand($invoice), $replacement) === $replacement && $calls === 0,
        'Deferred retirement preserves a replacement payment form without provider cancellation');
    DB::table('ae_stripe_attempts')->where('invoice_id', $invoice->id)->delete();
})();

// A second Pay can retire the command while the owner reads its intent, but not after the owner claims the Confirm.
if (!getenv('PAY_OUTBOX_CASE') || getenv('PAY_OUTBOX_CASE') === 'caller') foreach (['reserved', 'sending'] as $phase) (function () use ($gateway, $owner, $phase) {
    Illuminate\Support\Facades\Route::get('/fixture/payment-return', fn () => null)->name('extensions.gateways.ae-stripe.payment-return');
    Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
    $invoice = nativeInvoice($phase === 'reserved' ? 9982 : 9984);
    $first = nativeAgreement(9981, 'pm_first'); $second = nativeAgreement(9982, 'pm_second');
    $intent = (object) ['id' => 'pi_overlap', 'status' => 'requires_payment_method', 'amount' => 2000,
        'amount_received' => 0, 'currency' => 'usd', 'customer' => 'cus_owner', 'confirmation_method' => 'manual', 'payment_method' => 'pm_first', 'metadata' => (object) ['invoice_id' => $invoice->id]];
    seedCheckoutCommand($invoice, ['key' => 'overlap', 'intent_id' => $intent->id, 'agreement_id' => $first->id,
        'amount_minor' => 2000, 'card' => 'pm_first']);
    $params = ['payment_method' => $first->external_reference, 'return_url' => '/return', 'use_stripe_sdk' => 'true'];
    $posts = []; $reservationBlocked = $confirmationBlocked = $paramsBlocked = false; $during = $claim = null;
    $interleaved = false;
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($gateway, $invoice, $intent, $first, $second, $params, $phase, &$posts, &$reservationBlocked, &$confirmationBlocked, &$paramsBlocked, &$during, &$claim, &$interleaved) {
        if (!$interleaved && ($phase === 'reserved' && $verb === 'get' && $path === '/payment_intents/' . $intent->id
            || $phase === 'sending' && str_ends_with($path, '/confirm'))) {
            $interleaved = true;
            $claim = checkoutClaim($invoice);
            check(checkoutCommand($invoice)['state'] === ['reserved' => 'prepared', 'sending' => 'sent'][$phase], 'The competing caller enters during the requested confirmation phase');
            try {
                invoke($gateway, 'checkoutIntent', $invoice, new PaymentRequest(Payer::SavedCard, 'cus_owner', $second->id));
            } catch (Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) { $reservationBlocked = true; }
            try {
                invoke($gateway, 'confirmAttempt', $invoice, $intent->id,
                    ['payment_method' => $second->external_reference, 'return_url' => '/return', 'use_stripe_sdk' => 'true'], null, 2000, 'usd');
            } catch (App\Exceptions\DisplayException $e) { $confirmationBlocked = $e instanceof Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException; }
            try {
                invoke($gateway, 'confirmAttempt', $invoice, $intent->id, array_replace($params, ['return_url' => '/changed-return']), 'overlap', 2000, 'usd');
            } catch (Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) { $paramsBlocked = true; }
            $during = checkoutCommand($invoice) + ['claim' => checkoutClaim($invoice)];
            check($reservationBlocked === ($phase === 'sending') && $confirmationBlocked && $paramsBlocked && $during['claim'] === $claim,
                'A competing caller preserves the original confirmation while ' . $phase);
        }
        if ($verb === 'get' && str_starts_with($path, '/payment_methods/')) return nativeCard(basename($path));
        if ($verb === 'get') return $intent;
        $posts[] = [$path, $data];
        return (object) array_replace((array) $intent, $path === '/payment_intents' ? ['id' => 'pi_second', 'status' => 'requires_payment_method']
            : ['status' => str_ends_with($path, '/confirm') ? 'requires_action' : 'canceled']);
    };
    try { $result = invoke($gateway, 'confirmAttempt', $invoice, $intent->id, $params, 'overlap', 2000, 'usd')->intent; }
    catch (Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) { $result = null; }
    $stored = checkoutCommand($invoice);
    DB::table('ae_stripe_attempts')->where('invoice_id', $invoice->id)->delete(); $first->forceDelete(); $second->forceDelete();
    if ($phase === 'reserved') return check($result === null && $stored['intent_id'] === 'pi_second' && array_column($posts, 0) === ['/payment_intents/pi_overlap/cancel', '/payment_intents'],
        'A second Pay that wins verified retirement during the first read starts its own intent; the old intent gets no Confirm');
    check($reservationBlocked && $confirmationBlocked && $paramsBlocked && count($posts) === 1 && $during['agreement_id'] === $first->id
        && $during['claim'] === $claim,
        'Overlapping Pay cannot send or replace the first instruction while ' . $phase);
    check($result->status === 'requires_action' && $stored['agreement_id'] === $first->id
        && $stored['request']['confirm']['payment_method'] === $first->external_reference && !payments(),
        'Authentication recovery stays bound to the card that was actually confirmed');
})();

// An interrupted provider read claims nothing; the owner's next call claims the command's one send.
if (!getenv('PAY_OUTBOX_CASE') || getenv('PAY_OUTBOX_CASE') === 'caller') (function () use ($gateway, $owner) {
    $invoice = nativeInvoice(9983);
    $agreement = nativeAgreement(9983, 'pm_reserved');
    $intent = (object) ['id' => 'pi_reserved', 'status' => 'requires_payment_method', 'amount' => 2000,
        'amount_received' => 0, 'currency' => 'usd', 'customer' => 'cus_owner', 'confirmation_method' => 'manual', 'payment_method' => 'pm_reserved'];
    $params = ['payment_method' => $agreement->external_reference, 'return_url' => '/return', 'use_stripe_sdk' => 'true'];
    seedCheckoutCommand($invoice, ['key' => 'reserved', 'intent_id' => $intent->id, 'agreement_id' => $agreement->id,
        'amount_minor' => 2000, 'card' => 'pm_reserved']);
    $claim = null; $failRead = true; $keys = [];
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($intent, $invoice, &$claim, &$failRead, &$keys) {
        if ($failRead) {
            $failRead = false;
            $claim = checkoutClaim($invoice);
            throw new Illuminate\Http\Client\ConnectionException('Provider read interrupted');
        }
        if ($verb === 'get') return str_starts_with($path, '/payment_methods/') ? nativeCard(basename($path)) : $intent;
        $keys[] = idempotencyKey($request);
        return (object) array_replace((array) $intent, ['status' => str_ends_with($path, '/confirm') ? 'requires_action' : 'requires_payment_method']);
    };
    try { invoke($gateway, 'confirmAttempt', $invoice, $intent->id, $params, 'reserved', 2000, 'usd'); }
    catch (Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) {}
    check($claim === null && checkoutClaim($invoice) === null && !$keys, 'An interrupted read claims nothing and sends no payment');
    $result = invoke($gateway, 'confirmAttempt', $invoice, $intent->id, $params, 'reserved', 2000, 'usd')->intent;
    check($result->status === 'requires_action' && $keys === ['reserved_c'] && checkoutClaim($invoice)['key'] === 'reserved_c',
        'The owner then claims the one send under the command key');
    DB::table('ae_stripe_attempts')->where('invoice_id', $invoice->id)->delete(); $agreement->forceDelete();
})();
if (getenv('PAY_OUTBOX_CASE')) return;
$GLOBALS['stripeCalls'] = [];

// The mutex must belong to the row's owner; gateway and unrelated customers do not qualify.
$guardInvoice = nativeInvoice(9991);
foreach (['gateway', 'user:8', 'user:7'] as $scope) {
    Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks::transaction($scope, function () use ($scope, $guardInvoice) {
        $read = fn () => DB::table('ae_stripe_payment_reviews')->where('intent_id', 'fixture')->where('invoice_id', $guardInvoice->id)->first();
        $write = fn () => DB::table('ae_stripe_receipts')->where('invoice_id', -1)->update(['user_id' => 7]);
        if ($scope !== 'user:7') {
            rejects($read, 'Review guard needs the owner lock');
            rejects($write, 'Return write needs owner lock');
        } else { $read(); $write(); check(true, 'The matching owner scope permits review reads and return writes'); }
    });
}
require __DIR__ . '/checkout-locks-gaps.php';
require __DIR__ . '/checkout-locks-gap-writes.php';
require __DIR__ . '/checkout-locks-deadlocks.php';
// Expired customer claims: remote success is recovered, failed creation can be retried, and stale readers cannot bind.
if (getenv('AE_STRIPE_BLOCKER_CASE') !== 'staff') (function () use ($gateway, $customer) {
    $failures = [];
    foreach (['lost', 'failed', 'incomplete', 'ambiguous', 'replaced'] as $case) {
        try {
            $owner = $customer(100 + array_search($case, ['lost', 'failed', 'incomplete', 'ambiguous', 'replaced']), null);
            $claim = ['key' => 'customer_expired_' . $case, 'previous' => null, 'created' => time() - 25 * 3600,
                'payload' => ['email' => $owner->email, 'name' => $owner->name, 'metadata' => ['user_id' => $owner->id]]];
            $claim['payload']['metadata']['ae_stripe_customer_claim'] = $claim['key'];
            seedCustomerClaim($owner, $claim);
            $posts = $pages = 0;
            $GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($owner, $claim, $case, &$posts, &$pages) {
                check(DB::transactionLevel() === 0, 'Customer recovery HTTP holds no database locks');
                if ($verb === 'get' && $path === '/customers') {
                    ++$pages;
                    if ($pages === 1) return ['data' => [['id' => 'cus_unrelated', 'metadata' => ['user_id' => 999]]], 'has_more' => true];
                    check(($data['starting_after'] ?? null) === 'cus_unrelated', 'Customer recovery reads beyond an unrelated first page');
                    if ($case === 'incomplete') throw new RuntimeException('Customer list unavailable');
                    if ($case === 'replaced') DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->update(['key' => 'customer_new_owner']);
                    $matches = $case === 'failed' ? [] : [['id' => 'cus_recovered', 'metadata' => $claim['payload']['metadata']]];
                    if ($case === 'ambiguous') $matches[] = ['id' => 'cus_duplicate', 'metadata' => $claim['payload']['metadata']];
                    return ['data' => $matches, 'has_more' => false];
                }
                if ($verb === 'post' && $path === '/customers') {
                    ++$posts;
                    check($case === 'failed' && $data['metadata']['ae_stripe_customer_claim'] !== $claim['key'], 'Only fully listed absent claims get a new creation marker');
                    return ['id' => 'cus_replacement'];
                }
                throw new RuntimeException('Unexpected customer recovery HTTP');
            };
            try { $result = invoke($gateway, 'createOrGetStripeCustomer', $owner, false); $error = null; }
            catch (Throwable $e) { $error = $e; }
            if (in_array($case, ['incomplete', 'ambiguous', 'replaced'], true)) {
                check($error !== null && $pages === 2 && !$posts && !$owner->properties()->where('key', 'stripe_id')->exists()
                    && DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->exists(), 'Incomplete, ambiguous or superseded recovery cannot replace or bind a claim: ' . $case);
            } else {
                check($error === null && $pages === 2 && $posts === ($case === 'failed' ? 1 : 0)
                    && $owner->properties()->where('key', 'stripe_id')->value('value') === $result->id
                    && !DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->exists(), 'Expired customer claim recovers without blocking or duplicate creation: ' . $case);
            }
        } catch (Throwable $e) { $failures[] = $case . ': ' . $e->getMessage(); }
    }
    check(!$failures, implode('; ', $failures));
    // A profile Stripe refuses drops the claim, so the corrected profile is sent on the next try.
    $owner = $customer(120, null);
    $owner->properties()->createMany([['key' => 'country', 'value' => 'United States'], ['key' => 'phone', 'value' => 'refused']]);
    $sent = [];
    $GLOBALS['stripeHandler'] = function ($verb, $path, $data) use (&$sent) {
        $sent[] = [$data['address']['country'] ?? null, $data['phone'] ?? null];
        if (count($sent) === 1) throw new StripeFixtureError(400, ['error' => ['type' => 'invalid_request_error', 'param' => 'phone']]);
        return ['id' => 'cus_corrected'];
    };
    try { invoke($gateway, 'createOrGetStripeCustomer', $owner, true); $refusal = null; } catch (Throwable $e) { $refusal = $e; }
    $dropped = !DB::table('ae_stripe_customer_claims')->where('user_id', $owner->id)->exists();
    $owner->properties()->where('key', 'phone')->update(['value' => '+1 555 0100']);
    $result = invoke($gateway, 'createOrGetStripeCustomer', $owner, true);
    check($refusal instanceof App\Exceptions\DisplayException && $dropped && $sent === [['US', 'refused'], ['US', '+1 555 0100']] && $result->id === 'cus_corrected'
        && $owner->properties()->where('key', 'stripe_id')->value('value') === 'cus_corrected', 'A refused customer profile drops its claim, the corrected profile is sent next and a country name goes out as its code: ' . json_encode($sent));
})();

// Staff creation and delivery must both preserve invoice permissions, including an empty authorized audience.
if (getenv('AE_STRIPE_BLOCKER_CASE') !== 'customer') (function () use ($gateway) {
    $staff = User::findOrFail(7);
    $permissions = ['admin.invoices.viewAny', 'admin.invoices.view', 'admin.invoices.update'];
    $role = App\Models\Role::create(['name' => 'Privacy fixture', 'permissions' => $permissions]);
    foreach (App\Models\User::whereNotNull('role_id')->get() as $candidate) $candidate->update(['role_id' => null]);
    $staff->update(['role_id' => $role->id]);
    $notice = ['title' => 'Private staff review', 'body' => 'Private invoice', 'url' => '/admin/invoices'];
    $audit = invoke($gateway, 'withPaymentLock', Invoice::findOrFail(372), fn () => App\Models\Audit::create([
        'event' => 'ae_stripe_attempt_review', 'auditable_type' => Invoice::class,
        'auditable_id' => 372, 'old_values' => [], 'new_values' => ['attempt_key' => 'customer_privacy']]));
    $role->update(['permissions' => []]);
    DB::transaction(fn () => invoke($gateway, 'queuePaymentNotices', ['kind' => 'ae_stripe_attempt_review', 'source' => 'customer_privacy'],
        invoke($gateway, 'staffPaymentNotices', 'invoice', $notice)));
    $creationSafe = !DB::table('ae_stripe_outbox')->where('source', 'customer_privacy')->exists()
        && App\Models\Audit::find($audit->id);
    $role->update(['permissions' => $permissions]);
    $queued = invoke($gateway, 'staffPaymentNotices', 'invoice', $notice);
    check(count($queued) === 1, 'An authorized recipient can be queued');
    DB::transaction(fn () => invoke($gateway, 'storePaymentNotices', ['kind' => 'ae_stripe_attempt_review', 'source' => 'revoked_privacy'], $queued));
    $role->update(['permissions' => []]);
    $row = DB::table('ae_stripe_outbox')->where('source', 'revoked_privacy')->first();
    invoke($gateway, 'deliverPaymentNotices', $row->id);
    $deliverySafe = DB::table('ae_stripe_outbox')->where('id', $row->id)->value('state') === 'skipped'
        && !App\Models\Notification::where('title', $notice['title'])->exists();
    check($creationSafe && $deliverySafe, 'Private staff notice creation authorized: ' . (int) $creationSafe . '; delivery after revocation authorized: ' . (int) $deliverySafe);
})();
