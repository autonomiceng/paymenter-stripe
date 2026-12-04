<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;

use App\Exceptions\DisplayException;
use App\Models\{BillingAgreement, Credit, Invoice, InvoiceTransaction, Order, Service, User};
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\{PaymentDeclinedException, PaymentPendingException};

trait CheckoutIntent
{
    private const LOCK_WITHOUT_WAIT = ' nowait';

    private bool $paymentStripeUnavailable = false;
    private bool $paymentRetryReserved = false;
    private function checkoutIntent($invoice, array $data, bool $elements = false, ?string $expectedRenewalKey = null, ?array &$recovery = null, ?array $scan = null)
    {
        $automated = $recovery !== null || !empty($data['renewal_start']) && !isset($data['accepted_amount']);
        for ($round = 0; $round < 4; ++$round) {
            $attempt = $this->reservePaymentAttempt($invoice, $data, $elements, $expectedRenewalKey, $recovery !== null);
            if ($recovery !== null) $recovery = $attempt;
            foreach (['renewal', 'automatic_renewal', 'customer_payment'] as $key) {
                if (array_key_exists($key, $attempt)) $data[$key] = $attempt[$key];
            }
            $creating = false;
            try {
                if (isset($attempt['intent'])) $intent = $this->request('get', '/payment_intents/' . $attempt['intent']);
                else {
                    abort_unless(($attempt['version'] ?? null) === 2 && isset($attempt['params']), 409);
                    // Creation never confirms. After key expiry an orphan cannot have charged.
                    if (time() - $attempt['created'] >= 23 * 3600) {
                        if ($recovery !== null || !empty($attempt['automatic_renewal'])) {
                            $nextKey = $this->rotatePaymentAttempt($invoice, $attempt, $expectedRenewalKey);
                            if ($expectedRenewalKey !== null && $nextKey !== null) $expectedRenewalKey = $nextKey;
                        } else $this->replacePaymentAttempt($invoice, $attempt);
                        continue;
                    }
                    $creating = true;
                    $intent = $this->request('post', '/payment_intents', $attempt['params'], $attempt['key']);
                }
            } catch (RequestException | ConnectionException $e) {
                if ($e instanceof RequestException && $this->definitePaymentRefusal($e) && $creating && !in_array($e->response->status(), [401, 403], true)) {
                    $this->storePaymentAttempt($invoice, $attempt, [
                        'notice_only' => true, 'retry' => true, 'failure_reason' => $this->paymentRefusalReason($e, $invoice),
                        'agreement_id' => null, 'confirmation' => null,
                    ], confirmationOnly: true);
                    throw new DisplayException($this->paymentRefusalReason($e, $invoice));
                }
                if ($e instanceof RequestException && $this->definitePaymentRefusal($e) && $e->response->status() !== 404) {
                    $this->storePaymentAttempt($invoice, $attempt, ['retry' => true]);
                    $this->paymentStripeUnavailable = true;
                    if (($attempt['checks'] ?? 0) >= 2) $this->notifyPaymentAccessRefusal();
                    $this->paymentPending($this->paymentRefusalReason($e, $invoice));
                }
                $this->paymentStripeUnavailable = true;
                if ($e instanceof RequestException && $e->response->status() === 404 && isset($attempt['intent'])) {
                    $this->paymentStripeUnavailable = false;
                    $this->holdPaymentAttempt($invoice, $attempt, $this->missingPaymentReason());
                }
                $this->storePaymentAttempt($invoice, $attempt, ['retry' => true]);
                $this->paymentPending('Stripe is unavailable. We will check this payment automatically.');
            }
            if (empty($intent->id) || isset($attempt['intent']) && $intent->id !== $attempt['intent']) {
                $this->holdPaymentAttempt($invoice, $attempt, 'Stripe returned a different payment ID. Link the verified payment before continuing.');
            }
            // Check before replaying an action that may clear the earlier payment.
            if (!isset($intent->amount_received) && ($intent->status === 'canceled'
                || !$creating && !in_array($intent->status, ['succeeded', 'processing', 'requires_capture'], true))) {
                if (!isset($attempt['intent']) && !$this->rememberPaymentIntent($invoice, $attempt, $intent)) continue;
                $this->holdPaymentAttempt($invoice, $attempt, 'Stripe did not report the received amount. Check the funds before replacing this payment.');
            }
            if (!empty($attempt['action'])) {
                try { $this->sendPaymentAction($invoice, $intent, $attempt['action']['kind'], scan: $scan, automated: $automated); }
                catch (RequestException | ConnectionException $e) {
                    $this->paymentStripeUnavailable = true;
                    $this->paymentPending('We are checking the earlier payment before replacing it.');
                }
                continue;
            }
            $declined = $this->declinedCommand($attempt, $intent);
            if (!empty($attempt['automatic_renewal']) && $declined) {
                try { $fresh = $this->request('get', '/payment_intents/' . $intent->id); }
                    catch (RequestException | ConnectionException $e) {
                        $this->paymentStripeUnavailable = true;
                        $this->paymentPending('We are checking this payment automatically. Refresh the invoice for its status.');
                    }
                $refused = $this->withPaymentLock($invoice, function ($user, $current) use ($attempt, $intent, $fresh) {
                    $stored = $this->readPaymentAttempt($user, $current);
                    if (!$this->samePaymentCommand($stored, $attempt) || empty($stored['automatic_renewal'])) $this->paymentPending();
                    if (!$this->declinedCommand($stored, $fresh)) return false;
                    $this->keepPreviousFailedAttempt($stored, $fresh);
                    // Keep the claimed confirmation until refusal and renewal policy commit together.
                    $this->recordIntentPayment($fresh, 'failed');
                    return $fresh;
                });
                if ($refused) return $refused; // The committed policy prevents this automatic caller from confirming.
                continue; // The attempt or provider result changed; inspect the current reservation again.
            }
            // A concurrent page load may have retired this unconfirmed native intent for Elements.
            if (!$this->rememberPaymentIntent($invoice, $attempt, $intent)) continue;
            if ($intent->status === 'succeeded') {
                if (!$this->invoicePaymentSucceeded($invoice, $intent->id)) {
                    if (InvoiceTransaction::where('transaction_id', $intent->id)->where('status', 'succeeded')->exists()) {
                        $this->holdPaymentAttempt($invoice, $attempt, 'This Stripe payment was recorded on another invoice. Check its invoice before continuing.');
                    }
                    return $intent;
                }
                // Replay the settlement to clear an attempt left by an older version.
                $this->recordIntentPayment($intent, 'succeeded');
                continue;
            }
            if (in_array($intent->status, ['processing', 'requires_capture'], true)) {
                return $intent;
            }
            if (($intent->amount_received ?? 0) > 0) {
                $this->holdPaymentAttempt($invoice, $attempt, 'Stripe received part of this payment. Check the funds before replacing it.');
            }
            if (in_array($intent->status, ['requires_payment_method', 'canceled'], true)) {
                foreach ($invoice->transactions()->where('status', 'processing')->get() as $transaction) {
                    if ($transaction->transaction_id === $intent->id) { $this->recordIntentPayment($intent, 'failed'); break; }
                }
            }
            if ($intent->status === 'canceled') {
                // A new checkout can take over only after Stripe proves the earlier payment canceled without funds.
                if ($expectedRenewalKey !== null) {
                    $this->cancelInvoicePayments($invoice, expectedAttemptKey: $expectedRenewalKey, scan: $scan, automated: $automated);
                    return $intent;
                }
                if ($recovery !== null) $this->rotatePaymentAttempt($invoice, $attempt);
                else $this->replacePaymentAttempt($invoice, $attempt);
                continue;
            }
            // Recovery reports refusal; only explicit checkout can retire the old debit instruction.
            if (!$elements && $declined) {
                if ($recovery !== null) $this->notifyRecoveryRefusal($invoice, $this->paymentFailureReason($intent->last_payment_error->code ?? null),
                    array_replace($attempt, ['confirmation' => null]));
                return $intent;
            }
            $usesElements = $this->isElementsAttempt($attempt, $intent);
            $changeFlow = $usesElements && !$elements && isset($attempt['agreement_id'])
                || $elements && !$usesElements && $intent->status === 'requires_payment_method';
            $adoptedAutomatic = str_starts_with($attempt['key'], 'adopt_') && ($intent->confirmation_method ?? 'automatic') !== 'manual';
            $revokedAutoPay = $elements && isset($attempt['auto_pay_agreement'])
                && (int) ($this->autoPayDefault($invoice->user)['agreement_id'] ?? 0) !== $attempt['auto_pay_agreement'];
            $mismatchedElements = $elements && $usesElements
                && !self::matchesRequestedMethodTypes($intent->payment_method_types ?? [], ['card', 'link']);
            $failedElements = $usesElements && $intent->status === 'requires_payment_method' && !empty($intent->last_payment_error);
            if ($changeFlow || $adoptedAutomatic || $failedElements || $revokedAutoPay || $mismatchedElements
                || strtolower($intent->currency) !== strtolower($invoice->currency_code)
                || $intent->customer !== $invoice->user->properties()->where('key', 'stripe_id')->first()?->value) {
                // Retire failed Elements authentication and changes between native Pay and Elements.
                try {
                    $fresh = $this->request('get', '/payment_intents/' . $intent->id);
                    $this->sendPaymentAction($invoice, $fresh, 'cancel', scan: $scan, automated: $automated);
                }
                catch (RequestException | ConnectionException $e) {
                    $this->paymentStripeUnavailable = true;
                    $this->storePaymentAttempt($invoice, $attempt, ['retry' => true]);
                    $this->paymentPending('We are checking the earlier payment before replacing it.');
                }
                // Read Stripe again: only a proven cancellation permits replacement.
                continue;
            }
            try {
                if (isset($intent->amount) && $intent->amount !== $attempt['due_amount']) {
                    $fresh = $this->request('get', '/payment_intents/' . $intent->id);
                    $intent = $this->sendPaymentAction($invoice, $fresh, 'amount', scan: $scan, automated: $automated);
                    if ($intent->status === 'canceled') continue;
                }
            } catch (RequestException | ConnectionException $e) {
                if ($e instanceof RequestException && $this->definitePaymentRefusal($e)) {
                    $this->storePaymentAttempt($invoice, $attempt, ['retry' => false, 'agreement_id' => null, 'confirmation' => null], confirmationOnly: true);
                    throw new DisplayException($this->paymentRefusalReason($e, $invoice));
                }
                $this->storePaymentAttempt($invoice, $attempt, ['retry' => true]);
                $this->paymentStripeUnavailable = true;
                $this->paymentPending('Stripe is unavailable. We will check this payment automatically.');
            }
            return $intent;
        }
        $this->paymentPending('Payment changed while loading. Refresh the invoice.');
    }

