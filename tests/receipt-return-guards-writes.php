<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt return guards at the native write boundary: real staff actions and native payment events.
// Loaded by tests/receipt-return-guards.php.
use App\Helpers\ExtensionHelper;
use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Payer, PaymentRequest, RenewalState, Rules};

// Exercise the native write boundary, with real staff actions and native payment events.
if (!$guardCase || str_starts_with($guardCase ?? '', 'gate-')) {
    $permissions = $staffRole->permissions;
    $staffRole->update(['permissions' => [...$permissions,
        'admin.invoice_transactions.viewAny', 'admin.invoice_transactions.view', 'admin.invoice_transactions.create',
        'admin.adjustment_notes.viewAny', 'admin.adjustment_notes.view', 'admin.adjustment_notes.create', 'admin.adjustment_notes.update']]);
    $panel = Filament\Facades\Filament::getCurrentPanel();
    Filament\Facades\Filament::setCurrentPanel('admin');
    foreach (['manual', 'gateway', 'credit', 'note', 'edit', 'api', 'ae'] as $path) {
        if ($guardCase && $guardCase !== 'gate-all' && $guardCase !== 'gate-' . $path) continue;
        [$i, $s] = $withPayment(6000, 100);
        $s->status = 'pending';
        $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 2000);
        $before = $activations;
        $staffPage = fn ($class) => Livewire\Livewire::test($class,
            ['ownerRecord' => $i, 'pageClass' => App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class]);
        $foreign = Gateway::firstOrCreate(['extension' => 'OtherFixture'], ['name' => 'Other', 'type' => 'gateway', 'enabled' => true]);
        $pay = function ($amount) use ($path, $i, $s, $deliver, $staffPage, $foreign, $owner, $staff) {
            if ($path === 'note' || $path === 'manual') {
                auth()->login($staff->fresh());
                if ($path === 'note') {
                    $notesPage = $staffPage(App\Admin\Resources\InvoiceResource\RelationManagers\AdjustmentNotesRelationManager::class);
                    $note = $i->adjustmentNotes()->first();
                    $notesPage->callTableAction($note ? 'edit' : 'create', $note,
                        ['type' => 'credit', 'amount' => (float) ($note?->amount ?? 0) - $amount, 'status' => 'active']);
                } else {
                    $staffPage(App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager::class)
                        ->callTableAction('create', null, ['amount' => $amount, 'fee' => 0]);
                }
            } elseif ($path === 'ae') {
                auth()->login($owner);
                $s->intent->id = 'pi_more_' . $amount;
                $s->intent->amount = $s->intent->amount_received = $amount * 100;
                $deliver($s);
            } else {
                ExtensionHelper::addPayment($i, $path === 'gateway' ? $foreign->extension : null, $amount, null, null, isCreditTransaction: $path === 'credit');
            }
        };
        $edit = function (bool $held) use ($path, $i, $staff, $saveInvoice) {
            if ($path === 'edit') {
                auth()->login($staff->fresh());
                $saveInvoice(Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]),
                    ['data.status' => 'paid']);
            } else {
                $request = App\Http\Requests\Api\Admin\Invoices\UpdateInvoiceRequest::create('/api/v1/admin/invoices/' . $i->id, 'PATCH', ['status' => 'paid']);
                $request->setContainer(app())->setRedirector(app('redirect'));
                $request->attributes->set('api_key_permissions', ['admin.invoices.update']);
                $request->validateResolved();
                $route = app('router')->getRoutes()->getByName('api.v1.admin.invoices.update');
                $update = fn () => $route->getController()->update($request, $i->fresh());
                if ($held) rejects($update, 'HTTP 409');
                else check($update()->response()->getStatusCode() === 200, 'Funded staff API update succeeds');
            }
        };
        if (in_array($path, ['edit', 'api'])) {
            // Fill native debt without events; only the explicit status write may settle this invoice.
            InvoiceTransaction::withoutEvents(fn () => ExtensionHelper::addPayment($i, null, 40));
            $mailbox = app(Filament\Notifications\NotificationMailbox::class);
            $mailbox->flush();
            $mailbox->pull();
            $edit(true);
        } else $pay(40);
        check($i->fresh()->status === 'pending' && $activations === $before && $i->fresh()->remaining === 0.0,
            'Held native settlement preserves payment or note without marking Paid: ' . $path);
        if ($path === 'edit') {
            $mailbox->flush();
            check((bool) array_filter($mailbox->pull(), fn ($notice) => filled($notice['body'] ?? null) && $notice['status'] === 'danger'),
                'Refused Paid edit tells staff how to resolve the hold');
        }
        // When the real return completes, the same path can settle using enough actual money.
        current($s->refunds)->status = 'succeeded';
        // Keep the provider fixture on the original receipt for the return poll.
        if ($path === 'ae') { $s->intent->id = 'pi_return'; $s->intent->amount = $s->intent->amount_received = 6000; }
        invoke($gateway, 'retryReceiptReturns');
        check($i->fresh()->remaining === 20.0 && $i->fresh()->status === 'pending', 'Return leaves the held invoice with its actual debt: ' . $path);
        $writes = 0;
        beforeWrite('invoices', function ($values) use (&$writes, $path) {
            if (($values['status'] ?? null) !== 'paid') return;
            check(holdsLock('invoices') && holdsLock('invoice_items') && holdsLock('adjustment_notes')
                && holdsLock('invoice_transactions') && holdsLock('ae_stripe_receipt_entries'), 'Paid SQL retains the current money locks: ' . $path);
            ++$writes;
        });
        if (in_array($path, ['edit', 'api'])) {
            InvoiceTransaction::withoutEvents(fn () => ExtensionHelper::addPayment($i, null, 20));
            $edit(false);
        } else $pay(20);
        beforeWrite('invoices', null);
        check($i->fresh()->status === 'paid' && $writes === 1 && $activations === $before + 1, 'Funded native settlement completes once: ' . $path);
        auth()->login($owner);
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-edit-memo'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        InvoiceTransaction::withoutEvents(fn () => ExtensionHelper::addPayment($i, null, 40));
        auth()->login($staff->fresh());
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
        $saveInvoice($page, ['data.status' => 'paid'], [false]);
        check($i->fresh()->status === 'paid', 'Funded form save commits Paid');
        $saveInvoice($page, ['data.status' => 'cancelled'], [false]);
        check($i->fresh()->status === 'cancelled', 'Same form can deliberately change its committed status again');
        auth()->login($owner);
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-current'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        InvoiceTransaction::withoutEvents(fn () => ExtensionHelper::addPayment($i, null, 40));
        auth()->login($staff->fresh());
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
        $before = $activations;
        $interleaved = false;
        // Another valid settlement commits after hydration, just before this save takes the row lock.
        beforeLock('invoices', function () use ($i, &$interleaved) {
            DB::table('invoices')->where('id', $i->id)->update(['status' => 'paid']);
            $interleaved = true;
        });
        $saveInvoice($page, ['data.status' => 'paid']);
        check($interleaved && $i->fresh()->status === 'paid' && $activations === $before,
            'Native Edit takes the locked status preimage and does not process the same Paid transition twice');
        auth()->login($owner);
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-credit-action'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        $s->status = 'pending'; $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 3000);
        ExtensionHelper::addPayment($i, null, 60);
        $credit = App\Models\Credit::create(['user_id' => $owner->id, 'currency_code' => 'USD', 'amount' => 5]);
        $page = new App\Livewire\Invoices\Show;
        $page->invoice = $i->fresh(); $page->selectedMethod = 'credit';
        try { $page->processPayment(); } catch (App\Exceptions\DisplayException) {}
        check((float) $credit->fresh()->amount === 5.0 && $i->fresh()->status === 'pending'
            && $i->transactions()->count() === 2, 'A held payment cannot increase spendable account credit');
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-stale'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        auth()->login($staff->fresh());
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
        $before = $activations; $due = (string) $i->fresh()->due_at;
        ExtensionHelper::addPayment($i, null, 40);
        $saveInvoice($page, ['data.due_at' => now()->addDays(9)->toDateString()]);
        check($i->fresh()->status === 'paid' && $activations === $before + 1, 'An unrelated stale Edit cannot undo Paid');
        check((string) $i->fresh()->due_at === $due, 'The refused stale Edit leaves the due date as it was');
        auth()->login($owner);
    }
    foreach (['duplicate', 'return-key', 'normal'] as $case) {
        if ($guardCase && !in_array($guardCase, ['gate-all', 'gate-' . ($case === 'normal' ? 'return-key' : $case)], true)) continue;
        [$i, $s] = $withPayment(6000, 100);
        $s->status = 'pending'; $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 2000);
        $before = $activations;
        $key = match ($case) { 'duplicate' => $s->intent->id, 'return-key' => $status($i, 'share')['key'], default => 'ordinary' };
        $i->transactions()->create(['amount' => 60, 'transaction_id' => $key, 'status' => 'succeeded']);
        check($i->fresh()->status === ($case === 'normal' ? 'paid' : 'pending')
            && $activations === $before + ($case === 'normal' ? 1 : 0), 'Only consistent receipt evidence can settle the invoice: ' . $case);
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-checkout'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        $refund = (object) ['id' => 're_open', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 2000, 'status' => 'pending', 'created' => 1793400000];
        $s->refunds['outside'] = $refund;
        $gateway->webhook(eventRequest($refund, type: 'refund.updated'));
        $reserve = fn (...$args) => invoke($gateway, 'reserveCommand', ...$args);
        $quote = new PaymentRequest(Payer::Form, acceptedAmount: 6000, acceptedCurrency: 'usd');
        rejects(fn () => $reserve($i, $quote), Rules::REVIEW);
        check(checkoutCommand($i) === null, 'No new payment command while an outside refund is pending');
        // A list and Pay refuse the same invoices, in the same words.
        $list = ['return open' => $i, 'dispute open' => nativeInvoice(829, 100)];
        $returned = $s->intent;
        $s->intent = (object) (['id' => 'pi_disputed', 'metadata' => (object) ['invoice_id' => '829', 'ae_stripe_gateway' => '1']] + (array) $returned);
        $deliver($s);
        $s->dispute = (object) ['id' => 'du_open', 'payment_intent' => 'pi_disputed', 'currency' => 'usd', 'amount' => 6000, 'status' => 'needs_response'];
        $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
        [$s->intent, $s->dispute] = [$returned, null];
        foreach (['unpaid' => null, 'next try planned' => null, 'bank check open' => ['state' => 'action', 'step' => 1, 'sent_at' => 1793400000, 'intent_id' => 'pi_open'],
            'staff check a payment' => ['state' => 'hold', 'intent_id' => 'pi_held'], 'staff check a payment without an id' => ['state' => 'hold']] as $name => $attempt) {
            $list[$name] = nativeInvoice(830 + count($list), 60);
            if ($attempt) seedCheckoutCommand($list[$name], $attempt + ['amount_minor' => 6000]);
        }
        seedRenewalSchedule($list['next try planned'], ['state' => RenewalState::Waiting, 'due_at' => time() + 86400]);
        $stripe = $GLOBALS['stripeHandler'];
        $intent = fn (string $name, string $id) => ['id' => $id, 'status' => 'requires_action', 'amount' => 6000, 'amount_received' => 0, 'currency' => 'usd',
            'customer' => 'cus_owner', 'client_secret' => $id . '_secret', 'metadata' => ['invoice_id' => (string) $list[$name]->id, 'ae_stripe_gateway' => '1']];
        $GLOBALS['stripeHandler'] = fn ($verb, $path, ...$rest) => match ($path) {
            '/payment_intents/pi_open' => $intent('bank check open', 'pi_open'),
            '/payment_intents/pi_held' => $intent('staff check a payment', 'pi_held'),
            '/customers/cus_owner' => ['id' => 'cus_owner'],
            '/customer_sessions' => ['client_secret' => 'cuss_test'],
            default => $stripe($verb, $path, ...$rest),
        };
        $pays = fn () => array_filter(array_map(function ($invoice) use ($gateway) {
            try { $gateway->pay($invoice, 60); } catch (App\Exceptions\DisplayException $e) { return $e->getMessage(); }
        }, $list));
        $listed = fn () => array_filter(array_map(fn ($invoice) => $gateway->cardRefusals($list)[$invoice->id] ?? null, $list));
        same('A list names the invoices that take no card until staff check a payment', array_fill_keys(['return open', 'dispute open',
            'staff check a payment', 'staff check a payment without an id'], Rules::REVIEW), $listed());
        same('Pay refuses the same invoices in the same words', $listed(), $pays());
        $queries = 0; DB::listen(function () use (&$queries) { ++$queries; });
        $cost = function (array $invoices) use ($gateway, &$queries) { $before = $queries; $gateway->cardRefusals($invoices); return $queries - $before; };
        same('One invoice and a list take the same queries', $cost([$i]), $cost($list));
        $held = $listed(); $nativeGateway->update(['enabled' => false]);
        same('A pause of all payments adds no invoice to the list', $held, $listed());
        same('Pay says the pause itself', array_fill_keys(array_keys($list), Rules::PAUSED), $pays());
        $nativeGateway->update(['enabled' => true]);
        $GLOBALS['stripeHandler'] = $stripe;
        $refund->status = 'succeeded';
        $gateway->webhook(eventRequest($refund, type: 'refund.updated'));
        $reservation = $reserve($i, $quote); [$command, $earlier] = [$reservation->command, $reservation->earlier];
        check(!$earlier && $command->amount_minor === 6000 && checkoutCommand($i)['key'] === $command->key,
            'The same current quote can reserve a payment once the outside refund is confirmed');
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-incoming'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        $s->status = 'pending'; $gateway->allocateReceiptReturn($i, 'pi_return', 'share', 2000);
        $before = $activations;
        $s->intent->id = 'pi_second'; $deliver($s);
        check(count($returns()) === 1 && $i->fresh()->status === 'paid' && $activations === $before + 1,
            'A received payment covering available debt is retained, not returned as native excess');
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-outside'], true)) {
        [$i, $s] = $withPayment(6000, 100);
        $s->refunds['outside'] = (object) ['id' => 're_outside_pending', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 2000, 'status' => 'pending', 'created' => 1793400000];
        $gateway->webhook(eventRequest($s->refunds['outside'], type: 'refund.updated'));
        $before = $activations;
        ExtensionHelper::addPayment($i, null, 40);
        check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 0.0 && $activations === $before,
            'Outside refund pending holds native settlement without discarding the payment');
        $s->refunds['outside']->status = 'succeeded';
        $gateway->webhook(eventRequest($s->refunds['outside'], type: 'refund.updated'));
        check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 20.0, 'Outside return records real cash and leaves debt pending');
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-dispute-release'], true)) {
        foreach (['won', 'lost'] as $outcome) {
            [$i, $s] = $withPayment(6000, 100);
            $s->dispute = (object) ['id' => 'du_release', 'payment_intent' => $s->intent->id,
                'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response'];
            $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
            $before = $activations;
            ExtensionHelper::addPayment($i, null, 40);
            check($i->fresh()->status === 'pending' && $activations === $before, 'Open dispute holds otherwise funded invoice');
            $s->dispute->status = $outcome;
            $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
            $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
            check($i->fresh()->status === ($outcome === 'won' ? 'paid' : 'pending')
                && $activations === $before + ($outcome === 'won' ? 1 : 0)
                && $i->fresh()->remaining === ($outcome === 'won' ? 0.0 : 20.0),
                'Dispute closure settles only verified funding, once: ' . $outcome);
        }
        [$i, $s] = $withPayment(6000, 100);
        $s->dispute = (object) ['id' => 'du_lowered', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 2000, 'status' => 'needs_response'];
        $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
        ExtensionHelper::addPayment($i, null, 50); $held = $i->fresh()->status;
        $s->dispute->amount = 1000;
        $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.updated'));
        same('An open dispute lowered to what was overpaid settles the invoice', ['pending', 'paid'], [$held, $i->fresh()->status]);
    }
    foreach (['credit-dispute', 'credit-dispute-excess'] as $case) {
        if ($guardCase && !in_array($guardCase, ['gate-all', 'gate-' . $case], true)) continue;
        [$i, $s] = $setup(6000, 100);
        $i->update(['status' => 'cancelled']); $s->status = 'failed'; $deliver($s);
        check($status($i)['state'] === 'credited' && $net() === 0.0 && credits()['7:usd'] === 60.0,
            'The late receipt has been returned in account credit, not cash');
        $i->adjustmentNotes()->sole()->update(['status' => 'voided']);
        DB::transaction(fn () => $i->fresh()->update(['status' => 'pending']));
        $s->dispute = (object) ['id' => 'du_after_credit', 'payment_intent' => $s->intent->id,
            'currency' => 'usd', 'amount' => 6000, 'status' => 'needs_response'];
        $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
        $before = $activations;
        if ($case === 'credit-dispute-excess') {
            $s->intent->id = 'pi_second'; $s->intent->amount = $s->intent->amount_received = 12000;
            $deliver($s);
            check(count($returns()) === 2 && count($s->posts) === 1 && $net() === 120.0,
                'An in-flight capture uses available debt and does not return unproved excess after credit');
            check($i->fresh()->status === 'pending' && $activations === $before, 'The captured funds cannot cover a possible independent loss');
        } else {
            ExtensionHelper::addPayment($i, null, 100);
            check($i->fresh()->status === 'pending' && $net() === 100.0 && $activations === $before,
                'Independent cash exposure after posted credit holds native Paid');
            $s->dispute->status = 'lost';
            $gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.closed'));
            check($net() === 40.0 && $i->fresh()->status === 'pending', 'The loss posts independently of credit');
            ExtensionHelper::addPayment($i, null, 60);
            check($i->fresh()->status === 'paid' && $activations === $before + 1, 'Covering the resolved loss settles once');
        }
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-closed'], true)) {
        foreach (['pending', 'succeeded'] as $returnState) {
            [$i, $s] = $setup(10000, 100);
            $i->update(['status' => 'cancelled']);
            $s->status = $returnState; $deliver($s);
            $before = $activations;
            auth()->login($staff->fresh());
            $edit = fn () => Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
            $saveInvoice($edit(), ['data.status' => 'pending']);
            check($i->fresh()->status === 'cancelled' && $activations === $before,
                'Staff cannot reopen a receipt-bound cancelled bill with zero debt: ' . $returnState);
            $note = $i->adjustmentNotes()->sole();
            $note->update(['description' => 'Review']);
            check($i->fresh()->status === 'cancelled' && $activations === $before, 'Editing the cancellation note cannot settle the closed bill');
            if ($returnState === 'pending') {
                $note->update(['status' => 'voided']);
                $i->adjustmentNotes()->create(['type' => 'debit', 'amount' => 10, 'status' => 'active']);
                $saveInvoice($edit(), ['data.status' => 'pending']);
                check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 10.0, 'Corrected debt can be reopened for review');
                ExtensionHelper::addPayment($i, null, 10);
                current($s->refunds)->status = 'succeeded'; invoke($gateway, 'retryReceiptReturns');
                check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 100.0 && $activations === $before,
                    'A corrected reopened bill cannot spend a wholly reserved closed receipt');
            }
            auth()->login($owner);
        }
    }
    if (!$guardCase || in_array($guardCase, ['gate-all', 'gate-paid-capture'], true)) {
        [$i, $s] = $withPayment(10000, 100);
        $s->intent->id = 'pi_paid_excess';
        $s->intent->amount = $s->intent->amount_received = 2000;
        $s->status = 'pending'; $deliver($s);
        $before = $activations;
        auth()->login($staff->fresh());
        $page = Livewire\Livewire::test(App\Admin\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $i->id]);
        $itemKey = array_key_first($page->get('data.items'));
        $saveInvoice($page, ['data.items.' . $itemKey . '.price' => 130, 'data.status' => 'pending']);
        ExtensionHelper::addPayment($i, null, 10);
        current($s->refunds)->status = 'succeeded'; invoke($gateway, 'retryReceiptReturns');
        check($i->fresh()->status === 'pending' && $i->fresh()->remaining === 20.0 && $activations === $before,
            'Paid capture reserved for return cannot settle increased reopened debt');
        auth()->login($owner);
    }
    Filament\Facades\Filament::setCurrentPanel($panel);
    $staffRole->update(['permissions' => $permissions]);
}
