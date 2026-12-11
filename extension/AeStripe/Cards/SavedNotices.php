<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Cards;

use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Settings;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Inheritance;

use App\Models\{Gateway, Invoice, Property, User};
use Illuminate\Support\Facades\{Auth, Cache, DB, Log};

/** The notice that a card saved while paying is ready: reserved, shown once, retried and expired. */
final class SavedNotices
{
    public function __construct(private Settings $settings) {}

    /** Livewire page hooks: notice state kept between requests, the notice poll, notices delivered, and the saved method binding. */
    public function register(Inheritance $inheritance): void
    {
        app(\Livewire\EventBus::class)->before('hydrate', function ($component, $memo) {
            \Livewire\store($component)->set('aeStripePendingState', $memo['aeStripePendingState'] ?? null);
            \Livewire\store($component)->set('aeStripeSavedNotice', $memo['aeStripeSavedNotice'] ?? null);
            \Livewire\store($component)->set('aeStripeNoticeDone', $memo['aeStripeNoticeDone'] ?? false);
            \Livewire\store($component)->set('aeStripeNoticeDelay', $memo['aeStripeNoticeDelay'] ?? false);
        });
        app(\Livewire\EventBus::class)->on('render', function ($component) {
            return function ($html, $replaceHtml) use ($component) {
                if ($interval = $this->savedNoticePollInterval($component)) {
                    // Skip non-element prefixes and respect quoted '>' inside the actual root tag.
                    $root = '/\A(?:\s|<!--.*?-->|<\?.*?\?>|<!DOCTYPE[^>]*>)*<[a-zA-Z][a-zA-Z0-9:-]*(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s';
                    $patched = preg_replace_callback($root, fn ($match) => $match[0] . '<span hidden data-ae-stripe-notice-poll wire:key="ae-stripe-notice-poll-' . $interval . '" wire:poll.' . $interval . 's="$refresh"></span>', $html, 1);
                    if (is_string($patched)) $replaceHtml($patched);
                }
            };
        });
        app(\Livewire\EventBus::class)->before('dehydrate', function ($component, $context) use ($inheritance) {
            $this->settings->hideInternalSettings($component);
            $this->deliverSavedMethodNotice($component, $context);
            $inheritance->deliverAutoPayPendingNotice($component, $context);
        });
        app(\Livewire\EventBus::class)->before('call', function ($component, $method, $params, $context, $returnEarly) {
            Bindings::bindNativeSavedMethod($component, $method, $returnEarly);
        });
    }

    public function savedNoticeKey(string $token): string
    {
        return 'ae_stripe_notice_' . hash('sha256', $token);
    }

    public function savedNoticeReceipt($intent): string
    {
        return 'ae_stripe_saved_' . hash('sha256', $intent->id . ':' . $intent->payment_method);
    }

    public function discardSavedMethodNotices($intent): void
    {
        if (empty($intent->metadata->invoice_id) || empty($intent->id)) return;
        $invoice = Invoice::findOrFail($intent->metadata->invoice_id);
        ExtensionLocks::user($invoice->user_id, function () use ($invoice, $intent) {
            $user = User::where('id', $invoice->user_id)->firstOrFail();
            foreach ($user->properties()->where('key', 'like', 'ae_stripe_notice_%')->get() as $property) {
                $notice = json_decode($property->value, true);
                if (($notice['intent_id'] ?? null) === $intent->id && ($notice['invoice_id'] ?? null) == $invoice->id
                    && ($notice['state'] ?? null) === 'pending') $user->properties()->where('key', $property->key)->delete();
            }
        });
    }

    public function completeSavedMethodNotices($intent, $saved): void
    {
        if ($saved !== true && !is_array($saved)) return;
        $invoice = Invoice::findOrFail($intent->metadata->invoice_id);
        ExtensionLocks::user($invoice->user_id, function () use ($invoice, $intent, $saved) {
            $user = User::where('id', $invoice->user_id)->firstOrFail();
            foreach ($user->properties()->where('key', 'like', 'ae_stripe_notice_%')->get() as $property) {
                $notice = json_decode($property->value, true);
                if (($notice['intent_id'] ?? null) !== $intent->id || ($notice['invoice_id'] ?? null) != $invoice->id
                    || ($notice['user_id'] ?? null) != $user->id || !in_array($notice['state'] ?? null, ['pending', 'failed'], true) || ($notice['consumed'] ?? false)) continue;
                $notice['state'] = 'ready';
                $notice['notice'] = ['type' => 'success', 'message' => is_array($saved) ? $saved['message'] : Saving::ADDED];
                $user->properties()->updateOrCreate(['key' => $property->key], ['value' => json_encode($notice, JSON_THROW_ON_ERROR)]);
            }
        });
    }

