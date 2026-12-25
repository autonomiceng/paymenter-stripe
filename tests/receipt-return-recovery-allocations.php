<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Receipt return recovery: a caller's waived line or cancelled bill, and the reversal evidence that ends an unsent return.
// Loaded by tests/receipt-return-recovery.php.
use App\Helpers\ExtensionHelper;
use App\Models\{Credit, Gateway, InvoiceTransaction, Notification};

// A caller that waives a line before returning its money keeps one credit note. Native manual actions cannot alter owned receipts.
[$i, $s] = $withPayment(10000, 100);
$waiver = $i->adjustmentNotes()->create(['type' => 'credit', 'amount' => -30]);
$gateway->allocateReceiptReturn($i, 'pi_return', 'domains:waive', 3000);
$payment = InvoiceTransaction::where('transaction_id', 'pi_return')->sole();
check($i->fresh()->total === 70.0 && $i->fresh()->remaining === 0.0 && $refunded() === 30.0 && $i->adjustmentNotes()->count() === 1
    && $i->fresh()->status === 'paid' && !$gateway->supportsRefunds(),
    'One waiver and one confirmed refund close the live share without a second note, and native gateway refund stays disabled');
rejects(fn () => ExtensionHelper::refundLocally($payment, 1), 'HTTP 403');
try { ExtensionHelper::refund($payment, 1); throw new LogicException('Gateway refund accepted'); }
catch (RuntimeException) { check($refunded() === 30.0 && count($s->posts) === 1, 'Native gateway refund fails without changing the receipt'); }
$permissions = $staffRole->permissions;
$staffRole->update(['permissions' => [...$permissions, 'admin.invoice_transactions.update', 'admin.invoice_transactions.delete']]);
$panel = Filament\Facades\Filament::getCurrentPanel();
Filament\Facades\Filament::setCurrentPanel('admin');
$other = ExtensionHelper::addPayment(nativeInvoice(812, 1), null, 1, null, 'manual');
$gate = Illuminate\Support\Facades\Gate::forUser($staff->fresh());
check($gate->allows('update', $other) && $gate->allows('delete', $other)
    && $gate->denies('update', $payment), 'Unmanaged invoices retain native transaction authorization');
Filament\Facades\Filament::setCurrentPanel($panel);
$staffRole->update(['permissions' => $permissions]);
$calls = count($GLOBALS['stripeCalls']);
try { $gateway->pay($i, 30); throw new LogicException('Paid invoice was chargeable'); }
catch (App\Exceptions\DisplayException) { check(count($GLOBALS['stripeCalls']) === $calls, 'A paid invoice cannot start another payment'); }
$waiver->update(['status' => 'voided']);
$waiver->delete();
check($i->fresh()->total === 100.0 && $refunded() === 30.0, 'Native note changes do not change the cash record');

[$i, $s] = $withPayment(4000, 100); $outsideRefund($s, 're_partial', 1000);
invoke($gateway, 'withPaymentLock', $i, fn ($user, $current) => $current->adjustmentNotes()->create(['type' => 'credit', 'amount' => -15]));
$balance = invoke($gateway, 'withPaymentLock', $i, fn ($user, $current) => invoke($gateway, 'paymentBalance', $current));
check($i->fresh()->remaining === 55.0 && $balance === 5500 && $i->fresh()->status === 'pending',
    'Checkout quotes current native bill less note and net receipt');

// A cancellation waives the bill once, while confirmed outside return clears just its partial deposit.
[$i, $s] = $withPayment(4000, 100);
$i->refresh()->update(['status' => 'cancelled']);
$outsideRefund($s, 're_deposit', 4000);
check($i->fresh()->total === 0.0 && $i->fresh()->remaining === 0.0 && $refunded() === 40.0
    && count(payments()) === 1 && $i->adjustmentNotes()->count() === 1, 'Cancelled deposit refund clears native balance without a second credit note');

