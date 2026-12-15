<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
declare(strict_types=1);

namespace RestoreWork;

use App\Models\{BillingAgreement, Gateway, Invoice, User};
use Closure;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, PaymentLock};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use PDO;
use function check;

/** The offline restore test supplies check() and links the paid invoice to its service. */
final class PaymentFixture
{
    public static function seed(User $user, Closure $attachService): void
    {
        // Build invoice history without firing fulfillment or collection listeners.
        $gateway = Gateway::where('extension', 'AeStripe')->sole();
        $user->properties()->create(['key' => 'stripe_id', 'value' => 'cus_fixture']);
        $card = BillingAgreement::create(['user_id' => $user->id, 'gateway_id' => $gateway->id,
            'external_reference' => 'pm_fixture', 'name' => 'Fixture', 'type' => 'card']);
        $invoice = static function (int $price, bool $paid) use ($user, $gateway): Invoice {
            return Invoice::withoutEvents(static function () use ($price, $paid, $user, $gateway) {
                $invoice = Invoice::create(['user_id' => $user->id, 'currency_code' => 'USD',
                    'status' => $paid ? 'paid' : 'pending', 'due_at' => now()->addWeek()]);
                $invoice->items()->create(['quantity' => 1, 'price' => $price, 'description' => 'Fixture']);
                if ($paid) {
                    $invoice->transactions()->create(['gateway_id' => $gateway->id, 'transaction_id' => 'pi_paid',
                        'amount' => $price, 'fee' => 0, 'status' => 'succeeded']);
                }
                return $invoice;
            });
        };

        $paid = $invoice(30, true);
        $attachService($user, $paid);
        PaymentLock::withPaymentLock($paid, static function ($owner, $invoice) {
            Ledger::receiptHeaders()->insert(['intent_id' => 'pi_paid', 'invoice_id' => $invoice->id,
                'user_id' => $owner->id, 'customer' => 'cus_fixture', 'currency_code' => 'USD', 'received_minor' => 3000]);
            $receipt = Ledger::readReceipt($owner, 'pi_paid');
            Ledger::reserveReceiptReturn($receipt, 'staff:fixture', 500);
            Ledger::writeAllocation($owner, 'pi_paid', $receipt, 'staff:fixture');
        });
        PaymentLock::withPaymentLock($invoice(20, false), static function ($owner, $invoice) use ($card) {
            $request = ['currency' => 'usd', 'customer' => 'cus_fixture', 'amount' => 2000,
                'payment_method' => $card->external_reference, 'metadata' => ['invoice_id' => $invoice->id, 'ae_stripe_attempt' => 'fixture']];
            $command = Attempt::admit($owner, $invoice, ['key' => 'fixture', 'agreement_id' => $card->id,
                'card' => $card->external_reference, 'customer' => 'cus_fixture', 'amount_minor' => 2000,
                'by_customer' => true, 'needs_auto_pay' => false, 'request' => $request]);
            check(Attempt::bind($owner, $invoice, $command, 'pi_pending'), 'Charge binding');
            Attempt::claim($owner, $invoice, 1, ['payment_method' => $card->external_reference]);
            Outbox::queueMail(['kind' => 'ae_stripe_auto_pay_mail:card', 'source' => 'user_fixture_card_1'],
                ['user_id' => $owner->id, 'title' => 'Fixture', 'body' => 'Fixture', 'url' => '/']);
        });
    }

    public static function checkPending(Invoice $paid): Invoice
    {
        $facts = Ledger::receiptPostingFacts($paid);
        check(!$facts['invalid'] && $facts['hold'] && $facts['receipts']['pi_paid']['reservation'] === 500
            && DB::table('ae_stripe_receipt_entries')->sole()->state === 'reserved', 'Return reservation');
        $pending = Invoice::where('status', 'pending')->sole();
        $charge = Attempt::find($pending->user, $pending);
        check($charge->state->value === 'sent' && $charge->sent_at && $charge->intent_id === 'pi_pending'
            && $charge->request['confirm']['payment_method'] === 'pm_fixture', 'Pending confirm');
        $notice = DB::table('ae_stripe_outbox')->sole();
        check($notice->state === 'pending' && !$notice->sent_at && !$notice->attempts
            && str_contains(DB::table('jobs')->sole()->payload, 'DeliverReturnMail'), 'Queued notice');
        return $pending;
    }

    /** Return the tables the caller's snapshot must detect before rollback. */
    public static function introduceDrift(PDO $pdo): array
    {
        $pdo->exec('UPDATE ae_stripe_receipt_entries SET amount_minor = amount_minor + 1');
        $pdo->exec("UPDATE ae_stripe_outbox SET state = 'sent'");
        return ['ae_stripe_outbox', 'ae_stripe_receipt_entries'];
    }
}