    private function savedNoticeForPage($component): ?array
    {
        if (!$component instanceof \App\Livewire\Invoices\Show || $component->invoice->user_id != Auth::id()) return null;
        if (\Livewire\store($component)->get('aeStripeNoticeDone', false)) return null;
        $token = \Livewire\store($component)->get('aeStripeSavedNotice') ?? request()->input('saved_notice');
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{32}\z/', $token)) return null;
        $property = $component->invoice->user->properties()->where('key', $this->savedNoticeKey($token))->first();
        $notice = json_decode($property?->value ?? 'null', true);
        if (!is_array($notice) || ($notice['user_id'] ?? null) != Auth::id() || ($notice['invoice_id'] ?? null) != $component->invoice->id) $notice = null;
        return [$token, $property, $notice];
    }

    public function savedNoticePollInterval($component): int
    {
        $state = $this->savedNoticeForPage($component);
        if (!$state || ($state[2]['state'] ?? null) !== 'pending' || ($state[2]['consumed'] ?? false)) return 0;
        return ($state[2]['backoff'] ?? 0) > 0 ? 60 : 5;
    }

    public function deliverSavedMethodNotice($component, $context = null): void
    {
        if (!$state = $this->savedNoticeForPage($component)) {
            if ($context && $component instanceof \App\Livewire\Invoices\Show) {
                $context->addMemo('aeStripeNoticeDone', (bool) \Livewire\store($component)->get('aeStripeNoticeDone', false));
            }
            return;
        }
        [$token, $snapshot, $notice] = $state;
        $context?->addMemo('aeStripeSavedNotice', $token);
        $done = !$notice || ($notice['consumed'] ?? false);
        if (!$done && ($notice['state'] ?? null) === 'pending' && ($notice['backoff'] ?? 0) > 0) {
            if (!\Livewire\store($component)->get('aeStripeNoticeDelay', false)) $component->notify('Saving your payment method is delayed. We will keep trying.', 'warning');
            $context?->addMemo('aeStripeNoticeDelay', true);
        }
        if (!$done && !empty($notice['notice'])) {
            ExtensionLocks::user(Auth::id(), function () use ($component, $token, &$done) {
                $user = User::where('id', Auth::id())->firstOrFail();
                $property = $user->properties()->where('key', $this->savedNoticeKey($token))->first();
                $current = json_decode($property?->value ?? 'null', true);
                $done = true;
                if (!$current || ($current['user_id'] ?? null) != $user->id || ($current['invoice_id'] ?? null) != $component->invoice->id
                    || ($current['consumed'] ?? false) || empty($current['notice'])) return;
                $component->notify($current['notice']['message'], $current['notice']['type']);
                $current['consumed'] = true; $current['consumed_at'] = time();
                if (isset($current['receipt_key'])) {
                    $receipt = json_decode($user->properties()->where('key', $current['receipt_key'])->first()?->value ?? 'null', true);
                    if (is_array($receipt)) $user->properties()->updateOrCreate(['key' => $current['receipt_key']], ['value' => json_encode(array_replace($receipt, ['notice_consumed' => true]), JSON_THROW_ON_ERROR)]);
                }
                $property->update(['value' => json_encode($current, JSON_THROW_ON_ERROR)]);
            });
        }
        $context?->addMemo('aeStripeNoticeDone', $done);
    }

