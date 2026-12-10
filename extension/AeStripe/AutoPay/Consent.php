<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentRead;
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
     * The pay dialog's "Turn on Auto Pay" for a new card, once its payment succeeded and the card was saved. Every
     * path that saves the card calls this (the dialog, the bank return, the webhook). The choice is stored first as
     * that payment's paid consent, under the user lock only, so a busy saved-method lock never loses it; then
     * enrollPaidAutoPayConsent() and the scheduled sweep finish it like a saved-card turn-on and pay. The consent id
     * names the payment, so it is stored once and a later Off is never undone by a late webhook. The payment stands.
     */
    public static function turnOnPaidAutoPay($intent): void
    {
        $version = $intent->metadata->ae_stripe_auto_pay ?? null;
        if (!in_array($version, Account::AUTO_PAY_CONSENTS, true) || IntentRead::classify($intent) !== IntentRead::Succeeded
            || !is_string($intent->payment_method ?? null) || !is_string($intent->id ?? null)
            || !preg_match('/\A\d+\z/', (string) ($intent->metadata->ae_stripe_auto_pay_gen ?? ''))) return;
        $invoice = Invoice::where('id', $intent->metadata->invoice_id ?? null)->first();
        if (!$invoice) return;
        $userId = (int) $invoice->user_id;
        $key = Account::AUTO_PAY_CONSENT_KEY . $invoice->id;
        try {
            ExtensionLocks::transaction('user:' . $userId, function () use ($intent, $invoice, $userId, $key, $version) {
                $user = User::where('id', $userId)->firstOrFail();
                $stored = json_decode(PaymentLock::lockedUserProperty($user, $key)?->value ?? 'null', true);
                // Stored already for this payment, or another consent for this invoice is still open.
                if (($stored['id'] ?? null) === 'apc_' . $intent->id || in_array($stored['state'] ?? null, ['charging', 'paid'], true)) return;
                // The save receipt names the card kept for this payment, which is an older copy when it was a duplicate.
                $receipt = json_decode($user->properties()->where('key', 'ae_stripe_saved_' . hash('sha256', $intent->id . ':' . $intent->payment_method))->first()?->value ?? 'null', true);
                $gateway = Gateway::where('extension', 'AeStripe')->firstOrFail();
                $agreement = is_string($receipt['reference'] ?? null) ? BillingAgreement::where('user_id', $userId)
                    ->where('gateway_id', $gateway->id)->where('external_reference', $receipt['reference'])->first() : null;
                if (!$agreement) return;
                $user->properties()->updateOrCreate(['key' => $key], ['value' => json_encode([
                    'id' => 'apc_' . $intent->id, 'user_id' => $userId, 'invoice_id' => (int) $invoice->id,
                    'agreement_id' => (int) $agreement->id, 'version' => $version,
                    'accepted_at' => (int) ($intent->metadata->ae_stripe_auto_pay_at ?? 0) ?: time(),
                    'generation' => (int) $intent->metadata->ae_stripe_auto_pay_gen, 'state' => 'paid', 'intent' => $intent->id,
                ], JSON_THROW_ON_ERROR)]);
            });
        } catch (\Throwable $e) {
            report($e);
            Log::warning('AeStripe Auto Pay after payment will retry', ['invoice_id' => $invoice->id]);
            return;
        }
        self::enrollPaidAutoPayConsent($userId, $key, intentId: $intent->id);
    }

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
                'body' => __('Your payment for invoice :invoice went through, but Auto Pay did not turn on because the card is no longer saved. To turn on Auto Pay, add a card in Payment methods.',
                    ['invoice' => $label]),
                'url' => route('account.payment-methods'), 'link_label' => __('Turn on Auto Pay'),
            ]]);
        }
        $identities[] = $identity = ['kind' => 'ae_stripe_auto_pay_consent:' . ($failed ? 'failed' : 'retrying'), 'source' => 'consent_' . $consent['id']];
        $customer = 'customer #' . $user->id . ($user->email ? ' (' . $user->email . ')' : '');
        Outbox::storePaymentNotices($identity, Staff::staffPaymentNotices('invoice', [
            'title' => $failed ? 'Auto Pay did not turn on after payment' : 'Auto Pay after payment keeps failing',
            'body' => 'Invoice ' . $label . ' was paid by ' . $customer . ' with Pay and turn on Auto Pay. ' . ($failed
                ? 'Auto Pay did not turn on because the card is no longer saved. The customer was emailed.'
                : 'Turning on Auto Pay keeps failing and is still retrying. Check the logs for "AeStripe Auto Pay after payment will retry".'),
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
