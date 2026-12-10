<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Attempt;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;

use App\Models\{BillingAgreement, Gateway, Invoice, Service, User};

/** The account's Auto Pay state and its keys, and settlement's mark on a turn-on and pay consent. */
final class Account
{
    // Account scope: every recurring service, current and new. Older new-services-only consent does not carry over.
    // v2 is the sentence in autoPayConsent(); new turn-ons store it. v1 records, accepted under the same scope with
    // longer words, stay valid until the customer turns Auto Pay off.
    public const AUTO_PAY_CONSENT = 'auto_pay_account_v2';
    public const AUTO_PAY_CONSENTS = ['auto_pay_account_v1', self::AUTO_PAY_CONSENT];
    public const AUTO_PAY_PROPERTY = 'ae_stripe_auto_pay_default';
    public const AUTO_PAY_CARD = 'ae_stripe_auto_pay_card';
    // Counts every Off and every new turn-on. A consent given before the count moved is older than the customer's
    // latest choice, so a payment that lands later never turns Auto Pay on over it.
    public const AUTO_PAY_GENERATION = 'ae_stripe_auto_pay_gen';
    // A saved-card turn-on and pay's consent, per invoice, bound to one payment before it is charged.
    public const AUTO_PAY_CONSENT_KEY = 'ae_stripe_auto_pay_consent_';
    public const AUTO_PAY_PENDING = 'ae_stripe_auto_pay_pending';

    /**
     * The one Auto Pay consent, shown word for word wherever Auto Pay can be turned on: the pay dialog here, and any
     * theme's saved-card box or turn-on dialog. A theme renders `text`, then a `terms_label` link to `terms_url` when
     * it is set, under a `label` box or button, and sends `version` back with the turn-on.
     *
     * @param  string|null  $card  "•••• 4242", "your Link wallet", or null for a card being entered ("this card")
     * @return array{version: string, label: string, text: string, terms_label: string, terms_url: ?string}
     */
    public static function autoPayConsent(?string $card = null): array
    {
        $terms = trim((string) config('settings.tos', ''));
        return [
            'version' => self::AUTO_PAY_CONSENT,
            'label' => __('Turn on Auto Pay'),
            'text' => __('Charges :card for every renewal invoice. Turn off any time in Payment methods.',
                ['card' => $card ?? __('this card')]),
            'terms_label' => __('Terms'),
            'terms_url' => $terms === '' ? null : $terms,
        ];
    }

    /** Whether the pay dialog offers "Turn on Auto Pay": only while it is off and this gateway takes card payments. */
    public static function autoPayOffered(User $user): bool
    {
        return Bundled::gatewayEnabled() && Bundled::bundledInactive() && !self::autoPayOn($user);
    }

    /**
     * Auto Pay is on for the account with a default, or while any renewing service is linked to a saved method here.
     * Turning it on links every service to one card, so it is never offered over services already set one by one.
     */
    public static function autoPayOn(User $user, bool $lock = false): bool
    {
        if (self::autoPayDefault($user, lock: $lock)) return true;
        $gateway = Gateway::where('extension', 'AeStripe')->first();
        if (!$gateway) return false;
        foreach (self::autoPayServices($user) as $service) {
            if (!$service->billing_agreement_id || ($service->plan?->type ?? null) !== 'recurring'
                || $service->status === Service::STATUS_CANCELLED) continue;
            $agreement = BillingAgreement::where('id', $service->billing_agreement_id)->where('user_id', $user->id)
                ->where('gateway_id', $gateway->id)->first();
            if ($agreement && empty($agreement->deleted_at)) return true;
        }
        return false;
    }

    /** The Auto Pay choice count, read when consent is given and checked again before that consent turns Auto Pay on. */
    public static function autoPayGeneration(User $user, bool $lock = false): int
    {
        $key = self::AUTO_PAY_GENERATION;
        return (int) (($lock ? PaymentLock::lockedUserProperty($user, $key) : $user->properties()->where('key', $key)->first())?->value ?? 0);
    }

