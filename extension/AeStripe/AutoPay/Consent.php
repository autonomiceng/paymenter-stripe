<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Index;

use App\Models\{BillingAgreement, Gateway, Invoice, Property, User};
use Illuminate\Support\Facades\{DB, Log};

/** A paid Auto Pay consent turning Auto Pay on after its payment, retried until it finishes. */
final class Consent
{
    /**
     * Turns Auto Pay on from a paid consent, after its settlement committed: the saved-method lock comes before the
     * user lock, so it cannot run inside settlement. Every later record of the same payment (bank return, webhook,
     * recovery) calls it again, and retryAutoPayConsents() retries what none of them finished; both act only on a
     * paid consent and end it the same way:
     * - enrolled: the consent's card is enabled;
     * - changed: Auto Pay is on, or the customer made a newer choice (Off) since, so their choice stays. This is
     *   checked first, so a newer choice is never reported as a failure, even when the card is gone too;
     * - failed: with no newer choice, the consent's card is no longer saved. The customer gets one email and staff
     *   one notice.
     * Any error leaves it paid and retries with backoff, without a cap; staff get one notice once it keeps failing.
     * The payment stands either way.
     */
    public static function enrollPaidAutoPayConsent(int $userId, string $key, ?string $consentId = null, ?string $intentId = null): void
    {
        $peek = json_decode(User::where('id', $userId)->first()?->properties()->where('key', $key)->first()?->value ?? 'null', true);
        if (($peek['state'] ?? null) !== 'paid' || $consentId && $peek['id'] !== $consentId || $intentId && $peek['intent'] !== $intentId) return;
        if (!Bundled::gatewayEnabled() || !Bundled::bundledInactive()) return;
        try {
            Index::withSavedMethodBindingLock($userId, fn () => ExtensionLocks::transaction('user:' . $userId, function () use ($userId, $key, $peek) {
                $user = User::where('id', $userId)->firstOrFail();
                $consent = json_decode(PaymentLock::lockedUserProperty($user, $key)?->value ?? 'null', true);
                if (($consent['state'] ?? null) !== 'paid' || $consent['id'] !== $peek['id']) return;
                // A newer choice comes first: whatever happened to the card since, the customer's own choice stands.
                $state = match (true) {
                    Account::autoPayOn($user, lock: true), $consent['generation'] !== Account::autoPayGeneration($user, lock: true) => 'changed',
                    !self::autoPayConsentCardSaved($user, $consent) => 'failed',
                    default => 'enrolled',
                };
                if ($state === 'enrolled') Enrollment::enableAutoPay($user, (int) $consent['agreement_id'], (int) $consent['accepted_at'], $consent['version']);
                if ($state === 'failed') self::queueAutoPayConsentNotices($user, $consent, true);
                $user->properties()->updateOrCreate(['key' => $key], ['value' => json_encode(
                    array_replace($consent, ['state' => $state]), JSON_THROW_ON_ERROR)]);
            }));
        } catch (\Throwable $e) {
            self::deferAutoPayConsent($userId, $key, $peek['id'], $e);
        }
    }

    /** The consent's card is still a saved card of this gateway. A removal in progress is retried, not final. */
    private static function autoPayConsentCardSaved(User $user, array $consent): bool
    {
        $gateway = Gateway::where('extension', 'AeStripe')->first();
        $agreement = $gateway ? BillingAgreement::where('id', $consent['agreement_id'])->where('user_id', $user->id)
            ->where('gateway_id', $gateway->id)->first() : null;
        if (!$agreement || !empty($agreement->deleted_at)) return false;
        $customer = $user->properties()->where('key', 'stripe_id')->first()?->value;
        return !(Index::savedMethodIndex($user, $agreement->external_reference, $customer, $gateway)['removed'] ?? false);
    }