// Reversal evidence ends only a caller allocation that has never been sent.
foreach (['lost', 'won', 'foreign'] as $reversal) {
    foreach ([false, true] as $sent) {
        [$i, $s] = $withPayment(2000, 20);
        $key = 'domains:void';
        if ($sent) {
            $s->drop = true;
            $gateway->allocateReceiptReturn($i, 'pi_return', $key, 2000);
            $marker = $status($i, $key)['sent_at'];
            check($marker !== null, 'An uncertain send has a committed marker');
        }
        if ($reversal === 'foreign') {
            $s->refunds['external'] = (object) ['id' => 're_external', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100, 'status' => 'succeeded'];
            $event = eventRequest($s->refunds['external'], type: 'refund.created');
        } else {
            $s->dispute = (object) ['id' => 'dp_return', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100, 'status' => $reversal];
            $s->intent->latest_charge->disputed = true;
            $event = eventRequest($s->dispute, type: 'charge.dispute.updated');
        }
        $a = $gateway->allocateReceiptReturn($i, 'pi_return', $key, 2000);
        check($a['state'] === ($reversal === 'foreign' && !$sent ? 'void' : 'review') && ($returns()['pi_return:' . $key]['due_at'] === null) === ($a['state'] === 'void')
            && count($gateway->receiptReversalProjection($i, 'pi_return')) === (int) ($reversal === 'foreign') && count($s->posts) === (int) $sent && !credits(),
            'Remote-only ' . $reversal . ' holds the reservation until it is recorded; a refund list records a foreign refund like its webhook');
        $gateway->webhook($event);
        if ($reversal === 'lost') $s->intent->latest_charge->disputed = false;
        invoke($gateway, 'retryReceiptReturns');
        $a = $status($i, $key);
        $observations = $gateway->receiptReversalProjection($i, 'pi_return');
        check(count($observations) === 1 && $observations[0]['status'] === ($reversal === 'foreign' ? 'refunded' : $reversal)
            && $observations[0]['amount_minor'] === 100, 'The caller sees the recorded reversal when reading the return outcome');
        check($a['state'] === ($sent ? 'review' : 'void') && $a['sent_at'] === ($sent ? $marker : null)
            && count($s->posts) === (int) $sent && !credits() && count(payments()) === ($reversal === 'lost' ? 2 : 1), 'Reversal ' . $reversal . ' voids only an unsent caller allocation');
        if ($sent) continue;
        $calls = count($GLOBALS['stripeCalls']);
        invoke($gateway, 'retryReceiptReturns');
        check($gateway->allocateReceiptReturn($i, 'pi_return', $key, 2000) === $a && count($GLOBALS['stripeCalls']) === $calls
            && $returns()['pi_return:' . $key]['due_at'] === null, 'Void is terminal across sweep, status and same-key allocation');
        $replacement = $gateway->allocateReceiptReturn($i, 'pi_return', 'domains:replacement', 2000);
        check($replacement['state'] === 'void' && !$s->posts && !credits(), 'Void releases the full reserved capacity without moving money');
    }
}

// A recorded reversal is not proof of a different, as-yet-unrecorded reversal.
[$i, $s] = $withPayment(2000, 20);
foreach (['first', 'second'] as $suffix) {
    $s->refunds[$suffix] = (object) ['id' => 're_' . $suffix, 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100, 'status' => 'succeeded'];
}
$gateway->webhook(eventRequest($s->refunds['first'], type: 'refund.created'));
$s->intent->latest_charge->disputed = true;
$s->dispute = (object) ['id' => 'dp_return', 'payment_intent' => 'pi_return', 'currency' => 'usd', 'amount' => 100, 'status' => 'needs_response'];
$key = 'domains:multiple-reversals';
$a = $gateway->allocateReceiptReturn($i, 'pi_return', $key, 2000);
check($a['state'] === 'review' && $returns()['pi_return:' . $key]['due_at'] !== null && !$s->posts && !credits()
    && count($gateway->receiptReversalProjection($i, 'pi_return')) === 2, 'Recorded refunds, one recorded from the refund list, cannot stand in for an unrecorded dispute');
$gateway->webhook(eventRequest($s->dispute, type: 'charge.dispute.created'));
invoke($gateway, 'retryReceiptReturns');
check($status($i, $key)['state'] === 'void' && count($gateway->receiptReversalProjection($i, 'pi_return')) === 3 && !$s->posts && !credits(),
    'Void leaves all the recorded reversals visible to the caller');
