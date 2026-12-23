<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, AttemptState, RenewalState, Rules};
use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;

use App\Exceptions\DisplayException;
use App\Models\{BillingAgreement, Invoice, Service, User};
use Illuminate\Support\Facades\DB;

/**
 * The account's Auto Pay state and the consent a payment carries to turn it on; the only reader and writer of the
 * ae_stripe_auto_pay and ae_stripe_auto_pay_pending tables.
 */
final class Account
{
    // Account scope: every recurring service, current and new. The sentence is in autoPayConsent().
    public const AUTO_PAY_CONSENT = 'auto_pay_account_v3';
    private const TABLE = 'ae_stripe_auto_pay';
    private const PENDING = 'ae_stripe_auto_pay_pending';
    private const NO_CONSENT = ['consent_version' => null, 'consented_at' => null, 'consent_generation' => null,
        'consent_staff_id' => null, 'card_set_by' => null, 'card_set_at' => null];
    public const AUTO_PAY_CHANGED = 'Auto Pay changed. Refresh the invoice before paying.';
    public const AUTO_PAY_TERMS_CHANGED = 'Auto Pay did not turn on. Refresh the page to review the current terms and try again.';

    /**
     * The one Auto Pay consent, shown word for word wherever Auto Pay can be turned on: the pay dialog here, and any
     * theme's saved-card box or turn-on dialog. A theme renders `text`, then a `terms_label` link to `terms_url` when
     * it is set, under a `label` box or button, and sends `version` back with the turn-on.
     *
     * @param  string|null  $card  "Visa •••• 4242", "your Link wallet", or null for a card being entered ("this card")
     * @return array{version: string, label: string, text: string, terms_label: string, terms_url: ?string}
     */
    public static function autoPayConsent(?string $card = null): array
    {
        $terms = trim((string) config('settings.tos', ''));
        return [
            'version' => self::AUTO_PAY_CONSENT,
            'label' => __('Turn on Auto Pay'),
            'text' => __('Charges :card for every renewal invoice. Turn off any time.',
                ['card' => $card ?? __('this card')]),
            'terms_label' => __('Terms'),
            'terms_url' => $terms === '' ? null : $terms,
        ];
    }

    /** Every turn-on checks that the customer saw the current words: the `version` the page sends back. */
    public static function assertConsentShown(mixed $version): void
    {
        if ($version !== self::AUTO_PAY_CONSENT) throw new DisplayException(self::AUTO_PAY_TERMS_CHANGED);
    }

