<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Client, ErrorRead, IntentFact, RequestException};

use App\Exceptions\DisplayException;
use App\Livewire\Invoices\Show;
use Illuminate\Support\Facades\Auth;

/**
 * The invoice page while a sent payment waits for its answer or its money, as after a reload during Pay. The stored
 * payment alone decides whether that wait hides Pay (Attempt::paymentBlock). The page is drawn as core's own wait and
 * polls checkPaymentStatus with it, but core's checkPayment flag is only read here: it may be another gateway's wait.
 * Each poll asks Stripe while the answer can still change, and sends no charge.
 */
final class PaymentCheck
{
    /** Recovery cancels an unanswered send after half of this, on its next five-minute run. A page left open asks no longer. */
    private const WATCH_SECONDS = 2 * Rules::SEND_ANSWER_SECONDS;
    private const WATCH = 'aeStripeWatchPayment';
    /** The payment the page waits for: its stored key and id, since when, its block and whether the page still asks. */
    private const WAIT = 'aeStripePaymentWait';

    public function __construct(private Client $client, private Intents $intents, private Cancellation $cancellation) {}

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
        $store = \Livewire\store($component);
        if (($watch = $store->get(self::WATCH)) && $component->invoice->status === 'pending' && Auth::id() == $component->invoice->user_id) {
            if ($wait = self::newWait(Attempt::find($component->invoice->user, $component->invoice), loading: $watch === 'load')) {
                $store->set(self::WAIT, $wait);
                // A reload keeps ?pay in the address, and the payment window it opens would offer a second payment.
                $component->showPayModal = false;
            }
        }
        if ($store->get(self::WAIT)) $view->with(['checkPayment' => true, 'showPayModal' => false]);
    }

    /** Core's wait always says the payment is processing. One that stopped asking drops the spinner beside its words, and the poll unless core waits too. */
    public function words(object $component, string $html): string
    {
        if (!$wait = \Livewire\store($component)->get(self::WAIT)) return $html;
        $words = e(__(match ($wait['block']) {
            'review' => Rules::UNDER_REVIEW,
            'processing' => $wait['asks'] ? 'invoices.payment_processing' : Rules::PROCESSING,
            default => $wait['asks'] ? 'Checking payment' : Rules::CHECKING,
        }));
        $html = str_replace(e(__('invoices.payment_processing')), $words, $html);
        if ($wait['asks']) return $html;
        if (!$component->checkPayment) $html = preg_replace('~\swire:poll[\w.-]*="checkPaymentStatus"~', '', $html) ?? $html;
        $spinner = '<svg\b[^>]*\banimate-spin\b[^>]*>(?:(?!</svg>).)*</svg>';
        $words = preg_quote($words, '~');
        return preg_replace(["~$spinner(\s*(?:<p>\s*)?$words)~s", "~($words\s*)$spinner~s"], '$1', $html) ?? $html;
    }

    public function hydrate(object $component, array $memo): void
    {
        \Livewire\store($component)->set(self::WAIT, $memo[self::WAIT] ?? null);
    }

    public function dehydrate(object $component, $context): void
    {
        if ($wait = \Livewire\store($component)->get(self::WAIT)) $context->addMemo(self::WAIT, $wait);
    }

    /** Before core's own check. True when core must not run now: the wait is only ours, or its words changed and core would skip the redraw. */
    public function poll(object $component): bool
    {
        $wait = \Livewire\store($component)->get(self::WAIT);
        if (!$wait || !$component instanceof Show || Auth::id() != $component->invoice->user_id) return false;
        $alone = !$component->checkPayment;
        if (!$wait['asks']) return $alone;
        // Core sees only failures after its first check, so that one comes before a failure recorded here.
        if (!$alone && !$component->lastChecked) return false;
        [$next, $told] = $this->check($component->invoice->refresh(), $wait);
        \Livewire\store($component)->set(self::WAIT, $next);
        if ($next) return $alone || $next !== $wait;
        if ($component->invoice->refresh()->status !== 'pending') return false; // Core announces a paid invoice.
        if ($alone && $told) $component->notify($told, $told === Rules::BANK_CHECK_OPEN ? 'info' : 'error');
        return true;
    }

    /**
     * The wait after one look at the stored payment and Stripe, or null with what to tell the customer once Pay is allowed.
     * The stored key says which payment the page waits for. Another tab may replace it, also during the read: the page then
     * treats the new one as a fresh page would, and nothing learned about the old one counts for it.
     */
    private function check($invoice, array $wait): array
    {
        if ($invoice->status !== 'pending') return [null, null];
        $outcome = null;
        $attempt = Attempt::find($invoice->user, $invoice);
        $id = $attempt->intent_id ?? $wait['id'];
        if (($attempt->key ?? $wait['key']) === $wait['key'] && $id !== null && BundledGateway::recordsPayments()
            && self::wait($wait['key'], $id, $wait['since'], self::block($attempt) ?? 'checking')['asks']) {
            try {
                $intent = $this->client->request('get', '/payment_intents/' . $id);
                $outcome = $this->intents->observeIntent($invoice, IntentFact::of($intent, $id));
                if ($outcome === Outcome::Released) $this->cancellation->endCanceled($invoice, $wait['key'], $intent);
            } catch (RequestException | DisplayException) {
                // Still unknown: the next poll asks again.
            } catch (\Throwable $e) {
                if (!PaymentLock::lockConflict($e)) ErrorRead::report($e, 'payment check', ['invoice_id' => $invoice->id]);
            }
            $attempt = Attempt::find($invoice->user, $invoice);
        }
        // A hold that was never sent refuses the card alone: account credit can still pay the invoice.
        if ($attempt?->state === AttemptState::Hold && $attempt->sent_at === null) return [null, Rules::REVIEW];
        if ($attempt && $attempt->key !== $wait['key']) return [self::newWait($attempt, loading: true), null];
        $block = self::block($attempt) ?? match (true) {
            $outcome === Outcome::Funds => 'processing',
            // A cancelled payment is told once it is gone: while it is still stored, the next look ends it.
            $attempt && in_array($outcome, [null, Outcome::Released], true) => 'checking',
            default => null,
        };
        if ($block) return [self::wait($wait['key'], $id, $wait['since'], $block), null];
        return [null, match (true) {
            in_array($outcome, [Outcome::Declined, Outcome::Released], true) => Rules::NOT_CHARGED,
            $outcome === Outcome::Hold => Rules::REVIEW,
            // The tab that opened a bank check can still finish it.
            $attempt?->state === AttemptState::Action => Rules::BANK_CHECK_OPEN,
            default => null,
        }];
    }

    /** A new wait for the stored payment, or null when Pay is free. */
    private static function newWait(?object $attempt, bool $loading): ?array
    {
        // The bank check can pass just before a reload, with Stripe charging the card.
        $checked = $loading && $attempt?->state === AttemptState::Action && $attempt->by_customer
            && $attempt->sent_at > time() - Rules::SEND_ANSWER_SECONDS;
        $block = self::block($attempt) ?? ($checked ? 'checking' : null);
        return $block ? self::wait($attempt->key, $attempt->intent_id, time(), $block) : null;
    }

    /** What keeps Pay away. A sent payment on hold waits for staff, not for Stripe. */
    private static function block(?object $attempt): ?string
    {
        $block = $attempt ? Attempt::paymentBlock($attempt) : null;
        return $block && $attempt->state === AttemptState::Hold ? 'review' : $block;
    }

    private static function wait(string $key, ?string $id, int $since, string $block): array
    {
        return ['key' => $key, 'id' => $id, 'since' => $since, 'block' => $block, 'asks' => $block !== 'review' && $since > time() - self::WATCH_SECONDS];
    }
}
