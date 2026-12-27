<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Move;

use Paymenter\Extensions\Gateways\AeStripe\Cards\Customers;
use Paymenter\Extensions\Gateways\AeStripe\ExtensionLocks;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Intents};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{Client, Endpoint, ErrorRead, IntentFact, IntentRead, Settings};

use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, Invoice, InvoiceTransaction, Service};
use Filament\Notifications\Notification;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\{Collection, LazyCollection, Str};
use Illuminate\Support\Facades\{DB, Log};

/**
 * Moving from core's bundled Stripe gateway: checks of every source, one transaction that hands over their saved cards and
 * removes the installed ones as core's Delete does, then follow-ups that Retry switch repeats: turning off the bundled
 * webhook, cancelling unfinished checkouts and checking Stripe for payments it missed. Undo gives the cards and rows
 * back while this gateway holds no money, attempt or card of its own. Only this class touches `ae_stripe_moves`.
 */
final class Move
{
    /** Stripe retries a live webhook delivery for up to three days, so a payment the bundled gateway missed is no older. */
    private const RECOVERY_WINDOW = 3 * 86400;
    /** The bundled gateway's webhook route, where core registers its Stripe endpoint. */
    private const BUNDLED_WEBHOOK = '/extensions/stripe/webhook';
    private const AGAIN = 'Then press Move to AE Stripe, or run ae-stripe:move again.';
    private const NOT_ENABLED = 'AE Stripe is not enabled with a checked Stripe account, so it cannot take over the saved cards. Enable it under '
        . 'Gateways and save its keys. ' . self::AGAIN;
    private const NOTHING = 'Nothing to move: Stripe Gateway is not installed and holds no saved cards.';
    private const SUBSCRIPTIONS = 'Stripe Gateway still renews %s through Stripe subscriptions, which AE Stripe does not run. On each of those '
        . 'services, press Cancel Subscription to cancel it in Stripe and choose a saved card under Billing Agreement. ' . self::AGAIN;
    /** A mismatch never tells the owner to change a working gateway's keys: the side that is wrong gets fixed, or a retired row is deleted. */
    private const ROW_STEP = ' Check which Stripe account and mode the store takes payments on. If Stripe Gateway #%1$d is right, add AE Stripe '
        . 'again with keys from that account. If AE Stripe is right and that gateway is retired, delete it under Gateways (see Retiring a '
        . 'Stripe Gateway in docs/migrating-from-bundled.md). ' . self::AGAIN;
    private const KEY_STEP = ' Check that the key saved on Stripe Gateway #%1$d still works and may read its account, or try again when Stripe '
        . 'answers. If that gateway is retired, delete it under Gateways (see Retiring a Stripe Gateway in docs/migrating-from-bundled.md). '
        . self::AGAIN;
    private const MODE = 'Nothing moved: Stripe Gateway #%1$d uses a %2$s key and AE Stripe does not.' . self::ROW_STEP;
    private const WRONG_ACCOUNT = 'Nothing moved: Stripe Gateway #%1$d takes payments on a different Stripe account from AE Stripe, and the move '
        . 'needs one account.' . self::ROW_STEP;
    private const UNCHECKED = 'Nothing moved: Stripe did not confirm which Stripe account Stripe Gateway #%1$d is on, because it refused the key, '
        . 'the key may not read the account, or Stripe did not answer.' . self::KEY_STEP;
    private const PROCESSING = 'Nothing moved: Stripe Gateway still has %s processing, for %s %s. If a bank declined one after the move, nothing '
        . 'would update its invoice and the customer could not pay it. Wait until each one finishes. If Stripe already shows one succeeded or '
        . 'failed, resend that event to Stripe Gateway\'s webhook from the Stripe Dashboard and check its invoice; if Stripe no longer offers '
        . 'the event, delete that transaction on the invoice and, if Stripe shows the payment succeeded, add it again with the same '
        . 'Transaction ID. ' . self::AGAIN;
    private const DUPLICATES = '%s share a Stripe card reference with another saved card. Paymenter does not allow this, so they came from an '
        . 'import or a manual edit. Merge them as Imported stores in docs/migrating-from-bundled.md describes. ' . self::AGAIN;
    private const ENDPOINT_FAILED = 'The cards moved, but turning off Stripe Gateway\'s webhook failed. Press Retry switch or run ae-stripe:move again.';
    private const CANCEL_FAILED = 'Stripe didn’t confirm that all unfinished checkouts were cancelled. Press Retry switch to check again.';
    private const RECOVERY_FAILED = 'The cards moved, but checking Stripe for payments Stripe Gateway missed did not finish. '
        . 'Press Retry switch or run ae-stripe:move again.';
    private const NO_ENDPOINT = 'No Stripe webhook points to Stripe Gateway at %s. If its webhook uses another address, turn it off in the Stripe Dashboard.';
    private const LISTED = 'Listed a Stripe payment on invoice %s for staff review: this store has not recorded it.';
    private const NO_UNDO = 'Nothing to undo: there is no move to AE Stripe to reverse.';
    private const UNDO_UNAVAILABLE = 'Undo is not available: %s.%s Keep AE Stripe active and keep the current database: restoring an earlier backup '
        . 'would lose later records while Stripe keeps the charges.';
    private const UNDO_WEBHOOK = 'Nothing was undone: Stripe did not confirm that Stripe Gateway\'s webhook at %s is on again. Press Undo the move '
        . 'again, or run ae-stripe:move --undo again.';
    private const UNDO_NO_ENDPOINT = 'Stripe has no webhook for Stripe Gateway at %s, so Stripe Gateway will not hear about payments. To add one, clear '
        . 'Stripe webhook secret on Stripe Gateway under Gateways and save: Paymenter creates the webhook.';

