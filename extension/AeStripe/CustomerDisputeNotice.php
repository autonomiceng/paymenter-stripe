<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Filament\Actions\Action;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Livewire\Livewire;
use Paymenter\Extensions\Gateways\AeStripe\Panel\{Row, Value};
use Paymenter\Extensions\Gateways\AeStripe\Panel\Presentation\{Reader, State};
use Paymenter\Extensions\Gateways\AeStripe\Panel\Support\Sheet;
use Paymenter\Extensions\Gateways\AeStripe\Notices\Staff;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Reversals;

/** A lost dispute on any of the customer's invoices, under the native customer page head until staff resolve its invoice
 * review. The same page notice as the Domains account hold, through a public, page-scoped render hook. Staff only. */
final class CustomerDisputeNotice
{
    public static function boot(): void
    {
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE, function (): string {
            $page = Livewire::current(); $staff = auth()->user();
            if (!$page instanceof \App\Admin\Resources\UserResource\Pages\EditUser || !$staff || !Staff::canOpen($staff, 'invoice')) return '';
            $rows = [];
            foreach (Reversals::customerLostDisputes((int) $page->getRecord()->getKey()) as $i => $lost) {
                $value = Value::state(State::NeedsReview, Reader::Staff, $lost['amount'] . ' on invoice ' . $lost['invoice']
                    . ' was lost to a bank dispute. Check it in Stripe, then mark it resolved under Refunds and disputes on the invoice.');
                $open = Sheet::button(Action::make('open_lost_dispute_' . $i)->label('Open invoice')->url($lost['url']));
                $rows[] = $i === 0 ? Row::notice('lost-dispute', $value, $open) : Row::make('Lost dispute', $value)->key('row-lost-dispute-' . $i)->actions($open);
            }
            // The page form of a notice (P-NTC-5): one edge in the state's tone around the first lost dispute and any others.
            return $rows === [] ? '' : Schema::make($page)->components([Group::make($rows)
                ->extraAttributes(['class' => 'domains-page-notice', 'data-piece' => 'page-notice', 'role' => 'status'])])->toHtml();
        }, scopes: \App\Admin\Resources\UserResource::class);
    }
}
