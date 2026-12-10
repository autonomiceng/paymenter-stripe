<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Concerns;

use Paymenter\Extensions\Gateways\AeStripe\{DomainsRenewal, ExtensionLocks};

use App\Exceptions\DisplayException;
use App\Models\{Audit, BillingAgreement, Gateway, Invoice, InvoiceTransaction, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\PaymentPendingException;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Outcome, PaymentLock};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentRead;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;

trait ChargeRecovery
{
    private const SEND_ANSWER_SECONDS = 600;

    /** The hold and its staff review notice commit together. */
    private function storePaymentHold($invoice, object $attempt, string $reason): void
    {
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($attempt, $reason) {
            if (Attempt::find($user, $current)?->key !== $attempt->key) return;
            Attempt::hold($current, $reason);
            $this->sendAttemptReview($current);
        });
    }

    private function sendAttemptReview($invoice): void
    {
        PaymentLock::withPaymentLock($invoice, function ($user, $current) {
            $attempt = Attempt::find($user, $current);
            if ($attempt?->state !== 'hold') return;
            $audit = Audit::where('auditable_type', $current->getMorphClass())->where('auditable_id', $current->id)
                ->where('event', 'ae_stripe_attempt_review')->where('new_values->attempt_key', $attempt->key)->first();
            $audit ??= Audit::create(['event' => 'ae_stripe_attempt_review', 'auditable_type' => $current->getMorphClass(),
                'auditable_id' => $current->id, 'old_values' => [], 'new_values' => [
                    'attempt_key' => $attempt->key, 'reason' => $attempt->reason,
                    'confirm_key' => Attempt::confirmKey($attempt),
                    'resolution' => 'Use ae-stripe:resolve-charge to link the verified payment or record proof that it did not charge.',
                ]]);
            Outbox::queuePaymentNotices($audit, Staff::staffPaymentNotices('invoice', [
                'title' => 'Stripe payment needs review',
                'body' => Staff::invoiceNoticeBody('payment',
                    'Payment on invoice ' . Staff::invoiceLabel($current) . '.',
                    'Invoice ' . Staff::invoiceLabel($current) . ': ' . $attempt->reason . ' Use ae-stripe:resolve-charge.'),
                'url' => Staff::adminInvoiceUrl($current),
            ]));
        });
    }

    public function retryChargeAttempts(): void
    {
        $collect = Bundled::gatewayEnabled();
        Outbox::retryPaymentNotices();
        $this->paymentStripeUnavailable = false;
        foreach (Attempt::due(100) as $invoiceId) {
            $attempt = null;
            try {
                $invoice = Invoice::findOrFail($invoiceId);
                $scan = PaymentLock::withPaymentLock($invoice, function ($user, $current) {
                    // A schedule with no stored debit is scanned with no command.
                    $attempt = Attempt::find($user, $current);
                    $schedule = Attempt::schedule($user, $current);
                    if (!$attempt && !$schedule) return null;
                    return ['attempt' => $attempt, 'schedule' => $schedule, 'retire' => $this->shouldRetireScannedAttempt($current, $attempt)];
                });
                if (!$scan) continue;
                $attempt = $scan['attempt'];
                if ($scan['retire']) {
                    $this->cancelInvoicePayments($invoice, scan: $scan);
                    continue;
                }
                if (!$collect) continue; // Paused collection still retires old forms.
                $renewing = Attempt::automatic($attempt, $scan['schedule']);
                if (!$attempt || $renewing && in_array($scan['schedule']->renewal, ['waiting', 'stopped'], true)) {
                    $attempt = $this->advanceRenewalRetry($invoice, $scan);
                    if (!$attempt) continue;
                    $renewing = true;
                }
                $this->recoverChargeAttempt($invoice, $attempt, $scan, $renewing ? $scan['schedule']->authority[DomainsRenewal::CONTEXT] ?? null : null);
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

    private function shouldRetireScannedAttempt($invoice, ?object $attempt): bool
    {
        return $invoice->status !== 'pending' || $attempt?->state === 'retiring' || $this->shouldRetireObservedAttempt($invoice, $attempt)
            || $attempt && $attempt->agreement_id === null && $this->paymentBalance($invoice) < $attempt->amount_minor;
    }

    private function shouldRetireObservedAttempt($invoice, ?object $attempt): bool
    {
        if ($attempt?->state !== 'action' || $attempt->agreement_id === null
            || Attempt::automatic($attempt, Attempt::schedule($invoice->user, $invoice))) return false;
        if ((int) $attempt->amount_minor !== $this->paymentBalance($invoice)
            || strtolower($attempt->request['create']['currency']) !== strtolower($invoice->currency_code)) return true;
        $card = $attempt->card;
        $agreement = BillingAgreement::where('id', $attempt->agreement_id)->lockForUpdate()->first();
        $index = $agreement ? $this->savedMethodIndex($invoice->user, $card, $attempt->customer, $agreement->gateway) : [];
        return !$agreement || $agreement->user_id != $invoice->user_id || ($agreement->gateway->extension ?? null) !== 'AeStripe'
            || $agreement->external_reference !== $card || !empty($index['removing']) || !empty($index['removed']);
    }

    /**
     * Automatic callers leave a send alone until its answer is overdue: Stripe answers or times out within seconds, so
     * after ten minutes the send was interrupted. A row already retiring was ruled on, and no Confirm can claim it.
     */
    private function canCancelAttemptAutomatically(object $stored, ?array $scan): bool
    {
        if ($scan !== null && !Attempt::same($stored, $scan['attempt'])) return false;
        if ($stored->state === 'retiring') return true;
        return ($scan === null || $stored->state === $scan['attempt']->state)
            && ($stored->state !== 'sent' || $stored->sent_at < time() - self::SEND_ANSWER_SECONDS);
    }

    /**
     * Recovery sends an unsent native command's first Confirm, or replays a claimed send. Authentication is the customer's.
     * $domains: the frozen Domains authority when the command is that renewal's own.
     */
    private function recoverChargeAttempt($invoice, object $attempt, ?array $scan = null, ?array $domains = null): void
    {
        [$attempt, $intent, $outcome] = $this->checkoutIntent($invoice, [], expectedRenewalKey: $domains ? $attempt->key : null, resume: $attempt);
        if ($outcome !== Outcome::Action && $outcome !== Outcome::Pending) return; // Decided, or waiting on funds.
        $stored = PaymentLock::withPaymentLock($invoice, fn ($user, $current) => Attempt::find($user, $current));
        if (!Attempt::same($stored, $attempt) || $stored->intent_id !== $intent->id) return;
        // Only the customer can authenticate or return from it; each scan's read recovers a missed webhook.
        if ($stored->state === 'action' || $outcome === Outcome::Action) return;
        if ($stored->agreement_id === null) {
            // An interrupted Elements send releases by verified cancel after the same cutoff as native retirement.
            $this->cancelInvoicePayments($invoice, expectedAttemptKey: $stored->key, scan: $scan, automated: true);
            return;
        }
        $this->confirmAttempt($invoice, $intent->id, ['off_session' => 'true'], $stored->key,
            expectedRenewalKey: $domains ? $stored->key : null, recovering: true, scan: $scan);
    }

    private function notifyUnpaidInvoice($invoice, string $reason, string $eventKey): void
    {
        try {
            PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($reason, $eventKey) {
                $stored = Attempt::find($user, $current);
                if ($stored && $stored->key !== $eventKey) return; // A successor owns the balance.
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
        Outbox::queuePaymentNotices($audit, [['user_id' => $invoice->user_id, 'title' => 'Payment not completed',
            'body' => $reason, 'url' => route('invoices.show', $invoice)]]);
    }

    private function notifyPaymentAccessRefusal(): void
    {
        DB::afterCommit(function () {
            try {
                $id = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
                ExtensionLocks::transaction('gateway', function () use ($id) {
                    $gateway = $this->settings->gatewayRowForUpdate($id)->firstOrFail();
                    $fingerprint = hash('sha256', $this->settings->config('stripe_secret_key'));
                    $audit = Audit::where('auditable_type', $gateway->getMorphClass())->where('auditable_id', $gateway->id)
                        ->where('event', 'ae_stripe_access_refused')->where('new_values->key_fingerprint', $fingerprint)->first();
                    $audit ??= Audit::create(['event' => 'ae_stripe_access_refused', 'auditable_type' => $gateway->getMorphClass(),
                        'auditable_id' => $gateway->id, 'old_values' => [], 'new_values' => ['key_fingerprint' => $fingerprint]]);
                    Outbox::queuePaymentNotices($audit, Staff::staffPaymentNotices('gateway', [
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
        $held = PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($release, $evidence) {
            $attempt = Attempt::find($user, $current);
            if ($attempt?->state !== 'hold') throw new DisplayException('This payment does not need staff review.');
            if ($release) {
                if (strlen(trim($evidence)) < 12) throw new DisplayException('Provide proof from the original Stripe account.');
                $this->requireNoFundsToRelease($current, $attempt);
            }
            return $attempt;
        });
        $heldIntent = $held->intent_id;
        if ($accountedEvidence !== '' && !$heldIntent) throw new DisplayException('Link the verified payment before accounting for its funds.');
        $readId = $release || $accountedEvidence !== '' ? $heldIntent : $intentId;
        try { $intent = $readId ? $this->client->request('get', '/payment_intents/' . $readId) : null; }
        catch (\Illuminate\Http\Client\RequestException $e) {
            if (!$release || $e->response->status() !== 404) throw $e;
            throw new DisplayException(Attempt::MISSING);
        }
        if ($release && $heldIntent && $this->canCancelPayment($intent)) {
            $intent = $this->sendPaymentCancellation($invoice, $intent, closing: $held, staffRelease: true);
        }
        PaymentLock::withPaymentLock($invoice, function ($user, $current) use ($intent, $evidence, $accountedEvidence, $checkedConfirmKey, $held, $heldIntent, $release) {
            $attempt = Attempt::find($user, $current);
            if (!Attempt::same($attempt, $held) || $attempt->intent_id !== $heldIntent
                || $attempt->state !== 'hold') throw new DisplayException('The held payment changed. Check it again.');
            if ($accountedEvidence !== '') {
                if ($attempt->intent_id !== $intent->id || !in_array(IntentRead::classify($intent), [IntentRead::Succeeded, IntentRead::Canceled], true)
                    || strlen(trim($accountedEvidence)) < 12) throw new \App\Exceptions\DisplayException('Finish or cancel the Stripe payment and provide proof that its funds were refunded or credited.');
                $this->endAttempt($user, $current);
            } elseif (!$release) {
                if ($attempt->intent_id && $attempt->intent_id !== $intent->id) throw new \App\Exceptions\DisplayException('Account for the held payment before linking a different payment.');
                abort_unless(($intent->metadata->invoice_id ?? null) == $current->id
                    && ($intent->customer ?? null) === $user->properties()->where('key', 'stripe_id')->first()?->value, 409);
                Attempt::bind($user, $current, $attempt, $intent->id);
            } else {
                if ($heldIntent && !$this->verifiedPaymentCancellation($intent, $user, $current, $attempt))
                    throw new DisplayException('Stripe must confirm cancellation with no funds before releasing this payment.');
                $this->requireNoFundsToRelease($current, $attempt);
                $this->endAttempt($user, $current);
            }
            $resolution = Audit::create(['event' => 'ae_stripe_attempt_resolved', 'auditable_type' => $current->getMorphClass(),
                'auditable_id' => $current->id, 'old_values' => [], 'new_values' => [
                    'attempt_key' => $attempt->key, 'payment_intent_id' => $intent?->id, 'evidence' => $accountedEvidence ?: $evidence,
                    'funds_accounted' => $accountedEvidence !== '', 'checked_confirm_key' => $checkedConfirmKey ?: null,
                ]]);
            if ($release || $accountedEvidence !== '') DB::afterCommit(fn () => $this->notifyUnpaidInvoice($current,
                'Payment not completed. Open the invoice to pay the amount still due.', 'resolution_' . $resolution->id));
        });
    }

    private function requireNoFundsToRelease($invoice, object $attempt): void
    {
        $id = $attempt->intent_id ?? '';
        if (!$id && $attempt->step !== null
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
}