    public function __construct(private Settings $settings, private Client $client, private Endpoint $endpoint, private Intents $intents) {}

    /** The banner's buttons: staff who may edit gateways move or undo, then read the result or the refusal on the page. */
    public function press(Request $request, bool $undo)
    {
        abort_unless($request->user()?->hasPermission('admin.gateways.update'), 403);
        try {
            $result = $undo ? $this->undo() : $this->move((int) $request->user()->id);
            if (!$undo && !$result->failed) session()->flash('ae_stripe_moved', true);
            if ($result->lines) {
                Notification::make()->title($result->title)->body(implode(' ', $result->lines))
                    ->status($result->failed ? 'warning' : 'success')->persistent()->send();
            }
        } catch (DisplayException $e) {
            Notification::make()->title($undo ? 'Undo refused' : 'Move refused')->body($e->getMessage())->danger()->persistent()->send();
        }
        return back();
    }

    /** Moves the saved cards of every source; with no source left after a move whose follow-ups failed, repeats only those. */
    public function move(?int $staffId): Result
    {
        $fork = Settings::gatewayQuery()->where('enabled', true)->first() ?? throw new DisplayException(self::NOT_ENABLED);
        $sources = Plan::sources();
        if ($sources->isEmpty()) {
            $last = self::last();
            if (!$last || $last->undone_at !== null || $last->finished_at !== null) throw new DisplayException(self::NOTHING);
            try {
                $this->endpoint->verifyMoveDestination();
            } catch (DisplayException $e) {
                return new Result('The cards already moved to AE Stripe', [$e->getMessage()], true);
            }
            return $this->followUp($last->id);
        }
        $this->check($sources);
        $this->endpoint->verifyMoveDestination();
        $id = ExtensionLocks::transaction('gateway', function () use ($fork, $staffId, $sources) {
            $sources = Gateway::withTrashed()->whereIn('id', $sources->pluck('id'))->lockForUpdate()->get();
            $agreements = BillingAgreement::withTrashed()->whereIn('gateway_id', $sources->pluck('id'))->orderBy('id')->get(['id', 'gateway_id'])
                ->mapToGroups(fn ($card) => [$card->gateway_id => $card->id])->toArray();
            // Removed saved cards move too, so a card's history names one gateway.
            BillingAgreement::withTrashed()->whereIn('id', array_merge([], ...array_values($agreements)))->update(['gateway_id' => $fork->id]);
            $installed = $sources->reject->trashed();
            foreach ($installed as $row) {
                // As core's Delete: its disabled hook, then a soft delete, which keeps its payments as history.
                ExtensionHelper::call($row, 'disabled', [$row], mayFail: true);
                $row->delete();
            }
            return DB::table('ae_stripe_moves')->insertGetId(['fork_gateway_id' => $fork->id,
                'bundled_gateway_ids' => json_encode($installed->pluck('id')->values()->all()), 'agreement_ids' => json_encode((object) $agreements),
                'moved_by' => $staffId, 'moved_at' => time()]);
        });
        return $this->followUp($id);
    }