    /** Whether the pay dialog offers "Turn on Auto Pay": only while it is off, allowed and this gateway takes card payments. */
    public static function autoPayOffered(User $user): bool
    {
        return BundledGateway::takesPayments() && !self::autoPayOn($user) && !Rules::oneTimeOnly($user);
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

    /**
     * The Auto Pay choice count, read when consent is given and checked again before that consent turns Auto Pay on.
     * Every Off and every turn-on moves it, so a payment that lands later never turns Auto Pay on over a newer choice.
     */
    public static function autoPayGeneration(User $user): int
    {
        return self::row($user)?->generation ?? 0;
    }

    /** The caller holds the user lock. */
    public static function nextAutoPayGeneration(User $user): int
    {
        $next = self::autoPayGeneration($user) + 1;
        self::save($user, ['generation' => $next]);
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

    /** Whether payment metadata (autoPayIntentConsent) carries an Auto Pay consent. */
    public static function autoPayOptIn(array $metadata): bool
    {
        return ($metadata['ae_stripe_auto_pay'] ?? '') !== '';
    }

    /** Whether two payments' metadata (autoPayIntentConsent) carry the same Auto Pay choice: none, or the same consent words under the same choice count. */
    public static function sameAutoPayConsent(array $metadata, array $other): bool
    {
        $choice = fn (array $consent) => [$consent['ae_stripe_auto_pay'] ?? '', $consent['ae_stripe_auto_pay_gen'] ?? ''];
        return $choice($metadata) === $choice($other);
    }

    /** A saved card or off-session saving consent alone never grants this scope. */
    public static function autoPayDefault(User $user): ?array
    {
        if (!$row = self::consented($user)) return null;
        return ['version' => $row->consentVersion, 'user_id' => (int) $user->id, 'accepted_at' => $row->consentedAt, 'agreement_id' => $row->cardId]
            + ($row->consentStaffId === null ? [] : ['consent_via' => 'phone', 'consent_staff' => $row->consentStaffId])
            + ($row->cardSetBy === null ? [] : ['card_set_by' => $row->cardSetBy, 'card_set_at' => $row->cardSetAt]);
    }

    /** The account's row while it holds a consent in our words for this customer's saved card here; null otherwise. */
    public static function consented(User $user): ?AccountRow
    {
        $row = self::row($user);
        return $row?->consentVersion === self::AUTO_PAY_CONSENT && self::ownCard($user, $row->cardId) ? $row : null;
    }

    /** The customer's saved choice, independent of charging consent; while Auto Pay is on, the card it charges. */
    public static function autoPayCard(User $user): ?int
    {
        $card = self::row($user)?->cardId;
        return self::ownCard($user, $card) ? $card : null;
    }

    public static function row(User $user): ?AccountRow
    {
        $row = DB::table(self::TABLE)->where('user_id', $user->id)->first();
        return $row ? AccountRow::from($row) : null;
    }

    private static function save(User $user, array $values): void { DB::table(self::TABLE)->updateOrInsert(['user_id' => $user->id], $values); }

    private static function ownCard(User $user, ?int $id): bool
    {
        $gateway = Settings::gatewayQuery()->first();
        return $id && $gateway && BillingAgreement::where('id', $id)->where('user_id', $user->id)->where('gateway_id', $gateway->id)->first();
    }

    /**
     * Consent to charge $agreementId, given at $acceptedAt (by phone when $staffId took it), recorded as choice
     * $generation; $cardSetBy staff moved it to this card. The only writer of consent: it sets every part at once.
     */
    public static function storeAutoPayConsent(User $user, int $agreementId, int $acceptedAt, int $generation, ?int $staffId = null,
        ?int $cardSetBy = null): void
    {
        self::save($user, ['card_id' => $agreementId, 'consent_version' => self::AUTO_PAY_CONSENT, 'consented_at' => $acceptedAt,
            'consent_generation' => $generation, 'consent_staff_id' => $staffId, 'card_set_by' => $cardSetBy,
            'card_set_at' => $cardSetBy === null ? null : time()]);
    }

    /** Staff move the customer's consent to another card: the acceptance stays; the card, its count and who moved it are new. */
    public static function storeStaffAutoPayCard(User $user, int $agreementId, int $generation, int $staffId): void
    {
        $consent = self::consented($user) ?? throw new \LogicException('Staff can move only a recorded Auto Pay consent.');
        self::storeAutoPayConsent($user, $agreementId, $consent->consentedAt, $generation, $consent->consentStaffId, $staffId);
    }

    /** Off keeps the card as the customer's choice. */
    public static function forgetAutoPayConsent(User $user): void { self::save($user, self::NO_CONSENT); }

    /**
     * A card pick alone, from the picker or staff with Auto Pay off. False, saving nothing, while a consent charges
     * another card: only a turn-on changes that card. A consent whose card is gone already reads off and goes with the pick.
     */
    public static function rememberAutoPayCard(User $user, int $agreementId): bool
    {
        if ($consent = self::consented($user)) return $consent->cardId === $agreementId;
        self::save($user, ['card_id' => $agreementId] + self::NO_CONSENT);
        return true;
    }

    /** A removed card stops being the choice and ends the consent that charges it, counted as a new choice. */
    public static function forgetAutoPayCard(User $user, int $agreementId): void
    {
        $row = self::row($user);
        if ($row?->cardId !== $agreementId) return;
        if ($row->consentedAt !== null) self::nextAutoPayGeneration($user);
        self::save($user, ['card_id' => null] + self::NO_CONSENT);
    }

    /** Card cleanup moves the choice, and the consent on it, from a removed duplicate to the kept card. */
    public static function moveAutoPayCard(User $user, int $from, int $to): void
    {
        DB::table(self::TABLE)->where('user_id', $user->id)->where('card_id', $from)->update(['card_id' => $to]);
    }

    public static function pendingAutoPay(Service $service): ?PendingRow
    {
        $row = DB::table(self::PENDING)->where('service_id', $service->id)->first();
        return $row ? new PendingRow((int) $row->service_id, (int) $row->user_id, (int) $row->consent_generation) : null;
    }

    public static function setPendingAutoPay(PendingRow $pending): void
    {
        DB::table(self::PENDING)->updateOrInsert(['service_id' => $pending->serviceId],
            ['user_id' => $pending->userId, 'consent_generation' => $pending->consentGeneration]);
    }

    public static function servicesPendingAutoPay() { return Service::whereIn('id', DB::table(self::PENDING)->select('service_id')); }
    public static function clearPendingAutoPay(Service $service) { return DB::table(self::PENDING)->where('service_id', $service->id)->delete(); }

    public static function clearPendingAutoPayIf(PendingRow $pending): int
    {
        return DB::table(self::PENDING)->where('service_id', $pending->serviceId)->where('user_id', $pending->userId)
            ->where('consent_generation', $pending->consentGeneration)->delete();
    }

    /** How the consent line names a saved method: "Visa •••• 4242" or "your Link wallet". */
    public static function autoPayCardLabel(BillingAgreement $agreement): string
    {
        if ($agreement->type === 'link') return __('your Link wallet');
        return preg_match('/^(.*?)\\s*\\*{4} ?([0-9]{4})$/', (string) $agreement->name, $card) ? ltrim($card[1] . ' •••• ' . $card[2]) : (string) $agreement->name;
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
     * renewal charge or retry is still planned for it and may go out, false otherwise. Auto Pay charges renewal invoices
     * when they are issued, so a new order's first invoice, or a renewal whose retries stopped, is paid by hand. Read only.
     */
    public static function autoPayCoversInvoice(Invoice $invoice): ?bool
    {
        $user = $invoice->user;
        if (!$user || !self::autoPayOn($user)) return null;
        $renewal = Attempt::schedule($user, $invoice);
        if (!in_array($renewal?->state, [RenewalState::Active, RenewalState::Waiting], true)) return false;
        // The retry job collects nothing while payments are paused, or while staff must check the payment it started.
        if (!BundledGateway::takesPayments() || Attempt::find($user, $invoice)?->state === AttemptState::Hold) return false;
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
