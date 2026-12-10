<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;
use Paymenter\Extensions\Gateways\AeStripe\SavedMethodRetryException;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Client\RequestException;
use App\Exceptions\DisplayException;

/** Adding a payment method from the account page: Stripe setup, saving consent and the saved result. */
final class Setup
{
    public function __construct(private Settings $settings, private Client $client, private Customers $customers, private Saving $saving) {}

    public function createBillingAgreement($user)
    {
        abort_unless(Bundled::gatewayEnabled(), 409);
        abort_unless(Auth::id() == $user->id, 403);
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
        abort_unless(Bundled::gatewayEnabled(), 409);
        $request->validate([
            'setup_intent' => 'required|string|regex:/^seti_[a-zA-Z0-9]{24,}$/|max:255',
        ]);

        $setupIntent = $this->client->request('get', '/setup_intents/' . $request->input('setup_intent'));

        if ($setupIntent->status !== 'succeeded') {
            return redirect()->route('account.payment-methods')->with('notification', [
                'type' => 'danger',
                'message' => 'Could not add your payment method. Try again.',
            ]);
        }
        // Validate if user id matches
        if (Auth::id() != $setupIntent->metadata->user_id) {
            abort(403, 'Unauthorized');
        }

        try {
            $saved = $this->saving->setupBillingAgreement($setupIntent);
            abort_unless($saved, 409);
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
            'message' => 'Payment method added successfully.',
        ]);
    }

    public function setupConsent(Request $request)
    {
        abort_unless(Bundled::gatewayEnabled(), 409);
        $request->validate([
            'intent' => 'required|string|regex:/^seti_[a-zA-Z0-9]+$/|max:255',
            'consent' => 'required|accepted',
            'version' => 'sometimes|string|in:' . implode(',', Saving::SAVE_CONSENTS),
        ]);
        abort_unless($request->boolean('consent'), 422);
        $version = $request->input('version') ?? 'off_session_v1';
        abort_unless(in_array($version, Saving::SAVE_CONSENTS, true), 422);
        $intent = $this->client->request('get', '/setup_intents/' . $request->input('intent'));
        $user = User::findOrFail(Auth::id());
        $customer = $user->properties()->where('key', 'stripe_id')->first()?->value;
        abort_unless(($intent->metadata->user_id ?? null) == Auth::id()
            && ($intent->metadata->is_billing_agreement ?? null) === '1'
            && $customer && ($intent->customer ?? null) === $customer, 403);
        if ($intent->status === 'requires_action') {
            abort_unless(in_array($intent->metadata->ae_stripe_setup_consent ?? null, Saving::SAVE_CONSENTS, true)
                && !empty($intent->metadata->ae_stripe_setup_consent_at)
                && ($intent->metadata->ae_stripe_setup_consent_user ?? null) == Auth::id(), 409);
            return response()->json(['ok' => true]);
        }
        abort_unless(in_array($intent->status, ['requires_payment_method', 'requires_confirmation']), 409);
        // Record the versioned terms and authenticated acceptance before confirmation.
        $this->client->request('post', '/setup_intents/' . $intent->id, ['metadata' => [
            'ae_stripe_setup_consent' => $version,
            'ae_stripe_setup_consent_at' => (string) time(),
            'ae_stripe_setup_consent_user' => (string) Auth::id(),
        ]]);
        return response()->json(['ok' => true]);
    }

    private function accountSetupIntent($user, array $data)
    {
        $property = 'ae_stripe_setup';
        $digest = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $reserve = function (?string $completedKey = null) use ($user, $property, $digest) {
            return ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $property, $digest, $completedKey) {
                $owner = User::where('id', $user->id)->firstOrFail();
                $stored = $owner->properties()->where('key', $property)->first()?->value;
                $attempt = $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : null;
                if ($attempt && $attempt['key'] !== $completedKey) {
                    abort_unless(isset($attempt['intent']) || $attempt['digest'] === $digest, 409);
                    return $attempt;
                }
                $attempt = ['key' => 'setup_' . bin2hex(random_bytes(16)), 'digest' => $digest, 'created' => time()];
                $owner->properties()->updateOrCreate(['key' => $property], ['value' => json_encode($attempt, JSON_THROW_ON_ERROR)]);
                return $attempt;
            });
        };
        $attempt = $reserve();
        while (isset($attempt['intent'])) {
            $intent = $this->client->request('get', '/setup_intents/' . $attempt['intent']);
            if (in_array($intent->status, ['succeeded', 'canceled'], true)) {
                // Only rotate the terminal attempt we inspected; another opener may have advanced it.
                $attempt = $reserve($attempt['key']);
                continue;
            }
            abort_unless($intent->customer === $data['customer']
                && ($intent->metadata->user_id ?? null) == $user->id
                && ($intent->metadata->is_billing_agreement ?? null) === '1'
                && ($intent->metadata->ae_stripe_gateway ?? null) === '1', 409);
            abort_unless(in_array($intent->status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true), 409);
            if (isset($data['allowed_payment_method_types'], $intent->payment_method_types)
                && !$this->client->matchesRequestedMethodTypes($intent->payment_method_types, $data['allowed_payment_method_types'])) {
                // An unfinished intent from an earlier release offers other methods. Replace it with the current set.
                try {
                    $canceled = $this->client->request('post', '/setup_intents/' . $intent->id . '/cancel');
                } catch (RequestException $error) {
                    if ($error->response->json('error.code') !== 'setup_intent_unexpected_state') throw $error;
                    // Another request may have completed or canceled this intent after our lookup.
                    $canceled = $this->client->request('get', '/setup_intents/' . $intent->id);
                    if (!in_array($canceled->status, ['succeeded', 'canceled'], true)) throw $error;
                }
                abort_unless(($canceled->id ?? null) === $intent->id
                    && in_array($canceled->status, ['succeeded', 'canceled'], true), 409);
                $attempt = $reserve($attempt['key']);
                continue;
            }
            return $intent;
        }
        // Commit the retry key before HTTP. An ambiguous response must never create a second intent.
        abort_unless(time() - $attempt['created'] < 23 * 3600, 409);
        $intent = $this->client->request('post', '/setup_intents', $data, $attempt['key']);
        ExtensionLocks::transaction('user:' . $user->id, function () use ($user, $property, $attempt, $intent) {
            $owner = User::where('id', $user->id)->firstOrFail();
            $current = json_decode($owner->properties()->where('key', $property)->first()->value, true, flags: JSON_THROW_ON_ERROR);
            abort_unless($current['key'] === $attempt['key'], 409);
            $owner->properties()->updateOrCreate(['key' => $property], ['value' => json_encode($attempt + ['intent' => $intent->id], JSON_THROW_ON_ERROR)]);
        });
        return $intent;
    }
}