    private function reservePaymentAttempt($invoice, array $data, bool $elements = false, ?string $expectedRenewalKey = null, bool $recovering = false): array
    {
        $this->paymentRetryReserved = false;
        $domains = !empty($data['renewal_start']) && $this->retainedRenewalInvoice($invoice)
            ? $this->domainsRenewalContext($invoice) : null;
        $attempt = $this->withPaymentLock($invoice, function ($user, $current) use ($data, $elements, $domains, $expectedRenewalKey, $recovering) {
            // Lock the native renewal's orders and services before reading any payment rows.
            $renewalServices = null;
            if (!empty($data['renewal_start']) && $current->status === 'pending' && ($ids = $this->nativeRenewalServices($current))) {
                $renewalServices = $this->lockPaymentServices($ids);
            }
            $amount = $this->paymentBalance($current);
            if ($current->status !== 'pending' || $amount <= 0) throw new DisplayException('This invoice has no payment due. Refresh the invoice.');
            $attempt = $this->readPaymentAttempt($user, $current);
            $this->requireDomainsRenewalAttempt($attempt, $expectedRenewalKey);
            $resuming = $recovering || $expectedRenewalKey !== null;
            if ($resuming && (!$attempt || !empty($attempt['renewal_only']))) $this->paymentPending();
            if (!$resuming && !empty($data['renewal_start']) && !isset($data['accepted_amount'])
                && (!empty($attempt['renewal']) || !empty($attempt['automatic_renewal']))) $this->paymentPending();
            if (in_array($attempt['confirmation']['phase'] ?? null, ['reserved', 'sending'], true)) {
                if ($resuming) return $attempt + ['due_amount' => $amount];
                $claim = $attempt['confirmation'];
                // A turn-on and pay's consent belongs to its own confirmation; another one's claim cannot carry it.
                if (isset($data['auto_pay_consent']) && $data['auto_pay_consent'] !== ($attempt['auto_pay_consent'] ?? null)) {
                    throw new DisplayException('We are checking the earlier payment. Refresh the invoice for its status.');
                }
                if (isset($data['agreement_id']) && $data['agreement_id'] != ($claim['agreement'] ?? null)
                    || isset($data['accepted_amount'], $claim['amount']) && $data['accepted_amount'] !== $claim['amount']
                    || isset($data['accepted_currency'], $claim['currency']) && strtolower($data['accepted_currency']) !== strtolower($claim['currency'])) {
                    $this->paymentPending('We are checking the earlier payment. Refresh the invoice for its status.');
                }
                return $attempt + ['due_amount' => $amount];
            }
            $inputs = array_intersect_key($data, $inputKeys = array_flip(['accepted_amount', 'accepted_currency', 'auto_pay_agreement', 'auto_pay_consent']));
            $quote = $resuming && !empty($attempt['agreement_id']) && empty($attempt['confirmation']) ? $attempt : $inputs;
            if (!($elements && $attempt) && isset($quote['accepted_currency']) && strtolower($current->currency_code) !== $quote['accepted_currency']) {
                throw new DisplayException('The amount due changed. Refresh the invoice before paying.');
            }
            if ($resuming) return $attempt + ['due_amount' => $amount];
            $customerPay = $elements || array_key_exists('renewal_start', $data) && !$data['renewal_start'];
            $context = array_intersect_key($attempt ?? $data, array_flip(['renewal', 'automatic_renewal', 'customer_payment'])) + $inputs;
            if (!($elements && $attempt) && isset($context['auto_pay_agreement']) && empty($attempt['confirmation']) && empty($attempt['funds_pending'])
                && (int) ($this->autoPayDefault($user, true)['agreement_id'] ?? 0) !== $context['auto_pay_agreement']) {
                throw new DisplayException('The Auto Pay card changed. Refresh Payment methods before paying.');
            }
            if (!empty($attempt['renewal_only'])) {
                if (!$customerPay) throw new DisplayException('This renewal is waiting for its next automatic retry. Open the invoice to pay now.');
                $attempt = null;
            }
            if (!empty($attempt['notice_only'])) $attempt = null; // A new Pay starts fresh; this marker can only notify.
            if (!$attempt) {
                // Earlier bank debits have a transaction ID but no attempt property.
                $processing = $this->lockedTransactions($current->transactions(), 'processing');
                foreach ($processing as $transaction) {
                    if (($transaction->gateway->extension ?? null) === 'AeStripe') {
                        $attempt = ['key' => 'adopt_' . $transaction->transaction_id, 'created' => time(), 'intent' => $transaction->transaction_id, 'retry' => true];
                        break;
                    }
                }
            }
            if (!$attempt) {
                $attempt = $this->newPaymentAttempt($current, array_replace($data, [
                    'customer' => $user->properties()->where('key', 'stripe_id')->firstOrFail()->value,
                ]), $amount, $elements);
                $attempt = array_replace($attempt, $context);
                if (!empty($data['renewal_start']) && empty($attempt['customer_payment'])
                    && !isset($attempt['automatic_renewal']) && ($renewalServices !== null || $this->retainedRenewalInvoice($current))) {
                    $attempt['automatic_renewal'] = true;
                    $renewal = $this->renewalEnrollment($current, (int) $data['agreement_id'], $domains, $renewalServices);
                    if ($renewal) $attempt['renewal'] = $renewal;
                }
            }
            if ($customerPay) {
                unset($attempt['automatic_renewal'], $attempt['failure_reason'], $attempt['failure_notified']);
                if (isset($attempt['renewal'])) $attempt['renewal'] = $this->stopRenewal($attempt['renewal']);
                $attempt['customer_payment'] = true; // Only an explicit customer takeover removes automatic authority.
            } elseif (!empty($data['renewal_start']) && empty($attempt['customer_payment']) && ($renewalServices !== null || $this->retainedRenewalInvoice($current))) {
                $attempt['automatic_renewal'] = true;
            }
            if (isset($data['agreement_id']) && (empty($attempt['automatic_renewal'])
                || ($attempt['renewal']['state'] ?? null) === 'active' && empty($attempt['confirmation']))) {
                $attempt = array_replace(array_diff_key($attempt, $inputKeys), $inputs);
                $attempt['agreement_id'] = $data['agreement_id'];
                $attempt['agreement_pending'] = true;
                $attempt['retry'] = true;
            }
            $this->writePaymentAttempt($user, $current, $attempt);
            return $attempt + ['due_amount' => $amount];
        });
        $this->paymentRetryReserved = !empty($attempt['retry']);
        return $attempt;
    }

