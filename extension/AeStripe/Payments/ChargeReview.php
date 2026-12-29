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
    public string $answer = '';
    public string $paymentId = '';
    public string $proof = '';
    private User $actor;

    public static function register(): void
    {
        Livewire::component('ae-stripe-charge-review', self::class);
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE, function () {
            if (!self::allowed(Auth::user())) return '';
            $invoice = Livewire::current()->getRecord();
            if (!$invoice->user) return '';
            $attempt = Attempt::find($invoice->user, $invoice);
            if ($attempt?->state !== AttemptState::Hold) return '';
            return Livewire::mount('ae-stripe-charge-review', ['invoice' => $invoice], 'review-' . $attempt->key);
        }, [EditInvoice::class, ViewInvoice::class]);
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
        $proof = '';
        if ($manual || $result === 'accounted') {
            $this->proof = trim($this->proof);
            $this->validate([
                'proof' => ['required', 'min:12', 'max:500', 'regex:/^[^\p{C}\p{Zl}\p{Zp}]+$/uD'],
                'answer' => $manual ? 'required|in:paid,unpaid' : 'exclude',
                'paymentId' => $manual && $paid ? 'required|max:255|regex:/^pi_[a-zA-Z0-9]+$/D' : 'exclude',
            ], ['proof.regex' => 'Enter the evidence on one line.', 'paymentId.regex' => 'Enter the payment ID starting with pi_.']);
            $proof = $this->proof;
        }
        try {
            $resolution->resolve($this->invoice, $paid ? ($manual ? $this->paymentId : $this->checked['id']) : null,
                $manual ? $proof : '', $result === 'accounted' ? $proof : '',
                reference: $this->reference, checked: $this->checked, actor: $this->actor);
        } catch (DisplayException | RequestException $e) {
            $this->refused($e);
            return;
        }
        Notification::make()->title($paid ? 'Payment recorded' : 'Payment hold released')->success()->send();
        $this->redirect(Staff::adminInvoiceUrl($this->invoice));
    }

    private function refused(DisplayException | RequestException $e): void
    {
        $this->checked = null;
        if ($e instanceof RequestException) ErrorRead::report($e, 'charge resolution');
        $this->addError('review', $e instanceof DisplayException ? $e->getMessage()
            : 'Stripe did not answer. The payment stays on hold. Check again later.');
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
            'amount' => Money::display((int) $attempt->amount_minor, $currency),
            'date' => gmdate('M j, Y, H:i', $attempt->sent_at ?? $attempt->created_at),
            'id' => $id, 'url' => Staff::paymentUrl($id),
            'key' => Attempt::confirmKey($attempt) ?? $attempt->key,
            'result' => $this->checked['result'] ?? null,
            'received' => Money::display((int) ($this->checked['received'] ?? 0), $currency),
        ]);
    }
}
