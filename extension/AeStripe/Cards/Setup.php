<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\CardLimits;
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account;
use Paymenter\Extensions\Gateways\AeStripe\Payments\Rules;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Claim, Client};
use Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException;

use App\Models\User;
use Illuminate\Http\Request;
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

        // Return the client secret to the frontend to complete the setup
        return view('gateways.ae-stripe::billing-agreement', ['intent' => $setupIntent, 'type' => 'setup', 'stripePublishableKey' => $this->settings->config('stripe_publishable_key'),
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
        if ($setupIntent->status !== 'succeeded') {
            CardLimits::failed($request);
            return $failed();
        }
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

    public function setupConsent(Request $request)
    {
        if (!BundledGateway::takesPayments()) return response()->json(['message' => Rules::PAUSED], 409);
        $request->validate([
            'intent' => 'required|string|regex:/^seti_[a-zA-Z0-9]+$/|max:255',
            'consent' => 'required|accepted',
        ]);
        abort_unless($request->boolean('consent') && $request->input('version') === Saving::SAVE_CONSENT, 422);
        $user = User::findOrFail(Auth::id());
        if (Rules::oneTimeOnly($user)) return response()->json(['message' => Rules::ONE_TIME_ONLY], 409);
        $intent = $this->client->request('get', '/setup_intents/' . $request->input('intent'));
        abort_unless(($intent->metadata->user_id ?? null) == Auth::id()
            && ($intent->metadata->is_billing_agreement ?? null) === '1'
            && Customers::owns($user, $intent), 403);
        // Each Add card attempt records consent first, so an error left on the setup means the last card failed.
        if (!empty($intent->last_setup_error)) CardLimits::failed($request);
        if ($intent->status === 'requires_action') {
            abort_unless(($intent->metadata->ae_stripe_setup_consent ?? null) === Saving::SAVE_CONSENT
                && !empty($intent->metadata->ae_stripe_setup_consent_at)
                && ($intent->metadata->ae_stripe_setup_consent_user ?? null) == Auth::id(), 409);
            return response()->json(['ok' => true]);
        }
        abort_unless(in_array($intent->status, ['requires_payment_method', 'requires_confirmation']), 409);
        // Record the versioned terms and authenticated acceptance before confirmation.
        $this->client->request('post', '/setup_intents/' . $intent->id, ['metadata' => [
            'ae_stripe_setup_consent' => Saving::SAVE_CONSENT,
            'ae_stripe_setup_consent_at' => (string) time(),
            'ae_stripe_setup_consent_user' => (string) Auth::id(),
        ]]);
        return response()->json(['ok' => true]);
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
