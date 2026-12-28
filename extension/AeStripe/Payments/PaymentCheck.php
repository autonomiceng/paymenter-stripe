<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Client, ErrorRead, IntentFact, RequestException};

use App\Exceptions\DisplayException;
use App\Livewire\Invoices\Show;
use Illuminate\Support\Facades\Auth;

/**
 * The invoice page while a sent payment waits for its answer or its money, as after a reload during Pay. It uses core's
 * own waiting state, which hides Pay and polls checkPaymentStatus. Each poll reads the payment at Stripe and sends no
 * charge, and the page offers Pay again only once the stored payment no longer blocks one (Attempt::paymentBlock).
 */
final class PaymentCheck
{
    private const WATCH = 'aeStripeWatchPayment';
    /** The payment the page waits for and the block it last showed: 'checking' or 'processing'. */
    private const WAITS = 'aeStripeCheckedPayment';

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
        // The bank check can pass just before a reload, with Stripe charging the card.
        $checked = $watch === 'load' && $attempt?->state === AttemptState::Action && $attempt->by_customer
            && $attempt->sent_at > time() - Rules::SEND_ANSWER_SECONDS;
        $block = self::block($attempt) ?? ($checked ? 'checking' : null);
        if (!$block) return;
        \Livewire\store($component)->set(self::WAITS, [$attempt->intent_id, $block]);
        // A reload keeps ?pay in the address, and the payment window it opens would offer a second payment.
        [$component->checkPayment, $component->showPayModal] = [true, false];
        // Livewire has already read the page's properties for this render.
        $view->with(['checkPayment' => true, 'showPayModal' => false]);
    }

    /** Core's waiting state says the payment is processing. Until Stripe answers, that is not known. */
    public function words(object $component, string $html): string
    {
        return (\Livewire\store($component)->get(self::WAITS)[1] ?? null) === 'checking'
            ? str_replace(e(__('invoices.payment_processing')), e(__('Checking payment')), $html) : $html;
    }

    public function hydrate(object $component, array $memo): void
    {
        \Livewire\store($component)->set(self::WAITS, $memo[self::WAITS] ?? null);
    }

    public function dehydrate(object $component, $context): void
    {
        if ($waits = \Livewire\store($component)->get(self::WAITS)) $context->addMemo(self::WAITS, $waits);
    }

    /**
     * Runs before core's poll reads the invoice; core itself announces a paid one. True when the page must draw its wait
     * again, which core's poll skips.
     */
    public function poll(object $component): bool
    {
        [$id, $shown] = \Livewire\store($component)->get(self::WAITS) ?? [null, null];
        if (!$id || !$component instanceof Show || Auth::id() != $component->invoice->user_id || !BundledGateway::recordsPayments()) return false;
        $invoice = $component->invoice;
        try {
            $outcome = $this->intents->observeIntent($invoice, IntentFact::of($this->client->request('get', '/payment_intents/' . $id), $id));
        } catch (RequestException | DisplayException) {
            return false; // Still unknown: the next poll asks again.
        } catch (\Throwable $e) {
            if (!PaymentLock::lockConflict($e)) ErrorRead::report($e, 'payment check', ['invoice_id' => $invoice->id]);
            return false;
        }
        $attempt = Attempt::find($invoice->user, $invoice);
        $ended = in_array($outcome, [Outcome::Declined, Outcome::Released], true);
        $replaced = $attempt && $attempt->intent_id !== $id;
        // Another tab may have replaced this payment: the wait then follows the new one.
        $block = $ended && !$replaced ? null : self::block($attempt) ?? ($outcome === Outcome::Funds ? 'processing' : null);
        if ($block) {
            \Livewire\store($component)->set(self::WAITS, [self::block($attempt) ? $attempt->intent_id : $id, $block]);
            if ($block === $shown) return false;
            $this->watch($component, loading: false);
            return true;
        }
        \Livewire\store($component)->set(self::WAITS, null);
        if ($invoice->fresh()->status !== 'pending') return false;
        // Core would add its own words for a failed payment seen since its last check.
        [$component->checkPayment, $component->lastChecked] = [false, null];
        if ($outcome === Outcome::Hold) $component->notify(Rules::REVIEW, 'error');
        // The tab that opened the bank check can still finish it.
        elseif ($attempt?->state === AttemptState::Action) $component->notify(Rules::BANK_CHECK_OPEN, 'info');
        elseif ($ended && !$replaced) $component->notify(Rules::NOT_CHARGED, 'error');
        return false;
    }

    /** What keeps Pay away. A held payment waits for staff, not for Stripe. */
    private static function block(?object $attempt): ?string
    {
        return $attempt && $attempt->state !== AttemptState::Hold ? Attempt::paymentBlock($attempt) : null;
    }
}