    private function rememberPaymentIntent($invoice, array $attempt, $intent): bool
    {
        $values = [
            'intent' => $intent->id,
            'latest_charge' => $intent->latest_charge->id ?? $intent->latest_charge ?? null,
            'funds_pending' => ($intent->amount_received ?? 0) > 0 || in_array($intent->status, ['succeeded', 'processing', 'requires_capture'], true),
            'retry' => !empty($attempt['confirmation']) || !empty($attempt['agreement_id']) || in_array($intent->status, ['succeeded', 'processing', 'requires_capture'], true),
        ];
        // An agreement is an interrupted instruction, never permission to repeat a debit.
        if (in_array($intent->status, ['succeeded', 'processing', 'requires_capture', 'requires_action'], true)) $values['agreement_id'] = null;
        if ($this->declinedCommand($attempt, $intent) || in_array($intent->status, ['processing', 'requires_capture'], true)) {
            $values += ['agreement_id' => null, 'confirmation' => null];
            $values['retry'] = $values['funds_pending'];
        }
        return $this->withPaymentLock($invoice, function ($user, $current) use ($attempt, $intent, $values) {
            $stored = $this->readPaymentAttempt($user, $current);
            if (($stored['key'] ?? null) !== $attempt['key']) return false;
            if (!$this->samePaymentCommand($stored, $attempt)
                || $intent->status === 'canceled' && !(($intent->amount_received ?? null) > 0)
                    && !$this->verifiedPaymentCancellation($intent, $user, $current, $stored + ['intent' => $intent->id])) $this->paymentPending();
            $refused = $this->declinedCommand($stored, $intent);
            if ($refused) $this->keepPreviousFailedAttempt($stored, $intent);
            $this->writePaymentAttempt($user, $current, array_replace($stored, $values));
            // The earlier refusal, cleared confirmation and new outcome commit together.
            if ($refused) $this->recordIntentPayment($intent, 'failed');
            return true;
        });
    }

    private function keepPreviousFailedAttempt(array $attempt, $intent): void
    {
        // A rolled-back confirmation can still have its earlier refusal under the intent ID.
        if (!empty($attempt['confirmation']['previous_charge'])
            && $attempt['confirmation']['previous_charge'] !== ($intent->latest_charge ?? null)) {
            $this->keepFailedAttempt((object) ['id' => $intent->id, 'latest_charge' => $attempt['confirmation']['previous_charge']]);
        }
    }

    /**
     * Native payments are keyed by transaction ID, so confirming a refused intent again would overwrite its Failed row
     * with the new outcome. Re-key the earlier refusal by its charge first, so every attempt stays on the invoice.
     */
    private function keepFailedAttempt($intent): void
    {
        $charge = is_string($intent->latest_charge ?? null) && $intent->latest_charge !== '' ? $intent->latest_charge : 'failed_' . bin2hex(random_bytes(6));
        // By primary key: an update by transaction_id would lock every row and gap of invoice_transactions.
        $failed = array_map(fn ($row) => $row->id, $this->lockedTransactions(InvoiceTransaction::where('transaction_id', $intent->id), 'failed'));
        if ($failed) InvoiceTransaction::whereKey($failed)->update(['transaction_id' => $intent->id . ':' . $charge]);
    }

