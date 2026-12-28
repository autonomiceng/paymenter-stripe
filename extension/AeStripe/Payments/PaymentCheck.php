<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Client, ErrorRead, IntentFact, RequestException};

use App\Exceptions\DisplayException;
use App\Livewire\Invoices\Show;
use Illuminate\Support\Facades\Auth;

/**
 * The invoice page while a sent payment waits for its answer or its money, as after a reload during Pay. It uses core's
 * own waiting state, which hides Pay and polls checkPaymentStatus. Each poll reads the stored payment, then asks Stripe
 * only while the answer can still change, and sends no charge. The wait ends when Pay is allowed again
 * (Attempt::paymentBlock), when staff must review the payment, or after WATCH_SECONDS.
 */
final class PaymentCheck
{
    /** Recovery cancels an unanswered send after half of this, on its next five-minute run. A page left open asks no longer. */
    private const WATCH_SECONDS = 2 * Rules::SEND_ANSWER_SECONDS;
    private const WATCH = 'aeStripeWatchPayment';
    /** The payment the page asks about (id, null once it stopped asking), since when, and its words in place of core's. */
    private const WAIT = 'aeStripePaymentWait';

    public function __construct(private Client $client, private Intents $intents) {}

    /**
     * The next render looks for a payment that blocks Pay: a page load ($loading) and a Pay on the page ask for it. Other renders
     * do not, because the card form open on the page may be sending its own payment.
     */
    public function watch(object $component, bool $loading): void
    {
        if ($component instanceof Show) \Livewire\store($component)->set(self::WATCH, $loading ? 'load' : 'pay');
    }

    public function beforeRender(object $component, $view): void
    {
        $watch = \Livewire\store($component)->get(self::WATCH);
        if (!$watch || $component->invoice->status !== 'pending' || Auth::id() != $component->invoice->user_id) return;
        $attempt = Attempt::find($component->invoice->user, $component->invoice);
        // The bank check can pass just before a reload, with Stripe charging the card. A page core already keeps waiting
        // may wait for another gateway, whose payment a finished check here says nothing about.
        $checked = $watch === 'load' && !$component->checkPayment && $attempt?->state === AttemptState::Action && $attempt->by_customer
            && $attempt->sent_at > time() - Rules::SEND_ANSWER_SECONDS;
        $block = self::block($attempt) ?? ($checked ? 'checking' : null);
        if (!$block) return;
        \Livewire\store($component)->set(self::WAIT, self::wait($block, $attempt->intent_id, time()));
        // A reload keeps ?pay in the address, and the payment window it opens would offer a second payment.
        [$component->checkPayment, $component->showPayModal] = [true, false];
        // Livewire has already read the page's properties for this render.
        $view->with(['checkPayment' => true, 'showPayModal' => false]);
    }

    /** Core's waiting state always says the payment is processing, and always polls. A wait that ended drops the poll and the spinner beside its words. */
    public function words(object $component, string $html): string
    {
        if (!$wait = \Livewire\store($component)->get(self::WAIT)) return $html;
        if ($wait['words']) $html = str_replace(e(__('invoices.payment_processing')), e(__($wait['words'])), $html);
        if ($wait['id']) return $html;
        $spinner = '<svg\b[^>]*\banimate-spin\b[^>]*>(?:(?!</svg>).)*</svg>';
        $words = preg_quote(e(__($wait['words'])), '~');
        return preg_replace(['~\swire:poll[\w.-]*="checkPaymentStatus"~', "~$spinner(\s*(?:<p>\s*)?$words)~s", "~($words\s*)$spinner~s"], ['', '$1', '$1'], $html) ?? $html;
    }

    public function hydrate(object $component, array $memo): void
    {
        \Livewire\store($component)->set(self::WAIT, $memo[self::WAIT] ?? null);
    }

    public function dehydrate(object $component, $context): void
    {
        if ($wait = \Livewire\store($component)->get(self::WAIT)) $context->addMemo(self::WAIT, $wait);
    }

    /**
     * Runs before core's poll reads the invoice; core itself announces a paid one. True when the page must draw its wait
     * again, which core's poll skips.
     */
    public function poll(object $component): bool
    {
        $wait = \Livewire\store($component)->get(self::WAIT);
        if (!isset($wait['id']) || !$component instanceof Show || Auth::id() != $component->invoice->user_id) return false;
        $invoice = $component->invoice->fresh();
        $attempt = Attempt::find($invoice->user, $invoice);
        // Another tab may have replaced the payment: the wait then follows the new one.
        $id = $attempt->intent_id ?? $wait['id'];
        $since = $id === $wait['id'] ? $wait['since'] : time();
        $outcome = null;
        if ($invoice->status === 'pending' && self::block($attempt) !== 'review' && !self::late($since) && BundledGateway::recordsPayments()) {
            try {
                $outcome = $this->intents->observeIntent($invoice, IntentFact::of($this->client->request('get', '/payment_intents/' . $id), $id));
            } catch (RequestException | DisplayException) {
                // Still unknown: the next poll asks again.
            } catch (\Throwable $e) {
                if (!PaymentLock::lockConflict($e)) ErrorRead::report($e, 'payment check', ['invoice_id' => $invoice->id]);
            }
            $attempt = Attempt::find($invoice->user, $invoice);
        }
        $ended = in_array($outcome, [Outcome::Declined, Outcome::Released], true) && ($attempt->intent_id ?? $id) === $id;
        $block = $ended ? null : self::block($attempt) ?? match (true) {
            $outcome === Outcome::Funds => 'processing',
            $outcome === null && $attempt !== null => 'checking',
            default => null,
        };
        $status = $invoice->fresh()->status;
        if ($block && $status === 'pending') {
            $next = self::wait($block, $attempt->intent_id ?? $id, $since);
            \Livewire\store($component)->set(self::WAIT, $next);
            return $next['words'] !== $wait['words'];
        }
        \Livewire\store($component)->set(self::WAIT, null);
        if ($status === 'paid') return false;
        // Core would add its own words for a failed payment seen since its last check.
        [$component->checkPayment, $component->lastChecked] = [false, null];
        if ($status !== 'pending') return false;
        // Core waits again, with no end, on a reload that still has ?checkPayment.
        $component->js("const url = new URL(location.href); url.searchParams.delete('checkPayment'); history.replaceState(history.state, '', url)");
        if ($outcome === Outcome::Hold) $component->notify(Rules::REVIEW, 'error');
        // The tab that opened the bank check can still finish it.
        elseif ($attempt?->state === AttemptState::Action) $component->notify(Rules::BANK_CHECK_OPEN, 'info');
        elseif ($ended) $component->notify(Rules::NOT_CHARGED, 'error');
        return false;
    }

    /** What keeps Pay away. A sent payment on hold waits for staff, not for Stripe. */
    private static function block(?object $attempt): ?string
    {
        $block = $attempt ? Attempt::paymentBlock($attempt) : null;
        return $block && $attempt->state === AttemptState::Hold ? 'review' : $block;
    }

    private static function wait(string $block, string $id, int $since): array
    {
        $late = self::late($since);
        return ['id' => $late || $block === 'review' ? null : $id, 'since' => $since, 'words' => match ($block) {
            'review' => Rules::UNDER_REVIEW,
            'processing' => $late ? Rules::PROCESSING : null,
            default => $late ? Rules::CHECKING : 'Checking payment',
        }];
    }

    private static function late(int $since): bool
    {
        return $since <= time() - self::WATCH_SECONDS;
    }
}
