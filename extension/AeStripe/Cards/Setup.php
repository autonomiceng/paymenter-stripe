<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\CardLimits;
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Rules;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Claim, Client, ErrorRead};
use Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException;

use App\Models\User;
use Illuminate\Http\Request;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException;
use Illuminate\Support\Facades\Auth;
use App\Exceptions\DisplayException;

/** Adding a payment method from the account page: Stripe setup, saving consent and the saved result. */
final class Setup
{
    private const VERIFY_EMAIL = 'Confirm your email to add a card.';

    public function __construct(private Settings $settings, private Client $client, private Customers $customers, private Saving $saving) {}

    private function verificationUrl(User $user): ?string
    {
        if (!config('settings.mail_must_verify') || $user->hasVerifiedEmail()
            || $user->invoices()->where('status', 'paid')->exists() || $user->services()->where('status', 'active')->exists()) return null;

        session()->flash('notification', ['type' => 'danger', 'message' => self::VERIFY_EMAIL]);
        return route('verification.notice');
    }

    public function createBillingAgreement($user, ?int $replaces = null)
    {
        if (!BundledGateway::takesPayments()) throw new DisplayException(Rules::PAUSED);
        abort_unless(Auth::id() == $user->id, 403);
        if (Rules::oneTimeOnly($user)) throw new DisplayException(Rules::ONE_TIME_ONLY);
        if ($replaces !== null && !Account::autoPayCharges($user, $replaces)) throw new DisplayException(Index::CHANGED_RETRY);
        CardLimits::checkNewCard($user->id);
        if ($url = $this->verificationUrl($user)) return $url;
        // Create or fetch a Stripe customer for this user, use detailed info based on setting
        $includeDetails = (bool) $this->settings->config('stripe_send_address');
        $customer = $this->customers->createOrGetStripeCustomer($user, $includeDetails);

        $setupIntent = $this->accountSetupIntent($user, [
            'metadata' => [
                'user_id' => $user->id,
                'is_billing_agreement' => '1',
                'ae_stripe_gateway' => '1',
            ] + ($replaces === null ? [] : ['ae_stripe_replaces' => (string) $replaces]),
            'usage' => 'off_session',
            'customer' => $customer->id,
            // Auto Pay charges a saved card or Link later, so the form offers only those.
            'allowed_payment_method_types' => ['card', 'link'],
        ]);

        // The page gets the setup's id only: the card is confirmed on the server (confirmSetup), never with a client secret in the page.
        return view('gateways.ae-stripe::billing-agreement', ['intent' => $setupIntent->id, 'type' => 'setup', 'stripePublishableKey' => $this->settings->config('stripe_publishable_key'),
            // Stripe Elements needs a currency even to save a card; the shop's default keeps its card brands and Link offer.
            'currency' => strtolower((string) config('settings.default_currency', 'usd')),
            'linkDisplay' => $this->settings->stripeLinkDisplay(), 'businessName' => $this->settings->stripeBusinessName(),
            'saveConsentVersion' => Saving::SAVE_CONSENT,
            'replaces' => $replaces, 'autoPay' => $replaces ? Account::autoPayConsent() : null]);
    }

    public function setupAgreement(Request $request)
    {
        $back = fn (string $message, string $type = 'danger') => redirect()->route('account.payment-methods')
            ->with('notification', ['type' => $type, 'message' => $message]);
        if (!BundledGateway::takesPayments()) return $back(Rules::PAUSED);
        $request->validate([
            'setup_intent' => 'required|string|regex:/^seti_[a-zA-Z0-9]{24,}$/|max:255',
        ]);

        try {
            $saved = $this->saving->setupBillingAgreement($request->input('setup_intent'), fromRedirect: true);
        } catch (DisplayException | SavedMethodRetryException $e) {
            return $back($e->getMessage());
        } catch (RequestException $e) {
            // The setup's webhook can still save the card.
            ErrorRead::report($e, 'Add card return');
            return $back("Could not confirm your payment method was saved. Refresh in two minutes and add it again only if it's missing.");
        }

        if (!$saved) return $back('Could not add your payment method. Try again.');
        return $back(is_array($saved) ? $saved['message'] : Saving::ADDED, 'success');
    }

