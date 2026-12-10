<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentFact;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Saving;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Customers;
use Paymenter\Extensions\Gateways\AeStripe\Cards\AfterPayment;

use App\Exceptions\DisplayException;
use Illuminate\Http\Client\{ConnectionException, RequestException};
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** The customer pay page: the payment form, its confirmation and the bank return. */
final class Checkout
{
    public function __construct(private Settings $settings, private Client $client, private Customers $customers, private Intents $intents, private AfterPayment $afterPayment, private Commands $commands) {}

    public function pay($invoice, $total)
    {
        abort_unless(Bundled::gatewayEnabled(), 409);
        abort_unless(Auth::id() == $invoice->user_id, 403);
        try {
            [$attempt, $quote, $status] = PaymentLock::withPaymentLock($invoice, fn ($user, $current) => [
                Attempt::find($user, $current),
                (object) ['amount' => Ledger::paymentBalance($current, $held), 'hold' => $held, 'currency' => strtolower($current->currency_code)], $current->status,
            ]);
            if ($quote->hold && !$attempt?->intent_id) Rules::paymentPending(Commands::RETURN_HOLD);
            if ($status !== 'pending' || $quote->amount <= 0) throw new DisplayException('This invoice has no payment due. Refresh the invoice.');
            $intent = $attempt?->intent_id ? $this->client->request('get', '/payment_intents/' . $attempt->intent_id) : null;
        } catch (RequestException | ConnectionException $e) {
            $accessRefused = $e instanceof RequestException && in_array($e->response->status(), [401, 403], true);
            Rules::paymentPending($accessRefused ? Rules::paymentRefusalReason($e, $invoice)
                : 'We are checking the earlier payment. Refresh the invoice for its status.');
        } catch (\Throwable $e) {
            if (!PaymentLock::lockConflict($e)) throw $e;
            \Illuminate\Support\Facades\Log::warning('AeStripe Pay lock conflict', ['invoice_id' => $invoice->id]);
            throw new DisplayException('Could not prepare your payment. Try again.');
        }
        if ($intent && !Rules::paymentMatchesAttempt($intent, $invoice->user, $invoice, $attempt)) Rules::paymentPending();
        $outcome = $intent ? $this->intents->observeIntent($invoice, IntentFact::of($intent, $attempt->intent_id)) : null;
        if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
        if ($outcome === Outcome::Paid || $outcome === Outcome::Funds) {
            return view('gateways.ae-stripe::payment-status', ['message' => $outcome === Outcome::Paid
                ? 'Payment received. Refresh the invoice to check its status.' : 'Payment pending. Refresh the invoice to check its status.']);
        }
        if ($outcome === Outcome::Pending && $attempt->step !== null) {
            Rules::paymentPending('We are checking the earlier payment. Refresh the invoice for its status.');
        }
        // Only an authentication the customer still owes continues the earlier payment.
        if ($outcome !== Outcome::Action) $intent = null;
        if ($quote->hold && !$intent) Rules::paymentPending(Commands::RETURN_HOLD);
        // Do not fall back to an anonymous intent: saved methods require this customer.
        try {
            $customer = $this->customers->createOrGetStripeCustomer($invoice->user, (bool) $this->settings->config('stripe_create_customers'));
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('AeStripe customer setup failed', [
                'invoice_id' => $invoice->id, 'error' => get_class($e),
            ]);
            throw $e instanceof DisplayException ? $e : new DisplayException('Could not prepare your payment. Try again.');
        }
        if ($intent && $intent->customer !== $customer->id) Rules::paymentPending();
        // API assumptions must be verified against the pinned API version in a sandbox.
        // https://docs.stripe.com/api/customer_sessions/create
        // Removal is disabled: native agreements may still reference a removed method.
        // Redisplay is disabled: the theme lists saved methods beside this form, so Stripe shows only a new one.
        $session = null;
        try {
            $session = $this->client->request('post', '/customer_sessions', [
                'customer' => $customer->id,
                'components' => ['payment_element' => [
                    'enabled' => 'true',
                    'features' => [
                        'payment_method_redisplay' => 'disabled',
                        'payment_method_save' => 'disabled',
                        'payment_method_remove' => 'disabled',
                    ],
                ]],
            ]);
        } catch (RequestException | ConnectionException $e) {
            \Illuminate\Support\Facades\Log::warning('AeStripe customer session unavailable', [
                'invoice_id' => $invoice->id, 'http_status' => $e instanceof RequestException ? $e->response->status() : null,
            ]);
        }

        return view('gateways.ae-stripe::pay', [
            'invoice' => $invoice, 'total' => $total, 'intent' => $intent, 'quote' => $intent ?? $quote,
            'resuming' => $intent !== null,
            'paymentAmount' => Rules::paymentAmountLabel($intent ?? $quote, $invoice),
            'autoPayDates' => Account::invoiceAutoPayDates($invoice),
            'customerSessionSecret' => $session?->client_secret,
            'stripePublishableKey' => $this->settings->config('stripe_publishable_key'),
            'linkDisplay' => $this->settings->stripeLinkDisplay(),
            'businessName' => $this->settings->stripeBusinessName(),
            'autoPay' => Account::autoPayOffered($invoice->user) ? Account::autoPayConsent() : null,
        ]);
    }

