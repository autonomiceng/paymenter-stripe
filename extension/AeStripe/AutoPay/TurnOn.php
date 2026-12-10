<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Charges;

use App\Models\BillingAgreement;
use App\Models\Invoice;
use App\Models\User;

/** Turning Auto Pay on with one payment: the consent, the first charge, then the other invoices as Auto Pay payments. */
final class TurnOn
{
    public function __construct(private Charges $charges) {}

    /**
     * Turn on and pay, from the one consent in the Turn on dialog. The consent is stored before any charge, bound to
     * this payment: user, invoice, card, words, time, the Auto Pay choice count and a random id that goes on the
     * PaymentIntent. Only recordIntentPayment() decides what it is worth: a success of that exact intent with that
     * card marks it paid, and its failure, or another payment of the invoice, ends it. Auto Pay turns on from a paid
     * consent only (enrollPaidAutoPayConsent), never from the invoice's status. Once it is on, the other invoices
     * are paid as Auto Pay payments, each under the gateway's Auto Pay card check. The caller checks that each
     * invoice is the customer's own, open, and at the amount shown.
     *
     * @param  array<int, array{0: Invoice, 1: string}>  $invoices  invoice and accepted amount, oldest first
     * @return array{enabled: bool, invoices: array<int, array{id: int, status: string, message?: string}>, message: ?string}
     */
    public function turnOnAutoPayAndPay(User $user, BillingAgreement $agreement, array $invoices, string $version): array
    {
        $result = ['enabled' => false, 'invoices' => [], 'message' => null];
        if ($version !== Account::AUTO_PAY_CONSENT || !$invoices) {
            return ['message' => 'Auto Pay did not turn on. Refresh the page and try again.'] + $result;
        }
        if (!Bundled::gatewayEnabled() || !Bundled::bundledInactive()) {
            return ['message' => 'Payments are paused. Try again later or open a ticket.'] + $result;
        }
        [$first, $amount] = $invoices[0];
        $key = Account::AUTO_PAY_CONSENT_KEY . $first->id;
        // The dialog was offered while Auto Pay was off; a choice made since then is newer than this consent.
        $consent = ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $agreement, $first, $key) {
            $locked = User::where('id', $user->id)->firstOrFail();
            if (Account::autoPayOn($locked, lock: true)) return null;
            $consent = ['id' => 'apc_' . bin2hex(random_bytes(12)), 'user_id' => (int) $locked->id, 'invoice_id' => (int) $first->id,
                'agreement_id' => (int) $agreement->id, 'version' => Account::AUTO_PAY_CONSENT, 'accepted_at' => time(),
                'generation' => Account::autoPayGeneration($locked, lock: true), 'state' => 'charging', 'intent' => null];
            $locked->properties()->updateOrCreate(['key' => $key], ['value' => json_encode($consent, JSON_THROW_ON_ERROR)]);
            return $consent;
        });
        if (!$consent) return ['message' => 'Auto Pay changed. Refresh the invoice before paying.'] + $result;
        $pay = function (Invoice $invoice, string $amount, bool $autoPay, ?string $consentId = null) use ($agreement): array {
            try {
                $autoPay ? $this->charges->chargeAutoPayAccepted($invoice, $amount, $agreement) : $this->charges->chargeAccepted($invoice, $amount, $agreement, false, $consentId);
            } catch (\Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException $e) {
                return ['id' => (int) $invoice->id, 'status' => 'processing'];
            } catch (\App\Exceptions\DisplayException $e) {
                return ['id' => (int) $invoice->id, 'status' => $invoice->fresh()->status, 'message' => $e->getMessage()];
            } catch (\Throwable $e) {
                report($e);
                return ['id' => (int) $invoice->id, 'status' => $invoice->fresh()->status, 'message' => 'Could not take this payment. Try again or contact support.'];
            }
            return ['id' => (int) $invoice->id, 'status' => $invoice->fresh()->status];
        };
        $paid = $pay($first, $amount, false, $consent['id']);
        $result['invoices'][] = ['id' => $paid['id'], 'status' => $paid['status']];
        // The settlement already acted on this consent; only its record says whether this payment turned Auto Pay on.
        Consent::enrollPaidAutoPayConsent((int) $user->id, $key, $consent['id']);
        $state = ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $key, $consent, $paid) {
            $locked = User::where('id', $user->id)->firstOrFail();
            $stored = json_decode(PaymentLock::lockedUserProperty($locked, $key)?->value ?? 'null', true);
            if (($stored['id'] ?? null) !== $consent['id']) return 'ended';
            // A paid consent stays for retryAutoPayConsents() when this enrollment could not finish.
            if (in_array($stored['state'], ['enrolled', 'changed', 'failed'], true) || $stored['state'] === 'charging' && $paid['status'] !== 'processing') {
                $locked->properties()->where('key', $key)->delete();
            }
            return $stored['state'];
        });
        if ($state === 'enrolled') {
            $result['enabled'] = true;
            foreach (array_slice($invoices, 1) as [$invoice, $amount]) {
                // A later invoice that is not paid keeps its own reason.
                $result['invoices'][] = array_intersect_key($pay($invoice, $amount, true), array_flip(['id', 'status', 'message']));
            }
            return $result;
        }
        if ($state === 'changed') return ['message' => 'The payment went through. Auto Pay was changed in another window, so that choice stays.'] + $result;
        if ($state === 'paid') return ['message' => 'The payment went through. Auto Pay turns on in a few minutes.'] + $result;
        if ($state === 'failed') return ['message' => 'The payment went through. Auto Pay is off because this card is no longer saved. Add a card in Payment methods to turn it on.'] + $result;
        if ($state === 'charging' && $paid['status'] === 'processing') return ['message' => 'The payment is processing. Auto Pay turns on once it goes through.'] + $result;
        if (isset($paid['message'])) return ['message' => $paid['message']] + $result;
        // Ended without this payment: it failed, or another payment paid the invoice first.
        return ['message' => $paid['status'] === 'paid' ? 'This invoice was already paid, so Auto Pay was not turned on.' : 'This payment was not completed.'] + $result;
    }
}
