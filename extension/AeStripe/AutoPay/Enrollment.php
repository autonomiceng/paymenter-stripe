<?php

namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Rules};
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\Cards\{Customers, Details, Index, Removal, SavedCardCheck, Saving};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;

use App\Exceptions\DisplayException;
use App\Models\{BillingAgreement, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Turning Auto Pay on, off or to another card, and the email that confirms each change. */
final class Enrollment
{
    private const CARD_PICK_WHILE_ON = 'Auto Pay was turned on for this account with another card. Reload the page to change the Auto Pay card.';

    private const CARD_UNCHECKED = 'Stripe is unavailable. Your Auto Pay card did not change. Try again.';

    /**
     * On with the chosen card: links every recurring service to it, stores the consent and queues the "Auto Pay is on"
     * email, or with $cardSetBy, staff move the existing consent to the card and queue the card-changed email. The same
     * card already on is the same enrollment: services are linked again, the consent stays and no second email goes out.
     * Every On stops old renewal work. $consentStaffId: the staff member who took the consent by phone or gave
     * it while acting as the customer. The caller holds the user row lock.
     */
    public static function enableAutoPay(User $user, int $agreementId, ?int $acceptedAt = null, ?int $consentStaffId = null,
        ?int $cardSetBy = null): int
    {
        if (Rules::oneTimeOnly($user)) throw new DisplayException(Rules::ONE_TIME_ONLY);
        return self::enroll($user, self::bindableCard($user, $agreementId), $acceptedAt, $consentStaffId, $cardSetBy);
    }

    /** The caller checked account policy, ownership and binding availability under this same user lock. */
    private static function enroll(User $user, BillingAgreement $agreement, ?int $acceptedAt = null, ?int $consentStaffId = null,
        ?int $cardSetBy = null): int
    {
        Attempt::stopWaiting($user);
        $generation = Account::nextAutoPayGeneration($user);
        $current = Account::autoPayDefault($user);
        if (($current['agreement_id'] ?? null) !== (int) $agreement->id) {
            if ($cardSetBy !== null) {
                Account::storeStaffAutoPayCard($user, (int) $agreement->id, $generation, $cardSetBy);
                self::queueAutoPayCardMail($user, $agreement, $generation);
            } else {
                Account::storeAutoPayConsent($user, (int) $agreement->id, $acceptedAt ?? time(), $generation, $consentStaffId);
                self::queueAutoPayOnMail($user, $agreement, $generation, changed: $current !== null);
            }
        }
        $services = 0;
        foreach (Account::recurringServices($user) as $service) {
            if ($service->billing_agreement_id != $agreement->id) $service->update(['billing_agreement_id' => (int) $agreement->id]);
            Account::clearPendingAutoPay($service);
            $services++;
        }
        return $services;
    }

    /**
     * The Auto Pay consent carried on a PaymentIntent ($metadata) turns Auto Pay on with the saved card $card in the
     * transaction that records the payment: the card save for a new card, settlement for a saved card's turn-on and
     * pay. Every refusal is checked first and none throws, because an exception here would roll back that record: the
     * words are not ours, the choice count moved since the consent (a newer choice), Auto Pay is already on, payments
     * are paused, the account is one-time-only, or the card is not this customer's saved card here or is being removed.
     * A refused consent leaves the payment as it is, with Auto Pay off. The caller holds the user lock.
     */
    public static function enableFromPayment(User $user, string $card, object $metadata): void
    {
        if (($metadata->ae_stripe_auto_pay ?? null) !== Account::AUTO_PAY_CONSENT) return;
        $generation = (string) ($metadata->ae_stripe_auto_pay_gen ?? '');
        $gateway = Settings::gatewayQuery()->first();
        if (!$gateway || !preg_match('/\A\d+\z/', $generation) || !BundledGateway::takesPayments()
            || (int) $generation !== Account::autoPayGeneration($user) || Account::autoPayOn($user) || Rules::oneTimeOnly($user)) return;
        $agreement = BillingAgreement::where('external_reference', $card)->where('user_id', $user->id)->where('gateway_id', $gateway->id)->first();
        $customer = Customers::id($user);
        if (!$agreement || Index::savedMethodUnavailable($user, $card, $customer, $gateway)) return;
        // The agreement lookup can ignore case. The card index compares exact references.
        if ($card !== $agreement->external_reference) Index::assertSavedMethodBindable($user, $agreement);
        self::enroll($user, $agreement, (int) ($metadata->ae_stripe_auto_pay_at ?? 0) ?: time(),
            (int) ($metadata->ae_stripe_auto_pay_staff ?? 0) ?: null);
    }

    /** Under the binding and user locks. Only the choice that was shown can authorize removing the old card. */
    public static function replaceCard(User $user, int $replaces, BillingAgreement $next, Removal $removal, object $consent): ?array
    {
        if (($consent->ae_stripe_auto_pay ?? null) !== Account::AUTO_PAY_CONSENT || empty($consent->ae_stripe_auto_pay_at)
            || (string) ($consent->ae_stripe_auto_pay_gen ?? '') !== (string) Account::autoPayGeneration($user)
            || !Account::autoPayCharges($user, $replaces) || !BundledGateway::takesPayments() || Rules::oneTimeOnly($user)) return null;
        $old = self::bindableCard($user, $replaces);
        if ($old->id == $next->id) return null;
        $services = self::enroll($user, $next, (int) $consent->ae_stripe_auto_pay_at, (int) ($consent->ae_stripe_auto_pay_staff ?? 0) ?: null);
        $removal->afterReplacement($user, $old, $next->id);
        $message = __('Your next renewal charges :card.', ['card' => self::cardInWords($next)]);
        return compact('services', 'message');
    }

    /**
     * Off for the account, by the customer's switch or an opened dispute: stops waiting renewal retries, keeps the card
     * choice, deletes the consent record and unlinks every service, including links set per service. $actorId turned it
     * off, null for a dispute. The caller holds the user lock.
     */
    public static function disableAutoPay(User $user, ?int $actorId, string $reason): void
    {
        Attempt::stopWaiting($user);
        // Off is the latest word: any consent still waiting on a payment is now older and cannot turn it on.
        Account::nextAutoPayGeneration($user);
        Account::forgetAutoPayConsent($user, $actorId, $reason);
        foreach (Account::autoPayServices($user) as $service) {
            Account::clearPendingAutoPay($service);
            if ($service->billing_agreement_id) $service->update(['billing_agreement_id' => null]);
        }
    }

    /** Off from the customer's switch or another extension, under the user lock. */
    public static function turnOffAutoPay(User $user): void
    {
        ExtensionLocks::user($user->id, fn () => self::disableAutoPay(User::where('id', $user->id)->firstOrFail(),
            Account::actor(), Account::TURNED_OFF));
    }

    /**
     * Authenticated account switch, independent of paying any invoice. Off needs no consent. On links every recurring
     * service to the chosen card; off unlinks them all, including links set per service before the account switch.
     * Open invoices are never charged by this: native renewal charges happen only when an invoice is issued, and either
     * way the switch stops any waiting renewal retry. TurnOn::turnOnAutoPayAndPay is the call that turns it on and pays
     * the open invoices the customer chose. Stripe subscriptions keep their own billing.
     */
    public static function saveAutoPayDefault(Request $request, Saving $saving, Removal $removal)
    {
        $request->validate([
            'enabled' => 'sometimes|boolean',
            'agreement_id' => 'required_without:enabled|required_if:enabled,true|integer|min:1',
            'consent' => 'accepted_if:enabled,true',
            'version' => 'required_if:enabled,true|string',
            'replaces' => 'sometimes|integer|min:1|different:agreement_id|prohibited_unless:enabled,true',
        ]);
        if ($request->input('enabled') !== null && !$request->boolean('enabled')) {
            self::turnOffAutoPay(User::where('id', Auth::id())->firstOrFail());
            return response()->json(['ok' => true, 'enabled' => false]);
        }
        if ($request->boolean('enabled') && !BundledGateway::takesPayments()) {
            return response()->json(['message' => Rules::PAUSED], 409);
        }
        $change = fn () => ExtensionLocks::user(Auth::id(), function () use ($request) {
            $user = User::where('id', Auth::id())->firstOrFail();
            // A picker change alone saves a preference while Auto Pay is off, never enables or disables any service.
            if ($request->input('enabled') === null) {
                $agreement = self::bindableCard($user, $request->input('agreement_id'));
                if (!Account::rememberAutoPayCard($user, (int) $agreement->id, Account::actor())) return response()->json(['message' => self::CARD_PICK_WHILE_ON], 409);
                return response()->json(['ok' => true]);
            }
            abort_unless($request->boolean('consent'), 422);
            Account::assertConsentShown($request->input('version'));
            $services = self::enableAutoPay($user, (int) $request->input('agreement_id'), consentStaffId: Account::actingStaff());
            return response()->json(['ok' => true, 'enabled' => true, 'services' => $services]);
        });
        try {
            if ($request->input('replaces') !== null) {
                $change = fn () => self::replaceSavedCard($request, $saving, $removal);
            }
            return Index::withSavedMethodBindingLock((int) Auth::id(), $change);
        } catch (\Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException | DisplayException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /** The saved-method lock spans verification at Stripe. A newer Auto Pay choice during that read wins. */
    private static function replaceSavedCard(Request $request, Saving $saving, Removal $removal)
    {
        abort_unless($request->boolean('enabled') && $request->boolean('consent'), 422);
        Account::assertConsentShown($request->input('version'));
        $user = User::where('id', Auth::id())->firstOrFail();
        $old = (int) $request->input('replaces');
        $consent = (object) Account::autoPayIntentConsent($user, true);
        $next = self::bindableCard($user, $request->input('agreement_id'));
        if (!Account::autoPayCharges($user, $old)) throw new DisplayException(Index::CHANGED_RETRY);
        $check = $saving->checkSavedCard($user, $next);
        if ($check === SavedCardCheck::Unknown) return response()->json(['message' => self::CARD_UNCHECKED], 503);
        if ($check !== SavedCardCheck::Usable) throw new DisplayException(Index::CHANGED_RETRY);
        $result = ExtensionLocks::user($user->id, fn () => self::replaceCard(User::findOrFail($user->id), $old,
            self::bindableCard($user, $next->id), $removal, $consent));
        if (!$result) throw new DisplayException(Index::CHANGED_RETRY);
        return response()->json(['ok' => true, 'enabled' => true] + $result);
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
        abort_unless(!$customerAgreed || BundledGateway::takesPayments(), 409, Rules::PAUSED);
        return Index::withSavedMethodBindingLock((int) $user->id, fn () => ExtensionLocks::user($user->id,
            function () use ($user, $agreement, $staffId, $customerAgreed) {
                $user = User::where('id', $user->id)->firstOrFail();
                $agreement = self::bindableCard($user, $agreement->id);
                $current = Account::autoPayDefault($user);
                if (!$current && !$customerAgreed) {
                    // On through services linked one by one: a saved preference would not move their charges, so ask for consent.
                    abort_unless(!Account::autoPayOn($user), 409, 'Auto Pay is on through linked services. The customer must agree again.');
                    Account::rememberAutoPayCard($user, (int) $agreement->id, $staffId);
                    return ['enabled' => false, 'turned_on' => false, 'services' => 0];
                }
                if (Rules::oneTimeOnly($user)) throw new DisplayException(Rules::ONE_TIME_ONLY);
                $services = $current ? self::enroll($user, $agreement, cardSetBy: $staffId)
                    : self::enroll($user, $agreement, time(), consentStaffId: $staffId);
                return ['enabled' => true, 'turned_on' => !$current, 'services' => $services];
            }));
    }

    /** The customer's saved card here, which Auto Pay may bind: 403 for any other card, a retry while it is being removed. */
    private static function bindableCard(User $user, mixed $agreementId): BillingAgreement
    {
        $agreement = BillingAgreement::where('id', $agreementId)->where('user_id', $user->id)
            ->where('gateway_id', Settings::gatewayQuery()->firstOrFail()->id)->first();
        abort_unless($agreement, 403);
        Index::assertSavedMethodBindable($user, $agreement);
        return $agreement;
    }

    /** A removed card turns account Auto Pay off when it was the account card, and unlinks the services it paid. */
    public static function autoPayCardRemoved(User $user, int $agreementId): void
    {
        Account::forgetAutoPayCard($user, $agreementId);
        foreach (Account::autoPayServices($user) as $service) {
            if ($service->billing_agreement_id == $agreementId) $service->update(['billing_agreement_id' => null]);
        }
    }

    /**
     * Every turn-on, and every other card the customer picks while on, sends one email that confirms it: the card, what is
     * charged and how to stop. It joins the turn-on's transaction, so a rolled-back turn-on sends nothing, and delivery
     * retries from the outbox.
     */
    private static function queueAutoPayOnMail(User $user, BillingAgreement $agreement, int $generation, bool $changed): void
    {
        // One source per choice, so the outbox keeps one email even if the turn-on is retried.
        self::queueAutoPayMail($user, 'on', $generation, $changed ? __('Auto Pay card changed') : __('Auto Pay is on'),
            self::autoPayInWords($agreement));
    }

    /** Staff moved Auto Pay to another card. One email per change. */
    private static function queueAutoPayCardMail(User $user, BillingAgreement $agreement, int $generation): void
    {
        self::queueAutoPayMail($user, 'card', $generation, __('Auto Pay card changed'),
            __('Our team changed it.') . ' ' . self::autoPayInWords($agreement));
    }

    private static function autoPayInWords(BillingAgreement $agreement): string
    {
        return __('Every renewal invoice is now charged to :card. You can turn Auto Pay off in Payment methods.',
            ['card' => self::cardInWords($agreement)]);
    }

    private static function cardInWords(BillingAgreement $agreement): string
    {
        return Details::endingIn($agreement->name) ?? Account::autoPayCardLabel($agreement);
    }

    private static function queueAutoPayMail(User $user, string $kind, int $generation, string $title, string $body): void
    {
        $identity = ['kind' => 'ae_stripe_auto_pay_mail:' . $kind, 'source' => 'user_' . $user->id . '_' . $kind . '_' . $generation];
        Outbox::queueNoticeAndMail($identity, [
            'user_id' => (int) $user->id, 'title' => $title, 'body' => $body,
            'url' => route('account.payment-methods'), 'link_label' => __('Open Payment methods'),
        ]);
    }
}
