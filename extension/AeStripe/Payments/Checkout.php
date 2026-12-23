<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\Stripe\{ErrorRead, IntentFact, Money};
use Paymenter\Extensions\Gateways\AeStripe\{BankCheckException, BundledGateway, CardLimits};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Account;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Saving;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;
use Paymenter\Extensions\Gateways\AeStripe\Cards\Customers;
use Paymenter\Extensions\Gateways\AeStripe\Cards\AfterPayment;

use App\Exceptions\DisplayException;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException;
use App\Models\{BillingAgreement, Invoice};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** The customer pay page: the payment form, its confirmation and the bank return. */
final class Checkout
{
    private const NOT_PREPARED = 'Could not prepare your payment. Try again.';
    private const CHOOSE_ANOTHER = 'This payment was not completed. Choose another payment method on the invoice.';
    private const BANK_CHECK = 'Your bank needs you to confirm this payment.';
    private const BANK_CHECK_SCRIPT = __DIR__ . '/../resources/js/bank-check.js';

    public function __construct(private Settings $settings, private Client $client, private Customers $customers, private Intents $intents, private AfterPayment $afterPayment, private Commands $commands) {}

    /**
     * A saved-card Pay whose bank asks the customer to confirm it. Only the invoice's customer paying now gets the check
     * on the same payment (resources/js/bank-check.js). A Livewire page's response opens it, which keeps every message
     * beside the card, and the confirm route then sends the Confirm the check allows or records the refusal, as it does
     * for the card form. A JSON caller such as Pay and turn on Auto Pay gets it in the refusal (BankCheckException), opens
     * it and then continues that payment by its intent (continueBankCheck). Anyone else gets the refusal alone.
     */
    public function bankCheck($invoice, object $intent, PaymentRequest $request, BillingAgreement $card): BankCheckException
    {
        if (!Commands::ownerPays($invoice, $request)) return new BankCheckException(self::BANK_CHECK);
        $check = ['key' => $this->settings->config('stripe_publishable_key'), 'secret' => $intent->client_secret,
            'url' => route('extensions.gateways.ae-stripe.confirm'), 'csrf' => csrf_token(),
            'paid' => route('invoices.show', $invoice) . '?checkPayment=true', 'card' => $card->ulid,
            // This Pay's own saving and Auto Pay choice: the confirm route refuses one the payment did not start with.
            'body' => ['invoice' => (int) $invoice->id, 'intent' => $intent->id, 'amount' => (int) $intent->amount,
                'save' => ($request->metadata['ae_stripe_consent'] ?? null) === '1', 'auto_pay' => Account::autoPayOptIn($request->metadata)]];
        if (!$page = \Livewire\Livewire::current()) return new BankCheckException(self::BANK_CHECK, $check);
        \Livewire\store($page)->set('aeStripeBankCheck', true);
        // Livewire runs this after the response.
        $page->js("(async () => {\n" . file_get_contents(\Paymenter\Extensions\Gateways\AeStripe\AeStripe::FORM_SCRIPT)
            . file_get_contents(self::BANK_CHECK_SCRIPT) . "\nawait finishBankCheck("
            . json_encode($check, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ', () => $wire.selectedMethod);' . "\n})()");
        return new BankCheckException(self::BANK_CHECK);
    }

    /** The bank's own prompt asks for the check, so the Pay that opens it drops core's toast of this refusal (AeStripe page hooks). */
    public static function withoutBankCheckToast(object $component): void
    {
        if (!\Livewire\store($component)->get('aeStripeBankCheck')) return;
        $toast = ['name' => 'notify', 'params' => [['message' => self::BANK_CHECK, 'type' => 'error']]];
        \Livewire\store($component)->set('dispatched', array_values(array_filter(\Livewire\store($component)->get('dispatched', []),
            fn ($event) => $event->serialize() !== $toast)));
    }

    /** The invoices that take no card until staff check a payment, by our own records: invoice id => Pay's words. The number of reads does not grow with the list. */
    public function cardRefusals(iterable $invoices): array
    {
        $invoices = collect($invoices)->keyBy('id');
        $attempts = Attempt::statesFor($invoices);
        return collect(Ledger::receiptPostingFactsFor($invoices))->filter(fn ($facts, $id) => Rules::needsReview($attempts[$id] ?? null, $facts['hold']))->map(fn () => Rules::REVIEW)->all();
    }

    public function pay($invoice, $total)
    {
        if (!BundledGateway::takesPayments()) throw new DisplayException(Rules::PAUSED);
        abort_unless(Auth::id() == $invoice->user_id, 403);
        try {
            [$attempt, $quote, $status] = PaymentLock::withPaymentLock($invoice, fn ($user, $current) => [
                Attempt::find($user, $current),
                (object) ['amount' => Ledger::paymentBalance($current, $held), 'hold' => $held, 'currency' => strtolower($current->currency_code)], $current->status,
            ]);
            // A payment at Stripe is read first: its answer can end a staff hold.
            if (!$attempt?->intent_id && Rules::needsReview($attempt, $quote->hold)) Rules::paymentReconcileMessage();
            if ($status !== 'pending' || $quote->amount <= 0) throw new DisplayException(Rules::NO_PAYMENT_DUE);
            $intent = $attempt?->intent_id ? $this->client->request('get', '/payment_intents/' . $attempt->intent_id) : null;
        } catch (RequestException $e) {
            $error = ErrorRead::ofRequest($e);
            Rules::paymentPending($error->accessRefused() ? Rules::paymentFailureReason($error, $invoice)
                : Rules::CHECKING_EARLIER);
        } catch (\Throwable $e) {
            if (!PaymentLock::lockConflict($e)) throw $e;
            \Illuminate\Support\Facades\Log::warning('AeStripe Pay lock conflict', ['invoice_id' => $invoice->id]);
            throw new DisplayException(self::NOT_PREPARED);
        }
        if ($intent && !Rules::paymentMatchesAttempt($intent, $invoice->user, $invoice, $attempt)) Rules::paymentPending();
        $fact = $intent ? IntentFact::of($intent, $attempt->intent_id) : null;
        $outcome = $fact ? $this->intents->observeIntent($invoice, $fact) : null;
        if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
        if ($outcome === Outcome::Paid || $outcome === Outcome::Funds) {
            return view('gateways.ae-stripe::payment-status', ['message' => $outcome === Outcome::Paid
                ? 'Payment received. Refresh the invoice to check its status.' : Rules::PROCESSING]);
        }
        // The form opens beside a saved card's bank check that passed: its submit cancels that payment first.
        if ($outcome === Outcome::Pending && $attempt->step !== null && !Attempt::authenticated($attempt, $fact)) {
            Rules::paymentPending(Rules::CHECKING_EARLIER);
        }
        // Only an authentication the customer still owes on an earlier form continues that payment. A saved card's opens
        // again from its own Pay, so this form takes a new card and its submit cancels the saved card's payment.
        if ($outcome !== Outcome::Action || $attempt->agreement_id !== null) $intent = null;
        if ($quote->hold && !$intent) Rules::paymentReconcileMessage();
        // Do not fall back to an anonymous intent: saved methods require this customer.
        try {
            $customer = $this->customers->createOrGetStripeCustomer($invoice->user, (bool) $this->settings->config('stripe_create_customers'));
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('AeStripe customer setup failed', [
                'invoice_id' => $invoice->id, 'error' => get_class($e),
            ]);
            throw $e instanceof DisplayException ? $e : new DisplayException(self::NOT_PREPARED);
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
        } catch (RequestException $e) {
            \Illuminate\Support\Facades\Log::warning('AeStripe customer session unavailable', ['invoice_id' => $invoice->id] + ErrorRead::ofRequest($e)->context());
        }

        return view('gateways.ae-stripe::pay', [
            'invoice' => $invoice, 'total' => $total, 'intent' => $intent, 'quote' => $intent ?? $quote,
            'resuming' => $intent !== null,
            'paymentAmount' => Money::display(($intent ?? $quote)->amount, ($intent ?? $quote)->currency, $invoice),
            'autoPayDates' => Account::invoiceAutoPayDates($invoice),
            'customerSessionSecret' => $session?->client_secret,
            'stripePublishableKey' => $this->settings->config('stripe_publishable_key'),
            'linkDisplay' => $this->settings->stripeLinkDisplay(),
            'businessName' => $this->settings->stripeBusinessName(),
            'autoPay' => Account::autoPayOffered($invoice->user) ? Account::autoPayConsent() : null,
            'saveOffered' => !Rules::oneTimeOnly($invoice->user),
        ]);
    }

    public function confirmPayment(Request $request)
    {
        if (!BundledGateway::takesPayments()) return response()->json(['message' => Rules::PAUSED], 409);
        $request->validate([
            'invoice' => 'required_with:confirmation_token|integer|min:1',
            'intent' => 'required_without:confirmation_token|string|regex:/^pi_[a-zA-Z0-9]+$/|max:255',
            'confirmation_token' => 'nullable|string|regex:/^ctoken_[a-zA-Z0-9]+$/|max:255',
            'amount' => 'required|integer|min:1', 'currency' => 'required_with:confirmation_token|alpha:ascii|size:3',
            'save' => 'required|boolean', 'auto_pay' => 'sometimes|boolean', 'auto_pay_version' => 'nullable|string|max:64',
            'saved_notice' => 'nullable|string|regex:/^[a-f0-9]{32}$/',
        ]);
        $autoPay = $request->boolean('auto_pay');
        $save = $request->boolean('save');
        $token = $request->input('confirmation_token');
        $noticeToken = $request->input('saved_notice');
        $reserved = $reread = false;
        try {
            if (!$token) $intent = $this->client->request('get', '/payment_intents/' . $request->input('intent'));
            $invoice = Invoice::findOrFail($request->input('invoice') ?? $intent->metadata->invoice_id ?? null);
            $customer = Customers::id($invoice->user);
            abort_unless(Auth::id() == $invoice->user_id && $customer, 403);
            // Saving needs a fresh choice here; a resumed payment keeps the one it started with and its save is refused later.
            if ($token && $save && Rules::oneTimeOnly($invoice->user)) throw new DisplayException(Rules::ONE_TIME_PAYMENT);
            $params = ['return_url' => route('extensions.gateways.ae-stripe.payment-return', ['invoice' => $invoice->id, 'saved_notice' => $noticeToken]), 'use_stripe_sdk' => 'true'];
            if ($token) {
                if ($autoPay && !$save) throw new DisplayException('Save this card to turn on Auto Pay.');
                if ($autoPay && !Account::autoPayOffered($invoice->user)) throw new DisplayException(Account::AUTO_PAY_CHANGED);
                if ($autoPay) Account::assertConsentShown($request->input('auto_pay_version'));
                $form = new PaymentRequest(Payer::Form, $customer, acceptedAmount: (int) $request->input('amount'),
                    acceptedCurrency: strtolower($request->input('currency')), metadata: [
                        'ae_stripe_consent' => $save ? '1' : '0',
                        'ae_stripe_consent_at' => $save ? (string) time() : '',
                        'ae_stripe_consent_version' => $save ? Saving::SAVE_CONSENT : '',
                    ] + Account::autoPayIntentConsent($invoice->user, $autoPay));
                $payment = $this->commands->checkoutIntent($invoice, $form, reserved: $reserved);
                $intent = $payment->intent;
                if ($payment->outcome === null) {
                    $options = ['setup_future_usage' => $save ? 'off_session' : 'none'];
                    $payment = $this->commands->confirmAttempt($invoice, $intent->id, $params + ['confirmation_token' => $token,
                        'payment_method_options' => ['card' => $options, 'link' => $options]], $payment->command->key);
                }
                [$intent, $outcome] = [$payment->intent, $payment->outcome];
            } else {
                abort_unless($save === (($intent->metadata->ae_stripe_consent ?? null) === '1')
                    && $autoPay === (($intent->metadata->ae_stripe_auto_pay ?? '') !== ''), 409);
                [$intent, $outcome] = $this->continuePayment($invoice, $intent, (int) $request->input('amount'), $params, $reread);
            }
            if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
            if ($outcome === Outcome::Paid) $noticeToken = $this->afterPayment->saveConsentedMethod($intent, $noticeToken);
            return response()->json(['intent' => $intent->id, 'status' => $intent->status, 'saved_notice' => $noticeToken,
                'client_secret' => $outcome === Outcome::Action ? $intent->client_secret : null]);
        } catch (DisplayException $e) {
            $declined = $e instanceof \Paymenter\Extensions\Gateways\AeStripe\PaymentDeclinedException;
            if ($declined && !$reread && !CardLimits::bankCheck($e->stripeCode)) CardLimits::failed($request);
            return response()->json(['message' => $e->getMessage(), 'intent' => $intent->id ?? null, 'declined' => $declined], 409);
        } catch (\PDOException | \Illuminate\Database\QueryException $e) {
            if (!$token || !$reserved && !PaymentLock::lockConflict($e)) throw $e;
            report($e);
            return response()->json(['message' => $reserved ? Rules::CHECKING : self::NOT_PREPARED], 409);
        } catch (RequestException $e) {
            return response()->json(['message' => Rules::UNAVAILABLE], 503);
        }
    }

    /**
     * The payment the invoice's customer confirmed in the browser, named by its intent and read fresh. Only that intent
     * moves: a decline Stripe reported refuses with its reason ($reread: its own confirmation counted it), a saved
     * card's bank check that passed gets the Confirm it owes at $amount, and a released or replaced payment refuses.
     *
     * @return array{0: object, 1: Outcome}
     */
    public function continuePayment($invoice, object $intent, int $amount, array $params, ?bool &$reread = null): array
    {
        abort_unless((int) ($intent->metadata->invoice_id ?? 0) === (int) $invoice->id && $intent->customer === Customers::id($invoice->user)
            && ($intent->metadata->ae_stripe_gateway ?? null) === '1', 403);
        $fact = IntentFact::of($intent);
        $outcome = $this->intents->observeIntent($invoice, $fact);
        if ($outcome === Outcome::Declined) {
            $reread = true;
            throw new \Paymenter\Extensions\Gateways\AeStripe\PaymentDeclinedException(
                Rules::paymentFailureReason(ErrorRead::ofPayment($fact->error), $invoice));
        }
        // Only a saved card's own Confirm after authentication is still owed here.
        $owed = $outcome === Outcome::Pending && ($intent->confirmation_method ?? null) === 'manual';
        if ($outcome === Outcome::Released || $outcome === Outcome::Pending && !$owed) throw new DisplayException(Rules::NOT_COMPLETED);
        if (!$owed) return [$intent, $outcome];
        $payment = $this->commands->confirmAttempt($invoice, $intent->id, $params, expectedAmount: $amount, expectedCurrency: $intent->currency);
        return [$payment->intent, $payment->outcome];
    }

    /**
     * Turn on and pay's first payment after its bank check (TurnOn): the named intent only, which must be that request's
     * own payment on this card with its Auto Pay consent. It never starts a payment or carries newer consent, so a later
     * Off still wins at settlement. A check still open is returned again; one that failed refuses with its reason.
     */
    public function continueBankCheck(Invoice $invoice, string $amount, BillingAgreement $card, string $id): void
    {
        if (!preg_match('/\Api_[a-zA-Z0-9]+\z/', $id)) throw new DisplayException(Rules::NOT_COMPLETED);
        $intent = $this->client->request('get', '/payment_intents/' . $id);
        if (($intent->payment_method ?? null) !== $card->external_reference || !Account::autoPayOptIn((array) $intent->metadata)) {
            throw new DisplayException(Rules::NOT_COMPLETED);
        }
        [$intent, $outcome] = $this->continuePayment($invoice, $intent, Money::toMinorUnits($amount, $invoice->currency_code),
            ['return_url' => route('extensions.gateways.ae-stripe.payment-return', ['invoice' => $invoice->id]), 'use_stripe_sdk' => 'true']);
        if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
        if ($outcome === Outcome::Funds) Rules::paymentProcessing();
        // An owed Confirm Stripe has not decided yet: its outcome is still being checked.
        if ($outcome === Outcome::Pending) Rules::paymentPending();
        if ($outcome === Outcome::Action) {
            throw $this->bankCheck($invoice, $intent, new PaymentRequest(Payer::SavedCard, metadata: (array) $intent->metadata), $card);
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
            if (!BundledGateway::recordsPayments()) throw new DisplayException(Rules::PAUSED);
            $id = $request->input('payment_intent');
            if (!is_string($id) || !preg_match('/^pi_[a-zA-Z0-9]+$/', $id)) throw new DisplayException('Could not check this payment. Open the invoice to check its status.');
            $intent = $this->client->request('get', '/payment_intents/' . $id);
            $owner = Invoice::findOrFail($intent->metadata->invoice_id ?? null);
            abort_unless(Auth::id() == $owner->user_id && (!$invoice || $invoice->id === $owner->id)
                && Customers::owns($owner->user, $intent)
                && ($intent->metadata->ae_stripe_gateway ?? null) === '1', 403);
            $invoice = $owner;
            $secret = $request->input('payment_intent_client_secret');
            $fact = IntentFact::of($intent);
            if (!is_string($secret) || !is_string($intent->client_secret ?? null) || !hash_equals($intent->client_secret, $secret)) {
                // A link without Stripe's redirect binding may read status, but cannot change it.
                throw new DisplayException(match (Attempt::rule($fact)) {
                    Outcome::Paid => 'Payment received. Open the invoice to check its status.',
                    Outcome::Action, Outcome::Pending => 'This payment is not finished. Open the invoice to continue.',
                    Outcome::Declined, Outcome::Released => self::CHOOSE_ANOTHER,
                    Outcome::Funds => 'Payment processing. Open the invoice to check its status.',
                    default => 'Checking payment. Open the invoice to check its status.',
                });
            }
            $outcome = $this->intents->observeIntent($invoice, $fact);
            if ($outcome === Outcome::Pending && ($intent->confirmation_method ?? null) === 'manual') {
                if (!BundledGateway::takesPayments()) throw new DisplayException(Rules::PAUSED);
                // The observed native return claims the second Confirm with the command's frozen card and amount.
                $payment = $this->commands->confirmAttempt($invoice, $id, ['return_url' => route('extensions.gateways.ae-stripe.payment-return',
                    ['invoice' => $invoice->id, 'saved_notice' => $noticeToken]), 'use_stripe_sdk' => 'true']);
                [$intent, $outcome] = [$payment->intent, $payment->outcome];
            }
            if ($outcome === Outcome::Hold) Rules::paymentReconcileMessage();
            if ($outcome === Outcome::Paid) $noticeToken = $this->afterPayment->saveConsentedMethod($intent, $noticeToken);
            if (in_array($outcome, [Outcome::Declined, Outcome::Released, Outcome::Pending], true)) throw new DisplayException(self::CHOOSE_ANOTHER);
            if ($outcome === Outcome::Action) throw new DisplayException('This payment still needs authentication. Open the invoice to finish it.');
            return redirect()->to($this->afterPayment->savedMethodDestination($invoice, $noticeToken));
        } catch (DisplayException $e) {
            $message = $e->getMessage();
        } catch (RequestException $e) {
            $message = 'We are checking this payment automatically. Open the invoice for its status.';
        } catch (\Throwable $e) {
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) throw $e;
            ErrorRead::report($e, 'payment return check', ['invoice_id' => $invoice?->id]);
            $message = 'Could not finish checking this payment. Open the invoice to check its status.';
        }
        return view('gateways.ae-stripe::payment-return', ['message' => $message,
            'invoiceUrl' => $invoice ? route('invoices.show', $invoice) : route('invoices')]);
    }
}
