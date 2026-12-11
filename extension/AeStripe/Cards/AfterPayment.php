<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\Stripe\IntentRead;
use Paymenter\Extensions\Gateways\AeStripe\Payments\PaymentLock;
use Paymenter\Extensions\Gateways\AeStripe\Adoption\Bundled;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Client;

use App\Exceptions\DisplayException;
use App\Models\Invoice;
use Illuminate\Support\Facades\Auth;

/** After a paid checkout: save the card the customer chose to keep and return them to the invoice. */
final class AfterPayment
{
    public function __construct(private Client $client, private Saving $saving, private SavedNotices $savedNotices) {}

    // Reserve the tab destination before saving: a webhook can complete it even after this response.
    public function saveConsentedMethod($intent, ?string $token = null): ?string
    {
        $reserved = false;
        try {
            if (($intent->metadata->ae_stripe_gateway ?? null) !== '1' || ($intent->metadata->ae_stripe_consent ?? null) !== '1'
                || empty($intent->id) || empty($intent->payment_method)
                || isset($intent->created) && $intent->created < time() - SavedNotices::RETENTION) return null;
            $invoice = Invoice::findOrFail($intent->metadata->invoice_id);
            if ($invoice->user_id != Auth::id() || !Customers::owns($invoice->user, $intent)) return null;
            $token = is_string($token) && preg_match('/\A[a-f0-9]{32}\z/', $token) ? $token : bin2hex(random_bytes(16));
            $token = PaymentLock::withPaymentLock($invoice, fn ($user, $invoice) => $this->savedNotices->reserve($user, $invoice, $intent, $token));
            if ($token === null) return null;
            $reserved = true;
            $saved = $this->savePaidMethod($intent);
            if ($saved === true || is_array($saved)) return $token;
        } catch (DisplayException $e) {
            $this->savedNotices->noticeWarning('AeStripe saved method refused', ['invoice_id' => $intent->metadata->invoice_id ?? null]);
        } catch (\Throwable $e) {
            // A notice failure must never turn an already settled payment into a payment error.
            $this->savedNotices->noticeWarning('AeStripe saved method confirmation deferred', ['invoice_id' => $intent->metadata->invoice_id ?? null, 'error' => get_class($e)]);
            return $reserved ? $token : null;
        }
        return null;
    }

    public function savedMethodDestination($invoice, ?string $token): string
    {
        $url = route('invoices.show', $invoice);
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query(['checkPayment' => 'true', 'saved_notice' => $token]);
    }

    public function savePaidMethod($intent, $recoveryNotice = null)
    {
        try { $saved = $this->savePaidMethodDetails($intent); }
        catch (DisplayException $e) {
            try { $this->savedNotices->discardSavedMethodNotices($intent); } catch (\Throwable $ignored) {
                if ($recoveryNotice) $this->savedNotices->savedNoticeAccessWarning('refusal cleanup unavailable', $recoveryNotice, 'local');
                else $this->savedNotices->noticeWarning('AeStripe notice cleanup will retry');
            }
            throw $e;
        }
        try {
            if ($saved === true || is_array($saved)) $this->savedNotices->completeSavedMethodNotices($intent, $saved);
            else $this->savedNotices->discardSavedMethodNotices($intent);
        } catch (\Throwable $e) {
            if ($recoveryNotice) $this->savedNotices->savedNoticeAccessWarning('notice completion unavailable', $recoveryNotice, 'local');
            else $this->savedNotices->noticeWarning('AeStripe saved method notice will retry');
        }
        return $saved;
    }

    private function savePaidMethodDetails($intent)
    {
        if (($intent->metadata->ae_stripe_gateway ?? null) !== '1'
            || ($intent->metadata->ae_stripe_consent ?? null) !== '1') {
            return;
        }
        $invoice = Invoice::findOrFail($intent->metadata->invoice_id);
        if (!Customers::owns($invoice->user, $intent) || empty($intent->payment_method)) {
            \Illuminate\Support\Facades\Log::warning('AeStripe saved method customer mismatch', ['invoice_id' => $invoice->id]);
            return;
        }
        $finished = $this->saving->finishedSave($invoice->user, $intent->id, $intent->payment_method);
        if ($finished !== null) return $finished;
        $method = $this->client->request('get', '/payment_methods/' . $intent->payment_method);
        if (!in_array($method->type, ['card', 'link'])) {
            return; // The checkout opt-in authorizes saving a card or Link only.
        }
        if (($intent->payment_method_options->{$method->type}->setup_future_usage ?? null) !== 'off_session') return;
        // Payments confirmed before versions were recorded showed the v1 box.
        $version = $intent->metadata->ae_stripe_consent_version ?? null;
        // The pay dialog's "Turn on Auto Pay" for this card: the save turns it on, for a payment that succeeded only.
        return $this->saving->persistAgreement($invoice->user, $method, ['source' => $intent->id,
            'version' => in_array($version, Saving::SAVE_CONSENTS, true) ? $version : 'off_session_v1', 'accepted_at' => (int) ($intent->metadata->ae_stripe_consent_at ?? $intent->created ?? time()), 'user_id' => $invoice->user_id],
            IntentRead::classify($intent) === IntentRead::Succeeded ? $intent->metadata : null);
    }

    public function retrySavedMethodNotices(): void
    {
        if (!Bundled::takesPayments()) return;
        foreach ($this->savedNotices->dueSavedNotices() as $notice) {
            $saving = false;
            try {
                $invoice = Invoice::find($notice->invoice_id);
                if (!$invoice || $invoice->user_id != $notice->user_id || !preg_match('/\Api_[a-zA-Z0-9_]+\z/', $notice->intent_id)) {
                    $this->savedNotices->changeSavedNotice($notice, fn () => null);
                    continue;
                }
                $intent = $this->client->request('get', '/payment_intents/' . $notice->intent_id);
                $confirmed = ($intent->id ?? null) === $notice->intent_id && ($intent->metadata->invoice_id ?? null) == $invoice->id && IntentRead::classify($intent) === IntentRead::Succeeded;
                if ($confirmed) {
                    $saving = true;
                    $this->savePaidMethod($intent, $notice);
                }
                $readable = is_object($intent) && is_string($intent->id ?? null) && is_string($intent->status ?? null);
                $this->savedNotices->deferSavedNotice($notice, consumeAttempt: $readable && !$confirmed);
                if (!$readable) $this->savedNotices->savedNoticeAccessWarning('intent response unavailable', $notice, 'intent');
            } catch (\Illuminate\Http\Client\RequestException $e) {
                $status = $e->response->status();
                $missing = !$saving && $status === 404 && $e->response->json('error.code') === 'resource_missing';
                $this->savedNotices->deferSavedNotice($notice, $missing ? 86400 : null, consumeAttempt: $missing, missingIntent: $missing);
                $this->savedNotices->savedNoticeAccessWarning(in_array($status, [401, 403, 404], true) ? 'check Stripe account and mode; resource access unavailable' : 'provider HTTP ' . $status, $notice, $saving ? 'saving' : 'intent');
                if (in_array($status, [401, 403, 429], true) || $status >= 500) break;
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $this->savedNotices->deferSavedNotice($notice);
                $this->savedNotices->savedNoticeAccessWarning('provider connection unavailable', $notice, $saving ? 'saving' : 'intent'); break;
            } catch (\Throwable $e) {
                $this->savedNotices->deferSavedNotice($notice);
                $this->savedNotices->savedNoticeAccessWarning('local recovery unavailable', $notice, $saving ? 'saving' : 'intent');
            }
        }
    }
}