    /**
     * Refusals before any write. The move never takes a card from a gateway that can charge it and gives it to one that cannot: each
     * installed source's own key must be in this gateway's mode and on its verified account. A removed source charges nothing, and
     * no saved card is read: one saved on another account cannot be charged now either, and declines at its next renewal.
     */
    private function check(Collection $sources): void
    {
        // The bundled gateway marks each service it renews through a Stripe subscription.
        $services = Service::whereNotNull('subscription_id')
            ->whereHas('properties', fn ($query) => $query->where('key', 'has_stripe_subscription')->where('value', '1'))->count();
        if ($services) throw new DisplayException(sprintf(self::SUBSCRIPTIONS, Result::count($services, 'service')));
        $shared = BillingAgreement::withTrashed()->selectRaw('count(*) as cards')->groupBy('external_reference')->havingRaw('count(*) > 1')->get();
        if ($shared->isNotEmpty()) throw new DisplayException(sprintf(self::DUPLICATES, Result::count((int) $shared->sum('cards'), 'saved card')));
        $processing = InvoiceTransaction::with('invoice')->whereIn('gateway_id', $sources->reject->trashed()->pluck('id'))->where('status', 'processing')->get();
        $invoices = $processing->map(fn ($row) => $row->invoice->number ?: $row->invoice_id)->unique();
        if ($invoices->isNotEmpty()) throw new DisplayException(sprintf(self::PROCESSING, Result::count($processing->count(), 'payment'),
            Str::plural('invoice', $invoices->count()), $invoices->implode(', ')));
        $mode = $this->settings->stripeKeyMode((string) $this->settings->config('stripe_secret_key'));
        $ours = $this->settings->savedContinuityState()['account'] ?? throw new DisplayException(self::NOT_ENABLED);
        foreach ($sources->reject->trashed() as $row) {
            // The model decrypts the key. A row without one takes no payments.
            if (!$key = $row->settings()->where('key', 'stripe_secret_key')->first()?->value) continue;
            if (($theirs = $this->settings->stripeKeyMode($key)) !== $mode) throw new DisplayException(sprintf(self::MODE, $row->id, $theirs));
            try {
                $account = $this->endpoint->accountOf($key);
            } catch (RequestException $e) {
                Log::warning('AeStripe move refused: the account check failed', $e->error->context());
                throw new DisplayException(sprintf(self::UNCHECKED, $row->id));
            }
            if ($account !== $ours) throw new DisplayException(sprintf(self::WRONG_ACCOUNT, $row->id));
        }
    }

    /** After commit, and again on each retry. A failed check never reverses the move. */
    private function followUp(int $id): Result
    {
        $move = DB::table('ae_stripe_moves')->find($id);
        $failed = $lines = [];
        try {
            $endpoint = $this->endpoint();
            if ($endpoint?->status === 'enabled') $this->client->request('post', '/webhook_endpoints/' . $endpoint->id, ['disabled' => 'true']);
            if (!$endpoint) $lines[] = sprintf(self::NO_ENDPOINT, url(self::BUNDLED_WEBHOOK));
        } catch (\Throwable $e) {
            ErrorRead::report($e, 'move webhook follow-up');
            $failed[] = self::ENDPOINT_FAILED;
        }
        try {
            if (!$this->closeCheckouts($move)) $failed[] = self::CANCEL_FAILED;
        } catch (\Throwable $e) {
            ErrorRead::report($e, 'move checkout cancellation');
            $failed[] = self::CANCEL_FAILED;
        }
        try {
            // Each payment reaches the result as the scan finds it, even when a later read or settlement fails.
            foreach ($this->recover($move) as $line) $lines[] = $line;
        } catch (\Throwable $e) {
            ErrorRead::report($e, 'move payment recovery');
            $failed[] = self::RECOVERY_FAILED;
        }
        if (!$failed) DB::table('ae_stripe_moves')->where('id', $id)->update(['finished_at' => time()]);
        $why = self::undoRefusal($move);
        return new Result($failed ? 'The switch didn’t finish' : 'Moved to AE Stripe',
            [...$lines, ...$failed, ...array_filter([$why])], $failed !== []);
    }