    private function failedPaymentId($intent, array $attempt): string
    {
        $charge = is_object($intent->latest_charge ?? null) ? ($intent->latest_charge->id ?? null) : ($intent->latest_charge ?? null);
        $source = $charge ?: ($attempt['refusal_key'] ?? $attempt['confirmation']['key'] ?? $attempt['key'] ?? null);
        return $source ? $intent->id . ':' . $source : $intent->id;
    }

    private function hasFailedPayment($invoice, string $id): bool
    {
        foreach ($invoice->transactions()->where('status', 'failed')->get() as $row) {
            if ($row->transaction_id === $id || str_starts_with($row->transaction_id, $id . ':')) return true;
        }
        return false;
    }

    private function chargeOfCommand(array $attempt, $intent): bool
    {
        $charge = $intent->latest_charge->id ?? $intent->latest_charge ?? null;
        return is_string($charge) && $charge !== '' && (isset($attempt['confirmation'])
            ? $charge !== ($attempt['confirmation']['previous_charge'] ?? null)
            : $charge === ($attempt['latest_charge'] ?? null));
    }

    private function declinedCommand(array $attempt, $intent, bool $confirmRefused = false): bool
    {
        if ($intent->status !== 'requires_payment_method' || ($intent->amount_received ?? null) !== 0) return false;
        $phase = $attempt['confirmation']['phase'] ?? null;
        if ($confirmRefused || $phase === 'observed') return true;
        return $phase === 'sending' && $this->chargeOfCommand($attempt, $intent);
    }

    private function newPaymentAttempt($invoice, array $data, int $amount, bool $elements = false): array
    {
        $params = $this->checkoutPaymentData($invoice, $amount, $data['customer']);
        if ($elements) $params['allowed_payment_method_types'] = ['card', 'link'];
        else $params['confirmation_method'] = 'manual';
        $key = 'checkout_' . bin2hex(random_bytes(16));
        $params['metadata']['ae_stripe_attempt'] = $key;
        return ['version' => 2, 'key' => $key, 'created' => time(), 'params' => $params, 'elements' => $elements];
    }

    private function isElementsAttempt(array $attempt, $intent): bool
    {
        return !empty($attempt['elements']) && ($attempt['intent'] ?? $intent->id) === $intent->id
            && ($intent->confirmation_method ?? null) === 'automatic';
    }

    private function retireFailedElementsPayment($invoice, $intent)
    {
        if (($intent->status ?? null) !== 'requires_payment_method' || empty($intent->last_payment_error)) return $intent;
        $elements = $this->withPaymentLock($invoice, fn ($user, $current) => $this->isElementsAttempt($this->readPaymentAttempt($user, $current) ?? [], $intent));
        if (!$elements) return $intent;
        $fresh = $this->request('get', '/payment_intents/' . $intent->id);
        return $fresh->status === 'requires_payment_method' && !empty($fresh->last_payment_error)
            ? $this->sendPaymentAction($invoice, $fresh, 'cancel') : $fresh;
    }

    /**
     * Runs $callback under the customer's extension scope and the invoice's exact primary key, and runs it again when MariaDB
     * rolls it back as a deadlock victim. With $rerun, a rolled back transaction runs again only while $rerun() is
     * true: a callback that sends a Stripe write makes it false first, so that write is never sent twice.
     * Shared money order: gateway scope, owner and any credit used, invoice and its items, then dependent rows.
     * An invoice-only native transaction must defer any work that needs the gateway scope or owner.
     */
    private function withPaymentLock($invoice, callable $callback, ?callable $rerun = null, bool $withCredit = false, ?callable $missingInvoice = null)
    {
        $locked = function () use ($invoice, $callback, $withCredit, $missingInvoice) {
            $user = User::where('id', $invoice->user_id)->lockForUpdate()->firstOrFail();
            $credit = $withCredit ? $this->lockedCredit($user, $invoice->currency_code) : null;
            $query = Invoice::where('id', $invoice->id)->lockForUpdate();
            $current = $missingInvoice ? $query->first() : $query->firstOrFail();
            if (!$current) return $missingInvoice();
            abort_unless($current->user_id === $user->id, 403);
            abort_unless(!$withCredit || $current->currency_code === $invoice->currency_code, 409);
            $current->setRelation('items', $current->items()->orderBy('id')->lockForUpdate()->get());
            return $callback($user, $current, $credit);
        };
        for ($attempt = 1; ; ++$attempt) {
            try {
                return ExtensionLocks::transaction('user:' . $invoice->user_id, $locked, $rerun ? 1 : self::SETTLEMENT_ATTEMPTS);
            } catch (\Throwable $e) {
                if ($attempt >= self::SETTLEMENT_ATTEMPTS || DB::transactionLevel() > 0 || ($rerun && !$rerun())) throw $e;
                $queryError = $e instanceof QueryException ? $e : $e->getPrevious();
                if ($queryError instanceof QueryException && str_ends_with($queryError->getSql(), ' for update' . self::LOCK_WITHOUT_WAIT)
                    && in_array((int) ($queryError->errorInfo[1] ?? 0), [1205, 3572], true)) {
                    // Core service upgrades can already hold a service before taking its owner. Wait on that
                    // row here, after rolling back the money prefix, then recheck the complete scope.
                    $sql = substr($queryError->getSql(), 0, -strlen(self::LOCK_WITHOUT_WAIT));
                    DB::transaction(fn () => DB::select($sql, $queryError->getBindings()));
                } elseif (!$rerun || !$this->lockConflict($e)) {
                    throw $e;
                }
            }
        }
    }

    /** Lock referenced orders before services and recheck a service if its order changed during discovery. */
    private function lockPaymentServices(array $ids): array
    {
        sort($ids, SORT_NUMERIC);
        $orderIds = [];
        foreach ($ids as $id) {
            $orderId = Service::where('id', $id)->first()?->order_id ?? null;
            if ($orderId !== null) $orderIds[$orderId] = $orderId;
        }
        sort($orderIds, SORT_NUMERIC);
        $lock = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'for update' . self::LOCK_WITHOUT_WAIT : true;
        foreach ($orderIds as $id) {
            Order::where('id', $id)->lock($lock)->firstOrFail();
        }
        $services = [];
        foreach ($ids as $id) {
            $query = Service::where('id', $id);
            $service = ($lock === true ? $query->lockForUpdate() : $query->lock($lock))->first();
            if (!$service) continue;
            $orderId = $service->order_id ?? null;
            abort_unless($orderId === null || in_array($orderId, $orderIds, true), 409);
            $services[$id] = $service;
        }
        return $services;
    }

    /** A deadlock or lock wait timeout, after which MariaDB has rolled the work back and it can run again. */
    private function lockConflict(\Throwable $e): bool
    {
        return $e instanceof \Illuminate\Database\DeadlockException || $e instanceof \Illuminate\Database\QueryException
            && preg_match('/SQLSTATE\[40001\]|Deadlock found when trying to get lock|Lock wait timeout exceeded/', $e->getMessage());
    }