    /**
     * A failed enrollment try: deadlocks, lock timeouts and busy locks pass, so the consent stays paid and the sweep
     * tries again after a backoff that doubles from one minute up to an hour. After ten tries or an hour, staff get
     * one notice; the retries continue. If this record cannot be written either, the next pass tries again.
     */
    private static function deferAutoPayConsent(int $userId, string $key, string $consentId, \Throwable $error): void
    {
        Log::warning('AeStripe Auto Pay after payment will retry', ['user_id' => $userId, 'error' => get_class($error)]);
        $first = false;
        try {
            ExtensionLocks::transaction('user:' . $userId, function () use ($userId, $key, $consentId, &$first) {
                $user = User::where('id', $userId)->firstOrFail();
                $consent = json_decode(PaymentLock::lockedUserProperty($user, $key)?->value ?? 'null', true);
                if (($consent['state'] ?? null) !== 'paid' || $consent['id'] !== $consentId) return;
                $now = time();
                $tries = ($consent['tries'] ?? 0) + 1;
                $since = $consent['failing_since'] ?? $now;
                $first = $tries === 1;
                $notice = empty($consent['staff_notice']) && ($tries >= 10 || $now - $since >= 3600);
                if ($notice) self::queueAutoPayConsentNotices($user, $consent, false);
                $user->properties()->updateOrCreate(['key' => $key], ['value' => json_encode(array_replace($consent, [
                    'tries' => $tries, 'failing_since' => $since, 'next_at' => $now + min(60 * 2 ** min($tries - 1, 6), 3600),
                ], $notice ? ['staff_notice' => true] : []), JSON_THROW_ON_ERROR)]);
            });
        } catch (\Throwable $ignored) {
            // The paid record is unchanged, so the next pass tries again.
        }
        if ($first && !$error instanceof \Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException) report($error);
    }

    /**
     * Notices for a paid consent that did not turn Auto Pay on. Failed: one email to the customer and one staff
     * notice. Still retrying: one staff notice. Each has a fixed source, so a repeat queues nothing new.
     */
    private static function queueAutoPayConsentNotices(User $user, array $consent, bool $failed): void
    {
        $invoice = Invoice::where('id', $consent['invoice_id'])->first();
        $label = $invoice ? Staff::invoiceLabel($invoice) : '#' . $consent['invoice_id'];
        $identities = [];
        if ($failed) {
            $identities[] = $identity = ['kind' => 'ae_stripe_auto_pay_mail:failed', 'source' => 'consent_' . $consent['id']];
            Outbox::storePaymentNotices($identity, [[
                'user_id' => (int) $user->id, 'title' => __('Auto Pay is not on'),
                'body' => __('Your payment for invoice :invoice went through. Auto Pay did not turn on because the card is no longer saved. Add a card in Payment methods to turn it on.',
                    ['invoice' => $label]),
                'url' => route('account.payment-methods'), 'link_label' => __('Turn on Auto Pay'),
            ]]);
        }
        $identities[] = $identity = ['kind' => 'ae_stripe_auto_pay_consent:' . ($failed ? 'failed' : 'retrying'), 'source' => 'consent_' . $consent['id']];
        Outbox::storePaymentNotices($identity, Staff::staffPaymentNotices('invoice', [
            'title' => $failed ? 'Auto Pay did not turn on' : 'Auto Pay is retrying',
            'body' => 'Invoice ' . $label . ' was paid. ' . ($failed
                ? 'Its card is no longer saved. The customer was emailed.'
                : 'Turning on Auto Pay keeps failing. Search the logs for "AeStripe Auto Pay after payment will retry".'),
            'url' => $invoice ? Staff::adminInvoiceUrl($invoice) : url('/admin'),
        ]));
        DB::afterCommit(function () use ($identities) {
            foreach ($identities as $identity) foreach (DB::table('ae_stripe_outbox')->where('source', $identity['source'])
                ->whereIn('kind', [$identity['kind'] . ':staff', $identity['kind'] . ':customer'])->get() as $row) Outbox::deliverPaymentNotices($row->id);
        });
    }

    /**
     * The scheduled pass for paid consents whose enrollment did not finish: a busy saved-method lock, a database
     * error, or a process lost between settlement and enrollment. A consent waits out its backoff. It only runs
     * enrollPaidAutoPayConsent(), with its checks under the locks, so it never charges, a repeat changes nothing,
     * and each email's source keeps it to one.
     */
    public static function retryAutoPayConsents(): void
    {
        foreach (Property::where('key', 'like', Account::AUTO_PAY_CONSENT_KEY . '%')->where('value', 'like', '%"state":"paid"%')
            ->orderBy('updated_at')->limit(100)->get() as $property) {
            // The enrollment reads only this user's own record under its lock.
            if (!preg_match('/^' . Account::AUTO_PAY_CONSENT_KEY . '[0-9]+$/', $property->key)) continue;
            if ((json_decode($property->value, true)['next_at'] ?? 0) > time()) continue;
            try { self::enrollPaidAutoPayConsent((int) $property->model_id, $property->key); } catch (\Throwable $e) { report($e); }
        }
    }

    /** After recordIntentPayment() committed a success: turn on a consent that payment made paid. */
    public static function enrollAfterPayment($intent): void
    {
        $invoice = Invoice::where('id', $intent->metadata->invoice_id ?? null)->first();
        if ($invoice) self::enrollPaidAutoPayConsent((int) $invoice->user_id, Account::AUTO_PAY_CONSENT_KEY . $invoice->id, intentId: $intent->id);
    }
}