    /** Removed agreements move for history but do not count as saved cards. */
    public static function cardCount(object $move): int
    {
        return BillingAgreement::whereIn('id', self::moved($move))->count();
    }

    private static function moved(object $move): array
    {
        return array_merge([], ...array_values(json_decode($move->agreement_ids, true)));
    }

    /** The Stripe endpoint at the bundled gateway's exact address, so another store on the same account is never touched. */
    private function endpoint(): ?object
    {
        return LazyCollection::make(fn () => $this->listed('/webhook_endpoints'))->firstWhere('url', url(self::BUNDLED_WEBHOOK));
    }

    /** Every object of a Stripe list, a page at a time. */
    private function listed(string $path, array $filters = []): \Generator
    {
        $after = null;
        do {
            $page = $this->client->request('get', $path, $filters + ['limit' => 100] + ($after ? ['starting_after' => $after] : []));
            if (!is_array($page->data ?? null) || !is_bool($page->has_more ?? null)) throw new \UnexpectedValueException('Incomplete Stripe list.');
            yield from $page->data;
            $next = end($page->data)->id ?? null;
            if ($page->has_more && (!$next || $next === $after)) throw new \UnexpectedValueException('Missing Stripe page cursor.');
            $after = $next;
        } while ($page->has_more);
    }

    /** A checkout can outlive the three-day webhook window. Never include one started after the switch. */
    private function closeCheckouts(object $move): bool
    {
        $complete = true;
        foreach ($this->listed('/payment_intents', ['created' => ['lte' => $move->moved_at]]) as $listed) {
            if (isset($listed->metadata->ae_stripe_gateway) || !isset($listed->metadata->invoice_id, $listed->customer)) continue;
            $status = IntentRead::classify($listed);
            if ($status->paidOrPending() || $status === IntentRead::Canceled) continue;
            $id = $listed->metadata->invoice_id;
            if (!is_string($id) || !preg_match('/\A[1-9][0-9]*\z/', $id)) continue;
            $invoice = Invoice::find($id);
            if (!$invoice?->user || !Customers::owns($invoice->user, $listed)) continue;
            $fact = IntentFact::of($listed);
            if ($fact->read === IntentRead::Unknown) {
                $complete = false;
                continue;
            }
            if ($fact->received !== 0) continue;
            try {
                if (!$this->closeCheckout($invoice, $fact)) $complete = false;
            } catch (RequestException $e) {
                ErrorRead::report($e, 'move checkout check', ['invoice_id' => $invoice->id]);
                $complete = false;
            }
        }
        return $complete;
    }

    /** Recheck the exact owner and status before the POST. Only the independent read afterwards settles a lost reply. */
    private function closeCheckout(Invoice $invoice, IntentFact $listed): bool
    {
        $path = '/payment_intents/' . $listed->id;
        $current = IntentFact::of($this->client->request('get', $path), $listed->id);
        if ($current->read === IntentRead::Unknown) return false;
        // A changed payment is no longer ours to cancel.
        if (!in_array($current->read, [IntentRead::NeedsPaymentMethod, IntentRead::NeedsConfirmation, IntentRead::NeedsAction], true)
            || $current->received !== 0 || isset($current->intent->metadata->ae_stripe_gateway)
            || ($current->intent->metadata->invoice_id ?? null) !== (string) $invoice->id
            || $current->customer !== $listed->customer) return true;
        try {
            $this->client->request('post', $path . '/cancel', ['cancellation_reason' => 'abandoned'], 'ae_move_cancel_' . $listed->id);
        } catch (RequestException $e) {
            ErrorRead::report($e, 'move checkout cancellation', ['invoice_id' => $invoice->id]);
        }
        $after = IntentFact::of($this->client->request('get', $path), $listed->id);
        return $after->read === IntentRead::Canceled && $after->received === 0;
    }