    private function paymentBalance($invoice): int
    {
        $paid = array_sum(array_map(fn ($row) => $row->amount, $this->lockedTransactions($invoice->transactions(), 'succeeded')));
        return $this->toMinorUnits($invoice->total - $paid, $invoice->currency_code);
    }

    private function readPaymentAttempt($user, $invoice): ?array
    {
        $stored = $this->lockedUserProperty($user, 'ae_stripe_checkout_' . $invoice->id)?->value;
        return $stored ? $this->clearFinishedPaymentConstraints(json_decode($stored, true, flags: JSON_THROW_ON_ERROR)) : null;
    }

    /** Read extension properties under the customer's extension scope, without locking shared index gaps. */
    private function lockedUserProperty($user, string $key)
    {
        return $user->properties()->where('key', $key)->first();
    }

    /** Read and sort the customer's extension properties without a locking range scan. */
    private function lockedUserProperties($user, string $prefix): array
    {
        $rows = [];
        foreach ($user->properties()->where('key', 'like', $prefix . '%')->get() as $row) {
            if ($locked = $user->properties()->where('key', $row->key)->first()) $rows[] = $locked;
        }
        return $rows;
    }

    /**
     * Discover payments after the invoice lock, then lock existing rows by primary key in id order. An enclosing
     * transaction needs locking discovery because its earlier read view can omit newly committed payments. Fresh
     * transactions avoid range locks: invoice_transactions has no transaction_id index, and even invoice_id locks
     * share an index gap with the next invoice, so two settlements that subsequently insert could deadlock.
     */
    private function lockedTransactions($query, ?string $status = null): array
    {
        $query = $status === null ? $query : $query->where('status', $status);
        $ids = ExtensionLocks::currentRead($query)->pluck('id')->all();
        $locked = [];
        sort($ids);
        foreach ($ids as $id) {
            $row = InvoiceTransaction::whereKey($id)->lockForUpdate()->first();
            if (!$row) continue;
            if ($status === null || ($row->status->value ?? $row->status) === $status) $locked[] = $row;
        }
        return $locked;
    }

    /**
     * The owner's account credit in a currency, then locked by primary key. Creation callers take the core user row
     * before the transaction's first plain read. Null when there is none; the caller inserts without a locking read. A locking
     * read of a missing credit locks the credits user_id index gap shared with other customers, and two customers who
     * each lock that gap and then insert their credit deadlock.
     */
    private function lockedCredit($user, string $currency): ?Credit
    {
        $credit = Credit::where('user_id', $user->id)->where('currency_code', $currency)->orderBy('id');
        $id = ExtensionLocks::currentRead($credit)->value('id');
        return $id ? Credit::whereKey($id)->lockForUpdate()->first() : null;
    }

    private function clearFinishedPaymentConstraints(array $attempt): array
    {
        // An ended instruction cannot constrain a later Pay. Unknown confirmations and funds keep their constraints.
        if (empty($attempt['agreement_id']) && empty($attempt['confirmation']) && empty($attempt['funds_pending']) && empty($attempt['state'])) {
            unset($attempt['accepted_amount'], $attempt['accepted_currency'], $attempt['auto_pay_agreement'], $attempt['auto_pay_consent']);
        }
        return $attempt;
    }

    private function writePaymentAttempt($user, $invoice, array $attempt): void
    {
        $attempt = $this->clearFinishedPaymentConstraints($attempt);
        if (empty($attempt['agreement_id'])) unset($attempt['agreement_pending']);
        $user->properties()->updateOrCreate(['key' => 'ae_stripe_checkout_' . $invoice->id], ['value' => json_encode($attempt, JSON_THROW_ON_ERROR)]);
    }

    private function replacePaymentAttempt($invoice, array $attempt): void
    {
        $this->withPaymentLock($invoice, function ($user, $current) use ($attempt) {
            $stored = $this->readPaymentAttempt($user, $current);
            if ($this->samePaymentCommand($stored, $attempt)) $this->endPaymentAttempt($user, $current, $stored);
        });
    }

    private function endPaymentAttempt($user, $invoice, array $attempt, bool $retiredWithoutFunds = false): void
    {
        if (isset($attempt['renewal']) && $invoice->status === 'pending' && $this->paymentBalance($invoice) > 0) {
            $schedule = array_intersect_key($attempt, array_flip(['version', 'key', 'created', 'renewal',
                'scanned_at', 'failure_reason', 'failure_notified']));
            if ($schedule['renewal']['state'] === 'active') {
                $schedule['renewal']['state'] = $retiredWithoutFunds && !empty($schedule['renewal']['retry_due']) ? 'waiting' : 'stopped';
                unset($schedule['renewal']['retry_due']);
            }
            $this->writePaymentAttempt($user, $invoice, $schedule + ['renewal_only' => true, 'retry' => false]);
        } else $user->properties()->where('key', 'ae_stripe_checkout_' . $invoice->id)->delete();
    }

    private function rotatePaymentAttempt($invoice, array $attempt, ?string $expectedRenewalKey = null): ?string
    {
        return $this->withPaymentLock($invoice, function ($user, $current) use ($attempt, $expectedRenewalKey) {
            $stored = $this->readPaymentAttempt($user, $current);
            $this->requireDomainsRenewalAttempt($stored, $expectedRenewalKey);
            if (!$this->samePaymentCommand($stored, $attempt) || ($stored['intent'] ?? null) !== ($attempt['intent'] ?? null)
                || !empty($stored['retire']) || !empty($stored['action'])) return null;
            // Only an unsent instruction can move. Confirmations belong to their original intent.
            if (!empty($stored['confirmation']) || empty($stored['agreement_id']) && empty($stored['automatic_renewal'])) {
                $this->endPaymentAttempt($user, $current, $stored);
                return null;
            }
            $customer = $stored['params']['customer'] ?? $user->properties()->where('key', 'stripe_id')->firstOrFail()->value;
            $next = $this->newPaymentAttempt($current, ['customer' => $customer], $this->paymentBalance($current),
                empty($stored['agreement_id']) && !empty($stored['elements']));
            unset($stored['intent'], $stored['latest_charge'], $stored['refusal_key'], $stored['notified_charge']);
            $this->writePaymentAttempt($user, $current, array_replace($stored, $next));
            return $next['key'];
        });
    }

    private function storePaymentAttempt($invoice, array $attempt, array $values, bool $confirmationOnly = false): bool
    {
        return $this->withPaymentLock($invoice, function ($user, $current) use ($attempt, $values, $confirmationOnly) {
            $stored = $this->readPaymentAttempt($user, $current);
            if ($confirmationOnly && !$this->samePaymentCommand($stored, $attempt)) return false;
            if (($stored['key'] ?? null) !== $attempt['key']) return false;
            $this->writePaymentAttempt($user, $current, array_replace($stored, $values));
            return true;
        });
    }