    // Recheck the exact reservation under the owner lock after every provider read.
    public function changeSavedNotice($snapshot, callable $change): void
    {
        ExtensionLocks::user($snapshot->model_id, function () use ($snapshot, $change) {
            $user = User::where('id', $snapshot->model_id)->first();
            $current = $user?->properties()->where('key', $snapshot->key)->first();
            if (!$current || $current->id !== $snapshot->id || $current->value !== $snapshot->value) return;
            $notice = json_decode($current->value, true);
            $next = $change($user, is_array($notice) ? $notice : [], $current);
            if ($next === null) $user->properties()->where('key', $current->key)->delete();
            else $current->update(['value' => json_encode($next, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        });
    }

    public function noticeWarning(string $message, array $context = []): void
    {
        try { Log::warning($message, $context); } catch (\Throwable $e) {} // Notice housekeeping cannot fail a settled payment.
    }

    // Durable keyset rotation survives cache eviction without rewriting young or future-due reservations.
    public function savedNoticeBatch(string $kind)
    {
        return ExtensionLocks::transaction('notice-batch:' . $kind, function () use ($kind) {
            $gateway = Settings::gatewayQuery()->firstOrFail();
            $key = 'ae_stripe_notice_cursor_' . $kind;
            $cursor = (int) ($gateway->settings()->where('key', $key)->first()?->value ?? 0);
            $query = Property::where('key', 'like', 'ae_stripe_notice_%')->where('model_type', (new User)->getMorphClass());
            if ($kind === 'orphans') $query->whereNotIn('model_id', User::select('id'));
            else $query->whereIn('model_id', User::select('id'));
            if ($kind === 'retry') $query->where('value', 'like', '%"state"%"pending"%');
            $rows = (clone $query)->where('id', '>', $cursor)->orderBy('id')->limit(200)->get();
            if ($rows->isEmpty() && $cursor) $rows = $query->orderBy('id')->limit(200)->get();
            $gateway->settings()->updateOrCreate(['key' => $key], ['value' => (string) ($rows->last()?->id ?? 0)]);
            return $rows;
        });
    }

    private function savedNoticeCreatedAt(array $notice, $property): ?int
    {
        return is_numeric($notice['created_at'] ?? null) ? (int) $notice['created_at']
            : ($property->created_at?->timestamp ?? $property->updated_at?->timestamp);
    }

    public function savedNoticeAccessWarning(string $reason, $property, string $stage): void
    {
        try {
            // Aggregate by configured account key, without logging the key or provider response.
            if (!Cache::add('ae-stripe-notice-warning-' . hash('sha256', $this->settings->config('stripe_secret_key') . ':' . $reason), true, 3600)) return;
            $notice = json_decode($property->value, true);
            $this->noticeWarning('AeStripe saved method confirmation delayed: ' . $reason,
                ['invoice_id' => $notice['invoice_id'] ?? null, 'stage' => $stage]);
        } catch (\Throwable $e) {} // Diagnostics cannot block saving or payment settlement.
    }

    public function pruneSavedMethodNotices(): void
    {
        foreach ($this->savedNoticeBatch('prune') as $property) {
            $snapshot = json_decode($property->value, true);
            $created = $this->savedNoticeCreatedAt(is_array($snapshot) ? $snapshot : [], $property);
            if ($created !== null && $created >= time() - 30 * 86400) continue;
            try { $this->changeSavedNotice($property, function ($user, $notice, $current) {
                $created = $this->savedNoticeCreatedAt($notice, $current);
                // Unknown legacy age starts a retention period once; it cannot discard consented work.
                if ($created === null) return array_replace($notice, ['created_at' => time()]);
                if ($created >= time() - 30 * 86400) return $notice;
                if (isset($notice['receipt_key'])) {
                    $receipt = json_decode($user->properties()->where('key', $notice['receipt_key'])->first()?->value ?? 'null', true);
                    if (is_array($receipt)) $user->properties()->updateOrCreate(['key' => $notice['receipt_key']],
                        ['value' => json_encode(array_replace($receipt, ['notice_consumed' => true]), JSON_THROW_ON_ERROR)]);
                }
                return null; // Retire only notice metadata; payment and saving receipts remain intact.
            }); } catch (\Throwable $e) { $this->savedNoticeAccessWarning('retention storage unavailable', $property, 'local'); }
        }
        // Missing owners get their own bounded pass so they cannot displace live retention or recovery.
        foreach ($this->savedNoticeBatch('orphans') as $property) {
            $notice = json_decode($property->value, true);
            $created = $this->savedNoticeCreatedAt(is_array($notice) ? $notice : [], $property);
            if ($created !== null && $created >= time() - 30 * 86400) continue;
            try { ExtensionLocks::user($property->model_id, function () use ($property, $notice) {
                if (User::where('id', $property->model_id)->exists()) return;
                $current = Property::where('id', $property->id)->where('model_type', $property->model_type)
                    ->where('model_id', $property->model_id)->lockForUpdate()->first();
                if (!$current || $current->value !== $property->value) return;
                $created = $this->savedNoticeCreatedAt(is_array($notice) ? $notice : [], $current);
                if ($created !== null && $created >= time() - 30 * 86400) return;
                if ($created === null) $current->update(['value' => json_encode(array_replace(is_array($notice) ? $notice : [], ['created_at' => time()]), JSON_THROW_ON_ERROR)]);
                else $current->delete(); // Only expired notice metadata; never saving or payment receipts.
            }); } catch (\Throwable $e) { $this->savedNoticeAccessWarning('retention storage unavailable', $property, 'local'); }
        }
    }

    public function deferSavedNotice($property, ?int $delay = null, bool $consumeAttempt = false, bool $missingIntent = false): void
    {
        try { $this->changeSavedNotice($property, function ($user, $notice) use ($delay, $consumeAttempt, $missingIntent) {
            if (($notice['state'] ?? null) !== 'pending') return $notice;
            // Only the intent's own missing/mismatched/non-success state consumes its budget.
            $attempts = ($notice['attempts'] ?? 0) + (int) $consumeAttempt;
            $backoff = min(6, ($notice['backoff'] ?? 0) + 1);
            $next = ['backoff' => $backoff, 'retry_at' => time() + ($delay ?? min(3600, 60 * 2 ** ($consumeAttempt ? min($attempts, 6) : $backoff - 1)))];
            if ($consumeAttempt) {
                $next += ['attempts' => $attempts, 'state' => $attempts >= 20 ? 'failed' : 'pending'];
                if ($attempts === 20) DB::afterCommit(fn () => $this->noticeWarning('AeStripe saved method confirmation recovery exhausted; ' . ($missingIntent ? 'check Stripe account access or missing intent' : 'intent did not succeed or match'),
                    ['invoice_id' => $notice['invoice_id'] ?? null]));
            }
            return array_replace($notice, $next);
        }); } catch (\Throwable $e) { $this->savedNoticeAccessWarning('retry storage unavailable', $property, 'local'); }
    }
}