    /**
     * Payments Stripe Gateway may have missed: succeeded ones started in the 3 days before the move, not started by this gateway,
     * naming an invoice here and not recorded under their id. Settlement lists each for staff, once, and records none.
     */
    private function recover(object $move): \Generator
    {
        $window = ['gte' => $move->moved_at - self::RECOVERY_WINDOW, 'lte' => $move->moved_at];
        foreach ($this->listed('/payment_intents', ['created' => $window]) as $intent) {
            $invoice = isset($intent->metadata->ae_stripe_gateway) || $intent->status !== 'succeeded' ? null : Invoice::find($intent->metadata->invoice_id ?? null);
            if (!$invoice || InvoiceTransaction::where('transaction_id', $intent->id)->where('status', 'succeeded')->exists()) continue;
            $this->intents->recordIntentPayment($intent, 'succeeded', prepareMethod: false);
            yield sprintf(self::LISTED, $invoice->number ?: $invoice->id);
        }
    }

    /**
     * Gives each saved card back to the source it came from and brings back the rows the move removed; payments stay as they are.
     * The webhook comes back on first, outside the transaction: until Stripe confirms it, nothing is undone and Undo can run again.
     */
    public function undo(): Result
    {
        $move = self::last() ?? throw new DisplayException(self::NO_UNDO);
        if ($why = self::undoRefusal($move)) throw new DisplayException($why);
        // A move that only took cards from a removed Stripe Gateway leaves it removed, and its webhook has nothing to deliver to.
        $installed = json_decode($move->bundled_gateway_ids) !== [];
        $lines = [$installed ? 'Stripe Gateway is back with its saved cards, and AE Stripe is off again.' : 'The saved cards are back on the removed Stripe Gateway.'];
        if ($installed) {
            try {
                $endpoint = $this->endpoint();
                if ($endpoint?->status === 'disabled') $endpoint = $this->client->request('post', '/webhook_endpoints/' . $endpoint->id, ['disabled' => 'false']);
            } catch (\Throwable $e) {
                ErrorRead::report($e, 'move undo webhook');
                $endpoint = (object) ['status' => 'unconfirmed'];
            }
            if ($endpoint && $endpoint->status !== 'enabled') throw new DisplayException(sprintf(self::UNDO_WEBHOOK, url(self::BUNDLED_WEBHOOK)));
            $lines[] = $endpoint ? 'Stripe Gateway\'s webhook is on.' : sprintf(self::UNDO_NO_ENDPOINT, url(self::BUNDLED_WEBHOOK));
        }
        ExtensionLocks::transaction('gateway', function () use ($move) {
            if ($why = self::undoRefusal(DB::table('ae_stripe_moves')->find($move->id))) throw new DisplayException($why);
            Gateway::withTrashed()->whereIn('id', json_decode($move->bundled_gateway_ids))->get()->each->restore();
            foreach (json_decode($move->agreement_ids, true) as $gateway => $ids) {
                BillingAgreement::withTrashed()->whereIn('id', $ids)->where('gateway_id', $move->fork_gateway_id)->update(['gateway_id' => $gateway]);
            }
            DB::table('ae_stripe_moves')->where('id', $move->id)->update(['undone_at' => time()]);
        });
        return new Result('Move undone', $lines, $installed && !$endpoint);
    }

    /**
     * Why Undo cannot run now, or null when it can: the banner asks before showing Undo, and undo() before its webhook step and in
     * its transaction. Before the move this gateway held nothing, so any payment, attempt or card the move did not bring is its own.
     */
    public static function undoRefusal(object $move): ?string
    {
        if ($move->undone_at !== null) return self::NO_UNDO;
        $reason = match (true) {
            Ledger::receiptHeaders()->exists() => ['AE Stripe has recorded a payment', ''],
            BillingAgreement::withTrashed()->where('gateway_id', $move->fork_gateway_id)->whereNotIn('id', self::moved($move))->exists() => ['AE Stripe has saved a card', ''],
            Attempt::any() || InvoiceTransaction::where('gateway_id', $move->fork_gateway_id)->where('status', 'processing')->exists()
                => ['AE Stripe has a payment or renewal in progress', ' Try again once it ends.'],
            default => null,
        };
        return $reason ? sprintf(self::UNDO_UNAVAILABLE, ...$reason) : null;
    }

    public static function last(): ?object
    {
        return DB::table('ae_stripe_moves')->orderByDesc('id')->first();
    }
}
