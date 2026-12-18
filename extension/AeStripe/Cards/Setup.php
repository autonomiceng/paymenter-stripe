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
    public function __construct(private Settings $settings, private Client $client, private Customers $customers, private Saving $saving) {}

    public function createBillingAgreement($user)
    {
        if (!BundledGateway::takesPayments()) throw new DisplayException(Rules::PAUSED);
        abort_unless(Auth::id() == $user->id, 403);
        if (Rules::oneTimeOnly($user)) throw new DisplayException(Rules::ONE_TIME_ONLY);
        // Create or fetch a Stripe customer for this user, use detailed info based on setting
        $includeDetails = (bool) $this->settings->config('stripe_create_customers');
        $customer = $this->customers->createOrGetStripeCustomer($user, $includeDetails);

        $setupIntent = $this->accountSetupIntent($user, [
            'metadata' => [
                'user_id' => $user->id,
                'is_billing_agreement' => '1',
                'ae_stripe_gateway' => '1',
            ],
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
            'autoPayConsentVersion' => Account::AUTO_PAY_CONSENT, 'autoPayDefault' => Account::autoPayDefault($user)]);
    }

    public function setupAgreement(Request $request)
    {
        if (!BundledGateway::takesPayments()) return redirect()->route('account.payment-methods')->with('notification', ['type' => 'danger', 'message' => Rules::PAUSED]);
        $request->validate([
            'setup_intent' => 'required|string|regex:/^seti_[a-zA-Z0-9]{24,}$/|max:255',
        ]);

        $setupIntent = $this->client->request('get', '/setup_intents/' . $request->input('setup_intent'));

        $failed = fn () => redirect()->route('account.payment-methods')->with('notification', [
            'type' => 'danger',
            'message' => 'Could not add your payment method. Try again.',
        ]);
        if ($setupIntent->status !== 'succeeded') return $failed();
        // Validate if user id matches
        if (Auth::id() != $setupIntent->metadata->user_id) {
            abort(403, 'Unauthorized');
        }

        try {
            $saved = $this->saving->setupBillingAgreement($setupIntent);
            if (!$saved) return $failed();
        } catch (DisplayException | SavedMethodRetryException $e) {
            return redirect()->route('account.payment-methods')->with('notification', [
                'type' => 'danger', 'message' => $e->getMessage(),
            ]);
        }

        if (is_array($saved)) return redirect()->route('account.payment-methods')->with('notification', [
            'type' => 'success', 'message' => $saved['message'],
        ]);
        return redirect()->route('account.payment-methods')->with('notification', [
            'type' => 'success',
            'message' => Saving::ADDED,
        ]);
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
        ]);
        abort_unless($request->boolean('consent') && $request->input('version') === Saving::SAVE_CONSENT, 422);
        $user = User::findOrFail(Auth::id());
        if (Rules::oneTimeOnly($user)) return response()->json(['message' => Rules::ONE_TIME_ONLY], 409);
        $intent = $this->client->request('get', '/setup_intents/' . $request->input('intent'));
        abort_unless(($intent->metadata->user_id ?? null) == Auth::id()
            && ($intent->metadata->is_billing_agreement ?? null) === '1'
            && Customers::owns($user, $intent), 403);
        abort_unless(in_array($intent->status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true), 409);
        // Record the versioned terms and authenticated acceptance before confirmation.
        $this->client->request('post', '/setup_intents/' . $intent->id, ['metadata' => [
            'ae_stripe_setup_consent' => Saving::SAVE_CONSENT,
            'ae_stripe_setup_consent_at' => (string) time(),
            'ae_stripe_setup_consent_user' => (string) Auth::id(),
        ]]);
        try {
            $intent = $this->client->request('post', '/setup_intents/' . $intent->id . '/confirm', [
                'confirmation_token' => $request->input('confirmation_token'),
                'return_url' => route('extensions.gateways.ae-stripe.setup-agreement'), 'use_stripe_sdk' => 'true',
            ]);
        } catch (RequestException $e) {
            $code = ErrorRead::ofRequest($e)->code;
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
        $reserve = function (?string $completedKey = null) use ($user, $digest) {
            return ExtensionLocks::user($user->id, function () use ($user, $digest, $completedKey) {
                $owner = User::where('id', $user->id)->firstOrFail();
                $attempt = Claim::setup($owner);
                if ($attempt && $attempt->key !== $completedKey) {
                    abort_unless(isset($attempt->intent) || $attempt->digest === $digest, 409);
                    return $attempt;
                }
                return Claim::reserveSetup($owner, $digest);
            });
        };
        $attempt = $reserve();
        while (isset($attempt->intent)) {
            $intent = $this->client->request('get', '/setup_intents/' . $attempt->intent);
            if (in_array($intent->status, ['succeeded', 'canceled'], true)) {
                // Only rotate the terminal attempt we inspected; another opener may have advanced it.
                $attempt = $reserve($attempt->key);
                continue;
            }
            abort_unless($intent->customer === $data['customer']
                && ($intent->metadata->user_id ?? null) == $user->id
                && ($intent->metadata->is_billing_agreement ?? null) === '1'
                && ($intent->metadata->ae_stripe_gateway ?? null) === '1', 409);
            abort_unless(in_array($intent->status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true), 409);
            return $intent;
        }
        // Commit the retry key before HTTP. An ambiguous response must never create a second intent.
        abort_unless(Claim::live($attempt->created), 409);
        $intent = $this->client->request('post', '/setup_intents', $data, $attempt->key);
        ExtensionLocks::user($user->id, fn () => Claim::recordSetup($user, $attempt->key, $intent->id));
        return $intent;
    }
}
