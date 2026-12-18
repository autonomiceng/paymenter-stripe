<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Charges, Rules};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\ErrorRead;

use App\Models\BillingAgreement;
use App\Models\Invoice;
use App\Models\User;

/** Turning Auto Pay on with one payment: the first charge carries the consent, then the other invoices are Auto Pay payments. */
final class TurnOn
{
    public function __construct(private Charges $charges) {}

    /**
     * Turn on and pay, from the one consent in the Turn on dialog. The consent goes on the first invoice's PaymentIntent:
     * the words, the time and the Auto Pay choice count (Account::autoPayIntentConsent). Settlement turns Auto Pay on in
     * the transaction that records that payment's success, never from the invoice's status, so a processing payment
     * turns it on once it goes through, and a choice made since the dialog opened stays. Once it is on, the other
     * invoices are paid as Auto Pay payments, each under the gateway's Auto Pay card check. The caller checks that each
     * invoice is the customer's own, open, and at the amount shown. When the bank asks to confirm the first payment, its
     * result carries `bank_check` (Checkout::bankCheck) and the message says so.
     *
     * @param  array<int, array{0: Invoice, 1: string}>  $invoices  invoice and accepted amount, oldest first
     * @return array{enabled: bool, invoices: array<int, array{id: int, status: string, message?: string, bank_check?: array}>, message: ?string}
     */
    public function turnOnAutoPayAndPay(User $user, BillingAgreement $agreement, array $invoices, string $version): array
    {
        $result = ['enabled' => false, 'invoices' => [], 'message' => null];
        if (!$invoices) return ['message' => 'Auto Pay did not turn on. Refresh the page and try again.'] + $result;
        try {
            Account::assertConsentShown($version);
        } catch (\App\Exceptions\DisplayException $e) {
            return ['message' => $e->getMessage()] + $result;
        }
        if (!BundledGateway::takesPayments()) {
            return ['message' => Rules::PAUSED] + $result;
        }
        if (Rules::oneTimeOnly($user)) return ['message' => Rules::ONE_TIME_ONLY] + $result;
        // The dialog was offered while Auto Pay was off; a choice made since then is newer than this consent.
        if (Account::autoPayOn($user)) return ['message' => Account::AUTO_PAY_CHANGED] + $result;
        [$first, $amount] = $invoices[0];
        $pay = function (Invoice $invoice, string $amount, bool $autoPay, ?array $consent = null) use ($agreement): array {
            try {
                $autoPay ? $this->charges->chargeAutoPayAccepted($invoice, $amount, $agreement) : $this->charges->chargeAccepted($invoice, $amount, $agreement, false, $consent);
            } catch (\Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) {
                return ['id' => (int) $invoice->id, 'status' => 'processing'];
            } catch (\Paymenter\Extensions\Gateways\AeStripe\BankCheckException $e) {
                return ['id' => (int) $invoice->id, 'status' => $invoice->fresh()->status, 'message' => $e->getMessage()] + array_filter(['bank_check' => $e->check]);
            } catch (\App\Exceptions\DisplayException $e) {
                return ['id' => (int) $invoice->id, 'status' => $invoice->fresh()->status, 'message' => $e->getMessage()];
            } catch (\Throwable $e) {
                ErrorRead::report($e, 'Auto Pay turn-on payment', ['invoice_id' => $invoice->id]);
                return ['id' => (int) $invoice->id, 'status' => $invoice->fresh()->status, 'message' => 'Could not take this payment. Try again or open a ticket.'];
            }
            return ['id' => (int) $invoice->id, 'status' => $invoice->fresh()->status];
        };
        $paid = $pay($first, $amount, false, Account::autoPayIntentConsent($user, true));
        // A first payment the bank asks the customer to confirm carries its check. The caller opens it, then sends this same
        // request again, which continues that payment and turns Auto Pay on only with the choice it carries (Commands::samePay).
        $result['invoices'][] = array_intersect_key($paid, array_flip(['id', 'status', 'bank_check']));
        if (isset($paid['message'])) return ['message' => $paid['message']] + $result;
        // Settlement turned Auto Pay on with this card, unless a newer choice, a card being removed or a pause refused it.
        if ((Account::autoPayDefault($user)['agreement_id'] ?? null) === (int) $agreement->id) {
            $result['enabled'] = true;
            foreach (array_slice($invoices, 1) as [$invoice, $amount]) {
                // A later invoice that is not paid keeps its own reason.
                $result['invoices'][] = array_intersect_key($pay($invoice, $amount, true), array_flip(['id', 'status', 'message']));
            }
            return $result;
        }
        if ($paid['status'] === 'processing') return ['message' => 'The payment is processing. Auto Pay turns on once it goes through.'] + $result;
        return ['message' => 'The payment went through, but Auto Pay did not turn on. Turn it on in Payment methods.'] + $result;
    }
}
