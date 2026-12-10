<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use Paymenter\Extensions\Gateways\AeStripe\{DomainsRenewal, ExtensionLocks};

use App\Exceptions\DisplayException;
use App\Models\{Audit, BillingAgreement, Gateway, Invoice, InvoiceTransaction, Property, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentRead;

trait ChargeRecovery
{
    private function missingPaymentReason(): string
    {
        return 'Stripe cannot find this payment. Restore access to its original Stripe account before releasing it.';
    }

    private function holdPaymentAttempt($invoice, array $attempt, string $reason): never
    {
        $this->storePaymentAttempt($invoice, $attempt, ['state' => 'reconcile', 'reason' => $reason, 'retry' => true]);
        try { $this->sendAttemptReview($invoice); } catch (\Throwable $e) { report($e); }
        $this->paymentReconcileMessage();
    }

    private function sendAttemptReview($invoice): void
    {
        $this->withPaymentLock($invoice, function ($user, $current) {
            $attempt = $this->readPaymentAttempt($user, $current);
            if (($attempt['state'] ?? null) !== 'reconcile' || ($attempt['alert_sent'] ?? false)) return;
            $audit = Audit::where('auditable_type', $current->getMorphClass())->where('auditable_id', $current->id)
                ->where('event', 'ae_stripe_attempt_review')->where('new_values->attempt_key', $attempt['key'])->first();
            $audit ??= Audit::create(['event' => 'ae_stripe_attempt_review', 'auditable_type' => $current->getMorphClass(),
                'auditable_id' => $current->id, 'old_values' => [], 'new_values' => [
                    'attempt_key' => $attempt['key'], 'reason' => $attempt['reason'],
                    'confirm_key' => $attempt['confirmation']['key'] ?? null,
                    'resolution' => 'Use ae-stripe:resolve-charge to link the verified payment or record proof that it did not charge.',
                ]]);
            $this->queuePaymentNotices($audit, $this->staffPaymentNotices('invoice', [
                'title' => 'Stripe payment needs review',
                'body' => $this->invoiceNoticeBody('payment',
                    'Payment on invoice ' . $this->invoiceLabel($current) . '.',
                    'Invoice ' . $this->invoiceLabel($current) . ': ' . $attempt['reason'] . ' Use ae-stripe:resolve-charge.'),
                'url' => $this->adminInvoiceUrl($current),
            ]));
            $this->writePaymentAttempt($user, $current, array_replace($attempt, ['alert_sent' => true]));
        });
    }

    public function retryChargeAttempts(): void
    {
        $collect = $this->gatewayEnabled();
        $this->retryPaymentNotices();
        $this->paymentStripeUnavailable = false;
        foreach (Property::where('key', 'like', 'ae_stripe_checkout_%')
            ->orderByRaw('CASE WHEN value LIKE ? OR (value LIKE ? AND value NOT LIKE ?) THEN 0 ELSE 1 END',
                ['%"retry":true%', '%"agreement_id":%', '%"agreement_id":null%'])
            ->orderBy('updated_at')->limit(100)->get() as $property) {
            if (!preg_match('/^ae_stripe_checkout_([0-9]+)$/', $property->key, $match)) continue;
            $attempt = null;
            try {
                $invoice = Invoice::findOrFail($match[1]);
                if ($property->model_id != $invoice->user_id || $property->model_type !== $invoice->user->getMorphClass()) continue;
                $scan = $this->withPaymentLock($invoice, function ($user, $current) use ($collect) {
                    $attempt = $this->readPaymentAttempt($user, $current);
                    if (!$attempt) return null;
                    $previousScan = $attempt['scanned_at'] ?? 0;
                    $attempt['scanned_at'] = microtime(true);
                    if ($collect && (!empty($attempt['retry']) || !empty($attempt['agreement_id']))) {
                        $attempt['checks'] = ($attempt['checks'] ?? 0) + 1;
                    }
                    $this->writePaymentAttempt($user, $current, $attempt);
                    return ['attempt' => $attempt, 'previous_at' => $previousScan,
                        'retire' => $this->shouldRetireScannedAttempt($current, $attempt)];
                });
                if (!$scan) continue;
                $attempt = $scan['attempt'];
                if ($scan['retire']) {
                    $this->cancelInvoicePayments($invoice, scan: $scan);
                    continue;
                }
                if (!$collect) continue; // Paused collection still retires old forms.
                if ((!empty($attempt['automatic_renewal']) || !empty($attempt['renewal_only']))
                    && isset($attempt['renewal']) && $attempt['renewal']['state'] !== 'active') {
                    if (!empty($attempt['failure_reason']) && empty($attempt['failure_notified'])) {
                        $this->notifyRecoveryRefusal($invoice, $attempt['failure_reason'], $attempt, storedRefusal: true);
                    }
                    $attempt = $this->advanceRenewalRetry($invoice, $scan);
                    if (!$attempt) continue;
                }
                // Inspect legacy idle forms for missing intents without resuming or cancelling a reachable form.
                if (empty($attempt['retry']) && empty($attempt['agreement_id'])) {
                    if (!empty($attempt['elements']) && !empty($attempt['intent']) && empty($attempt['renewal_only'])) {
                        try { $this->request('get', '/payment_intents/' . $attempt['intent']); }
                        catch (\Illuminate\Http\Client\RequestException $e) {
                            if ($e->response->status() !== 404) throw $e;
                            $this->holdPaymentAttempt($invoice, $attempt, $this->missingPaymentReason());
                        }
                    }
                    continue;
                }
                $this->sendAttemptReview($invoice);
                if (!empty($attempt['failure_reason']) && empty($attempt['failure_notified'])) {
                    $this->notifyRecoveryRefusal($invoice, $attempt['failure_reason'], $attempt, storedRefusal: true);
                    continue;
                }
                if (!empty($attempt['authentication_check']) && empty($attempt['funds_pending'])
                    && $attempt['authentication_check']['key'] === ($attempt['confirmation']['key'] ?? null)
                    && $attempt['authentication_check']['at'] > time() - 3600) continue;
                $this->recoverChargeAttempt($invoice, $attempt, $scan);
                if ($this->paymentStripeUnavailable) break;
            } catch (PaymentPendingException $e) {
                if ($this->paymentStripeUnavailable) break; // One outage does not make the worker wait on every customer.
                // The durable retry marker survives an outage. Other invoices still get their turn.
            } catch (\App\Exceptions\DisplayException $e) {
                // Each refusal ends its own command and sends its own notice.
            } catch (\Illuminate\Http\Client\RequestException | \Illuminate\Http\Client\ConnectionException $e) { report($e); break; }
            catch (\Throwable $e) { report($e); }
        }
    }

    private function shouldRetireScannedAttempt($invoice, array $attempt): bool
    {
        return $invoice->status !== 'pending' || !empty($attempt['retire']) || $this->shouldRetireObservedAttempt($invoice, $attempt)
            || !empty($attempt['elements']) && isset($attempt['params']['amount'])
                && $this->paymentBalance($invoice) < $attempt['params']['amount'];
    }

    private function shouldRetireObservedAttempt($invoice, array $attempt): bool
    {
        if (($attempt['version'] ?? null) !== 3 || ($attempt['confirmation']['phase'] ?? null) !== 'observed' || !empty($attempt['elements'])
            || !empty($attempt['automatic_renewal']) || !empty($attempt['state']) || !empty($attempt['funds_pending'])) return false;
        if ($attempt['params']['amount'] !== $this->paymentBalance($invoice)
            || strtolower($attempt['params']['currency']) !== strtolower($invoice->currency_code)) return true;
        $card = $attempt['params']['payment_method'];
        $agreement = BillingAgreement::where('id', $attempt['agreement_id'])->lockForUpdate()->first();
        $index = $agreement ? $this->savedMethodIndex($invoice->user, $card, $attempt['params']['customer'], $agreement->gateway) : [];
        return !$agreement || $agreement->user_id != $invoice->user_id || ($agreement->gateway->extension ?? null) !== 'AeStripe'
            || $agreement->external_reference !== $card || !empty($index['removing']) || !empty($index['removed']);
    }

    private function canCancelAttemptAutomatically(?array $stored, ?array $scan): bool
    {
        $phase = $stored['confirmation']['phase'] ?? null;
        if ($scan === null) return $phase !== 'sending';
        $selected = $scan['attempt'];
        return $this->samePaymentCommand($stored, $selected) && ($stored['scanned_at'] ?? null) === $selected['scanned_at']
            && $phase === ($selected['confirmation']['phase'] ?? null)
            && ($phase !== 'sending' || isset($stored['confirmation']['sent_at'])
                && $stored['confirmation']['sent_at'] < $scan['previous_at']);
    }

    /** Recovery sends an unsent native command's first Confirm, or replays a claimed send. Authentication is the customer's. */
    private function recoverChargeAttempt($invoice, array $attempt, ?array $scan = null): void
    {
        $domains = !empty($attempt['automatic_renewal'])
            ? ($attempt['renewal'][DomainsRenewal::CONTEXT] ?? null) : null;
        [$attempt, $intent] = $this->checkoutIntent($invoice, [], expectedRenewalKey: $domains ? $attempt['key'] : null, resume: $attempt, scan: $scan);
        $read = IntentRead::classify($intent);
        if ($read === IntentRead::Succeeded) { $this->recordIntentPayment($intent, 'succeeded'); return; }
        $stored = $this->withPaymentLock($invoice, fn ($user, $current) => $this->readPaymentAttempt($user, $current));
        if (!$this->samePaymentCommand($stored, $attempt) || ($stored['intent'] ?? null) !== $intent->id
            || !$read->open()) return;
        $phase = $stored['confirmation']['phase'] ?? null;
        if ($read === IntentRead::NeedsAction || $phase === 'observed') {
            // Only the customer can authenticate; hourly reads recover a missed webhook.
            $this->storePaymentAttempt($invoice, $stored, ['authentication_check' => ['key' => $stored['confirmation']['key'] ?? null, 'at' => time()]]
                + ($phase === 'sending' ? ['confirmation' => ['phase' => 'observed'] + $stored['confirmation']] : []), confirmationOnly: true);
            return;
        }
        if (!empty($stored['elements'])) {
            // An interrupted Elements send releases by verified cancel after the same scan cutoff as native retirement.
            if (!empty($stored['state'])) return;
            $this->cancelInvoicePayments($invoice, expectedAttemptKey: $stored['key'], scan: $scan, automated: true);
            return;
        }
        $intent = $this->confirmAttempt($invoice, $intent->id, ['off_session' => 'true'], $stored['key'],
            expectedRenewalKey: $domains ? $stored['key'] : null, recovering: true, scan: $scan);
        if (IntentRead::classify($intent) === IntentRead::Succeeded) $this->recordIntentPayment($intent, 'succeeded');
    }

    private function notifyRecoveryRefusal($invoice, string $reason, array $expected, bool $storedRefusal = false, bool $canceled = false, ?string $source = null): void
    {
        $this->withPaymentLock($invoice, function ($user, $current) use ($reason, $expected, $storedRefusal, $canceled, $source) {
            $attempt = $this->readPaymentAttempt($user, $current);
            if (!$this->samePaymentCommand($attempt, $expected)) return;
            if ($storedRefusal && ($attempt['failure_reason'] ?? null) !== $reason) return;
            if (!empty($attempt['failure_notified'])) return;
            if (!$canceled || $current->status === 'pending' && $this->paymentBalance($current) > 0) {
                $this->queueRefusalNotice($current, $reason, $source ?? $attempt['key']);
            }
            $attempt['failure_notified'] = true;
            if ($canceled) $this->endPaymentAttempt($user, $current, $attempt);
            else {
                if (($attempt['renewal']['state'] ?? null) === 'active') $attempt['renewal'] = $this->stopRenewal($attempt['renewal']);
                $this->writePaymentAttempt($user, $current, array_replace($attempt, ['failure_reason' => $reason, 'retry' => false]));
            }
        });
    }

    private function notifyUnpaidInvoice($invoice, string $reason, string $eventKey): void
    {
        try {
            $this->withPaymentLock($invoice, function ($user, $current) use ($reason, $eventKey) {
                $stored = $this->readPaymentAttempt($user, $current);
                if ($stored && empty($stored['renewal_only']) && $stored['key'] !== $eventKey) return; // A successor owns the balance.
                if ($current->status === 'pending' && $this->paymentBalance($current) > 0) $this->queueRefusalNotice($current, $reason, $eventKey);
            });
        } catch (\Throwable $e) { report($e); }
    }

    private function queueRefusalNotice($invoice, string $reason, string $eventKey): void
    {
        $key = hash('sha256', $eventKey . ':' . $reason);
        $audit = Audit::where('auditable_type', $invoice->getMorphClass())->where('auditable_id', $invoice->id)
            ->where('event', 'ae_stripe_payment_refused')->where('new_values->notice_key', $key)->first();
        $audit ??= Audit::create(['event' => 'ae_stripe_payment_refused', 'auditable_type' => $invoice->getMorphClass(),
            'auditable_id' => $invoice->id, 'old_values' => [], 'new_values' => ['notice_key' => $key, 'notice_source' => $eventKey]]);
        $this->queuePaymentNotices($audit, [['user_id' => $invoice->user_id, 'title' => 'Payment not completed',
            'body' => $reason, 'url' => route('invoices.show', $invoice)]]);
    }

    private function notifyPaymentAccessRefusal(): void
    {
        DB::afterCommit(function () {
            try {
                $id = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
                ExtensionLocks::transaction('gateway', function () use ($id) {
                    $gateway = $this->gatewayRowForUpdate($id)->firstOrFail();
                    $fingerprint = hash('sha256', $this->config('stripe_secret_key'));
                    $audit = Audit::where('auditable_type', $gateway->getMorphClass())->where('auditable_id', $gateway->id)
                        ->where('event', 'ae_stripe_access_refused')->where('new_values->key_fingerprint', $fingerprint)->first();
                    $audit ??= Audit::create(['event' => 'ae_stripe_access_refused', 'auditable_type' => $gateway->getMorphClass(),
                        'auditable_id' => $gateway->id, 'old_values' => [], 'new_values' => ['key_fingerprint' => $fingerprint]]);
                    $this->queuePaymentNotices($audit, $this->staffPaymentNotices('gateway', [
                        'title' => 'Stripe access needs attention',
                        'body' => 'Stripe refused payment checks. Check the API key and its permissions.',
                        'url' => url('/admin/gateways/' . $gateway->id . '/edit'),
                    ]));
                });
            } catch (\Throwable $e) { report($e); }
        });
    }

    public function resolveChargeAttempt($invoice, ?string $intentId, string $evidence = '', string $accountedEvidence = '', string $checkedConfirmKey = ''): void
    {
        $release = !$intentId && $accountedEvidence === '';
        $held = $this->withPaymentLock($invoice, function ($user, $current) use ($release, $evidence) {
            $attempt = $this->readPaymentAttempt($user, $current);
            if (($attempt['state'] ?? null) !== 'reconcile') throw new DisplayException('This payment does not need staff review.');
            if ($release) {
                if (strlen(trim($evidence)) < 12) throw new DisplayException('Provide proof from the original Stripe account.');
                $this->requireNoFundsToRelease($current, $attempt);
            }
            return $attempt;
        });
        $heldIntent = $held['intent'] ?? null;
        if ($accountedEvidence !== '' && !$heldIntent) throw new DisplayException('Link the verified payment before accounting for its funds.');
        $readId = $release || $accountedEvidence !== '' ? $heldIntent : $intentId;
        try { $intent = $readId ? $this->request('get', '/payment_intents/' . $readId) : null; }
        catch (\Illuminate\Http\Client\RequestException $e) {
            if (!$release || $e->response->status() !== 404) throw $e;
            throw new DisplayException($this->missingPaymentReason());
        }
        if ($release && $heldIntent && $this->canCancelPayment($intent)) {
            $intent = $this->sendPaymentCancellation($invoice, $intent, closing: $held, staffRelease: true);
        }
        $this->withPaymentLock($invoice, function ($user, $current) use ($intent, $evidence, $accountedEvidence, $checkedConfirmKey, $held, $heldIntent, $release) {
            $attempt = $this->readPaymentAttempt($user, $current);
            if (!$this->samePaymentCommand($attempt, $held) || ($attempt['intent'] ?? null) !== $heldIntent
                || ($attempt['state'] ?? null) !== 'reconcile') throw new DisplayException('The held payment changed. Check it again.');
            if ($accountedEvidence !== '') {
                if (($attempt['intent'] ?? null) !== $intent->id || !in_array(IntentRead::classify($intent), [IntentRead::Succeeded, IntentRead::Canceled], true)
                    || strlen(trim($accountedEvidence)) < 12) throw new \App\Exceptions\DisplayException('Finish or cancel the Stripe payment and provide proof that its funds were refunded or credited.');
                $this->endPaymentAttempt($user, $current, $attempt);
            } elseif (!$release) {
                if (!empty($attempt['intent']) && $attempt['intent'] !== $intent->id) throw new \App\Exceptions\DisplayException('Account for the held payment before linking a different payment.');
                abort_unless(($intent->metadata->invoice_id ?? null) == $current->id
                    && ($intent->customer ?? null) === $user->properties()->where('key', 'stripe_id')->first()?->value, 409);
                $attempt = array_replace($attempt, ['intent' => $intent->id, 'state' => null, 'retry' => true]);
                $this->writePaymentAttempt($user, $current, $attempt);
            } else {
                if ($heldIntent && !$this->verifiedPaymentCancellation($intent, $user, $current, $attempt))
                    throw new DisplayException('Stripe must confirm cancellation with no funds before releasing this payment.');
                $this->requireNoFundsToRelease($current, $attempt);
                $this->endPaymentAttempt($user, $current, $attempt);
            }
            $resolution = Audit::create(['event' => 'ae_stripe_attempt_resolved', 'auditable_type' => $current->getMorphClass(),
                'auditable_id' => $current->id, 'old_values' => [], 'new_values' => [
                    'attempt_key' => $attempt['key'], 'payment_intent_id' => $intent?->id, 'evidence' => $accountedEvidence ?: $evidence,
                    'funds_accounted' => $accountedEvidence !== '', 'checked_confirm_key' => $checkedConfirmKey ?: null,
                ]]);
            if ($release || $accountedEvidence !== '') DB::afterCommit(fn () => $this->notifyUnpaidInvoice($current,
                'Payment not completed. Open the invoice to pay the amount still due.', 'resolution_' . $resolution->id));
        });
    }

    private function requireNoFundsToRelease($invoice, array $attempt): void
    {
        $id = $attempt['intent'] ?? '';
        if (!empty($attempt['funds_pending']) || !$id && !empty($attempt['confirmation'])
            || $this->invoiceAuditExists($invoice, 'ae_stripe_payment_review', ['payment_intent_id' => $id])
            || InvoiceTransaction::where('transaction_id', $id)->where('status', 'processing')->exists()
            || InvoiceTransaction::where('transaction_id', $id)->where('status', 'succeeded')->exists()) {
            throw new DisplayException('This payment may still hold money. Restore access to its Stripe account and account for the funds first.');
        }
    }

    private function paymentManuallyAccounted($invoice, string $intentId): bool
    {
        return $this->invoiceAuditExists($invoice, 'ae_stripe_attempt_resolved', ['payment_intent_id' => $intentId, 'funds_accounted' => true]);
    }

    private function bindWebhookAttempt($user, $invoice, $intent, ?string $requestKey = null): void
    {
        // Called under the settlement's user and invoice locks.
        $attempt = $this->readPaymentAttempt($user, $invoice);
        if (!$attempt || !empty($attempt['renewal_only']) || isset($attempt['intent']) || ($intent->customer ?? null) !== $user->properties()->where('key', 'stripe_id')->first()?->value) return;
        if (($intent->metadata->ae_stripe_attempt ?? null) !== $attempt['key'] && $requestKey !== $attempt['key']) return;
        $this->writePaymentAttempt($user, $invoice, array_replace($attempt, ['intent' => $intent->id, 'state' => null, 'retry' => true]));
    }
}