    /**
     * The pay dialog's Auto Pay consent as PaymentIntent metadata: the words' version, when it was given, and the
     * choice count then. Its paid consent turns Auto Pay on only while the count is unchanged.
     */
    public static function autoPayIntentConsent(User $user, bool $autoPay): array
    {
        return ['ae_stripe_auto_pay' => $autoPay ? self::AUTO_PAY_CONSENT : '',
            'ae_stripe_auto_pay_at' => $autoPay ? (string) time() : '',
            'ae_stripe_auto_pay_gen' => $autoPay ? (string) self::autoPayGeneration($user) : ''];
    }

    /** A saved card or off-session saving consent alone never grants this scope. */
    public static function autoPayDefault(User $user, bool $lock = false): ?array
    {
        $key = self::AUTO_PAY_PROPERTY;
        $value = ($lock ? PaymentLock::lockedUserProperty($user, $key) : $user->properties()->where('key', $key)->first())?->value;
        $record = $value ? json_decode($value, true) : null;
        if (!is_array($record) || !in_array($record['version'] ?? null, self::AUTO_PAY_CONSENTS, true)
            || ($record['user_id'] ?? null) != $user->id || empty($record['accepted_at'])
            || !is_int($record['agreement_id'] ?? null)) return null;
        $gateway = Gateway::where('extension', 'AeStripe')->first();
        $query = $gateway ? BillingAgreement::where('id', $record['agreement_id'])
            ->where('user_id', $user->id)->where('gateway_id', $gateway->id) : null;
        $agreement = $query?->first();
        return $agreement ? $record : null;
    }

    /** The customer's saved choice, independent of charging consent. Older enabled accounts keep their card. */
    public static function autoPayCard(User $user, bool $lock = false): ?int
    {
        if ($default = self::autoPayDefault($user, $lock)) return $default['agreement_id'];
        $key = self::AUTO_PAY_CARD;
        $value = ($lock ? PaymentLock::lockedUserProperty($user, $key) : $user->properties()->where('key', $key)->first())?->value;
        $record = $value ? json_decode($value, true) : null;
        if (!is_array($record)) return null;
        if (($record['user_id'] ?? null) != $user->id || !is_int($record['agreement_id'] ?? null)) return null;
        $gateway = Gateway::where('extension', 'AeStripe')->first();
        $query = $gateway ? BillingAgreement::where('id', $record['agreement_id'])->where('user_id', $user->id)
            ->where('gateway_id', $gateway->id) : null;
        return $query?->first() ? $record['agreement_id'] : null;
    }

    /** How the consent line and the turn-on email name a saved method: "•••• 4242" or "your Link wallet". */
    public static function autoPayCardLabel(BillingAgreement $agreement): string
    {
        if ($agreement->type === 'link') return __('your Link wallet');
        return preg_match('/\\*{4} ?([0-9]{4})$/', (string) $agreement->name, $last4) ? '•••• ' . $last4[1] : (string) $agreement->name;
    }

    /** The user's services under lock, without Stripe subscriptions. Callers hold the user row lock. */
    public static function autoPayServices(User $user): array
    {
        $services = [];
        foreach (Service::where('user_id', $user->id)->get() as $service) {
            if ($service->user_id == $user->id && !$service->subscription_id) $services[] = $service;
        }
        return $services;
    }

