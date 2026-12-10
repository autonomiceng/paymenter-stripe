<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Outcome};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentFact;

use App\Helpers\ExtensionHelper;
use App\Exceptions\DisplayException;
use Illuminate\Http\Client\{ConnectionException, RequestException};
use App\Models\Audit;
use App\Models\Gateway;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/ReceiptReturns.php';

trait Checkout
{
    use ReceiptReturns;

    // Retry local settlement after rollback. Confirmation retries recording without repeating Stripe writes.
    private const SETTLEMENT_ATTEMPTS = 3;

    public function pay($invoice, $total)
    {
        abort_unless($this->gatewayEnabled(), 409);
        abort_unless(Auth::id() == $invoice->user_id, 403);
        try {
            [$attempt, $quote, $status] = $this->withPaymentLock($invoice, fn ($user, $current) => [
                Attempt::find($user, $current),
                (object) ['amount' => $this->paymentBalance($current, $held), 'hold' => $held, 'currency' => strtolower($current->currency_code)], $current->status,
            ]);
            if ($quote->hold && !$attempt?->intent_id) $this->paymentPending(self::RETURN_HOLD);
            if ($status !== 'pending' || $quote->amount <= 0) throw new DisplayException('This invoice has no payment due. Refresh the invoice.');
            $intent = $attempt?->intent_id ? $this->request('get', '/payment_intents/' . $attempt->intent_id) : null;
        } catch (RequestException | ConnectionException $e) {
            $accessRefused = $e instanceof RequestException && in_array($e->response->status(), [401, 403], true);
            $this->paymentPending($accessRefused ? $this->paymentRefusalReason($e, $invoice)
                : 'We are checking the earlier payment. Refresh the invoice for its status.');
        } catch (\Throwable $e) {
            if (!$this->lockConflict($e)) throw $e;
            \Illuminate\Support\Facades\Log::warning('AeStripe Pay lock conflict', ['invoice_id' => $invoice->id]);
            throw new DisplayException('Could not prepare your payment. Try again.');
        }
        if ($intent && !$this->paymentMatchesAttempt($intent, $invoice->user, $invoice, $attempt)) $this->paymentPending();
        $outcome = $intent ? $this->observeIntent($invoice, IntentFact::of($intent, $attempt->intent_id)) : null;
        if ($outcome === Outcome::Hold) $this->paymentReconcileMessage();
        if ($outcome === Outcome::Paid || $outcome === Outcome::Funds) {
            return view('gateways.ae-stripe::payment-status', ['message' => $outcome === Outcome::Paid
                ? 'Payment received. Refresh the invoice to check its status.' : 'Payment pending. Refresh the invoice to check its status.']);
        }
        if ($outcome === Outcome::Pending && $attempt->step !== null) {
            $this->paymentPending('We are checking the earlier payment. Refresh the invoice for its status.');
        }
        // Only an authentication the customer still owes continues the earlier payment.
        if ($outcome !== Outcome::Action) $intent = null;
        if ($quote->hold && !$intent) $this->paymentPending(self::RETURN_HOLD);
        // Do not fall back to an anonymous intent: saved methods require this customer.
        try {
            $customer = $this->createOrGetStripeCustomer($invoice->user, (bool) $this->config('stripe_create_customers'));
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('AeStripe customer setup failed', [
                'invoice_id' => $invoice->id, 'error' => get_class($e),
            ]);
            throw new DisplayException('Could not prepare your payment. Try again.');
        }
        if ($intent && $intent->customer !== $customer->id) $this->paymentPending();
        // API assumptions must be verified against the pinned API version in a sandbox.
        // https://docs.stripe.com/api/customer_sessions/create
        // Removal is disabled: native agreements may still reference a removed method.
        // Redisplay is disabled: the theme lists saved methods beside this form, so Stripe shows only a new one.
        $session = null;
        try {
            $session = $this->request('post', '/customer_sessions', [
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
            'paymentAmount' => $this->paymentAmountLabel($intent ?? $quote, $invoice),
            'autoPayDates' => $this->invoiceAutoPayDates($invoice),
            'customerSessionSecret' => $session?->client_secret,
            'stripePublishableKey' => $this->config('stripe_publishable_key'),
            'linkDisplay' => $this->stripeLinkDisplay(),
            'businessName' => $this->stripeBusinessName(),
            'autoPay' => $this->autoPayOffered($invoice->user) ? $this->autoPayConsent() : null,
        ]);
    }

    // Paymenter's Company Name; null lets Stripe fall back to the account name.
    private function stripeBusinessName(): ?string
    {
        $name = trim((string) config('settings.company_name', ''));
        return $name === '' ? null : $name;
    }

    private function stripeLinkDisplay(): string
    {
        $value = $this->config('stripe_link_display');
        return in_array($value, ['above_card', 'inside_card', 'stripe_default'], true) ? $value : 'above_card';
    }

    private function checkoutPaymentData($invoice, int $amount, string $customer): array
    {
        return [
            'description' => __('invoices.payment_for_invoice', ['number' => $invoice->number ?? $invoice->id]),
            'amount' => $amount, 'currency' => $invoice->currency_code,
            'metadata' => ['invoice_id' => $invoice->id, 'ae_stripe_gateway' => '1'],
            'customer' => $customer,
        ];
    }

    private function gatewayEnabled(): bool
    {
        return (bool) \App\Models\Gateway::where('extension', 'AeStripe')->first()?->enabled;
    }

    public function confirmPayment(Request $request)
    {
        abort_unless($this->gatewayEnabled(), 409);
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
            if (!$token) $intent = $this->request('get', '/payment_intents/' . $request->input('intent'));
            $invoice = Invoice::findOrFail($request->input('invoice') ?? $intent->metadata->invoice_id ?? null);
            $customer = $invoice->user->properties()->where('key', 'stripe_id')->first()?->value;
            abort_unless(Auth::id() == $invoice->user_id && $customer, 403);
            $params = ['return_url' => route('extensions.gateways.ae-stripe.payment-return', ['invoice' => $invoice->id, 'saved_notice' => $noticeToken]), 'use_stripe_sdk' => 'true'];
            if ($token) {
                if ($autoPay && !$save) throw new DisplayException('Save this card to turn on Auto Pay.');
                if ($autoPay && !$this->autoPayOffered($invoice->user)) throw new DisplayException('Auto Pay changed. Refresh the invoice before paying.');
                $data = ['customer' => $customer, 'accepted_amount' => (int) $request->input('amount'),
                    'accepted_currency' => strtolower($request->input('currency')), 'metadata' => [
                        'ae_stripe_consent' => $save ? '1' : '0',
                        'ae_stripe_consent_at' => $save ? (string) time() : '',
                        'ae_stripe_consent_version' => $save ? self::SAVE_CONSENT : '',
                    ] + $this->autoPayIntentConsent($invoice->user, $autoPay)];
                [$command, $intent, $outcome] = $this->checkoutIntent($invoice, $data, elements: true);
                if ($outcome === null) {
                    $options = ['setup_future_usage' => $save ? 'off_session' : 'none'];
                    $intent = $this->confirmAttempt($invoice, $intent->id, $params + ['confirmation_token' => $token,
                        'payment_method_options' => ['card' => $options, 'link' => $options]], $command->key, outcome: $outcome);
                }
            } else {
                abort_unless((int) ($intent->metadata->invoice_id ?? 0) === (int) $invoice->id
                    && $intent->customer === $customer && ($intent->metadata->ae_stripe_gateway ?? null) === '1', 403);
                $fact = IntentFact::of($intent);
                $outcome = $this->observeIntent($invoice, $fact);
                if ($outcome === Outcome::Declined) {
                    throw new \Paymenter\Extensions\Gateways\AeStripe\PaymentDeclinedException(
                        $this->paymentFailureReason($fact->error->code ?? null, $fact->error->decline_code ?? null));
                }
                // Only a saved card's own Confirm after authentication is still owed here.
                $owed = $outcome === Outcome::Pending && ($intent->confirmation_method ?? null) === 'manual';
                if ($outcome === Outcome::Released || $outcome === Outcome::Pending && !$owed) throw new DisplayException('This payment was not completed. Refresh the invoice to try another payment.');
                abort_unless($save === (($intent->metadata->ae_stripe_consent ?? null) === '1')
                    && $autoPay === (($intent->metadata->ae_stripe_auto_pay ?? '') !== ''), 409);
                if ($owed) $intent = $this->confirmAttempt($invoice, $intent->id, $params, expectedAmount: (int) $request->input('amount'), expectedCurrency: $intent->currency, outcome: $outcome);
            }
            if ($outcome === Outcome::Hold) $this->paymentReconcileMessage();
            if ($outcome === Outcome::Paid) $noticeToken = $this->saveConsentedMethod($intent, $noticeToken);
            return response()->json(['intent' => $intent->id, 'status' => $intent->status, 'saved_notice' => $noticeToken,
                'client_secret' => $outcome === Outcome::Action ? $intent->client_secret : null]);
        } catch (DisplayException $e) {
            return response()->json(['message' => $e->getMessage(), 'intent' => $intent->id ?? null,
                'declined' => $e instanceof \Paymenter\Extensions\Gateways\AeStripe\PaymentDeclinedException], 409);
        } catch (\PDOException | \Illuminate\Database\QueryException $e) {
            if (!$token || !$this->paymentRetryReserved && !$this->lockConflict($e)) throw $e;
            report($e);
            return response()->json(['message' => $this->paymentRetryReserved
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
            if (!$this->gatewayEnabled()) throw new DisplayException('Payments are paused. Please check back later.');
            $id = $request->input('payment_intent');
            if (!is_string($id) || !preg_match('/^pi_[a-zA-Z0-9]+$/', $id)) throw new DisplayException('Could not check this payment. Open the invoice to check its status.');
            $intent = $this->request('get', '/payment_intents/' . $id);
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
            $outcome = $this->observeIntent($invoice, $fact);
            if ($outcome === Outcome::Pending && ($intent->confirmation_method ?? null) === 'manual') {
                // The observed native return claims the second Confirm with the command's frozen card and amount.
                $intent = $this->confirmAttempt($invoice, $id, ['return_url' => route('extensions.gateways.ae-stripe.payment-return',
                    ['invoice' => $invoice->id, 'saved_notice' => $noticeToken]), 'use_stripe_sdk' => 'true'], outcome: $outcome);
            }
            if ($outcome === Outcome::Hold) $this->paymentReconcileMessage();
            if ($outcome === Outcome::Paid) $noticeToken = $this->saveConsentedMethod($intent, $noticeToken);
            if (in_array($outcome, [Outcome::Declined, Outcome::Released, Outcome::Pending], true)) throw new DisplayException('This payment was not completed. Choose another payment method on the invoice.');
            if ($outcome === Outcome::Action) throw new DisplayException('This payment still needs authentication. Open the invoice to finish it.');
            return redirect()->to($this->savedMethodDestination($invoice, $noticeToken));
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

    private function recordIntentPayment($intent, $status, bool $prepareMethod = true, ?string $subscriptionInvoiceId = null)
    {
        $invoice = Invoice::findOrFail($intent->metadata->invoice_id);
        $owned = ExtensionLocks::holds('user:' . $invoice->user_id);
        if (DB::transactionLevel() > 0 && !$owned) {
            DB::afterCommit(fn () => $this->recordIntentPayment($intent, $status, $prepareMethod, $subscriptionInvoiceId));
            return;
        }
        if ($prepareMethod) $intent = $this->prepareTransactionMethod($invoice, $intent, $status);
        $this->withPaymentLock($invoice, function ($user, $current) use ($intent, $status, $subscriptionInvoiceId) {
            $this->settleLockedIntent($user, $current, $intent, $status, $subscriptionInvoiceId);
            if ($status === 'succeeded') DB::afterCommit(fn () => $this->enrollAfterPayment($intent));
        });
    }

    /** Native transaction events may settle the invoice. Only an open bill may enter paid processing. */
    private function writeNativeTransaction($invoice, callable $write, bool $suppressSettlement = false): mixed
    {
        return $suppressSettlement || $invoice->status !== 'pending' ? InvoiceTransaction::withoutEvents($write) : $write();
    }

    /** An intent that names the unbound command, in its metadata or as its Create's request key, supplies the identity after a lost Create answer. */
    private function bindNamedIntent($user, $invoice, $intent, ?string $requestKey = null): void
    {
        $attempt = Attempt::find($user, $invoice);
        if ($attempt && $attempt->intent_id === null && in_array($attempt->key, [$intent->metadata->ae_stripe_attempt ?? null, $requestKey], true)
            && ($intent->customer ?? null) === $user->properties()->where('key', 'stripe_id')->first()?->value) Attempt::bind($user, $invoice, $attempt, $intent->id);
    }

    private function settleLockedIntent($user, $invoice, $intent, string $status, ?string $subscriptionInvoiceId): void
    {
        if ($status === 'processing' && $this->lockedTransactions($invoice->transactions()->where('transaction_id', $intent->id), 'failed')) return;
        $this->bindNamedIntent($user, $invoice, $intent);
        // A delayed snapshot of a retired command must not reopen the invoice's payment slot.
        if ($status === 'processing' && isset($intent->metadata->ae_stripe_attempt)
            && Attempt::find($user, $invoice)?->intent_id !== $intent->id) return;
        if ($this->lockedTransactions(InvoiceTransaction::where('transaction_id', $intent->id), 'succeeded')) {
            if ($status === 'succeeded' && $this->invoicePaymentSucceeded($invoice, $intent->id)) $this->endSettledAttempt($user, $invoice, $intent->id);
            $this->schedulePaymentReviewAlert($invoice, $intent->id);
            DB::afterCommit(fn () => $this->processReceiptReturns($invoice, $intent->id));
            return;
        }
        if ($this->paymentManuallyAccounted($invoice, $intent->id)) return;
        if (!empty($intent->customer) && $intent->customer !== $invoice->user->properties()->where('key', 'stripe_id')->first()?->value) {
            \Illuminate\Support\Facades\Log::warning('AeStripe payment customer mismatch', ['invoice_id' => $invoice->id]);
            if ($status === 'succeeded') $this->recordPaymentReview($invoice, $intent, 'customer mismatch');
            return;
        }
        if (strtolower($invoice->currency_code) !== strtolower($intent->currency ?? '')) {
            \Illuminate\Support\Facades\Log::warning('AeStripe payment currency mismatch', ['invoice_id' => $invoice->id]);
            if ($status === 'succeeded') $this->recordPaymentReview($invoice, $intent, 'currency mismatch');
            return;
        }
        $closed = !in_array($invoice->status, ['pending', 'paid'], true);
        $funding = $status === 'succeeded' && $invoice->status === 'pending' ? $this->invoiceFunding($invoice) : null;
        if ($status === 'succeeded' && !($receipt = $this->claimReceipt($invoice, $intent, $closed, $subscriptionInvoiceId))) {
            if ($this->invoicePaymentSucceeded($invoice, $intent->id)) {
                $this->endSettledAttempt($user, $invoice, $intent->id);
                DB::afterCommit(fn () => $this->processReceiptReturns($invoice, $intent->id));
            }
            return;
        }
        if ($status !== 'succeeded' && ExtensionLocks::currentRead(
            $this->receiptHeaders()->where('intent_id', $intent->id)->where('closed_invoice', true))->exists()) return;
        if ($status === 'succeeded' && $closed) {
            \Illuminate\Support\Facades\Log::warning('AeStripe payment received for nonpending invoice', ['invoice_id' => $invoice->id]);
            $this->writeNativeTransaction($invoice, fn () => ExtensionHelper::addPayment($invoice, 'AeStripe',
                $this->fromMinorUnits($receipt['received_minor'], $receipt['currency']), null, $intent->id));
            $this->projectReceipt($invoice, $receipt);
            $this->reserveCapturedExcess($invoice, $receipt, $intent->amount_received);
            $this->endSettledAttempt($user, $invoice, $intent->id);
            return;
        }
        if ($status === 'succeeded') {
            if ($funding['invalid'] ?? false) $this->recordPaymentReview($invoice, $intent, 'inconsistent payment return evidence');
            else {
                $excess = max(0, $intent->amount_received - max(0, $this->toMinorUnits($funding['remaining'] ?? 0, $invoice->currency_code)));
                if ($invoice->status === 'paid' || $excess > 0) \Illuminate\Support\Facades\Log::warning('AeStripe payment received for paid invoice', ['invoice_id' => $invoice->id]);
                $this->reserveCapturedExcess($invoice, $receipt, $excess);
            }
        }
        $helper = match ($status) {
            'processing' => 'addProcessingPayment', 'failed' => 'addFailedPayment', default => 'addPayment',
        };
        $amount = $status === 'succeeded' ? $intent->amount_received : $intent->amount;
        $this->settleAutoPayConsent($user, $invoice, $intent, $status);
        // One send per intent, so its one outcome row is keyed by the intent.
        $transaction = $this->writeNativeTransaction($invoice, fn () => ExtensionHelper::{$helper}(
            $invoice, 'AeStripe', $this->fromMinorUnits($amount, $intent->currency), null, $intent->id));
        $this->recordTransactionMethod($transaction, $intent, $status === 'succeeded', $status === 'failed');
        if ($status === 'succeeded') $this->projectReceipt($invoice, $receipt);
        if ($status === 'succeeded') { $this->endSettledAttempt($user, $invoice, $intent->id); return; }
        $attempt = Attempt::find($user, $invoice);
        if ($attempt?->intent_id !== $intent->id) return;
        $outcome = Attempt::observe($user, $invoice, IntentFact::of($intent, refused: $status === 'failed'));
        if ($outcome === Outcome::Hold) $this->sendAttemptReview($invoice);
        // A failure is the intent's own outcome: it ends the command, and that intent is never confirmed again. A refused
        // form keeps its slot until verified cancellation: an earlier Stripe.js tab may still have this intent's secret.
        if ($outcome === Outcome::Declined && $attempt->agreement_id !== null) {
            $this->renewalRefused($user, $invoice, $attempt, $intent);
            $this->endAttempt($user, $invoice);
        } elseif ($outcome === Outcome::Released && $this->paymentMatchesAttempt($intent, $user, $invoice, $attempt)) {
            $this->endAttempt($user, $invoice, unfunded: true);
        }
    }

    private function endSettledAttempt($user, $invoice, string $intentId): void
    {
        if (Attempt::find($user, $invoice)?->intent_id === $intentId) $this->endAttempt($user, $invoice);
    }

    private function recordPaymentReview($invoice, $intent, string $reason): void
    {
        // The caller holds the user and invoice locks. Keep one staff record per invoice and PaymentIntent.
        if (in_array($reason, ['customer mismatch', 'currency mismatch', 'invoice not pending'], true)) {
            if (Attempt::find($invoice->user, $invoice)?->intent_id === $intent->id) Attempt::hold($invoice, $reason);
        }
        if (!$this->invoiceAuditExists($invoice, 'ae_stripe_payment_review', ['payment_intent_id' => $intent->id])) Audit::create([
            'event' => 'ae_stripe_payment_review',
            'auditable_type' => $invoice->getMorphClass(), 'auditable_id' => $invoice->id,
            'old_values' => [],
            'new_values' => [
                'payment_intent_id' => $intent->id,
                'amount_minor' => $intent->amount_received,
                'currency' => $intent->currency ?? '', 'reason' => $reason,
                'resolution' => 'Check Stripe and choose a refund or account credit; this needs your decision.',
            ],
        ]);
        $key = 'ae_stripe_payment_alert_' . $invoice->id . '_' . $intent->id;
        if (!$this->lockedUserProperty($invoice->user, $key)) {
            $invoice->user->properties()->updateOrCreate(['key' => $key],
                ['value' => json_encode(['reason' => $reason, 'sent' => false], JSON_THROW_ON_ERROR)]);
        }
        $this->schedulePaymentReviewAlert($invoice, $intent->id);
    }

    // Writers hold the owner lock before their first read. A plain read sees their records without locking
    // the shared index gap where neighbouring invoices insert their audits.
    private function invoiceAuditExists($invoice, string $event, array $values): bool
    {
        $query = Audit::where('auditable_type', $invoice->getMorphClass())->where('auditable_id', $invoice->id)->where('event', $event);
        foreach ($values as $field => $value) $query = $query->where('new_values->' . $field, $value);
        return (bool) $query->first();
    }

    private function schedulePaymentReviewAlert($invoice, string $intentId): void
    {
        // The caller holds the owner lock. Existing sent markers also cover pre-upgrade delivery.
        $key = 'ae_stripe_payment_alert_' . $invoice->id . '_' . $intentId;
        $property = $invoice->user->properties()->where('key', $key)->first();
        if (!$property) return;
        $alert = json_decode($property->value, true, flags: JSON_THROW_ON_ERROR);
        if ($alert['sent']) return;
        $audit = Audit::where('auditable_type', $invoice->getMorphClass())->where('auditable_id', $invoice->id)
            ->where('event', 'ae_stripe_payment_review')->where('new_values->payment_intent_id', $intentId)->firstOrFail();
        $this->queuePaymentNotices($audit, $this->staffPaymentNotices('invoice', [
            'title' => 'Stripe payment needs review', 'url' => $this->adminInvoiceUrl($invoice),
            'body' => $this->invoiceNoticeBody('payment',
                'Payment on invoice ' . $this->invoiceLabel($invoice) . '.',
                'Invoice ' . $this->invoiceLabel($invoice) . ', payment ' . $intentId . ': ' . $alert['reason']
                    . '. Check Stripe and choose a refund or account credit; this needs your decision.'),
        ]));
        $alert['sent'] = true; // Delivery is now owned by the outbox, independently of this property.
        $invoice->user->properties()->updateOrCreate(['key' => $key], ['value' => json_encode($alert, JSON_THROW_ON_ERROR)]);
    }

    /**
     * The amount being authorised, in the store's own price style ("$120.00") when the charge is in the invoice
     * currency and that currency has a symbol, otherwise with its code ("120.00 USD").
     */
    private function paymentAmountLabel($intent, $invoice): string
    {
        $value = $this->fromMinorUnits($intent->amount, $intent->currency);
        $decimals = $this->currencyDecimals($intent->currency);
        $currency = strtolower((string) ($invoice->currency_code ?? '')) === strtolower((string) $intent->currency)
            ? ($invoice->currency ?? null) : null;
        if (!$currency || ((string) ($currency->prefix ?? '') === '' && (string) ($currency->suffix ?? '') === '')) {
            return number_format($value, $decimals, '.', '') . ' ' . strtoupper($intent->currency);
        }
        [$point, $thousands] = match ($currency->format ?? null) {
            '1.000,00' => [',', '.'], '1 000,00' => [',', ' '], '1 000.00' => ['.', ' '], default => ['.', ','],
        };
        return $currency->prefix . number_format($value, $decimals, $point, $thousands) . $currency->suffix;
    }

    private function savePaidMethod($intent, $recoveryNotice = null)
    {
        try { $saved = $this->savePaidMethodDetails($intent); }
        catch (DisplayException $e) {
            try { $this->discardSavedMethodNotices($intent); } catch (\Throwable $ignored) {
                if ($recoveryNotice) $this->savedNoticeAccessWarning('refusal cleanup unavailable', $recoveryNotice, 'local');
                else $this->noticeWarning('AeStripe notice cleanup will retry');
            }
            throw $e;
        }
        try {
            if ($saved === true || is_array($saved)) $this->completeSavedMethodNotices($intent, $saved);
            else $this->discardSavedMethodNotices($intent);
        } catch (\Throwable $e) {
            if ($recoveryNotice) $this->savedNoticeAccessWarning('notice completion unavailable', $recoveryNotice, 'local');
            else $this->noticeWarning('AeStripe saved method notice will retry');
        }
        if ($saved === true || is_array($saved)) $this->turnOnPaidAutoPay($intent);
        return $saved;
    }

    private function savePaidMethodDetails($intent)
    {
        if (($intent->metadata->ae_stripe_gateway ?? null) !== '1'
            || ($intent->metadata->ae_stripe_consent ?? null) !== '1') {
            return;
        }
        $invoice = Invoice::findOrFail($intent->metadata->invoice_id);
        $customer = $invoice->user->properties()->where('key', 'stripe_id')->first()?->value;
        if (!$customer || ($intent->customer ?? null) !== $customer || empty($intent->payment_method)) {
            \Illuminate\Support\Facades\Log::warning('AeStripe saved method customer mismatch', ['invoice_id' => $invoice->id]);
            return;
        }
        $method = $this->request('get', '/payment_methods/' . $intent->payment_method);
        if (!in_array($method->type, ['card', 'link'])) {
            return; // The checkout opt-in authorizes saving a card or Link only.
        }
        if (($intent->payment_method_options->{$method->type}->setup_future_usage ?? null) !== 'off_session') return;
        // Payments confirmed before versions were recorded showed the v1 box.
        $version = $intent->metadata->ae_stripe_consent_version ?? null;
        $saved = $this->persistAgreement($invoice->user, $method, ['source' => $intent->id,
            'version' => in_array($version, self::SAVE_CONSENTS, true) ? $version : 'off_session_v1', 'accepted_at' => (int) ($intent->metadata->ae_stripe_consent_at ?? $intent->created ?? time()), 'user_id' => $invoice->user_id]);
        return $saved;
    }

    private function methodCustomerMatches($user, $method, bool $current = false): bool
    {
        $property = $user->properties()->where('key', 'stripe_id');
        $customer = ($current ? $property : $property)->first()?->value;
        if (!$customer || ($method->customer ?? null) !== $customer) {
            \Illuminate\Support\Facades\Log::warning('AeStripe saved method customer mismatch', ['user_id' => $user->id]);
            return false;
        }
        return true;
    }

}
