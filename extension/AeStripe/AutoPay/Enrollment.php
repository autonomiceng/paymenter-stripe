<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Attempt;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Index;

use App\Models\{BillingAgreement, Gateway, Service, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Turning Auto Pay on, off or to another card, and the email that confirms each change. */
final class Enrollment
{
    /** The caller holds the user lock. */
    private static function nextAutoPayGeneration(User $user): int
    {
        $next = Account::autoPayGeneration($user, lock: true) + 1;
        $user->properties()->updateOrCreate(['key' => Account::AUTO_PAY_GENERATION], ['value' => (string) $next]);
        return $next;
    }

    private static function rememberAutoPayCard(User $user, int $agreementId): void
    {
        $user->properties()->updateOrCreate(['key' => Account::AUTO_PAY_CARD], ['value' => json_encode([
            'user_id' => (int) $user->id, 'agreement_id' => $agreementId,
        ], JSON_THROW_ON_ERROR)]);
    }

    /**
     * On with the chosen card: links every recurring service to it, stores the consent record and queues the
     * "Auto Pay is on" email. The same card already on is the same enrollment: services are linked again, the record
     * stays and no second email goes out. Every On stops old renewal work. The caller holds the user row lock.
     */
    public static function enableAutoPay(User $user, int $agreementId, ?int $acceptedAt = null, string $version = Account::AUTO_PAY_CONSENT,
        array $extra = [], bool $cardChange = false): int
    {
        $gateway = Gateway::where('extension', 'AeStripe')->firstOrFail();
        $agreement = BillingAgreement::where('id', $agreementId)
            ->where('user_id', $user->id)->where('gateway_id', $gateway->id)->first();
        abort_unless($agreement, 403);
        Index::assertSavedMethodBindable($user, $agreement);
        Attempt::stopWaiting($user);
        self::rememberAutoPayCard($user, (int) $agreement->id);
        $generation = self::nextAutoPayGeneration($user);
        if ((Account::autoPayDefault($user, lock: true)['agreement_id'] ?? null) !== (int) $agreement->id) {
            $record = ['version' => $version, 'user_id' => (int) $user->id,
                'accepted_at' => $acceptedAt ?? time(), 'agreement_id' => (int) $agreement->id] + $extra;
            $user->properties()->updateOrCreate(['key' => Account::AUTO_PAY_PROPERTY], ['value' => json_encode($record, JSON_THROW_ON_ERROR)]);
            if ($cardChange) self::queueAutoPayCardMail($user, $agreement, $generation);
            else self::queueAutoPayOnMail($user, $agreement, $generation);
        }
        $services = 0;
        foreach (Account::autoPayServices($user) as $service) {
            if (($service->plan?->type ?? null) !== 'recurring' || $service->status === Service::STATUS_CANCELLED) continue;
            if ($service->billing_agreement_id != $agreement->id) $service->update(['billing_agreement_id' => (int) $agreement->id]);
            $service->properties()->where('key', Account::AUTO_PAY_PENDING)->delete();
            $services++;
        }
        return $services;
    }

    /**
     * The Auto Pay consent carried on a PaymentIntent ($metadata) turns Auto Pay on with the saved card $card in the
     * transaction that records the payment: the card save for a new card, settlement for a saved card's turn-on and
     * pay. Every refusal is checked first and none throws, because an exception here would roll back that record: the
     * words are not ours, the choice count moved since the consent (a newer choice), Auto Pay is already on, payments
     * are paused, or the card is not this customer's saved card here or is being removed. A refused consent leaves the
     * payment as it is, with Auto Pay off. The caller holds the user lock.
     */
    public static function enableFromPayment(User $user, string $card, object $metadata): void
    {
        $version = $metadata->ae_stripe_auto_pay ?? null;
        $generation = (string) ($metadata->ae_stripe_auto_pay_gen ?? '');
        $gateway = Gateway::where('extension', 'AeStripe')->first();
        if (!$gateway || !in_array($version, Account::AUTO_PAY_CONSENTS, true) || !preg_match('/\A\d+\z/', $generation)
            || !Bundled::gatewayEnabled() || !Bundled::bundledInactive()
            || (int) $generation !== Account::autoPayGeneration($user, lock: true) || Account::autoPayOn($user, lock: true)) return;
        $agreement = BillingAgreement::where('external_reference', $card)->where('user_id', $user->id)->where('gateway_id', $gateway->id)->first();
        $customer = $user->properties()->where('key', 'stripe_id')->first()?->value;
        if (!$agreement || Index::savedMethodUnavailable($user, $card, $customer, $gateway)) return;
        self::enableAutoPay($user, (int) $agreement->id, (int) ($metadata->ae_stripe_auto_pay_at ?? 0) ?: time(), $version);
    }

    /**
     * Off for the account, by the customer's switch or an opened dispute: stops waiting renewal retries, keeps the card
     * choice, deletes the consent record and unlinks every service, including links set per service. The caller holds
     * the user lock.
     */
    public static function disableAutoPay(User $user): void
    {
        $card = Account::autoPayDefault($user, lock: true)['agreement_id'] ?? null;
        if ($card) self::rememberAutoPayCard($user, $card);
        Attempt::stopWaiting($user);
        // Off is the latest word: any consent still waiting on a payment is now older and cannot turn it on.
        self::nextAutoPayGeneration($user);
        $user->properties()->where('key', Account::AUTO_PAY_PROPERTY)->delete();
        foreach (Account::autoPayServices($user) as $service) {
            $service->properties()->where('key', Account::AUTO_PAY_PENDING)->delete();
            if ($service->billing_agreement_id) $service->update(['billing_agreement_id' => null]);
        }
    }

    /**
     * Authenticated account switch, independent of paying any invoice. Off needs no consent. On links every recurring
     * service to the chosen card; off unlinks them all, including links set per service before the account switch.
     * Open invoices are never charged by this: native renewal charges happen only when an invoice is issued, and either
     * way the switch stops any waiting renewal retry. Stripe subscriptions keep their own billing.
     */
    public static function saveAutoPayDefault(Request $request)
    {
        $request->validate([
            'enabled' => 'sometimes|boolean',
            'agreement_id' => 'required_without:enabled|required_if:enabled,true|integer|min:1',
            'consent' => 'accepted_if:enabled,true',
            'version' => 'required_if:enabled,true|string',
        ]);
        if ($request->boolean('enabled') && !(Bundled::gatewayEnabled() && Bundled::bundledInactive())) {
            return response()->json(['message' => 'Payments are paused. Try again later or open a ticket.'], 409);
        }
        $change = fn () => ExtensionLocks::transaction('user:' . Auth::id(), function () use ($request) {
            $user = User::where('id', Auth::id())->firstOrFail();
            // A picker change alone saves a preference, never enables or disables any service.
            if ($request->input('enabled') === null) {
                $gateway = Gateway::where('extension', 'AeStripe')->firstOrFail();
                $agreement = BillingAgreement::where('id', $request->input('agreement_id'))
                    ->where('user_id', $user->id)->where('gateway_id', $gateway->id)->first();
                abort_unless($agreement, 403);
                Index::assertSavedMethodBindable($user, $agreement);
                self::rememberAutoPayCard($user, (int) $agreement->id);
                return response()->json(['ok' => true]);
            }
            if (!$request->boolean('enabled')) {
                self::disableAutoPay($user);
                return response()->json(['ok' => true, 'enabled' => false]);
            }
            abort_unless($request->boolean('consent') && $request->input('version') === Account::AUTO_PAY_CONSENT, 422);
            $services = self::enableAutoPay($user, (int) $request->input('agreement_id'));
            return response()->json(['ok' => true, 'enabled' => true, 'services' => $services]);
        });
        if ($request->input('enabled') !== null && !$request->boolean('enabled')) return $change();
        try {
            return Index::withSavedMethodBindingLock((int) Auth::id(), $change);
        } catch (\Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * Staff act on a customer's phone call. With Auto Pay on, every renewing service and the consent record move to the
     * chosen card; the customer's consent stays, the record names the staff member, and the customer gets an email
     * saying our team changed the card. With it off, only the card choice is saved, unless staff confirm the customer
     * agreed to Auto Pay on the call: then it turns on with that card, consent recorded as by phone via the staff
     * member at that time, and the customer gets the "Auto Pay is on" email.
     *
     * @return array{enabled: bool, turned_on: bool, services: int}
     */
    public static function staffSetAutoPayCard(User $user, BillingAgreement $agreement, int $staffId, bool $customerAgreed = false): array
    {
        abort_unless(!$customerAgreed || Bundled::gatewayEnabled() && Bundled::bundledInactive(), 409);
        return Index::withSavedMethodBindingLock((int) $user->id, fn () => ExtensionLocks::transaction('user:' . $user->id,
            function () use ($user, $agreement, $staffId, $customerAgreed) {
                $user = User::where('id', $user->id)->firstOrFail();
                $gateway = Gateway::where('extension', 'AeStripe')->firstOrFail();
                $agreement = BillingAgreement::where('id', $agreement->id)->where('user_id', $user->id)
                    ->where('gateway_id', $gateway->id)->first();
                abort_unless($agreement, 403);
                Index::assertSavedMethodBindable($user, $agreement);
                $current = Account::autoPayDefault($user, lock: true);
                if (!$current && !$customerAgreed) {
                    // On through services linked one by one: a saved preference would not move their charges, so ask for consent.
                    abort_unless(!Account::autoPayOn($user, lock: true), 409, 'Auto Pay is on through linked services. The customer must agree again.');
                    self::rememberAutoPayCard($user, (int) $agreement->id);
                    return ['enabled' => false, 'turned_on' => false, 'services' => 0];
                }
                if (!$current) {
                    $services = self::enableAutoPay($user, (int) $agreement->id, time(), Account::AUTO_PAY_CONSENT,
                        ['consent_via' => 'phone', 'consent_staff' => $staffId]);
                    return ['enabled' => true, 'turned_on' => true, 'services' => $services];
                }
                // Keep everything the consent record already says; only the card and who changed it are new.
                $kept = array_diff_key($current, array_flip(['version', 'user_id', 'accepted_at', 'agreement_id']));
                $services = self::enableAutoPay($user, (int) $agreement->id, (int) $current['accepted_at'], $current['version'],
                    ['card_set_by' => $staffId, 'card_set_at' => time()] + $kept, cardChange: true);
                return ['enabled' => true, 'turned_on' => false, 'services' => $services];
            }));
    }

    /** A removed card turns account Auto Pay off when it was the account card, and unlinks the services it paid. */
    public static function autoPayCardRemoved(User $user, int $agreementId): void
    {
        $value = $user->properties()->where('key', Account::AUTO_PAY_PROPERTY)->first()?->value;
        $record = $value ? json_decode($value, true) : null;
        if (is_array($record) && ($record['agreement_id'] ?? null) === $agreementId) {
            self::nextAutoPayGeneration($user);
            $user->properties()->where('key', Account::AUTO_PAY_PROPERTY)->delete();
        }
        $choice = $user->properties()->where('key', Account::AUTO_PAY_CARD)->first()?->value;
        if ($choice && (json_decode($choice, true)['agreement_id'] ?? null) === $agreementId) {
            $user->properties()->where('key', Account::AUTO_PAY_CARD)->delete();
        }
        foreach (Account::autoPayServices($user) as $service) {
            if ($service->billing_agreement_id == $agreementId) $service->update(['billing_agreement_id' => null]);
        }
    }

    /**
     * Every turn-on sends one email that confirms it: the card, what is charged and how to stop. It joins the turn-on's
     * transaction, so a rolled-back turn-on sends nothing, and delivery retries from the outbox.
     */
    private static function queueAutoPayOnMail(User $user, BillingAgreement $agreement, int $generation): void
    {
        // One source per Off-to-On transition, so the outbox keeps one email even if the turn-on is retried.
        self::queueAutoPayMail($user, 'on', $generation, __('Auto Pay is on'),
            __('Auto Pay is on. We charge :card for every renewal invoice. To stop, turn off Auto Pay in Payment methods.',
                ['card' => Account::autoPayCardLabel($agreement)]));
    }

    /** Staff moved Auto Pay to another card on the customer's request. One email per change. */
    private static function queueAutoPayCardMail(User $user, BillingAgreement $agreement, int $generation): void
    {
        self::queueAutoPayMail($user, 'card', $generation, __('Auto Pay card changed'),
            __('Our team changed your Auto Pay card to :card. We charge it for every renewal invoice. To change it or turn off Auto Pay, open Payment methods.',
                ['card' => Account::autoPayCardLabel($agreement)]));
    }

    private static function queueAutoPayMail(User $user, string $kind, int $generation, string $title, string $body): void
    {
        $identity = ['kind' => 'ae_stripe_auto_pay_mail:' . $kind, 'source' => 'user_' . $user->id . '_' . $kind . '_' . $generation];
        Outbox::queueMail($identity, [
            'user_id' => (int) $user->id, 'title' => $title, 'body' => $body,
            'url' => route('account.payment-methods'), 'link_label' => __('Open Payment methods'),
        ]);
    }
}