    /**
     * Add card's one submit, so every card attempt passes the card limits: records the versioned consent, confirms the
     * setup with the card the browser collected as a confirmation token, and answers with its status. A card Stripe
     * declines counts as one failed attempt. Only a bank check gets the client secret, which Stripe.js needs to open it.
     */
    public function confirmSetup(Request $request)
    {
        if (!BundledGateway::takesPayments()) return response()->json(['message' => Rules::PAUSED], 409);
        $request->validate([
            'intent' => 'required|string|regex:/^seti_[a-zA-Z0-9]+$/|max:255',
            'confirmation_token' => 'required|string|regex:/^ctoken_[a-zA-Z0-9]+$/|max:255',
            'consent' => 'required|accepted',
            'replaces' => 'sometimes|integer|min:1',
        ]);
        abort_unless($request->boolean('consent') && $request->input('version') === Saving::SAVE_CONSENT, 422);
        $user = User::findOrFail(Auth::id());
        if (Rules::oneTimeOnly($user)) return response()->json(['message' => Rules::ONE_TIME_ONLY], 409);
        $replaces = $request->input('replaces');
        if ($replaces !== null && $request->input('auto_pay_version') !== Account::AUTO_PAY_CONSENT) {
            return response()->json(['message' => Account::AUTO_PAY_TERMS_CHANGED], 409);
        }
        $autoPay = Account::autoPayIntentConsent($user, $replaces !== null);
        if ($replaces !== null && !Account::autoPayCharges($user, (int) $replaces)) return response()->json(['message' => Index::CHANGED_RETRY], 409);
        if ($refusal = CardLimits::checkNewCard($user->id, $request)) return $refusal;
        if ($url = $this->verificationUrl($user)) return response()->json(['message' => self::VERIFY_EMAIL, 'redirect' => $url], 409);
        $intent = $this->client->request('get', '/setup_intents/' . $request->input('intent'));
        abort_unless(($intent->metadata->user_id ?? null) == Auth::id()
            && ($intent->metadata->is_billing_agreement ?? null) === '1'
            && Customers::owns($user, $intent), 403);
        abort_unless(($intent->metadata->ae_stripe_replaces ?? '') === (string) $replaces
            && in_array($intent->status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true), 409);
        // Record the versioned terms and authenticated acceptance before confirmation.
        $this->client->request('post', '/setup_intents/' . $intent->id, ['metadata' => [
            'ae_stripe_setup_consent' => Saving::SAVE_CONSENT,
            'ae_stripe_setup_consent_at' => (string) time(),
            'ae_stripe_setup_consent_user' => (string) Auth::id(),
            'ae_stripe_setup_consent_staff' => (string) Account::actingStaff(),
        ] + $autoPay]);
        try {
            $intent = $this->client->request('post', '/setup_intents/' . $intent->id . '/confirm', [
                'confirmation_token' => $request->input('confirmation_token'),
                'return_url' => route('extensions.gateways.ae-stripe.setup-agreement'), 'use_stripe_sdk' => 'true',
            ]);
        } catch (RequestException $e) {
            $code = $e->error->code;
            if ($e->error->unknown || ($e->error->type !== 'card_error' && !CardLimits::bankCheck($code))) throw $e;
            if (!CardLimits::bankCheck($code)) CardLimits::failed($request);
            // Stripe writes card errors for the customer, as Stripe.js showed them when the page confirmed.
            return response()->json(['message' => $e->error->cardMessage() ?: 'Could not save your payment method. Try again.'], 409);
        }
        // A failed bank check is counted by the setup_intent.setup_failed webhook. The secret cannot confirm other cards:
        // Stripe refuses a publishable-key confirm once the setup was confirmed with the secret key and a confirmation token.
        return response()->json(['status' => $intent->status,
            'client_secret' => $intent->status === 'requires_action' ? $intent->client_secret : null]);
    }

    private function accountSetupIntent($user, array $data)
    {
        $digest = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $reserve = function (?string $previousKey = null) use ($user, $digest) {
            return ExtensionLocks::user($user->id, function () use ($user, $digest, $previousKey) {
                $owner = User::where('id', $user->id)->firstOrFail();
                $attempt = Claim::setup($owner);
                // An unanswered request whose key expired starts over: a spare setup at Stripe has no consent and saves no card.
                if ($attempt && $attempt->key !== $previousKey && (isset($attempt->intent) || Claim::live($attempt->created))) {
                    abort_unless(isset($attempt->intent) || $attempt->digest === $digest, 409);
                    return $attempt;
                }
                return Claim::reserveSetup($owner, $digest);
            });
        };
        $attempt = $reserve();
        while (isset($attempt->intent)) {
            $intent = $this->client->request('get', '/setup_intents/' . $attempt->intent);
            if (!in_array($intent->status, ['succeeded', 'canceled'], true)) {
                abort_unless($intent->customer === $data['customer']
                    && ($intent->metadata->user_id ?? null) == $user->id
                    && ($intent->metadata->is_billing_agreement ?? null) === '1'
                    && ($intent->metadata->ae_stripe_gateway ?? null) === '1', 409);
                abort_unless(in_array($intent->status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true), 409);
                // The old card identifies a Replace for its whole lifetime. An Add has no old card.
                if (($intent->metadata->ae_stripe_replaces ?? null) === ($data['metadata']['ae_stripe_replaces'] ?? null)) return $intent;
            }
            // Only rotate the attempt we inspected; another opener may have advanced it.
            $attempt = $reserve($attempt->key);
        }
        // The retry key is committed before HTTP, so a lost answer is replayed. A late one cannot replace a newer claim.
        $intent = $this->client->request('post', '/setup_intents', $data, $attempt->key);
        ExtensionLocks::user($user->id, fn () => Claim::recordSetup($user, $attempt->key, $intent->id));
        return $intent;
    }
}
