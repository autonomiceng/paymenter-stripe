<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;

use App\Models\{Invoice, User};
use Illuminate\Support\Facades\{Auth, Cache, DB, Log};

/** The notice that a card saved while paying is ready: reserved, shown once, retried and expired. */
final class SavedNotices
{
    public const TABLE = 'ae_stripe_card_notices';
    /** How long a notice is kept. A payment older than this queues none, so a replayed save cannot revive a dropped one. */
    public const RETENTION = 30 * 86400;

    public function __construct(private Settings $settings) {}

    /** Queue the tab's notice for a paid intent inside the caller's payment lock; null when its receipt already showed one. */
    public function reserve($user, $invoice, $intent, string $token): ?string
    {
        $notices = DB::table(self::TABLE)->where('user_id', $user->id);
        $existing = (clone $notices)->where('intent_id', $intent->id)->where('invoice_id', $invoice->id)->value('token');
        if ($existing !== null) return $existing;
        // Stable replacement for a reused token; another intent never overwrites its destination.
        while ((clone $notices)->where('token', $token)->exists()) $token = substr(hash('sha256', $token . ':' . $intent->id . ':' . $invoice->id), 0, 32);
        $receiptKey = Records::receiptKey($intent->id, $intent->payment_method);
        if (Records::read($user, $receiptKey)['notice_consumed'] ?? false) return null;
        DB::table(self::TABLE)->insert(['user_id' => $user->id, 'token' => $token, 'invoice_id' => $invoice->id, 'intent_id' => $intent->id,
            'receipt_key' => $receiptKey, 'state' => CardNoticeState::Pending->value, 'created_at' => time()]);
        return $token;
    }

    public function discardSavedMethodNotices($intent): void
    {
        if (empty($intent->metadata->invoice_id) || empty($intent->id)) return;
        $invoice = Invoice::findOrFail($intent->metadata->invoice_id);
        ExtensionLocks::user($invoice->user_id, fn () => $this->ofIntent($invoice, $intent)->where('state', CardNoticeState::Pending->value)->delete());
    }

    public function completeSavedMethodNotices($intent, $saved): void
    {
        if ($saved !== true && !is_array($saved)) return;
        $invoice = Invoice::findOrFail($intent->metadata->invoice_id);
        ExtensionLocks::user($invoice->user_id, fn () => $this->ofIntent($invoice, $intent)->whereIn('state', [CardNoticeState::Pending->value, CardNoticeState::Failed->value])
            ->update(['state' => CardNoticeState::Ready->value, 'message' => is_array($saved) ? $saved['message'] : Saving::ADDED]));
    }

    private function ofIntent($invoice, $intent)
    {
        return DB::table(self::TABLE)->where('user_id', $invoice->user_id)->where('invoice_id', $invoice->id)->where('intent_id', $intent->id);
    }

    private function savedNoticeForPage($component): ?array
    {
        if (!$component instanceof \App\Livewire\Invoices\Show || $component->invoice->user_id != Auth::id()) return null;
        if (\Livewire\store($component)->get('aeStripeNoticeDone', false)) return null;
        $token = \Livewire\store($component)->get('aeStripeSavedNotice') ?? request()->input('saved_notice');
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{32}\z/', $token)) return null;
        return [$token, DB::table(self::TABLE)->where('user_id', Auth::id())->where('token', $token)->where('invoice_id', $component->invoice->id)->first()];
    }

    private function savedNoticePollInterval($component): int
    {
        $notice = $this->savedNoticeForPage($component)[1] ?? null;
        if (CardNoticeState::tryFrom($notice->state ?? '') !== CardNoticeState::Pending) return 0;
        return $notice->backoff > 0 ? 60 : 5;
    }

    /** While the page's notice is pending, adds a hidden poll to the rendered component's root tag. */
    public function addNoticePoll($component, $html, callable $replaceHtml): void
    {
        if ($interval = $this->savedNoticePollInterval($component)) {
            // Skip non-element prefixes and respect quoted '>' inside the actual root tag.
            $root = '/\A(?:\s|<!--.*?-->|<\?.*?\?>|<!DOCTYPE[^>]*>)*<[a-zA-Z][a-zA-Z0-9:-]*(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s';
            $patched = preg_replace_callback($root, fn ($match) => $match[0] . '<span hidden data-ae-stripe-notice-poll wire:key="ae-stripe-notice-poll-' . $interval . '" wire:poll.' . $interval . 's="$refresh"></span>', $html, 1);
            if (is_string($patched)) $replaceHtml($patched);
        }
    }

