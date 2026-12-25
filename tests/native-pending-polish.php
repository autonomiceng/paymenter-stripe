<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// The native editor, observer and Livewire hydration need the existing in-memory application fixture.
use App\Models\{Role, Service, User};
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\PendingRow;

$setDefault();
$service = $createWaiting();
$assert($pending($service), 'Fixture has pending setup.');
if (str_starts_with($case, 'polish-staff')) {
    $service->update(['expires_at' => now()->addWeek()]);
    $role = Role::create(['name' => 'Staff', 'permissions' => ['*']]);
    $user->update(['role_id' => $role->id]); $user->unsetRelation('role');
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    $page = Livewire::test(App\Admin\Resources\ServiceResource\Pages\EditService::class, ['record' => $service->id]);
    $field = $page->instance()->form->getComponentByStatePath('billing_agreement_id');
    $actions = $field->getHintActions();
    if ($case !== 'polish-staff-select') $assert((bool) array_filter($actions, fn ($a) => $a->getName() === 'aeStripeAutoPayOff'), 'Staff editor offers explicit pending Auto Pay opt-out beside None.');
    $page->set('data.quantity', 2)->call('save');
    $assert($service->fresh()->quantity === 2, 'Unrelated staff save succeeds: ' . json_encode($page->instance()->getErrorBag()->toArray()));
    $assert($pending($service), 'Unrelated staff edits preserve pending setup.');
    if ($case === 'polish-staff-select') {
        $page->set('data.billing_agreement_id', $old->id)->call('save');
        $assert(!$pending($service), 'Explicit staff card selection cancels pending inheritance before retry.');
        invoke($gateway, 'retryAutoPayInheritance');
        $assert($service->fresh()->billing_agreement_id === $old->id, 'Worker preserves explicit staff selection.');
        echo "PASS: $checks pending polish checks ($case, $theme)\n"; return;
    }
    if ($case === 'polish-staff-delayed') {
        invoke($gateway, 'retryAutoPayInheritance');
        $assert($service->fresh()->billing_agreement_id === $old->id, 'The scheduler can finish before the delayed staff click.');
    }
    if ($case === 'polish-staff-subscription') {
        $fired = false;
        DB::listen(function ($query) use (&$fired, $service) {
            if ($fired || DB::transactionLevel() === 0 || !str_starts_with($query->sql, 'select * from "users"')) return;
            $fired = true; $service->refresh()->update(['subscription_id' => 'sub_existing']);
        });
        $status = null;
        try {
            $page->call('mountAction', 'aeStripeAutoPayOff', [], ['schemaComponent' => 'form.billing_agreement_id'])->call('callMountedAction');
            $state = (new ReflectionProperty($page, 'lastState'))->getValue($page); $status = $state->getResponse()->status();
        } catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { $status = $e->getStatusCode(); }
        $assert($fired && in_array($status, [404, 409], true) && $pending($service), 'A subscription assigned during staff opt-out is refused without claiming Auto Pay is off: ' . json_encode([$fired, $status]));
        echo "PASS: $checks pending polish checks ($case, $theme)\n"; return;
    }
    $page->call('mountAction', 'aeStripeAutoPayOff', [], ['schemaComponent' => 'form.billing_agreement_id'])->call('callMountedAction');
    $assert(!$pending($service) && $service->fresh()->billing_agreement_id === null, 'Staff None action cancels pending setup immediately.');
    invoke($gateway, 'retryAutoPayInheritance'); invoke($gateway, 'retryAutoPayInheritance');
    $assert($service->fresh()->billing_agreement_id === null, 'Repeated passes cannot restore staff opt-out.');
    $service->update(['expires_at' => now()->addDay()]);
    $assert($service->fresh()->billing_agreement_id === null, 'Updating a service after staff opt-out leaves it unlinked.');
    Illuminate\Support\Facades\Artisan::call('app:cron-job');
    $assert($service->invoices()->count() === 1, 'Native renewal still issues an invoice after staff opt-out.');
    Illuminate\Support\Facades\Http::assertNothingSent();
} elseif ($case === 'polish-owner') {
    $otherUser = User::create(['email' => 'other@example.com', 'password' => 'synthetic']);
    $service->update(['user_id' => $otherUser->id]);
    $assert(!$pending($service), 'Actual ownership transition cancels old pending setup immediately.');
    $service->update(['user_id' => $user->id]); invoke($gateway, 'retryAutoPayInheritance');
    $assert($service->fresh()->billing_agreement_id === null, 'Ownership round trip cannot restore old pending consent.');
    $whilePaused(fn () => invoke($gateway, 'applyNewServiceAutoPay', $service->fresh()));
    $service->update(['quantity' => 2]);
    $assert($pending($service), 'A fresh pending request after transfer survives unchanged-owner edits.');
    invoke($gateway, 'retryAutoPayInheritance');
    $assert($service->fresh()->billing_agreement_id === $old->id, 'Fresh authorized work after transfer can complete.');
} elseif ($case === 'polish-owner-callback') {
    // The old owner's after-commit callback runs after the service moved: it must leave the new owner's request alone.
    $otherUser = User::create(['email' => 'other@example.com', 'password' => 'synthetic']);
    $newRow = new PendingRow($service->id, $otherUser->id, 0);
    invoke($gateway, 'clearPendingAutoPay', $service);
    DB::transaction(function () use ($service, $otherUser, $gateway, $newRow) {
        DB::afterCommit(function () use ($service, $otherUser, $newRow, $gateway) {
            $service->update(['user_id' => $otherUser->id]);
            invoke($gateway, 'setPendingAutoPay', $newRow);
        });
        invoke($gateway, 'applyNewServiceAutoPay', $service->fresh());
    });
    $assert(invoke($gateway, 'pendingAutoPay', $service) == $newRow && $service->fresh()->billing_agreement_id === null, 'Old after-commit callback cannot bind or delete the new owner pending request.');
} elseif ($case === 'polish-paused-disabled-off') {
    // Card payments paused: the request waits, and turning Auto Pay off still cancels it before the resume.
    $beforePause = invoke($gateway, 'pendingAutoPay', $service);
    $native->update(['enabled' => false]);
    invoke($gateway, 'retryAutoPayInheritance'); invoke($gateway, 'retryAutoPayInheritance');
    $assert(invoke($gateway, 'pendingAutoPay', $service) == $beforePause, 'A pause preserves the original request.');
    $gateway->saveAutoPayDefault(Illuminate\Http\Request::create('/', 'POST', ['enabled' => false]));
    invoke($gateway, 'retryAutoPayInheritance');
    $assert(!$pending($service), 'Revocation is cancelled even during operational pause.');
    $native->update(['enabled' => true]);
    invoke($gateway, 'retryAutoPayInheritance');
    $assert(!$pending($service) && $service->fresh()->billing_agreement_id === null, 'Resume does not restore the revoked setup.');
} elseif (str_starts_with($case, 'polish-select-')) {
    $selected = App\Models\BillingAgreement::create(['user_id' => $user->id, 'gateway_id' => $native->id, 'name' => 'Selected card', 'type' => 'visa', 'expiry' => '2030-06-30', 'external_reference' => 'pm_selected']);
    if ($case === 'polish-select-service') {
        Livewire::test(App\Livewire\Services\Show::class, ['service' => $service->fresh()])->set('selectedMethod', $selected->ulid)->call('updateBillingAgreement');
    } elseif ($case === 'polish-select-account') {
        $gateway->saveAutoPayDefault(Illuminate\Http\Request::create('/', 'POST', ['enabled' => true, 'agreement_id' => $selected->id, 'consent' => true, 'version' => $gateway::AUTO_PAY_CONSENT]));
    } else {
        // The invoice page binds the recurring service, then core pays: a web request, so this case boots alone.
        $invoice->items()->first()->update(['reference_type' => Service::class, 'reference_id' => $service->id]);
        $payments = 0;
        Illuminate\Support\Facades\Http::swap(new Illuminate\Http\Client\Factory); Illuminate\Support\Facades\Http::preventStrayRequests();
        Illuminate\Support\Facades\Http::fake(function ($request) use (&$payments) {
            if (str_ends_with($request->url(), '/payment_intents')) { ++$payments; return Illuminate\Support\Facades\Http::response(['error' => ['message' => 'Synthetic continuation']], 503); }
            throw new RuntimeException('Unexpected native invoice request');
        });
        Livewire::test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()])->set('selectedMethod', $selected->ulid)->set('setAsDefault', true)->call('processPayment');
        $assert($payments === 1, 'Invoice payment continues exactly once after choosing a recurring card.');
    }
    $assert(!$pending($service) && $service->fresh()->billing_agreement_id === $selected->id, 'Explicit selection cancels pending setup synchronously.');
    invoke($gateway, 'retryAutoPayInheritance'); invoke($gateway, 'retryAutoPayInheritance');
    $assert($service->fresh()->billing_agreement_id === $selected->id, 'Repeated workers preserve the explicit replacement.');
} elseif ($case === 'polish-inflight-off') {
    $fired = false;
    DB::listen(function ($query) use (&$fired, $gateway) {
        if ($fired || !str_starts_with($query->sql, 'select * from "users"')) return;
        $fired = true;
        $gateway->saveAutoPayDefault(Illuminate\Http\Request::create('/', 'POST', ['enabled' => false]));
    });
    invoke($gateway, 'retryAutoPayInheritance');
    $assert($fired && !$pending($service) && $service->fresh()->billing_agreement_id === null, 'An in-flight worker cannot restore an explicit opt-out.');
    // Auto Pay on again, then a newer consent for the same card: the request from before it binds nothing.
    $setDefault(); $waiting = $createWaiting();
    $assert($pending($waiting), 'Fixture has pending setup.');
    seedAutoPay($user, $old->id, columns: ['consent_generation' => 1]);
    invoke($gateway, 'retryAutoPayInheritance');
    $assert(!$pending($waiting) && !$waiting->fresh()->billing_agreement_id, 'New consent for the same card cannot revive an older request.');
} else throw new RuntimeException('Unknown polish case');
echo "PASS: $checks pending polish checks ($case, $theme)\n";
