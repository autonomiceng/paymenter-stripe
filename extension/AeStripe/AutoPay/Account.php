<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Attempt;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;

use App\Models\{BillingAgreement, Invoice, Service, User};

/** The account's Auto Pay state and the consent a payment carries to turn it on; the only reader and writer of its records. */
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
    public const AUTO_PAY_PENDING = 'ae_stripe_auto_pay_pending';
    public const AUTO_PAY_CHANGED = 'Auto Pay changed. Refresh the invoice before paying.';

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
        return Bundled::takesPayments() && !self::autoPayOn($user);
    }

    /**
     * Auto Pay is on for the account with a default, or while any renewing service is linked to a saved method here.
     * Turning it on links every service to one card, so it is never offered over services already set one by one.
     */
    public static function autoPayOn(User $user): bool
    {
        if (self::autoPayDefault($user)) return true;
        $gateway = Settings::gatewayQuery()->first();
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
    public static function autoPayGeneration(User $user): int
    {
        return (int) ($user->properties()->where('key', self::AUTO_PAY_GENERATION)->first()?->value ?? 0);
    }

    /** The caller holds the user lock. */
    public static function nextAutoPayGeneration(User $user): int
    {
        $next = self::autoPayGeneration($user) + 1;
        $user->properties()->updateOrCreate(['key' => self::AUTO_PAY_GENERATION], ['value' => (string) $next]);
        return $next;
    }

    /**
     * An Auto Pay consent as PaymentIntent metadata, from the pay dialog or a saved card's turn-on and pay: the words'
     * version, when it was given, and the choice count then. Its payment turns Auto Pay on only while the count is
     * unchanged (Enrollment::enableFromPayment).
     */
    public static function autoPayIntentConsent(User $user, bool $autoPay): array
    {
        return ['ae_stripe_auto_pay' => $autoPay ? self::AUTO_PAY_CONSENT : '',
            'ae_stripe_auto_pay_at' => $autoPay ? (string) time() : '',
            'ae_stripe_auto_pay_gen' => $autoPay ? (string) self::autoPayGeneration($user) : ''];
    }

    /** A saved card or off-session saving consent alone never grants this scope. */
    public static function autoPayDefault(User $user): ?array
    {
        $record = self::read($user, self::AUTO_PAY_PROPERTY);
        if (!self::consentRecord($record, $user->id)) return null;
        $gateway = Settings::gatewayQuery()->first();
        $query = $gateway ? BillingAgreement::where('id', $record['agreement_id'])
            ->where('user_id', $user->id)->where('gateway_id', $gateway->id) : null;
        $agreement = $query?->first();
        return $agreement ? $record : null;
    }

    /** A consent record in our words, accepted by $userId, naming a card: the account record or a service's pending copy. */
    public static function consentRecord($record, $userId): bool
    {
        return is_array($record) && in_array($record['version'] ?? null, self::AUTO_PAY_CONSENTS, true)
            && ($record['user_id'] ?? null) == $userId && !empty($record['accepted_at']) && is_int($record['agreement_id'] ?? null);
    }

    /** The customer's saved choice, independent of charging consent. Older enabled accounts keep their card. */
    public static function autoPayCard(User $user): ?int
    {
        if ($default = self::autoPayDefault($user)) return $default['agreement_id'];
        $record = self::read($user, self::AUTO_PAY_CARD);
        if (!is_array($record)) return null;
        if (($record['user_id'] ?? null) != $user->id || !is_int($record['agreement_id'] ?? null)) return null;
        $gateway = Settings::gatewayQuery()->first();
        $query = $gateway ? BillingAgreement::where('id', $record['agreement_id'])->where('user_id', $user->id)
            ->where('gateway_id', $gateway->id) : null;
        return $query?->first() ? $record['agreement_id'] : null;
    }

    private static function read(User $user, string $key): mixed { return json_decode($user->properties()->where('key', $key)->first()?->value ?? 'null', true); }
    private static function write(User $user, string $key, array $record): void { $user->properties()->updateOrCreate(['key' => $key], ['value' => json_encode($record, JSON_THROW_ON_ERROR)]); }
    public static function storeAutoPayDefault(User $user, array $record): void { self::write($user, self::AUTO_PAY_PROPERTY, $record); }
    public static function forgetAutoPayDefault(User $user): void { $user->properties()->where('key', self::AUTO_PAY_PROPERTY)->delete(); }
    // The card is stored twice on purpose: Off deletes the consent record and keeps this choice, so the picker and the
    // next turn-on keep the customer's card. A picker change saves only the choice.
    public static function rememberAutoPayCard(User $user, int $agreementId): void { self::write($user, self::AUTO_PAY_CARD, ['user_id' => (int) $user->id, 'agreement_id' => $agreementId]); }

    /** A removed card leaves the consent record (counted as a new choice) and the card choice that name it. */
    public static function forgetAutoPayCard(User $user, int $agreementId): void
    {
        if ((self::read($user, self::AUTO_PAY_PROPERTY)['agreement_id'] ?? null) === $agreementId) {
            self::nextAutoPayGeneration($user);
            self::forgetAutoPayDefault($user);
        }
        if ((self::read($user, self::AUTO_PAY_CARD)['agreement_id'] ?? null) === $agreementId) $user->properties()->where('key', self::AUTO_PAY_CARD)->delete();
    }

    /** Card cleanup moves both records from a removed duplicate to the kept card. False when one names another user. */
    public static function moveAutoPayCard(User $user, int $from, int $to): bool
    {
        foreach ([self::AUTO_PAY_PROPERTY, self::AUTO_PAY_CARD] as $key) {
            $record = self::read($user, $key);
            if (($record['agreement_id'] ?? null) != $from) continue;
            if (($record['user_id'] ?? null) != $user->id) return false;
            $record['agreement_id'] = $to;
            self::write($user, $key, $record);
        }
        return true;
    }

    /** The user records an Auto Pay choice (on, off, another card) changes. */
    public static function autoPayChoiceKey(string $key): bool { return in_array($key, [self::AUTO_PAY_PROPERTY, self::AUTO_PAY_CARD, self::AUTO_PAY_GENERATION], true); }

    // A new service's inherited consent (the account record as JSON, plus its bind retries) until it binds. The If form
    // deletes it only while it still holds $value.
    public static function pendingAutoPay(Service $service): ?string { return $service->properties()->where('key', self::AUTO_PAY_PENDING)->first()?->value; }
    public static function setPendingAutoPay(Service $service, string $value): void { $service->properties()->updateOrCreate(['key' => self::AUTO_PAY_PENDING], ['value' => $value]); }
    public static function servicesPendingAutoPay() { return Service::whereHas('properties', fn ($query) => $query->where('key', self::AUTO_PAY_PENDING)); }
    public static function clearPendingAutoPay(Service $service) { return $service->properties()->where('key', self::AUTO_PAY_PENDING)->delete(); }
    public static function clearPendingAutoPayIf(Service $service, string $value) { return $service->properties()->where('key', self::AUTO_PAY_PENDING)->where('value', $value)->delete(); }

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
}