    private function samePaymentCommand(?array $stored, array $attempt): bool
    {
        return isset($stored['key']) && $stored['key'] === ($attempt['key'] ?? null)
            && ($stored['confirmation']['key'] ?? null) === ($attempt['confirmation']['key'] ?? null)
            && ($stored['refusal_key'] ?? null) === ($attempt['refusal_key'] ?? null);
    }

    private function confirmationMatchesCaller(array $claim, array $params, ?BillingAgreement $agreement, ?int $amount, ?string $currency): bool
    {
        // Recovery supplies stored confirm fields; callers may also supply the complete instruction.
        $frozen = array_replace($claim['params'], array_intersect_key($claim['updates'] ?? [], array_flip(['metadata', 'setup_future_usage'])));
        return ($claim['agreement'] ?? null) == $agreement?->id && ($frozen == $params || $claim['params'] == $params)
            && (!isset($claim['amount'], $amount) || $claim['amount'] === $amount)
            && (!isset($claim['currency'], $currency) || strtolower($claim['currency']) === strtolower($currency));
    }

    private function confirmAttempt($invoice, string $intentId, array $params, ?BillingAgreement $agreement = null, ?int $expectedAmount = null, ?string $expectedCurrency = null, bool $callerQuote = false, ?string $expectedRenewalKey = null, ?array $recovery = null, ?array $callerConsent = null, ?array $scan = null)
    {
        // Commit the confirmation identity before HTTP. Other extension paths honor this claim until its answer is recorded.
        $attempt = $this->withPaymentLock($invoice, function ($user, $current) use ($intentId, $params, $agreement, $expectedAmount, $expectedCurrency, $callerQuote, $expectedRenewalKey, $recovery, $callerConsent) {
            $attempt = $this->readPaymentAttempt($user, $current);
            $this->requireDomainsRenewalAttempt($attempt, $expectedRenewalKey);
            if (($attempt['intent'] ?? null) !== $intentId || $recovery !== null && !$this->samePaymentCommand($attempt, $recovery)) $this->paymentPending('Payment changed. Refresh the invoice to check its status.');
            if ($callerConsent !== null && $callerConsent !== [$attempt['auto_pay_agreement'] ?? null, $attempt['auto_pay_consent'] ?? null]) {
                $this->paymentPending();
            }
            // The payment's turn-on and pay consent goes on every confirmation of it, including one recovery rebuilds.
            if (!empty($attempt['auto_pay_consent']) && !isset($params['confirmation_token'])) {
                $params['metadata'] = array_replace($params['metadata'] ?? [], ['ae_stripe_auto_pay_consent' => $attempt['auto_pay_consent']]);
            }
            if ($callerQuote) {
                // The caller confirms the quote it accepted. Another payment may have stored a different quote on this
                // shared attempt meanwhile; that one is never confirmed in this caller's name.
                if (($attempt['accepted_amount'] ?? null) !== $expectedAmount
                    || strtolower((string) ($attempt['accepted_currency'] ?? '')) !== strtolower((string) $expectedCurrency)) {
                    throw new DisplayException('The amount due changed. Refresh the invoice before paying.');
                }
            } else {
                $expectedAmount = $attempt['accepted_amount'] ?? $expectedAmount;
                $expectedCurrency = $attempt['accepted_currency'] ?? $expectedCurrency
                    ?? $attempt['confirmation']['currency'] ?? $attempt['params']['currency'] ?? null;
            }
            if (!empty($attempt['confirmation']) && (in_array($attempt['confirmation']['phase'] ?? null, ['reserved', 'sending'], true) || !empty($attempt['automatic_renewal']))
                && !$this->confirmationMatchesCaller($attempt['confirmation'], $params, $agreement, $expectedAmount, $expectedCurrency)) {
                $this->paymentPending('We are checking the earlier payment. Refresh the invoice for its status.');
            }
            if (!empty($attempt['automatic_renewal'])) {
                if (($attempt['renewal']['state'] ?? null) !== 'active') throw new DisplayException('Auto Pay stopped for this renewal. Open the invoice to pay the amount due.');
            }
            if (in_array($attempt['confirmation']['phase'] ?? null, ['reserved', 'sending'], true)) return $attempt;
            $key = 'confirm_' . bin2hex(random_bytes(16));
            if (($attempt['confirmation']['phase'] ?? null) === 'observed') {
                [$root, $round] = array_pad(explode('#', $attempt['confirmation']['key'], 2), 2, 0);
                $key = $root . '#' . ($round + 1);
            }
            $attempt['confirmation'] = ['key' => $key, 'params' => $params, 'agreement' => $agreement?->id, 'amount' => $expectedAmount, 'currency' => $expectedCurrency, 'previous_charge' => $attempt['latest_charge'] ?? null, 'phase' => 'reserved'];
            // Keep this identity after the confirmation is cleared; another Pay can reuse the checkout attempt.
            $attempt['refusal_key'] = $attempt['confirmation']['key'];
            unset($attempt['agreement_pending']); // The confirmation now owns this instruction.
            $attempt['retry'] = true;
            $attempt['failure_reason'] = null;
            $attempt['failure_notified'] = false;
            if ($expectedAmount !== null) $attempt['checkout_amount'] = $expectedAmount;
            if (isset($params['confirmation_token'])) $attempt['agreement_id'] = null;
            $this->writePaymentAttempt($user, $current, $attempt);
            return $attempt;
        });
        $expectedCurrency = $attempt['confirmation']['currency'] ?? $attempt['params']['currency'] ?? null;
        $params = array_replace($attempt['confirmation']['params'], array_intersect_key($attempt['confirmation']['updates'] ?? [], array_flip(['metadata', 'setup_future_usage'])));
        $expectedAmount = $attempt['confirmation']['amount'];
        $writeStarted = $confirmStarted = false;
        $previous = null;
        // Records Stripe's answer: a proven refusal ends this confirmation, and a declined renewal is recorded as failed.
        // The refusal, the failed payment and the renewal policy commit in one owner and invoice transaction, or not at all.
        $record = function ($outcome, bool $oneShot = false) use ($invoice, $attempt, $expectedRenewalKey, $recovery, &$previous) {
            return $this->withPaymentLock($invoice, function ($user, $current) use ($outcome, $invoice, $attempt, $expectedRenewalKey, $recovery, $previous) {
                // A late answer belongs only to its own confirmation, never to a later instruction on the same intent.
                $stored = $this->readPaymentAttempt($user, $current);
                if (!$this->samePaymentCommand($stored, $attempt)) {
                    if (!is_array($outcome) && $outcome->status !== 'requires_payment_method') return $outcome;
                    return new PaymentPendingException('Payment changed. Refresh the invoice to check its status.');
                }
                // Repeat the idempotent re-key if the confirmation transaction rolled back.
                if ($previous) $this->keepFailedAttempt($previous);
                if (is_array($outcome)) {
                    [$fresh, $e] = [$outcome['refused'], $outcome['error']];
                    if ($fresh->status === 'canceled' && !$this->verifiedPaymentCancellation($fresh, $user, $current, $stored)) $this->paymentPending();
                    $declined = $this->declinedCommand($stored, $fresh, $outcome['confirm_refused']);
                    if (!$declined && ($stored['renewal']['state'] ?? null) === 'active') $stored['renewal'] = $this->stopRenewal($stored['renewal']);
                    $reason = $this->paymentRefusalReason($e, $invoice, $declined ? ($fresh->last_payment_error->code ?? null) : null,
                        $declined ? ($fresh->last_payment_error->decline_code ?? null) : null);
                    if ($declined) $this->recordIntentPayment($fresh, 'failed');
                    else $this->writePaymentAttempt($user, $current, array_replace($stored, ['retry' => false, 'confirmation' => null, 'agreement_id' => null]));
                    if ($recovery !== null && (!$declined || empty($stored['automatic_renewal']))) {
                        $this->notifyRecoveryRefusal($current, $reason, array_replace($stored, ['confirmation' => null]), source: $declined ? null : $stored['confirmation']['key']);
                    }
                    return $declined ? new PaymentDeclinedException($reason) : new DisplayException($reason);
                }
                if ($this->declinedCommand($stored, $outcome)) {
                    $this->recordIntentPayment($outcome, 'failed');
                    $reason = $this->paymentFailureReason($outcome->last_payment_error->code ?? null, $outcome->last_payment_error->decline_code ?? null);
                    if ($recovery !== null && empty($stored['automatic_renewal'])) {
                        $this->notifyRecoveryRefusal($current, $reason, array_replace($stored, ['confirmation' => null]));
                    }
                    return new PaymentDeclinedException($reason);
                }
                return $outcome;
            }, $oneShot ? fn () => false : null);
        };
        $outcome = $result = null;
        try {
            $intent = $this->request('get', '/payment_intents/' . $intentId);
            $method = $agreement && in_array($intent->status, ['requires_payment_method', 'requires_confirmation'], true)
                ? $this->request('get', '/payment_methods/' . $agreement->external_reference) : null;
            $previous = clone $intent;
            if ($attempt['confirmation']['phase'] !== 'observed') $previous->latest_charge = $attempt['confirmation']['previous_charge'];
            $send = $this->withPaymentLock($invoice, function ($user, $current) use ($attempt, $intent, $params, $agreement, $method, $expectedAmount, $expectedCurrency, $expectedRenewalKey) {
                $stored = $this->readPaymentAttempt($user, $current);
                $this->requireDomainsRenewalAttempt($stored, $expectedRenewalKey);
                if (!$this->samePaymentCommand($stored, $attempt) || !empty($stored['action']) || !empty($stored['retire'])
                    || $intent->status === 'canceled' && !(($intent->amount_received ?? null) > 0)
                        && !$this->verifiedPaymentCancellation($intent, $user, $current, $stored)) $this->paymentPending();
                if (!in_array($intent->status, ['requires_payment_method', 'requires_confirmation'], true)) return $intent;
                if (!isset($intent->amount_received)) $this->paymentPending();
                if (!empty($stored['automatic_renewal'])) {
                    $authority = ($stored['renewal']['state'] ?? null) === 'active' ? $this->renewalAuthority($current, $stored['renewal']) : false;
                    if ($authority === null) $this->paymentPending();
                    if (!$authority) {
                        if ($expectedRenewalKey !== null && ($stored['confirmation']['phase'] ?? null) === 'sending') return 'cancel_revoked';
                        if ($expectedRenewalKey !== null) {
                            $stored['renewal']['state'] = 'stopped';
                            $this->writePaymentAttempt($user, $current, $stored);
                        }
                        return new DisplayException('Auto Pay stopped for this renewal. Open the invoice to pay the amount due.');
                    }
                }
                if (isset($stored['auto_pay_agreement'])
                    && (int) ($this->autoPayDefault($user, true)['agreement_id'] ?? 0) !== $stored['auto_pay_agreement']) {
                    return new DisplayException('The Auto Pay card changed. Refresh Payment methods before paying.');
                }
                $amount = $this->paymentBalance($current);
                if (isset($stored['confirmation']['updates']) && ($stored['confirmation']['updates']['amount'] ?? null) !== $amount) {
                    $this->paymentPending('The amount due changed. We are checking the earlier payment automatically.');
                }
                if ($current->status !== 'pending' || $amount <= 0) return new DisplayException('This invoice has no payment due. Refresh the invoice.');
                if ($expectedCurrency !== null && strtolower($current->currency_code) !== strtolower($expectedCurrency)
                    || strtolower($intent->currency) !== strtolower($current->currency_code) || $expectedAmount !== null && $amount !== $expectedAmount) {
                    return new DisplayException('The amount due changed. Refresh the invoice before paying.');
                }
                if ($agreement) {
                    if (($stored['agreement_id'] ?? $agreement->id) != $agreement->id) return new DisplayException('The payment method changed. Choose your payment method again.');
                    $active = BillingAgreement::where('id', $agreement->id)->lockForUpdate()->first();
                    if (!$active || $active->user_id != $user->id || ($active->gateway->extension ?? null) !== 'AeStripe'
                        || $active->external_reference !== $params['payment_method']) {
                        return new DisplayException('This payment method was removed. Choose another payment method.');
                    }
                    $index = $this->savedMethodIndex($user, $active->external_reference, $intent->customer, $active->gateway);
                    if (!empty($index['removing']) || !empty($index['removed'])) return new DisplayException('This payment method was removed. Choose another payment method.');
                    if (($method->customer ?? null) !== $intent->customer) return new DisplayException('This payment method is no longer saved. Choose another payment method.');
                }
                if ($intent->customer !== $user->properties()->where('key', 'stripe_id')->first()?->value) return new DisplayException('The payment account changed. Refresh the invoice before paying.');
                if (($intent->confirmation_method ?? null) !== 'manual' && !$this->isElementsAttempt($stored, $intent)) return new DisplayException('The payment form changed. Refresh the invoice before paying.');
                if (isset($params['confirmation_token']) && (!$this->isElementsAttempt($stored, $intent)
                    || !self::matchesRequestedMethodTypes($intent->payment_method_types ?? [], ['card', 'link']))) return new DisplayException('The payment form changed. Refresh the invoice before paying.');
                if (isset($stored['confirmation']['updates'])) return $stored['confirmation'];
                $updates = ['amount' => $amount];
                foreach (['metadata', 'setup_future_usage'] as $field) {
                    if (array_key_exists($field, $params)) { $updates[$field] = $params[$field]; unset($params[$field]); }
                }
                $stored['confirmation']['updates'] = $updates;
                $stored['confirmation']['params'] = $params;
                $stored['confirmation']['phase'] = 'sending';
                $stored['confirmation']['sent_at'] = microtime(true);
                if (!empty($stored['renewal']['retry_due'])) {
                    ++$stored['renewal']['retries'];
                    unset($stored['renewal']['retry_due']);
                }
                $this->writePaymentAttempt($user, $current, $stored);
                return $stored['confirmation'];
            });
            if (is_array($send)) {
                $writeStarted = true;
                $this->request('post', '/payment_intents/' . $intentId, $send['updates'], $send['key'] . '_update');
                $confirmStarted = true;
                $outcome = $this->request('post', '/payment_intents/' . $intentId . '/confirm', $send['params'], $send['key']);
            } else $result = $send === 'cancel_revoked'
                ? $this->sendPaymentAction($invoice, $intent, 'cancel', $attempt, scan: $scan, automated: true) : $send;
        } catch (RequestException | ConnectionException $e) {
            if ($e instanceof RequestException && $writeStarted && $this->definitePaymentRefusal($e)) {
                try {
                    $fresh = $this->request('get', '/payment_intents/' . $intentId);
                    if (($fresh->amount_received ?? null) === 0 && in_array($fresh->status, ['requires_payment_method', 'requires_confirmation', 'canceled'], true)) {
                        $outcome = ['refused' => $fresh, 'error' => $e, 'confirm_refused' => $confirmStarted && $e->response->status() === 402];
                    } else $result = $fresh;
                } catch (RequestException | ConnectionException $readError) { $result = $readError; }
            } else $result = $e;
        }
        if ($outcome !== null) {
            try { $result = $record($outcome, true); }
            catch (\Throwable $e) {
                // Retry only local recording; the already-sent provider writes are never rerun.
                if (DB::transactionLevel() > 0 || !$this->lockConflict($e)) throw $e;
                try { $result = $record($outcome); }
                catch (\Throwable $e) {
                    if (DB::transactionLevel() > 0 || !$this->lockConflict($e)) throw $e;
                    report($e);
                    $this->paymentPending('We are checking this payment automatically. Refresh the invoice for its status.');
                }
            }
        }
        if ($result === null || $result instanceof RequestException || $result instanceof ConnectionException) {
            $this->paymentStripeUnavailable = true;
            $this->paymentPending('We are checking this payment automatically. Refresh the invoice for its status.');
        }
        if (!($result instanceof DisplayException) && !isset($result->amount_received)
            && !in_array($result->status, ['processing', 'requires_capture'], true)) $this->paymentPending();
        if ($recovery !== null && $outcome === null && $result instanceof DisplayException) {
            $this->notifyRecoveryRefusal($invoice, $result->getMessage(), $attempt);
        }
        if (!($result instanceof DisplayException) && ($result->amount_received ?? 0) > 0
            && !in_array($result->status, ['succeeded', 'processing', 'requires_capture'], true)) {
            $this->storePaymentAttempt($invoice, $attempt, ['funds_pending' => true, 'agreement_id' => null, 'confirmation' => null], confirmationOnly: true);
            $this->holdPaymentAttempt($invoice, $attempt, 'Stripe received part of this payment. Check the funds before replacing it.');
        }
        if (!($result instanceof DisplayException) && $result->status === 'requires_action') {
            $this->rememberAuthentication($invoice, $attempt, $result);
            return $result;
        }
        $this->storePaymentAttempt($invoice, $attempt, ['retry' => !($result instanceof DisplayException)
            && in_array($result->status, ['succeeded', 'processing', 'requires_capture'], true), 'confirmation' => null, 'agreement_id' => null, 'funds_pending' => !($result instanceof DisplayException)
                && (($result->amount_received ?? 0) > 0 || in_array($result->status, ['succeeded', 'processing', 'requires_capture'], true)),
            'latest_charge' => $result->latest_charge->id ?? $result->latest_charge ?? $attempt['latest_charge'] ?? null], confirmationOnly: true);
        if ($result instanceof DisplayException) throw $result;
        return $result;
    }