    public function deliverSavedMethodNotice($component, $context = null): void
    {
        if (!$state = $this->savedNoticeForPage($component)) {
            if ($context && $component instanceof \App\Livewire\Invoices\Show) {
                $context->addMemo('aeStripeNoticeDone', (bool) \Livewire\store($component)->get('aeStripeNoticeDone', false));
            }
            return;
        }
        [$token, $notice] = $state;
        $context?->addMemo('aeStripeSavedNotice', $token);
        $delivery = CardNoticeState::tryFrom($notice->state ?? '');
        $done = !$notice || $delivery === CardNoticeState::Shown;
        if ($delivery === CardNoticeState::Pending && $notice->backoff > 0) {
            if (!\Livewire\store($component)->get('aeStripeNoticeDelay', false)) $component->notify('Saving your payment method is delayed. We will keep trying.', 'warning');
            $context?->addMemo('aeStripeNoticeDelay', true);
        }
        if ($delivery === CardNoticeState::Ready) {
            ExtensionLocks::user(Auth::id(), function () use ($component, $notice) {
                $user = User::where('id', Auth::id())->firstOrFail();
                // The claim: only the request that moves the row from ready shows it. A failure rolls the claim back.
                if (!DB::table(self::TABLE)->where('id', $notice->id)->where('state', CardNoticeState::Ready->value)->update(['state' => CardNoticeState::Shown->value])) return;
                $component->notify($notice->message, 'success');
                $this->consumeReceipt($user, $notice->receipt_key);
            });
            $done = true;
        }
        $context?->addMemo('aeStripeNoticeDone', $done);
    }

    // Recheck the exact row under the owner lock after every provider read. $change returns columns to set, or null to drop it.
    public function changeSavedNotice($snapshot, callable $change): void
    {
        ExtensionLocks::user($snapshot->user_id, function () use ($snapshot, $change) {
            $row = DB::table(self::TABLE)->where('id', $snapshot->id);
            if ((clone $row)->first() != $snapshot) return;
            $next = $change(User::where('id', $snapshot->user_id)->first());
            if ($next === null) $row->delete();
            elseif ($next) $row->update($next);
        });
    }

    /** Mark the card's save receipt so a replayed save cannot queue its notice again. */
    private function consumeReceipt($user, ?string $key): void
    {
        if ($user && $key && is_array($receipt = Records::read($user, $key))) Records::write($user, $key, array_replace($receipt, ['notice_consumed' => true]));
    }

    public function noticeWarning(string $message, array $context = []): void
    {
        try { Log::warning($message, $context); } catch (\Throwable $e) {} // Notice housekeeping cannot fail a settled payment.
    }

    /** Pending notices due for a retry whose user still exists, the longest due first. */
    public function dueSavedNotices()
    {
        return DB::table(self::TABLE)->where('state', CardNoticeState::Pending->value)->where('retry_at', '<=', time())->whereIn('user_id', User::select('id'))
            ->orderBy('retry_at')->orderBy('id')->limit(200)->get();
    }

    public function savedNoticeAccessWarning(string $reason, $notice, string $stage): void
    {
        try {
            // Aggregate by configured account key, without logging the key or provider response.
            if (!Cache::add('ae-stripe-notice-warning-' . hash('sha256', $this->settings->config('stripe_secret_key') . ':' . $reason), true, 3600)) return;
            $this->noticeWarning('AeStripe saved method confirmation delayed: ' . $reason, ['invoice_id' => $notice->invoice_id, 'stage' => $stage]);
        } catch (\Throwable $e) {} // Diagnostics cannot block saving or payment settlement.
    }

    public function pruneSavedMethodNotices(): void
    {
        // A notice whose user is gone is dropped too; payment and saving receipts remain intact.
        foreach (DB::table(self::TABLE)->where('created_at', '<', time() - self::RETENTION)->orderBy('id')->limit(200)->get() as $notice) {
            try { $this->changeSavedNotice($notice, function ($user) use ($notice) { $this->consumeReceipt($user, $notice->receipt_key); return null; }); }
            catch (\Throwable $e) { $this->savedNoticeAccessWarning('retention storage unavailable', $notice, 'local'); }
        }
    }

    public function deferSavedNotice($notice, ?int $delay = null, bool $consumeAttempt = false, bool $missingIntent = false): void
    {
        try { $this->changeSavedNotice($notice, function () use ($notice, $delay, $consumeAttempt, $missingIntent) {
            if (CardNoticeState::from($notice->state) !== CardNoticeState::Pending) return [];
            // Only the intent's own missing/mismatched/non-success state consumes its budget.
            $attempts = $notice->attempts + (int) $consumeAttempt;
            $backoff = min(6, $notice->backoff + 1);
            $next = ['backoff' => $backoff, 'retry_at' => time() + ($delay ?? min(3600, 60 * 2 ** ($consumeAttempt ? min($attempts, 6) : $backoff - 1)))];
            if ($consumeAttempt) {
                $next += ['attempts' => $attempts, 'state' => ($attempts >= 20 ? CardNoticeState::Failed : CardNoticeState::Pending)->value];
                if ($attempts === 20) DB::afterCommit(fn () => $this->noticeWarning('AeStripe saved method confirmation recovery exhausted; ' . ($missingIntent ? 'check Stripe account access or missing intent' : 'intent did not succeed or match'),
                    ['invoice_id' => $notice->invoice_id]));
            }
            return $next;
        }); } catch (\Throwable $e) { $this->savedNoticeAccessWarning('retry storage unavailable', $notice, 'local'); }
    }
}