    public function confirmPayment(Request $request)
    {
        abort_unless(Bundled::gatewayEnabled(), 409);
        $request->validate([
            'invoice' => 'required_with:confirmation_token|integer|min:1',
            'intent' => 'required_without:confirmation_token|string|regex:/^pi_[a-zA-Z0-9]+$/|max:255',
            'confirmation_token' => 'nullable|string|regex:/^ctoken_[a-zA-Z0-9]+$/|max:255',
            'amount' => 'required|integer|min:1', 'currency' => 'required_with:confirmation_token|alpha:ascii|size:3',
            'save' => 'required|boolean', 'auto_pay' => 'sometimes|boolean',
            'saved_notice' => 'nullable|string|regex:/^[a-f0-9]{32}$/',
        ]);
        $autoPay = $request->boolean('auto_pay');
        $save = $request->boolean('save');
        $token = $request->input('confirmation_token');
        $noticeToken = $request->input('saved_notice');
        try {
            if (!$token) $intent = $this->client->request('get', '/payment_intents/' . $request->input('intent'));
            $invoice = Invoice::findOrFail($request->input('invoice') ?? $intent->metadata->invoice_id ?? null);
            $customer = $invoice->user->properties()->where('key', 'stripe_id')->first()?->value;
            abort_unless(Auth::id() == $invoice->user_id && $customer, 403);
            $params = ['return_url' => route('extensions.gateways.ae-stripe.payment-return', ['invoice' => $invoice->id, 'saved_notice' => $noticeToken]), 'use_stripe_sdk' => 'true'];
            if ($token) {
                if ($autoPay && !$save) throw new DisplayException('Save this card to turn on Auto Pay.');
                if ($autoPay && !Account::autoPayOffered($invoice->user)) throw new DisplayException('Auto Pay changed. Refresh the invoice before paying.');
                $data = ['customer' => $customer, 'accepted_amount' => (int) $request->input('amount'),
                    'accepted_currency' => strtolower($request->input('currency')), 'metadata' => [
                        'ae_stripe_consent' => $save ? '1' : '0',
                        'ae_stripe_consent_at' => $save ? (string) time() : '',
                        'ae_stripe_consent_version' => $save ? Saving::SAVE_CONSENT : '',
                    ] + Account::autoPayIntentConsent($invoice->user, $autoPay)];
                [$command, $intent, $outcome] = $this->commands->checkoutIntent($invoice, $data, elements: true);
                if ($outcome === null) {
                    $options = ['setup_future_usage' => $save ? 'off_session' : 'none'];
                    $intent = $this->commands->confirmAttempt($invoice, $intent->id, $params + ['confirmation_token' => $token,
                        'payment_method_options' => ['card' => $options, 'link' => $options]], $command->key, outcome: $outcome);
                }
            } else {
                abort_unless((int) ($intent->metadata->invoice_id ?? 0) === (int) $invoice->id
                    && $intent->customer === $customer && ($intent->metadata->ae_stripe_gateway ?? null) === '1', 403);
                $fact = IntentFact::of($intent);
                $outcome = $this->intents->observeIntent($invoice, $fact);
                if ($outcome === Outcome::Declined) {
                    throw new \Paymenter\Extensions\Gateways\AeStripe\PaymentDeclinedException(
                        Rules::paymentFailureReason($fact->error->code ?? null, $fact->error->decline_code ?? null));
                }
                // Only a saved card's own Confirm after authentication is still owed here.
                $owed = $outcome === Outcome::Pending && ($intent->confirmation_method ?? null) === 'manual';
                if ($outcome === Outcome::Released || $outcome === Outcome::Pending && !$owed) throw new DisplayException('This payment was not completed. Refresh the invoice to try another payment.');
                abort_unless($save === (($intent->metadata->ae_stripe_consent ?? null) === '1')
                    && $autoPay === (($intent->metadata->ae_stripe_auto_pay ?? '') !== ''), 409);
                if ($owed) $intent = $this->commands->confirmAttempt($invoice, $intent->id, $params, expectedAmount: (int) $request->input('amount'), expectedCurrency: $intent->currency, outcome: $outcome);
            }
            if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
            if ($outcome === Outcome::Paid) $noticeToken = $this->afterPayment->saveConsentedMethod($intent, $noticeToken);
            return response()->json(['intent' => $intent->id, 'status' => $intent->status, 'saved_notice' => $noticeToken,
                'client_secret' => $outcome === Outcome::Action ? $intent->client_secret : null]);
        } catch (DisplayException $e) {
            return response()->json(['message' => $e->getMessage(), 'intent' => $intent->id ?? null,
                'declined' => $e instanceof \Paymenter\Extensions\Gateways\AeStripe\PaymentDeclinedException], 409);
        } catch (\PDOException | \Illuminate\Database\QueryException $e) {
            if (!$token || !$this->commands->paymentRetryReserved && !PaymentLock::lockConflict($e)) throw $e;
            report($e);
            return response()->json(['message' => $this->commands->paymentRetryReserved
                ? 'We are checking this payment automatically. Refresh the invoice for its status.'
                : 'Could not prepare your payment. Try again.'], 409);
        } catch (RequestException | ConnectionException $e) {
            return response()->json(['message' => 'Stripe is unavailable. We will check this payment automatically.'], 503);
        }
    }