    /** Local read-only dates for account, service and invoice opt-ins. No provider calls. */
    public static function autoPayDates(Service $service): array
    {
        $dates = ['service_id' => (int) $service->id, 'invoice_on' => null, 'charge_on' => null,
            'charge_timing' => 'invoice_creation', 'state' => 'not_scheduled'];
        if (($service->plan?->type ?? null) !== 'recurring' || $service->status !== 'active'
            || $service->cancellation || $service->price <= 0) return $dates;
        $dates['state'] = 'missing';
        $pending = $service->invoices()->where('status', 'pending')->first();
        if ($pending) return array_replace($dates, ['state' => 'existing_invoice',
            'invoice_on' => $pending->created_at?->format('Y-m-d'), 'invoice_id' => (int) $pending->id]);
        if (DomainsRenewal::isService($service)) {
            [$dates, $issue] = DomainsRenewal::calendar($service, $dates);
        } else {
            $expiry = $service->expires_at;
            $issue = $expiry ? \DateTimeImmutable::createFromInterface($expiry)
                ->modify(sprintf('%+d days', -(int) config('settings.cronjob_invoice', 7)))->format('Y-m-d') : null;
        }
        if (!$issue) return $dates;
        // An overdue calendar date is not a promise to charge in the past.
        $today = now()->format('Y-m-d');
        return array_replace($dates, ['invoice_on' => $issue, 'charge_on' => $issue > $today ? $issue : null,
            'state' => $issue <= $today ? 'next_billing_run' : 'scheduled']);
    }

    /**
     * Whether Auto Pay will pay this open invoice: null while Auto Pay is off (nothing to say), true while a
     * renewal charge or retry is still planned for it, false otherwise. Auto Pay charges renewal invoices when they
     * are issued, so a new order's first invoice, or a renewal whose retries stopped, is paid by hand. Read only.
     */
    public static function autoPayCoversInvoice(Invoice $invoice): ?bool
    {
        $user = $invoice->user;
        if (!$user || !self::autoPayOn($user)) return null;
        $renewal = Attempt::schedule($user, $invoice);
        if (!in_array($renewal?->renewal, ['active', 'waiting'], true)) return false;
        // A native renewal collects only under the consent it was reserved with (renewalAuthority).
        return isset($renewal->authority[DomainsRenewal::CONTEXT])
            || ($renewal->authority['generation'] ?? null) === self::autoPayGeneration($user);
    }

    public static function invoiceAutoPayDates(Invoice $invoice): array
    {
        $dates = [];
        foreach ($invoice->items as $item) {
            if ($item->reference_type !== (new Service)->getMorphClass()) continue;
            $service = $item->reference;
            if ($service && $service->user_id == $invoice->user_id && ($service->plan?->type ?? null) === 'recurring') {
                $dates[$service->id] = self::autoPayDates($service);
            }
        }
        return $dates;
    }

    /**
     * Settlement's half of a turn-on and pay, called by recordIntentPayment() under the user and invoice locks for
     * every payment it records on an invoice. The consent counts only for its own PaymentIntent: a success of that
     * intent with the consent's card marks it paid; its failure, or a success of any other payment, ends it.
     */
    public static function settleAutoPayConsent(User $user, $invoice, $intent, string $status): void
    {
        $key = self::AUTO_PAY_CONSENT_KEY . $invoice->id;
        $consent = json_decode(PaymentLock::lockedUserProperty($user, $key)?->value ?? 'null', true);
        if (!is_array($consent) || !in_array($status, ['succeeded', 'failed'], true) || ($consent['state'] ?? null) !== 'charging') return;
        $own = is_string($consent['id'] ?? null) && ($intent->metadata->ae_stripe_auto_pay_consent ?? null) === $consent['id'];
        if ($status === 'failed') {
            if ($own) $user->properties()->where('key', $key)->delete();
            return;
        }
        $agreement = is_int($consent['agreement_id'] ?? null) ? BillingAgreement::where('id', $consent['agreement_id'])
            ->where('user_id', $user->id)->first() : null;
        if (!$own || !$agreement || $agreement->external_reference !== ($intent->payment_method ?? null)) {
            $user->properties()->where('key', $key)->delete();
            return;
        }
        $user->properties()->updateOrCreate(['key' => $key], ['value' => json_encode(
            array_replace($consent, ['state' => 'paid', 'intent' => $intent->id]), JSON_THROW_ON_ERROR)]);
    }
}