    private function rememberAuthentication($invoice, array $attempt, $intent): void
    {
        $command = $attempt['confirmation'];
        $params = ['return_url' => route('extensions.gateways.ae-stripe.payment-return', ['invoice' => $invoice->id]), 'use_stripe_sdk' => 'true']
            + array_intersect_key($command['params'], ['payment_method' => true]);
        $resume = ['params' => $params, 'amount' => $command['amount'] ?? $intent->amount,
            'currency' => $command['currency'] ?? $intent->currency, 'phase' => 'observed'] + $command;
        unset($resume['updates']);
        $this->storePaymentAttempt($invoice, $attempt, ['retry' => true, 'agreement_id' => null, 'confirmation' => $resume,
            'latest_charge' => $intent->latest_charge->id ?? $intent->latest_charge ?? $attempt['latest_charge'] ?? null], confirmationOnly: true);
    }

    private function definitePaymentRefusal(RequestException $e): bool
    {
        return $e->response->status() >= 400 && $e->response->status() < 500 && !in_array($e->response->status(), [409, 429], true);
    }

    private function paymentRefusalReason(RequestException $e, $invoice, ?string $fallbackCode = null, ?string $fallbackDecline = null): string
    {
        if (str_contains($e->response->json('error.message') ?? '', 'The currency provided')) return "This card can't be charged in " . $invoice->currency_code . '. Use another payment method.';
        if (in_array($e->response->status(), [401, 403], true)) return 'Payments are paused. Please check back later or contact support.';
        return $this->paymentFailureReason($e->response->json('error.code') ?? $fallbackCode, $e->response->json('error.decline_code') ?? $fallbackDecline);
    }

    /** The customer's words for a refusal. The decline code, when Stripe sends one, names the real reason. */
    private function paymentFailureReason(?string $code, ?string $declineCode = null): string
    {
        if ($declineCode === 'insufficient_funds') return 'Insufficient funds. Try a different card, or contact your bank.';
        if ($code === 'payment_intent_authentication_failure' || $declineCode === 'authentication_required') {
            return 'Your bank did not confirm this payment. You were not charged. Try again or use a different card.';
        }
        return match ($code) {
            'amount_too_small' => "This balance is below Stripe's minimum. Use account credit or contact support to pay it.",
            'card_declined' => 'Your bank declined this card. Try a different card, or contact your bank.',
            'expired_card' => 'This card has expired. Choose another payment method.',
            'resource_missing' => 'The saved payment details are no longer available. Choose another payment method.',
            default => 'Stripe refused this payment. Choose another payment method or contact support.',
        };
    }

    private function paymentPending(string $message = 'Payment pending. Refresh the invoice to check its status.'): never
    {
        throw new PaymentPendingException($message);
    }

    private function paymentReconcileMessage(): never
    {
        $this->paymentPending('Payment needs review. Contact support to check this payment.');
    }
}
