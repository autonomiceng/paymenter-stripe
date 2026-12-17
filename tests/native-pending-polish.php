<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// The native editor, observer and Livewire hydration need the existing in-memory application fixture.
use App\Models\{Role, Service, User};
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\PendingRow;
use Paymenter\Extensions\Gateways\AeStripe\StripeRequest;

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
} elseif ($case === 'polish-generation') {
    seedAutoPay($user, $old->id, columns: ['consent_generation' => 1]);
    invoke($gateway, 'retryAutoPayInheritance');
    $assert(!$pending($service) && !$service->fresh()->billing_agreement_id, 'New consent for the same card cannot revive an older request.');
} elseif (str_starts_with($case, 'polish-paused-')) {
    $beforePause = invoke($gateway, 'pendingAutoPay', $service);
    $bundled = null;
    if (str_contains($case, 'disabled')) $native->update(['enabled' => false]);
    else $bundled = App\Models\Gateway::create(['name' => 'Stripe', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => true]);
    invoke($gateway, 'retryAutoPayInheritance'); invoke($gateway, 'retryAutoPayInheritance');
    $assert(invoke($gateway, 'pendingAutoPay', $service) == $beforePause, 'A pause preserves the original request.');
    $invalidate = preg_match('/-(off|removed|subscription|owner)$/', $case, $match) ? $match[1] : null;
    if ($invalidate === 'off') $gateway->saveAutoPayDefault(Illuminate\Http\Request::create('/', 'POST', ['enabled' => false]));
    elseif ($invalidate === 'removed') $old->delete();
    elseif ($invalidate === 'subscription') $service->update(['subscription_id' => 'sub_existing']);
    elseif ($invalidate === 'owner') { $otherUser = User::create(['email' => 'other@example.com', 'password' => 'synthetic']); $service->update(['user_id' => $otherUser->id]); }
    if ($invalidate) {
        invoke($gateway, 'retryAutoPayInheritance');
        $assert(!$pending($service), 'Revocation and invalid eligibility are cancelled even during operational pause.');
    }
    if ($bundled) $bundled->delete(); else $native->update(['enabled' => true]);
    invoke($gateway, 'retryAutoPayInheritance');
    $assert(!$pending($service) && $service->fresh()->billing_agreement_id === ($invalidate ? null : $old->id), 'Resume revalidates and completes pending setup.');
} elseif ($case === 'polish-storage') {
    $healthy = $createWaiting();
    $warnings = 0;
    Illuminate\Support\Facades\Log::listen(function ($event) use (&$warnings, $service) {
        if ($event->level !== 'warning' || ($event->context['service_id'] ?? null) !== $service->id) return;
        ++$warnings;
        throw new RuntimeException('Synthetic log outage');
    });
    DB::statement("CREATE TRIGGER fail_link BEFORE UPDATE OF billing_agreement_id ON services WHEN OLD.id = {$service->id} BEGIN SELECT RAISE(ABORT, 'fixture'); END");
    invoke($gateway, 'retryAutoPayInheritance');
    $assert($warnings === 1 && $pending($service) && !$service->fresh()->billing_agreement_id, 'A failed link warns and rolls back pending cancellation.');
    $assert($healthy->fresh()->billing_agreement_id === $old->id, 'A warning failure does not block the next service.');
    DB::statement('DROP TRIGGER fail_link');
    invoke($gateway, 'retryAutoPayInheritance');
    $assert(!$pending($service) && $service->fresh()->billing_agreement_id === $old->id, 'The next pass completes the link.');
} elseif (str_starts_with($case, 'polish-select-')) {
    $selected = App\Models\BillingAgreement::create(['user_id' => $user->id, 'gateway_id' => $native->id, 'name' => 'Selected card', 'type' => 'visa', 'expiry' => '2030-06-30', 'external_reference' => 'pm_selected']);
    if ($case === 'polish-select-service') {
        Livewire::test(App\Livewire\Services\Show::class, ['service' => $service->fresh()])->set('selectedMethod', $selected->ulid)->call('updateBillingAgreement');
    } elseif ($case === 'polish-select-account') {
        $gateway->saveAutoPayDefault(Illuminate\Http\Request::create('/', 'POST', ['enabled' => true, 'agreement_id' => $selected->id, 'consent' => true, 'version' => $gateway::AUTO_PAY_CONSENT]));
    } else {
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
} elseif (str_starts_with($case, 'polish-inflight-')) {
    $fired = false;
    DB::listen(function ($query) use (&$fired, $case, $gateway, $service) {
        if ($fired || !str_starts_with($query->sql, 'select * from "users"')) return;
        $fired = true;
        if ($case === 'polish-inflight-off') $gateway->saveAutoPayDefault(Illuminate\Http\Request::create('/', 'POST', ['enabled' => false]));
        else Livewire::test(App\Livewire\Services\Show::class, ['service' => $service->fresh()])->call('clearBillingAgreement');
    });
    invoke($gateway, 'retryAutoPayInheritance');
    $assert($fired && !$pending($service) && $service->fresh()->billing_agreement_id === null, 'An in-flight worker cannot restore an explicit opt-out.');
} elseif (str_starts_with($case, 'polish-poll')) {
    $invoice->items()->first()->update(['reference_type' => Service::class, 'reference_id' => $service->id]);
    if ($case === 'polish-poll-many') {
        $second = $createWaiting();
        $invoice->items()->create(['quantity' => 1, 'price' => 20, 'description' => 'Second service', 'reference_type' => Service::class, 'reference_id' => $second->id]);
        $assert($pending($second), 'Both invoice services have pending setup.');
    }
    foreach ([App\Livewire\Services\Show::class => ['service' => $service->fresh()], App\Livewire\Invoices\Show::class => ['invoice' => $invoice->fresh()]] as $class => $parameters) {
        if ($case === 'polish-poll-many') {
            foreach ([$service, $second] as $fixture) {
                $fixture->refresh()->update(['billing_agreement_id' => null]);
                $whilePaused(fn () => invoke($gateway, 'applyNewServiceAutoPay', $fixture->fresh()));
                $assert($pending($fixture), 'Each page scenario starts with both independent pending services.');
            }
        }
        $page = Livewire::test($class, $parameters);
        $assert(count($delivered($page)) === 1, 'First page load explains pending setup.');
        if ($case === 'polish-poll-many' && $class === App\Livewire\Invoices\Show::class) {
            $second->refresh()->update(['billing_agreement_id' => $old->id]);
            $page->call('$refresh');
            $assert(count($delivered($page)) === 1, 'Changing only the second service updates the invoice warning.');
        }
        $page->call('$refresh');
        $assert(!$delivered($page), 'Identical polling does not repeat pending setup warning.');
        $native->update(['enabled' => false]); $page->call('$refresh');
        $assert(count($delivered($page)) === 1, 'Changed paused state is explained once.');
        $page->call('$refresh'); $assert(!$delivered($page), 'Paused state does not repeat.');
        $native->update(['enabled' => true]);
        $newPage = Livewire::test($class, $parameters);
        $assert(count($delivered($newPage)) === 1, 'A new page explains pending work independently.');
        invoke($gateway, 'retryAutoPayInheritance'); $page->call('$refresh');
        $assert(!$delivered($page), 'Completed setup has no pending warning.');
        $service->refresh()->update(['billing_agreement_id' => null]);
        $whilePaused(fn () => invoke($gateway, 'applyNewServiceAutoPay', $service->fresh()));
        $assert($pending($service), 'Fixture has new pending work after completion.');
        $page->call('$refresh');
        $assert(count($delivered($page)) === 1, 'Later pending work on the same page explains its new state.');
        $page->call('notify', 'Payment not completed.', 'error');
        $assert(count($delivered($page)) === 1 && ($delivered($page)[0]['params'][0]['type'] ?? null) === 'error', 'Actual payment feedback is preserved without another pending warning.');
    }
} elseif (str_starts_with($case, 'polish-deferred') || in_array($case, ['polish-token', 'polish-prune', 'polish-refused', 'polish-token-collision'], true)) {
    invoke($gateway, 'clearPendingAutoPay', $service);
    $gateway = new Paymenter\Extensions\Gateways\AeStripe\AeStripe(['stripe_secret_key' => 'rk_test_fixture', 'stripe_webhook_secret' => 'whsec_fixture']);
    if (str_contains($case, 'first')) $old->forceDelete();
    $intent = json_decode(json_encode(['id' => 'pi_noticepolish', 'status' => 'succeeded', 'customer' => 'cus_fixture', 'payment_method' => 'pm_new',
        'currency' => 'usd', 'amount' => 2000, 'amount_received' => 2000,
        'payment_method_options' => ['card' => ['setup_future_usage' => 'off_session']],
        'metadata' => ['invoice_id' => $invoice->id, 'ae_stripe_gateway' => '1', 'ae_stripe_consent' => '1', 'ae_stripe_consent_version' => 'off_session_v3', 'ae_stripe_consent_at' => '1794071700']]));
    $save = fn ($object, $token) => invoke($gateway, 'saveConsentedMethod', $object, $token);
    $token = str_repeat('b', 32);
    if (str_starts_with($case, 'polish-deferred')) {
        $factory = Illuminate\Support\Facades\Http::getFacadeRoot();
        Illuminate\Support\Facades\Http::swap(new Illuminate\Http\Client\Factory);
        Illuminate\Support\Facades\Http::preventStrayRequests();
        Illuminate\Support\Facades\Http::fake(fn () => Illuminate\Support\Facades\Http::response(['error' => ['code' => 'api_error']], 503));
        $result = $save($intent, $token);
        Illuminate\Support\Facades\Http::swap($factory);
        $assert($result === $token, 'Transient save preserves the original tab destination for deferred confirmation.');
        $beforeLoad = str_contains($case, 'before');
        $page = $beforeLoad ? null : Livewire::withQueryParams(['saved_notice' => $token])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
        if ($page) $assert(!$delivered($page), 'No success notice appears while saving is still pending.');
        request()->query->remove('saved_notice');
        $otherTab = Livewire::withQueryParams([])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
        if (str_contains($case, 'recovery')) {
            Illuminate\Support\Facades\Http::swap(new Illuminate\Http\Client\Factory);
            Illuminate\Support\Facades\Http::preventStrayRequests();
            Illuminate\Support\Facades\Http::fake(function ($request) use ($intent, &$methods, $assert) {
                $assert(DB::transactionLevel() === 0, 'Notice recovery HTTP stays outside transactions.');
                if (str_ends_with($request->url(), '/payment_intents/' . $intent->id)) return Illuminate\Support\Facades\Http::response((array) $intent);
                foreach ($methods as $id => &$remote) if (str_ends_with($request->url(), '/payment_methods/' . $id)) return Illuminate\Support\Facades\Http::response($remote);
                foreach ($methods as $id => $copy) if (str_ends_with($request->url(), '/payment_methods/' . $id . '/detach')) return Illuminate\Support\Facades\Http::response(['customer' => null] + $copy);
                throw new RuntimeException('Unexpected notice recovery request');
            });
            invoke($gateway, 'retrySavedMethodNotices');
        } else {
            $body = json_encode(['api_version' => StripeRequest::API_VERSION, 'type' => 'payment_intent.succeeded', 'data' => ['object' => $intent]]);
            $at = time();
            $signature = 't=' . $at . ',v1=' . hash_hmac('sha256', $at . '.' . $body, 'whsec_fixture');
            $request = Illuminate\Http\Request::create('/', 'POST', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $signature], $body);
            $assert($gateway->webhook($request)->getStatusCode() === 200, 'Deferred webhook saves and settles successfully.');
            $assert($gateway->webhook($request)->getStatusCode() === 200, 'Duplicate webhook remains idempotent.');
            $assert(App\Models\InvoiceTransaction::where('transaction_id', $intent->id)->where('status', 'succeeded')->count() === 1, 'Notice recovery never duplicates payment settlement.');
        }
        request()->query->remove('saved_notice');
        $otherTab->call('$refresh'); $assert(!$delivered($otherTab), 'Deferred success is not consumed by another tab.');
        if ($page) $page->call('$refresh');
        else $page = Livewire::withQueryParams(['saved_notice' => $token])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
        $assert(count($delivered($page)) === 1, 'Original invoice receives deferred success before load or on its next poll.');
        $expected = str_contains($case, 'first') ? 'Payment method added.' : 'already saved';
        $assert(str_contains($delivered($page)[0]['params'][0]['message'] ?? '', $expected), 'Deferred first and duplicate saves keep the correct confirmation.');
        $page->call('$refresh'); $assert(!$delivered($page), 'Deferred confirmation is delivered once.');
    } elseif ($case === 'polish-token') {
        $first = $save($intent, $token);
        $assert($save($intent, $token) === $first, 'Same intent and token replay is stable.');
        $assert($save($intent, str_repeat('e', 32)) === $first, 'Parallel submissions for the same intent share one claimable destination.');
        $page = Livewire::withQueryParams(['saved_notice' => $first])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
        $assert(count($delivered($page)) === 1, 'Original intent delivers once.');
        $assert($save($intent, $token) === $first, 'Consumed intent replay preserves its token.');
        $page->call('$refresh'); $assert(!$delivered($page), 'Consumed intent replay cannot restore success.');
        $secondIntent = clone $intent; $secondIntent->id = 'pi_replacement';
        $second = $save($secondIntent, $token);
        $assert(is_string($second) && $second !== $first, 'Replacement intent receives its own notice identity on the same invoice.');
        $assert($save($secondIntent, $token) === $second, 'Replacement intent allocation is stable across concurrent retries.');
        $thirdIntent = unserialize(serialize($intent)); $thirdIntent->id = 'pi_other_invoice'; $thirdIntent->metadata->invoice_id = $other->id;
        $third = $save($thirdIntent, $token);
        $assert(is_string($third) && $third !== $first && $third !== $second, 'Other invoice cannot turn a notice token collision into a settled-payment error.');
    } elseif ($case === 'polish-token-collision') {
        foreach ([false, true] as $consumed) {
            $takenToken = str_repeat($consumed ? 'd' : 'c', 32);
            $key = DB::table('ae_stripe_card_notices')->insertGetId(['user_id' => $user->id, 'token' => $takenToken, 'invoice_id' => $invoice->id, 'intent_id' => 'pi_earlier',
                'state' => $consumed ? 'shown' : 'ready', 'message' => 'Payment method added.', 'created_at' => now()->timestamp]);
            $earlier = DB::table('ae_stripe_card_notices')->find($key);
            $intent->id .= $consumed ? 'consumed' : 'ready';
            $result = $save($intent, $takenToken);
            $assert(is_string($result) && $result !== $takenToken, 'Another intent\'s notice on the same token cannot suppress a new payment confirmation.');
            $assert(DB::table('ae_stripe_card_notices')->find($key) == $earlier, 'Earlier notices keep their original delivery state.');
        }
        $expired = clone $intent; $expired->id = 'pi_expirednotice'; $expired->created = now()->subDays(31)->timestamp;
        $assert($save($expired, str_repeat('f', 32)) === null, 'Expired payment confirmation is not recreated after notice retention.');
    } elseif ($case === 'polish-refused') {
        $prior = $save($intent, $token);
        $snapshot = DB::table('ae_stripe_card_notices')->get()->all();
        foreach (['no-consent', 'customer', 'owner', 'method', 'usage'] as $refusal) {
            $bad = unserialize(serialize($intent)); $bad->id .= $refusal;
            if ($refusal === 'no-consent') $bad->metadata->ae_stripe_consent = '0';
            elseif ($refusal === 'customer') $bad->customer = 'cus_other';
            elseif ($refusal === 'owner') { $otherUser = User::create(['email' => 'other@example.com', 'password' => 'synthetic']); auth()->login($otherUser); }
            elseif ($refusal === 'method') $methods['pm_new']['customer'] = 'cus_other';
            else $bad->payment_method_options->card->setup_future_usage = 'none';
            $assert($save($bad, str_repeat('c', 32)) === null, 'Refused saving has no success token: ' . $refusal);
            $assert(DB::table('ae_stripe_card_notices')->get()->all() == $snapshot, 'Refusal preserves other notices and creates no success notice: ' . $refusal);
            auth()->login($user); $methods['pm_new']['customer'] = 'cus_fixture';
        }
    } else {
        $token = $save($intent, $token);
        $page = Livewire::withQueryParams(['saved_notice' => $token])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
        $assert(count($delivered($page)) === 1, 'Fixture has consumed a real notice.');
        Illuminate\Support\Carbon::setTestNow(now()->addDays(31));
        invoke($gateway, 'retryAutoPayInheritance');
        $assert(!DB::table('ae_stripe_card_notices')->where('token', $token)->exists(), 'Used notice is pruned after retention.');
        $save($intent, $token);
        $page = Livewire::withQueryParams(['saved_notice' => $token])->test(App\Livewire\Invoices\Show::class, ['invoice' => $invoice->fresh()]);
        $assert(!$delivered($page), 'Receipt preserves once-only delivery after notice pruning.');
    }
} else throw new RuntimeException('Unknown polish case');
echo "PASS: $checks pending polish checks ($case, $theme)\n";
