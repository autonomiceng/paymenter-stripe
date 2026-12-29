<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use App\Admin\Resources\InvoiceResource\Pages\{EditInvoice, ViewInvoice};
use App\Exceptions\DisplayException;
use App\Models\{Invoice, User};
use Filament\Notifications\Notification;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\{Component, Livewire};
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{ErrorRead, Money, RequestException};

/** The invoice's held charge. Only the result and reference cross requests, never the Stripe reply. */
final class ChargeReview extends Component
{
    #[Locked] public Invoice $invoice;
    #[Locked] public array $reference;
    #[Locked] public ?array $checked = null;
    public string $answer = 'wait';
    public string $paymentId = '';
    public string $proof = '';
    private User $actor;

    public static function register(): void
    {
        Livewire::component('ae-stripe-charge-review', self::class);
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE, function () {
            $page = Livewire::current();
            if (!($page instanceof EditInvoice || $page instanceof ViewInvoice) || !self::allowed(Auth::user())) return '';
            $invoice = $page->getRecord();
            if (!$invoice->user) return '';
            $attempt = Attempt::find($invoice->user, $invoice);
            if ($attempt?->state !== AttemptState::Hold) return '';
            return Livewire::mount('ae-stripe-charge-review', ['invoice' => $invoice], 'review-' . $attempt->key);
        });
    }

    private static function allowed(?User $actor): bool
    {
        return $actor && Staff::canOpen($actor, 'invoice') && $actor->hasPermission('admin.invoice_transactions.update');
    }

    public function boot(): void
    {
        $actor = Auth::user()?->fresh();
        abort_unless(self::allowed($actor), 403);
        $this->actor = $actor;
    }

    public function mount(Invoice $invoice): void
    {
        $attempt = Attempt::find($invoice->user, $invoice);
        abort_unless($attempt?->state === AttemptState::Hold, 409);
        $this->invoice = $invoice;
        $this->reference = ChargeResolution::reference($attempt);
    }

    public function checkStripe(ChargeResolution $resolution): void
    {
        $this->reset('checked', 'answer', 'paymentId', 'proof');
        $this->resetValidation();
        try {
            $this->checked = $resolution->check($this->invoice, $this->reference);
        } catch (DisplayException | RequestException $e) {
            $this->refused($e);
        }
    }

    public function confirm(ChargeResolution $resolution): void
    {
        $result = $this->checked['result'] ?? null;
        abort_unless(in_array($result, ['paid', 'unpaid', 'cancel', 'manual', 'accounted'], true), 409);
        $manual = $result === 'manual';
        $paid = $manual ? $this->answer === 'paid' : $result === 'paid';
        $proof = $this->checked['evidence'] ?? '';
        if ($manual) {
            $this->proof = trim($this->proof);
            $this->validate([
                'proof' => ['required', 'min:12', 'max:500', 'regex:/^[^\p{C}\p{Zl}\p{Zp}]+$/uD'],
                'answer' => 'required|in:paid,unpaid',
                'paymentId' => $paid ? 'required|max:255|regex:/^pi_[a-zA-Z0-9]+$/D' : 'exclude',
            ], ['proof.regex' => 'Enter the evidence on one line.', 'paymentId.regex' => 'Enter the payment ID starting with pi_.']);
            $proof = $this->proof;
        }
        try {
            if ($manual && $paid) {
                $this->checked = $resolution->check($this->invoice, $this->reference, $this->paymentId) + ['evidence' => $proof];
                return;
            }
            $resolution->resolve($this->invoice, $paid ? $this->checked['id'] : null, $proof,
                reference: $this->reference, checked: $this->checked, actor: $this->actor);
        } catch (DisplayException | RequestException $e) {
            $this->refused($e);
            return;
        }
        Notification::make()->title($paid ? 'Payment recorded' : 'Payment review closed')->success()->send();
        $this->redirect(Staff::adminInvoiceUrl($this->invoice));
    }

    private function refused(DisplayException | RequestException $e): void
    {
        $this->checked = null;
        if ($e instanceof RequestException) ErrorRead::report($e, 'charge resolution');
        $this->addError('review', match (true) {
            $e instanceof RequestException => 'Stripe did not answer. Check again later.',
            $e->getMessage() === Attempt::MISSING => 'Stripe cannot find this payment. Ask whoever manages the gateway to restore the original Stripe connection, then check again.',
            default => $e->getMessage(),
        });
    }

    public function render()
    {
        $attempt = Attempt::find($this->invoice->user, $this->invoice);
        if ($attempt?->state !== AttemptState::Hold || ChargeResolution::reference($attempt) !== $this->reference) {
            return '<div role="status">The payment changed. Refresh the invoice to see the result.</div>';
        }
        $currency = $attempt->request['create']['currency'] ?? $this->invoice->currency_code;
        $id = $this->checked['id'] ?? $attempt->intent_id;
        return view('gateways.ae-stripe::charge-review', [
            'amount' => Money::display((int) $attempt->amount_minor, $currency, $this->invoice),
            'paused' => Attempt::paymentBlock($attempt) ? 'Invoice payments paused' : 'Card payments paused',
            'date' => gmdate('M j, Y, H:i', $attempt->sent_at ?? $attempt->created_at),
            'id' => $id, 'url' => Staff::paymentUrl($id),
            'key' => $attempt->key,
            'result' => $this->checked['result'] ?? null,
            'money' => fn ($field) => ($this->checked[$field] ?? 0) > 0
                ? Money::display($this->checked[$field], $currency, $this->invoice) : null,
        ]);
    }
}