    public function finishPayment(Request $request)
    {
        $noticeToken = $request->input('saved_notice');
        if (!is_string($noticeToken) || !preg_match('/\A[a-f0-9]{32}\z/', $noticeToken)) $noticeToken = null;
        // Keep a local invoice link even when Stripe cannot be reached on the bank return.
        $invoice = null;
        if ($request->input('invoice')) {
            $invoice = Invoice::findOrFail($request->input('invoice'));
            abort_unless(Auth::id() == $invoice->user_id, 403);
        }
        try {
            if (!Bundled::gatewayEnabled()) throw new DisplayException('Payments are paused. Try again later or open a ticket.');
            $id = $request->input('payment_intent');
            if (!is_string($id) || !preg_match('/^pi_[a-zA-Z0-9]+$/', $id)) throw new DisplayException('Could not check this payment. Open the invoice to check its status.');
            $intent = $this->client->request('get', '/payment_intents/' . $id);
            $owner = Invoice::findOrFail($intent->metadata->invoice_id ?? null);
            abort_unless(Auth::id() == $owner->user_id && (!$invoice || $invoice->id === $owner->id)
                && $intent->customer === $owner->user->properties()->where('key', 'stripe_id')->first()?->value
                && ($intent->metadata->ae_stripe_gateway ?? null) === '1', 403);
            $invoice = $owner;
            $secret = $request->input('payment_intent_client_secret');
            $fact = IntentFact::of($intent);
            if (!is_string($secret) || !is_string($intent->client_secret ?? null) || !hash_equals($intent->client_secret, $secret)) {
                // A link without Stripe's redirect binding may read status, but cannot change it.
                throw new DisplayException(match (Attempt::rule($fact)) {
                    Outcome::Paid => 'Payment received. Open the invoice to check its status.',
                    Outcome::Action, Outcome::Pending => 'This payment is not finished. Open the invoice to continue.',
                    Outcome::Declined, Outcome::Released => 'This payment was not completed. Choose another payment method on the invoice.',
                    default => 'Payment pending. Open the invoice to check its status.',
                });
            }
            $outcome = $this->intents->observeIntent($invoice, $fact);
            if ($outcome === Outcome::Pending && ($intent->confirmation_method ?? null) === 'manual') {
                // The observed native return claims the second Confirm with the command's frozen card and amount.
                $intent = $this->commands->confirmAttempt($invoice, $id, ['return_url' => route('extensions.gateways.ae-stripe.payment-return',
                    ['invoice' => $invoice->id, 'saved_notice' => $noticeToken]), 'use_stripe_sdk' => 'true'], outcome: $outcome);
            }
            if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
            if ($outcome === Outcome::Paid) $noticeToken = $this->afterPayment->saveConsentedMethod($intent, $noticeToken);
            if (in_array($outcome, [Outcome::Declined, Outcome::Released, Outcome::Pending], true)) throw new DisplayException('This payment was not completed. Choose another payment method on the invoice.');
            if ($outcome === Outcome::Action) throw new DisplayException('This payment still needs authentication. Open the invoice to finish it.');
            return redirect()->to($this->afterPayment->savedMethodDestination($invoice, $noticeToken));
        } catch (DisplayException $e) {
            $message = $e->getMessage();
        } catch (RequestException | ConnectionException $e) {
            $message = 'We are checking this payment automatically. Open the invoice for its status.';
        } catch (\Throwable $e) {
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) throw $e;
            report($e);
            $message = 'Could not finish checking this payment. Open the invoice to check its status.';
        }
        return view('gateways.ae-stripe::payment-return', ['message' => $message,
            'invoiceUrl' => $invoice ? route('invoices.show', $invoice) : route('invoices')]);
    }
}
