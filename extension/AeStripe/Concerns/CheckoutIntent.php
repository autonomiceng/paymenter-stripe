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
    /**
     * Every debit entry reserves one command: a fresh key, inputs frozen at reservation and one PaymentIntent, created
     * once under that key and confirmed only by the request holding the key. An earlier command's intent is read once
     * first. Funds or success settle it. An unanswered send or authentication keeps a competing Pay pending. A visible
     * decline ends it, and an unsent one ends only after Stripe confirms it canceled with no funds (PR 1b's check).
     * $resume continues that command only (recovery or a Domains renewal). Returns [command, intent].
     */
    private function checkoutIntent($invoice, array $data, bool $elements = false, ?string $expectedRenewalKey = null, ?array $resume = null, ?array $scan = null): array
    {
        $automated = $resume !== null || !empty($data['renewal_start']) && !isset($data['accepted_amount']);
        for ($round = 0; $round < 4; ++$round) {
            [$attempt, $earlier] = $this->reservePaymentAttempt($invoice, $data, $elements, $expectedRenewalKey, $resume);
            $creating = !isset($attempt['intent']);
            try {
                if ($creating && time() - $attempt['created'] >= 23 * 3600) {
                    // Its key may have expired. Creation never confirms, so an orphan cannot have charged. Recovery moves
                    // its command to a fresh key, keeping the renewal budget; anyone else ends it.
                    if ($resume === null) $this->replacePaymentAttempt($invoice, $attempt, retiredWithoutFunds: true);
                    else {
                        $resume = $this->rekeyPaymentAttempt($invoice, $attempt) ?? $this->paymentPending();
                        if ($expectedRenewalKey !== null) $expectedRenewalKey = $resume['key'];
                    }
                    continue;
                }
                $intent = $creating ? $this->request('post', '/payment_intents', $attempt['params'], $attempt['key'])
                    : $this->request('get', '/payment_intents/' . $attempt['intent']);
            } catch (RequestException | ConnectionException $e) {
                $refused = $e instanceof RequestException && $this->definitePaymentRefusal($e);
                if ($refused && $creating && !in_array($e->response->status(), [401, 403], true)) {
                    $reason = $this->paymentRefusalReason($e, $invoice);
                    $this->replacePaymentAttempt($invoice, $attempt, notice: $automated ? $reason : null);
                    throw new DisplayException($reason);
                }
                if ($refused && $e->response->status() === 404) $this->holdPaymentAttempt($invoice, $attempt, $this->missingPaymentReason());
                $this->paymentStripeUnavailable = true;
                // Only sent or due commands are retried; an idle form waits for its customer.
                if (empty($attempt['elements']) || isset($attempt['confirmation'])) $this->storePaymentAttempt($invoice, $attempt, ['retry' => true]);
                if ($refused && ($attempt['checks'] ?? 0) >= 2) $this->notifyPaymentAccessRefusal();
                $this->paymentPending($refused ? $this->paymentRefusalReason($e, $invoice) : 'Stripe is unavailable. We will check this payment automatically.');
            }
            if (empty($intent->id) || !$creating && $intent->id !== $attempt['intent']) {
                $this->holdPaymentAttempt($invoice, $attempt, 'Stripe returned a different payment ID. Link the verified payment before continuing.');
            }
            // The request that reserved this command owns it; a replaced reservation leaves only an unconfirmed orphan.
            if ($creating && !$this->rememberPaymentIntent($invoice, $attempt, $intent)) $this->paymentPending();
            $attempt['intent'] = $intent->id;
            if (!$earlier) return [$attempt, $intent];
            if ($creating) continue; // A replayed Create repeats its first answer: read the earlier intent fresh.
            if (!isset($intent->amount_received) && !in_array($intent->status, ['succeeded', 'processing', 'requires_capture'], true)) {
                $this->holdPaymentAttempt($invoice, $attempt, 'Stripe did not report the received amount. Check the funds before replacing this payment.');
            }
            if (!empty($attempt['action'])) {
                // Finish a claimed cancel whose reply was lost, then read the command again.
                try { $this->sendPaymentAction($invoice, $intent, 'cancel', scan: $scan, automated: $automated); }
                catch (RequestException | ConnectionException $e) {
                    $this->paymentStripeUnavailable = true;
                    $this->paymentPending('We are checking the earlier payment before replacing it.');
                }
                continue;
            }
            if ($intent->status === 'succeeded') {
                if (!$this->invoicePaymentSucceeded($invoice, $intent->id)) {
                    if (InvoiceTransaction::where('transaction_id', $intent->id)->where('status', 'succeeded')->exists()) {
                        $this->holdPaymentAttempt($invoice, $attempt, 'This Stripe payment was recorded on another invoice. Check its invoice before continuing.');
                    }
                    return [$attempt, $intent];
                }
                // Replay the settlement to clear an attempt left by an older version.
                $this->recordIntentPayment($intent, 'succeeded');
                continue;
            }
            if (in_array($intent->status, ['processing', 'requires_capture'], true)) return [$attempt, $intent];
            if (($intent->amount_received ?? 0) > 0) {
                $this->holdPaymentAttempt($invoice, $attempt, 'Stripe received part of this payment. Check the funds before replacing it.');
            }
            $declined = $intent->status === 'requires_payment_method' && !empty($intent->last_payment_error);
            if ($declined || $intent->status === 'canceled') {
                // Its own outcome ends the command: a verified cancel (a declined form, whose secret a bank check may have
                // exposed, is canceled too), or Failed settlement keyed by this intent.
                if (!$declined || !empty($attempt['elements'])) $this->cancelPaymentCommand($invoice, $attempt, $intent, recovered: $resume !== null);
                if ($declined || $this->processingPayment($invoice, $intent->id)) $this->recordIntentPayment($intent, 'failed');
                if ($declined && $resume !== null && empty($attempt['automatic_renewal'])) {
                    $this->notifyUnpaidInvoice($invoice, $this->paymentFailureReason($intent->last_payment_error->code ?? null, $intent->last_payment_error->decline_code ?? null), $attempt['key']);
                }
                if ($resume !== null) return [$attempt, $intent];
                continue;
            }
            if ($resume !== null) return [$attempt, $intent];
            // The customer's own authentication shows on the Pay page, and its return finishes it. Past that authentication,
            // a native debit's second Confirm belongs to the page or bank return that ran it: a new Pay gets pending.
            if ($elements && ($attempt['confirmation']['phase'] ?? null) === 'observed'
                && (!empty($attempt['elements']) || $intent->status === 'requires_action')) return [$attempt, $intent];
            if (isset($attempt['confirmation'])) $this->paymentPending('We are checking the earlier payment. Refresh the invoice for its status.');
            // The open form serves its first submit while it still matches the balance and this customer.
            if ($elements && !empty($attempt['elements']) && $attempt['version'] === 3 && $intent->amount === $attempt['due_amount']
                && self::matchesRequestedMethodTypes($intent->payment_method_types ?? [], ['card', 'link'])
                && strtolower($intent->currency) === strtolower($invoice->currency_code) && $intent->customer === ($data['customer'] ?? null)) {
                return [$attempt, $intent];
            }
            if ($automated) $this->paymentPending(); // Console and Domains never cancel another request's command.
            $this->cancelPaymentCommand($invoice, $attempt, $intent);
        }
        $this->paymentPending('Payment changed while loading. Refresh the invoice.');
    }

    /**
     * Under the payment lock, return the invoice's live command for inspection ([command, true]), or reserve a new
     * command for this caller ([command, false]). A legacy row naming a native intent, a hold and an unrecorded
     * processing debit keep Pay and renewal pending until settlement or staff release.
     */
    private function reservePaymentAttempt($invoice, array $data, bool $elements = false, ?string $expectedRenewalKey = null, ?array $resume = null, bool $paused = false): array
    {
        $this->paymentRetryReserved = false;
        $domains = !empty($data['renewal_start']) && $this->retainedRenewalInvoice($invoice)
            ? $this->domainsRenewalContext($invoice) : null;
        [$command, $earlier] = $this->withPaymentLock($invoice, function ($user, $current) use ($data, $elements, $domains, $expectedRenewalKey, $resume, $paused) {
            // Lock the native renewal's orders and services before reading any payment rows.
            $renewalServices = null;
            if (!empty($data['renewal_start']) && $current->status === 'pending' && ($ids = $this->nativeRenewalServices($current))) {
                $renewalServices = $this->lockPaymentServices($ids);
            }
            $amount = $this->paymentBalance($current);
            if ($current->status !== 'pending' || $amount <= 0) throw new DisplayException('This invoice has no payment due. Refresh the invoice.');
            $attempt = $this->readPaymentAttempt($user, $current);
            $this->requireDomainsRenewalAttempt($attempt, $expectedRenewalKey);
            $live = $attempt && empty($attempt['renewal_only']);
            if ($resume !== null) {
                if (!$live || !$this->samePaymentCommand($attempt, $resume)) $this->paymentPending();
                return [$attempt + ['due_amount' => $amount], true];
            }
            if (!empty($data['renewal_start']) && !isset($data['accepted_amount'])
                && (!empty($attempt['renewal']) || !empty($attempt['automatic_renewal']))) $this->paymentPending();
            if (!empty($attempt['state'])) $this->paymentReconcileMessage();
            // A paused dispatch, which sends nothing, takes over an idle form: only a claim under this lock confirms one.
            $idle = $paused && !empty($attempt['elements']) && !isset($attempt['confirmation']) && empty($attempt['action']);
            if ($live && !$idle && (($attempt['version'] ?? null) === 3 || isset($attempt['intent']))) {
                if (($attempt['version'] ?? null) !== 3 && empty($attempt['elements'])) $this->paymentPending();
                return [$attempt + ['due_amount' => $amount], true];
            }
            // A legacy row without an intent never confirmed: confirmation needed its recorded intent.
            foreach ($this->lockedTransactions($current->transactions(), 'processing') as $transaction) {
                if (($transaction->gateway->extension ?? null) === 'AeStripe') $this->paymentPending();
            }
            if (isset($data['accepted_amount']) && ($data['accepted_amount'] !== $amount
                || strtolower($data['accepted_currency']) !== strtolower($current->currency_code))) {
                throw new DisplayException('The amount due changed. Refresh the invoice before paying.');
            }
            if (isset($data['auto_pay_agreement']) && (int) ($this->autoPayDefault($user, true)['agreement_id'] ?? 0) !== $data['auto_pay_agreement']) {
                throw new DisplayException('The Auto Pay card changed. Refresh Payment methods before paying.');
            }
            $customerPay = $elements || array_key_exists('renewal_start', $data) && !$data['renewal_start'];
            if (!$customerPay && !empty($attempt['renewal_only'])) throw new DisplayException('This renewal is waiting for its next automatic retry. Open the invoice to pay now.');
            $command = array_replace($this->newPaymentAttempt($current, $data + ['customer' => $this->lockedUserProperty($user, 'stripe_id')?->value], $amount, $elements),
                array_intersect_key($attempt ?? [], array_flip(['renewal', 'automatic_renewal', 'customer_payment'])));
            if ($customerPay) {
                unset($command['automatic_renewal']);
                if (isset($command['renewal'])) $command['renewal'] = $this->stopRenewal($command['renewal']);
                $command['customer_payment'] = true; // Only an explicit customer takeover removes automatic authority.
            } elseif (!empty($data['renewal_start']) && empty($command['customer_payment'])
                && ($renewalServices !== null || $this->retainedRenewalInvoice($current))) {
                $command['automatic_renewal'] = true;
                $command['renewal'] ??= $this->renewalEnrollment($current, (int) $data['agreement_id'], $domains, $renewalServices);
                if ($command['renewal'] === null) unset($command['renewal']);
            }
            $this->writePaymentAttempt($user, $current, $command);
            return [$command + ['due_amount' => $amount], false];
        });
        $this->paymentRetryReserved = !empty($command['retry']) || $earlier;
        return [$command, $earlier];
    }

    private function rememberPaymentIntent($invoice, array $command, $intent): bool
    {
        return $this->withPaymentLock($invoice, function ($user, $current) use ($command, $intent) {
            $stored = $this->readPaymentAttempt($user, $current);
            if (!$this->samePaymentCommand($stored, $command) || ($stored['intent'] ?? $intent->id) !== $intent->id) return false;
            $this->writePaymentAttempt($user, $current, array_replace($stored, ['intent' => $intent->id]));
            return true;
        });
    }

    /**
     * Ends an unsent or canceled command once Stripe confirms its intent canceled with no funds (PR 1b's check).
     * $notice: an automatic caller's refusal, sent once with a link while the invoice still has a balance. A refusal
     * stops a renewal; a plain retirement keeps its due retry. When recovery ends a customer's unsent quoted saved-card
     * Pay, it tells them why; every other external cancel retires silently.
     */
    private function cancelPaymentCommand($invoice, array $command, $intent, ?string $notice = null, bool $recovered = false): void
    {
        try { $answer = $this->sendPaymentAction($invoice, $intent, 'cancel', closing: $command); }
        catch (RequestException | ConnectionException $e) {
            $this->paymentStripeUnavailable = true;
            $this->paymentPending('We are checking the earlier payment before replacing it.');
        }
        $this->withPaymentLock($invoice, function ($user, $current) use ($command, $answer, $notice, $recovered) {
            $stored = $this->readPaymentAttempt($user, $current);
            if (!$this->samePaymentCommand($stored, $command)) return; // Already ended.
            if (!$this->verifiedPaymentCancellation($answer, $user, $current, $stored)) $this->paymentPending();
            if ($recovered && !empty($stored['customer_payment']) && !empty($stored['retry']) && isset($stored['agreement_id'], $stored['accepted_amount']) && !isset($stored['confirmation'])) {
                $notice = $stored['accepted_amount'] !== $this->paymentBalance($current) || $stored['accepted_currency'] !== strtolower($current->currency_code) ? 'The amount due changed. Refresh the invoice before paying.'
                    : (isset($stored['auto_pay_agreement']) && (int) ($this->autoPayDefault($user, true)['agreement_id'] ?? 0) !== $stored['auto_pay_agreement']
                        ? 'The Auto Pay card changed. Refresh Payment methods before paying.' : 'This payment was not completed. Refresh the invoice to try another payment.');
            }
            if ($notice !== null && $current->status === 'pending' && $this->paymentBalance($current) > 0) $this->queueRefusalNotice($current, $notice, $stored['key']);
            $this->endPaymentAttempt($user, $current, $stored, retiredWithoutFunds: $notice === null);
        });
    }

    private function processingPayment($invoice, string $intentId): bool
    {
        return $invoice->transactions()->where('transaction_id', $intentId)->where('status', 'processing')->exists();
    }

    private function hasFailedPayment($invoice, string $id): bool
    {
        foreach ($invoice->transactions()->where('status', 'failed')->get() as $row) {
            if ($row->transaction_id === $id || str_starts_with($row->transaction_id, $id . ':')) return true;
        }
        return false;
    }

    /** A command freezes its Create inputs: the locked balance, customer, card, quote and Auto Pay consent. */
    private function newPaymentAttempt($invoice, array $data, int $amount, bool $elements = false): array
    {
        $key = 'checkout_' . bin2hex(random_bytes(16));
        $params = $this->checkoutPaymentData($invoice, $amount, $data['customer']);
        $params['metadata']['ae_stripe_attempt'] = $key;
        $command = ['version' => 3, 'key' => $key, 'created' => time(), 'elements' => $elements, 'retry' => !$elements];
        if ($elements) $params['allowed_payment_method_types'] = ['card', 'link'];
        else {
            $card = BillingAgreement::where('id', $data['agreement_id'])->first()?->external_reference;
            if (!$card) throw new DisplayException('This payment method was removed. Choose another payment method.');
            $params += ['confirmation_method' => 'manual', 'payment_method' => $card];
            if (isset($data['auto_pay_consent'])) $params['metadata']['ae_stripe_auto_pay_consent'] = $data['auto_pay_consent'];
            $command += array_intersect_key($data, array_flip(['agreement_id', 'accepted_amount', 'accepted_currency', 'auto_pay_agreement', 'auto_pay_consent']));
        }
        return $command + ['params' => $params];
    }

    private function rekeyPaymentAttempt($invoice, array $attempt): ?array
    {
        return $this->withPaymentLock($invoice, function ($user, $current) use ($attempt) {
            $stored = $this->readPaymentAttempt($user, $current);
            if (!$this->samePaymentCommand($stored, $attempt) || isset($stored['intent'])) return null;
            $stored = ['key' => $key = 'checkout_' . bin2hex(random_bytes(16)), 'created' => time()] + $stored; // Inputs stay frozen.
            $stored['params']['metadata']['ae_stripe_attempt'] = $key;
            $this->writePaymentAttempt($user, $current, $stored);
            return $stored;
        });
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
        return $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : null;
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

    private function writePaymentAttempt($user, $invoice, array $attempt): void
    {
        $user->properties()->updateOrCreate(['key' => 'ae_stripe_checkout_' . $invoice->id], ['value' => json_encode($attempt, JSON_THROW_ON_ERROR)]);
    }

    /** $notice: an automatic caller's refusal, sent once with a link while the invoice still has a balance. */
    private function replacePaymentAttempt($invoice, array $attempt, bool $retiredWithoutFunds = false, ?string $notice = null): void
    {
        $this->withPaymentLock($invoice, function ($user, $current) use ($attempt, $retiredWithoutFunds, $notice) {
            $stored = $this->readPaymentAttempt($user, $current);
            if (!$this->samePaymentCommand($stored, $attempt)) return;
            if ($notice !== null && $current->status === 'pending' && $this->paymentBalance($current) > 0) $this->queueRefusalNotice($current, $notice, $stored['key']);
            $this->endPaymentAttempt($user, $current, $stored, $retiredWithoutFunds);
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
            && ($stored['confirmation']['key'] ?? null) === ($attempt['confirmation']['key'] ?? null);
    }

    /**
     * Sends a command's one Confirm on its own intent. The owner key, from the reserving request or recovery, claims a
     * native command's send `<key>_c`; recovery replays a claimed send with its key and frozen body while the balance
     * still matches. Only the observed native return claims the second Confirm, `<key>_c2`. A legacy Elements submit
     * confirms only its own idle form and stops once that intent has failed. Anyone else gets pending.
     */
    private function confirmAttempt($invoice, string $intentId, array $params, ?string $ownerKey = null, ?int $expectedAmount = null, ?string $expectedCurrency = null, ?string $expectedRenewalKey = null, bool $recovering = false, ?array $scan = null)
    {
        $outcome = $result = $command = null;
        try {
            $intent = $this->request('get', '/payment_intents/' . $intentId);
            $method = ($intent->confirmation_method ?? null) === 'manual' && is_string($intent->payment_method ?? null)
                && in_array($intent->status, ['requires_payment_method', 'requires_confirmation'], true)
                ? $this->request('get', '/payment_methods/' . $intent->payment_method) : null;
            $send = $this->withPaymentLock($invoice, function ($user, $current) use ($intent, $params, $ownerKey, $method, $expectedAmount, $expectedCurrency, $expectedRenewalKey, $recovering, &$command) {
                $command = $stored = $this->readPaymentAttempt($user, $current) ?? [];
                $this->requireDomainsRenewalAttempt($stored, $expectedRenewalKey);
                $phase = $stored['confirmation']['phase'] ?? null;
                $elements = !empty($stored['elements']);
                $claimable = match (true) {
                    $ownerKey !== null => ($stored['key'] ?? null) === $ownerKey && ($phase === null && !$elements || $phase === 'sending' && $recovering),
                    $elements => $phase === null && !$this->hasFailedPayment($current, $intent->id),
                    default => $phase === 'observed' && $stored['confirmation']['key'] === $stored['key'] . '_c',
                };
                if (($stored['version'] ?? null) !== 3 || ($stored['intent'] ?? null) !== $intent->id || !$claimable
                    || !empty($stored['action']) || !empty($stored['retire'])
                    || $intent->status === 'canceled' && !(($intent->amount_received ?? null) > 0)
                        && !$this->verifiedPaymentCancellation($intent, $user, $current, $stored)) $this->paymentPending('Payment changed. Refresh the invoice to check its status.');
                if (!in_array($intent->status, ['requires_payment_method', 'requires_confirmation'], true)) return $intent;
                if (!isset($intent->amount_received) || !empty($intent->last_payment_error)) $this->paymentPending('Payment changed. Refresh the invoice to check its status.');
                // Revoked authority (the renewal's, Auto Pay's, the saved card's) or a changed balance: a claimed send is then
                // canceled, not replayed. If it reached Stripe, the cancel fails and its own outcome settles.
                $revoked = null;
                if (!empty($stored['automatic_renewal'])) {
                    $authority = ($stored['renewal']['state'] ?? null) === 'active' ? $this->renewalAuthority($current, $stored['renewal']) : false;
                    if ($authority === null) $this->paymentPending();
                    if (!$authority) $revoked = 'Auto Pay stopped for this renewal. Open the invoice to pay the amount due.';
                    if (!$authority && $phase !== 'sending' && isset($stored['renewal'])) $this->writePaymentAttempt($user, $current, array_replace($stored, ['renewal' => $this->stopRenewal($stored['renewal'])]));
                }
                if (isset($stored['auto_pay_agreement'])
                    && (int) ($this->autoPayDefault($user, true)['agreement_id'] ?? 0) !== $stored['auto_pay_agreement']) $revoked ??= 'The Auto Pay card changed. Refresh Payment methods before paying.';
                if (!$elements && $revoked === null) {
                    $card = $stored['params']['payment_method'] ?? null;
                    $active = BillingAgreement::where('id', $stored['agreement_id'] ?? 0)->lockForUpdate()->first();
                    $index = $active ? $this->savedMethodIndex($user, $card, $intent->customer, $active->gateway) : [];
                    if (!$active || $active->user_id != $user->id || ($active->gateway->extension ?? null) !== 'AeStripe' || $active->external_reference !== $card
                        || ($intent->payment_method ?? null) !== $card || !empty($index['removing']) || !empty($index['removed'])) $revoked = 'This payment method was removed. Choose another payment method.';
                    elseif (($method->customer ?? null) !== $intent->customer) $revoked = 'This payment method is no longer saved. Choose another payment method.';
                    $params = ['payment_method' => $card] + $params;
                }
                if ($revoked !== null) return new DisplayException($revoked);
                $amount = $this->paymentBalance($current);
                // Currency before any replay: equal minor units in another currency are another debit.
                $changed = strtolower($intent->currency) !== strtolower($current->currency_code) || $stored['params']['amount'] !== $amount;
                if ($phase === 'sending') return $changed ? new DisplayException('The amount due changed. Refresh the invoice before paying.') : $stored;
                if ($current->status !== 'pending' || $amount <= 0) return new DisplayException('This invoice has no payment due. Refresh the invoice.');
                if ($changed || $intent->amount !== $amount
                    || $expectedAmount !== null && $amount !== $expectedAmount
                    || $expectedCurrency !== null && strtolower($expectedCurrency) !== strtolower($current->currency_code)) {
                    return new DisplayException('The amount due changed. Refresh the invoice before paying.');
                }
                if ($intent->customer !== $user->properties()->where('key', 'stripe_id')->first()?->value) return new DisplayException('The payment account changed. Refresh the invoice before paying.');
                if (($intent->confirmation_method ?? null) !== ($elements ? 'automatic' : 'manual') || $elements
                    && !self::matchesRequestedMethodTypes($intent->payment_method_types ?? [], ['card', 'link'])) return new DisplayException('The payment form changed. Refresh the invoice before paying.');
                // Frozen at the claim: the Confirm body and, for a legacy form, its consent update.
                $update = array_intersect_key($params, array_flip(['metadata', 'setup_future_usage']));
                $stored['confirmation'] = ['key' => $stored['key'] . ($phase === 'observed' ? '_c2' : '_c'), 'phase' => 'sending',
                    'sent_at' => microtime(true), 'params' => array_diff_key($params, $update), 'update' => $update ?: null,
                    'agreement' => $stored['agreement_id'] ?? null];
                if (!empty($stored['renewal']['retry_due'])) {
                    ++$stored['renewal']['retries'];
                    unset($stored['renewal']['retry_due']);
                }
                $stored = array_replace($stored, ['retry' => true, 'failure_reason' => null, 'failure_notified' => false]);
                $this->writePaymentAttempt($user, $current, $stored);
                return $stored;
            });
            if (is_array($send)) {
                $command = $send;
                $claim = $send['confirmation'];
                if (!empty($claim['update'])) $this->request('post', '/payment_intents/' . $intentId, $claim['update'], $send['key'] . '_m');
                try { $result = $this->request('post', '/payment_intents/' . $intentId . '/confirm', $claim['params'], $claim['key']); }
                catch (RequestException $e) {
                    if (!$this->definitePaymentRefusal($e)) throw $e;
                    $result = $this->request('get', '/payment_intents/' . $intentId);
                    if (($result->amount_received ?? null) === 0 && in_array($result->status, ['requires_payment_method', 'requires_confirmation'], true)) $outcome = $e;
                }
            } elseif ($send instanceof DisplayException && ($command['confirmation']['phase'] ?? null) === 'sending') {
                // A revoked claimed send: its cancel ends the command and sends this reason.
                $result = $this->sendPaymentAction($invoice, $intent, 'cancel', ['reason' => $send->getMessage()] + $command, scan: $scan, automated: true);
            } elseif ($send instanceof DisplayException) {
                // Nothing was sent. An unsent saved-card command ends; an open form or a return only needs a refresh.
                if (!isset($command['confirmation']) && empty($command['elements'])) {
                    $this->cancelPaymentCommand($invoice, $command, $intent, $recovering ? $send->getMessage() : null);
                }
                throw $send;
            } else $result = $send;
        } catch (RequestException | ConnectionException $e) {
            $this->paymentStripeUnavailable = true;
            $this->paymentPending('We are checking this payment automatically. Refresh the invoice for its status.');
        }
        if (!isset($result->amount_received) && !in_array($result->status, ['processing', 'requires_capture'], true)) $this->paymentPending();
        if ($result->amount_received > 0 && !in_array($result->status, ['succeeded', 'processing', 'requires_capture'], true)) {
            $this->holdPaymentAttempt($invoice, $command, 'Stripe received part of this payment. Check the funds before replacing it.');
        }
        if (in_array($result->status, ['processing', 'requires_capture'], true)) $this->storePaymentAttempt($invoice, $command, ['funds_pending' => true], confirmationOnly: true);
        if ($result->status === 'requires_action') {
            $this->storePaymentAttempt($invoice, $command, ['confirmation' => ['phase' => 'observed'] + $command['confirmation']], confirmationOnly: true);
            return $result;
        }
        if ($result->status === 'canceled') {
            $this->cancelPaymentCommand($invoice, $command, $result, recovered: $recovering);
            throw new DisplayException('This payment was not completed. Refresh the invoice to try another payment.');
        }
        $declined = $result->status === 'requires_payment_method' && ($outcome?->response->status() === 402 || !empty($result->last_payment_error));
        if ($outcome === null && !$declined) return $result;
        // A refusal is this intent's own outcome: it ends the command, and the intent is never confirmed again.
        $reason = $outcome ? $this->paymentRefusalReason($outcome, $invoice, $result->last_payment_error->code ?? null, $result->last_payment_error->decline_code ?? null)
            : $this->paymentFailureReason($result->last_payment_error->code ?? null, $result->last_payment_error->decline_code ?? null);
        try { if ($declined) $this->recordIntentPayment($result, 'failed'); }
        catch (\Throwable $e) {
            // The sent Confirm never reruns: a lock conflict leaves its claim, and this decline, to recovery.
            if (DB::transactionLevel() > 0 || !$this->lockConflict($e)) throw $e;
            $this->paymentPending('We are checking this payment automatically. Refresh the invoice for its status.');
        }
        if (!$declined) $this->replacePaymentAttempt($invoice, $command, notice: $recovering ? $reason : null);
        if ($declined && $recovering && empty($command['automatic_renewal'])) $this->notifyUnpaidInvoice($invoice, $reason, $command['key']);
        throw $declined ? new PaymentDeclinedException($reason) : new DisplayException($reason);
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
