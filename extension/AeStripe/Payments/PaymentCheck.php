<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Paymenter\Extensions\Gateways\AeStripe\BundledGateway;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Client, ErrorRead, IntentFact, RequestException};

use App\Exceptions\DisplayException;
use App\Livewire\Invoices\Show;
use Illuminate\Support\Facades\Auth;

/**
 * The invoice page while a sent payment waits for its answer, as after a reload during Pay. It uses core's own waiting
 * state, which hides Pay and polls checkPaymentStatus. Each poll reads the payment at Stripe and sends nothing, and the
 * page offers Pay again only once the stored payment no longer blocks one.
 */
final class PaymentCheck
{
    private const WATCH = 'aeStripeWatchPayment';
    private const INTENT = 'aeStripeCheckedIntent';

    public function __construct(private Client $client, private Intents $intents) {}

    /**
     * The next render looks for an unanswered send: a page load ($loading) and a Pay on the page ask for it. Other renders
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
        if (!$attempt || !self::unanswered($attempt)
            // The bank check can pass just before a reload, with Stripe charging the card.
            && !($watch === 'load' && $attempt->state === AttemptState::Action
                && $attempt->by_customer && $attempt->sent_at > time() - Rules::SEND_ANSWER_SECONDS)) return;
        \Livewire\store($component)->set(self::INTENT, $attempt->intent_id);
        // A reload keeps ?pay in the address, and the payment window it opens would offer a second payment.
        [$component->checkPayment, $component->showPayModal] = [true, false];
        // Livewire has already read the page's properties for this render.
        $view->with(['checkPayment' => true, 'showPayModal' => false]);
    }

    /** Core's waiting state says the payment is processing. Until Stripe answers, that is not known. */
    public function words(object $component, string $html): string
    {
        return \Livewire\store($component)->get(self::INTENT)
            ? str_replace(e(__('invoices.payment_processing')), e(__('Checking payment')), $html) : $html;
    }

    public function hydrate(object $component, array $memo): void
    {
        \Livewire\store($component)->set(self::INTENT, $memo[self::INTENT] ?? null);
    }

    public function dehydrate(object $component, $context): void
    {
        if ($intent = \Livewire\store($component)->get(self::INTENT)) $context->addMemo(self::INTENT, $intent);
    }

    /** Runs before core's poll reads the invoice. Core itself announces a paid invoice. */
    public function poll(object $component): void
    {
        $id = \Livewire\store($component)->get(self::INTENT);
        if (!$id || !$component instanceof Show || Auth::id() != $component->invoice->user_id || !BundledGateway::recordsPayments()) return;
        $invoice = $component->invoice;
        try {
            $fact = IntentFact::of($this->client->request('get', '/payment_intents/' . $id), $id);
            $outcome = $this->intents->observeIntent($invoice, $fact);
        } catch (RequestException | DisplayException) {
            return; // Still unknown: the next poll asks again.
        } catch (\Throwable $e) {
            if (!PaymentLock::lockConflict($e)) ErrorRead::report($e, 'payment check', ['invoice_id' => $invoice->id]);
            return;
        }
        $attempt = Attempt::find($invoice->user, $invoice);
        if ($outcome === Outcome::Funds || $attempt?->intent_id === $id && self::unanswered($attempt)) return;
        \Livewire\store($component)->set(self::INTENT, null);
        if ($invoice->fresh()->status !== 'pending') return;
        // Core would add its own words for a failed payment seen since its last check.
        [$component->checkPayment, $component->lastChecked] = [false, null];
        if ($outcome === Outcome::Hold) $component->notify(Rules::REVIEW, 'error');
        elseif ($fact->received === 0) $component->notify(Rules::NOT_CHARGED, 'error');
    }

    /** A held payment waits for staff, not for Stripe. */
    private static function unanswered(object $attempt): bool
    {
        return $attempt->state !== AttemptState::Hold && Attempt::paymentBlock($attempt) === 'checking';
    }
}
