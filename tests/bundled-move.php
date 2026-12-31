<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Native suite: runs on tests/native-app.php (real Paymenter models, listeners and SQLite).
// Moving from core's bundled Stripe gateway, end to end: before the move, the banner and the refusals; a move of two sources
// with no payments that undo reverses; then the move again, whose scan fails part way and is retried: it records no payment
// Stripe Gateway missed and lists each for staff once, however often it is seen. Then a renewal settles through AE Stripe, a
// card from an old account declines at renewal, and Undo is no longer available.
use App\Exceptions\DisplayException;
use App\Models\{BillingAgreement, Gateway};
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Artisan, DB, Schema};
use Paymenter\Extensions\Gateways\AeStripe\Move\Move;
use Paymenter\Extensions\Gateways\AeStripe\{MoveCommand, StripeRequest, Webhook};

nativeSharedCache();
// A real install discovers core's listener that marks a funded invoice paid.
foreach ([App\Events\InvoiceTransaction\Created::class, App\Events\InvoiceTransaction\Updated::class] as $event) {
    app('events')->listen($event, App\Listeners\InvoiceSettlementListener::class);
}
app('router')->getRoutes()->refreshNameLookups();
$credentials = ['stripe_secret_key' => 'rk_live_fixture', 'stripe_publishable_key' => 'pk_live_fixture', 'stripe_webhook_secret' => 'whsec_test'];
$nativeGateway->settings()->create(['key' => 'ae_stripe_webhook_continuity', 'value' => json_encode(['account' => 'acct_fixture', 'mode' => 'live',
    'endpoint' => 'we_ae', 'delivery' => 'endpoint', 'credentials' => $credentials, 'previous' => []]), 'encrypted' => true]);
// Stripe Gateway with a saved card a service renews from, a removed card, a paid payment and one still processing.
$bundled = Gateway::create(['name' => 'Stripe', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => true]);
$bundled->settings()->create(['key' => 'stripe_secret_key', 'value' => 'rk_test_source', 'encrypted' => true]);
$card = nativeAgreement(1, 'pm_card', ['gateway_id' => $bundled->id]);
nativeAgreement(2, 'pm_removed', ['gateway_id' => $bundled->id, 'deleted_at' => '2026-11-01 12:00:00']);
$service = nativeService();
$service->update(['billing_agreement_id' => $card->id, 'expires_at' => now()->addDays(30)]);
// Its keys were edited in place from an old account: this card, saved there, cannot be charged on the account it uses now.
$staleService = nativeService();
$staleService->update(['billing_agreement_id' => nativeAgreement(5, 'pm_stale', ['gateway_id' => $bundled->id])->id, 'expires_at' => now()->addDays(30)]);
// A second source: a Stripe Gateway removed with Delete that still holds a saved card. A removed row is never checked.
$retired = Gateway::create(['name' => 'Stripe', 'extension' => 'Stripe', 'type' => 'gateway', 'enabled' => true]);
$retired->settings()->create(['key' => 'stripe_secret_key', 'value' => 'sk_test_retired', 'encrypted' => true]);
nativeAgreement(4, 'pm_old', ['gateway_id' => $retired->id]);
$retired->delete();
App\Helpers\ExtensionHelper::addPayment(nativeInvoice(31)->id, 'Stripe', 20, null, 'pi_past');
App\Helpers\ExtensionHelper::addProcessingPayment(nativeInvoice(32)->id, 'Stripe', 20, null, 'pi_inflight');
nativeInvoice(33);
nativeInvoice(35, 20, 'USD', 'INV-35');
$intent = fn (string $id, int $invoice, string $status, array $metadata = [], int $refunded = 0) => (object) ['id' => $id, 'status' => $status,
    'created' => time(), 'amount' => 2000, 'amount_received' => $status === 'succeeded' ? 2000 : 0, 'currency' => 'usd', 'customer' => 'cus_owner', 'payment_method' => 'pm_card',
    'metadata' => (object) (['invoice_id' => (string) $invoice] + $metadata), 'latest_charge' => (object) ['id' => 'ch_' . $id, 'amount_refunded' => $refunded,
        'payment_method_details' => (object) ['type' => 'card', 'card' => (object) ['brand' => 'visa', 'last4' => '4242']]]];
$endpoints = [['id' => 'we_ae', 'url' => 'https://paymenter.example.com/extensions/ae-stripe/webhook', 'status' => 'disabled',
        'livemode' => true, 'api_version' => StripeRequest::API_VERSION, 'enabled_events' => array_keys(Webhook::EVENTS)],
    ['id' => 'we_other', 'url' => 'https://other.example.com/extensions/stripe/webhook', 'status' => 'enabled'],
    ['id' => 'we_bundled', 'url' => 'https://paymenter.example.com/extensions/stripe/webhook', 'status' => 'enabled']];
// Each key's Stripe account, and whether the second page of recent payments fails. No saved card is ever read.
$accounts = $recent = [];
$pageTwoFails = false;
$stripe = function ($verb, $path, $data, $request) use (&$endpoints, &$recent, &$accounts, &$pageTwoFails) {
    if ($verb === 'get' && $path === '/account') return ['id' => $accounts[substr($request->header('Authorization')[0], strlen('Bearer '))] ?? 'acct_fixture'];
    if ($verb === 'get' && $path === '/webhook_endpoints') return ['data' => $endpoints, 'has_more' => false];
    if ($verb === 'post' && $path === '/webhook_endpoints/we_bundled') {
        $endpoints[2]['status'] = $data['disabled'] === 'true' ? 'disabled' : 'enabled';
        return $endpoints[2];
    }
    if ($verb === 'get' && $path === '/payment_intents') {
        if (isset($data['starting_after'])) throw new StripeFixtureError(400, ['error' => ['type' => 'invalid_request_error']]);
        return ['data' => $recent, 'has_more' => $pageTwoFails];
    }
    throw new RuntimeException('Unexpected Stripe request: ' . $verb . ' ' . $path);
};
$GLOBALS['stripeHandler'] = $stripe;
$listed = fn () => array_map(fn ($gateways) => array_map(fn ($gateway) => $gateway->extension, $gateways),
    [App\Helpers\ExtensionHelper::getCheckoutGateways(20, 'USD', 'invoice'), App\Helpers\ExtensionHelper::getBillingAgreementGateways()]);
$banner = fn () => (string) FilamentView::renderHook(PanelsRenderHook::CONTENT_START);
$page = function (string $name) {
    $route = app('router')->getRoutes()->getByName('filament.admin.' . $name . '.index');
    if (!$route) throw new RuntimeException('Missing admin page ' . $name);
    request()->setRouteResolver(fn () => $route);
};
$page('invoice.resources.invoices');
$moveUrl = route('extensions.gateways.ae-stripe.move');
$undoUrl = route('extensions.gateways.ae-stripe.move-undo');
$owners = fn () => BillingAgreement::withTrashed()->orderBy('id')->pluck('gateway_id')->all();
$reviews = fn (int $invoice, string $id) => App\Models\Audit::where('event', 'ae_stripe_payment_review')->where('auditable_id', $invoice)
    ->where('new_values->payment_intent_id', $id)->count();
// What a refused move says, or 'moved'.
$refusal = function () use ($gateway, $staff) {
    try { $gateway->moveFromBundled($staff->id); } catch (DisplayException $e) { return $e->getMessage(); }
    return 'moved';
};
$command = function (array $input) {
    $command = new MoveCommand;
    $command->setLaravel(app());
    $output = new Symfony\Component\Console\Output\BufferedOutput;
    $code = $command->run(new Symfony\Component\Console\Input\ArrayInput($input), $output);
    return [$code, array_values(array_filter(explode("\n", $output->fetch()), 'strlen'))];
};

// Before the move Stripe Gateway takes payments and AE Stripe ignores what it does not own.
same('Before the move only Stripe Gateway is offered', [['Stripe'], ['Stripe']], $listed());
check($gateway->webhook(eventRequest($intent('pi_unmarked', 33, 'succeeded')))->getData(true) === ['ignored' => true],
    'Before the move AE Stripe ignores an unmarked payment');
Filament::setCurrentPanel(Filament::getPanel('admin'));
auth()->login($owner);
same('Customers see no banner', '', trim($banner()));
auth()->login($staff);
$bundled->update(['enabled' => false]);
$html = $banner();
check(str_contains($html, 'action="' . $moveUrl . '"'),
    'Staff see the Move action on Invoices, even while Stripe Gateway is disabled');
$bundled->update(['enabled' => true]);
$bundled->delete();
check(str_contains($banner(), 'action="' . $moveUrl . '"'),
    'Move is still offered when only removed Stripe Gateways hold saved cards');
$bundled->restore();

// Each refusal says what to fix, and changes nothing.
$nativeGateway->update(['enabled' => false]);
same('A disabled AE Stripe shows no banner', '', trim($banner()));
check(str_contains($refusal(), 'AE Stripe is not enabled'), 'Move refuses while AE Stripe is off');
$nativeGateway->update(['enabled' => true]);
$legacy = tap(nativeService())->update(['subscription_id' => 'sub_legacy']);
$legacy->properties()->create(['key' => 'has_stripe_subscription', 'value' => '1']);
check(str_contains($refusal(), 'renews 1 service through Stripe subscriptions'), 'Move refuses while a service renews through a Stripe subscription');
$legacy->update(['subscription_id' => null]);
check(str_contains($refusal(), 'still has 1 payment processing, for invoice 32'), 'Move refuses while a Stripe Gateway payment is still processing, and names its invoice');
App\Helpers\ExtensionHelper::addPayment(32, 'Stripe', 20, null, 'pi_inflight'); // The bank payment finishes on Stripe Gateway.
$reason = $refusal();
check(str_contains($reason, '#' . $bundled->id) && str_contains($reason, 'test key'), 'Move refuses a source in the other mode, and names it');
$bundled->settings()->where('key', 'stripe_secret_key')->first()->update(['value' => 'rk_live_source']);
// Paymenter's own schema keeps card references unique; an imported store may not.
Schema::table('billing_agreements', fn ($table) => $table->dropUnique(['external_reference']));
$copy = nativeAgreement(3, 'pm_card', ['gateway_id' => $bundled->id]);
check(str_contains($refusal(), '2 saved cards share a Stripe card reference'), 'Move refuses a card reference saved twice, and counts the cards');
$copy->forceDelete();
// An installed Stripe Gateway proves its account with its own key.
$accounts['rk_live_source'] = 'acct_other';
check(str_contains($refusal(), 'Stripe Gateway #' . $bundled->id . ' takes payments on a different Stripe account'), 'Move refuses an installed row on another account');
unset($accounts['rk_live_source']);

// Saving credentials keeps an intentional pause. Move must leave both gateways alone until staff enable delivery.
same('The command refuses a disabled AE Stripe webhook', 1, $command(['--yes' => true])[0]);
check(!$bundled->fresh()->trashed() && $owners() === [$bundled->id, $bundled->id, $retired->id, $bundled->id] && Move::last() === null
    && !array_filter($GLOBALS['stripeCalls'], fn ($call) => $call[0] === 'post'), 'Refused moves leave every card, gateway and webhook in place');
$endpoints[0]['status'] = 'enabled';

// One three-day scan for missed payments and unfinished checkouts. A list entry alone never authorizes cancellation.
App\Helpers\ExtensionHelper::addPayment(nativeInvoice(36, 30)->id, 'Stripe', 10, null, 'pi_deposit');
$recent = [
    $intent('pi_started', 36, 'requires_payment_method'), $intent('pi_confirm', 33, 'requires_confirmation'),
    $intent('pi_card', 33, 'requires_action', ['billing_agreement_id' => '1']),
    $intent('pi_ours', 33, 'requires_confirmation', ['ae_stripe_gateway' => '1']),
    $intent('pi_guest', 33, 'requires_action'), $intent('pi_foreign', 33, 'requires_action'),
    $intent('pi_amount', 33, 'requires_action'), $intent('pi_currency', 33, 'requires_action'),
    $intent('pi_older', 33, 'requires_action'), $intent('pi_partial', 33, 'requires_payment_method'),
    $intent('pi_changed', 33, 'requires_confirmation'), $intent('pi_charging', 33, 'requires_action'),
    $intent('pi_changed_card', 33, 'requires_action'), $intent('pi_reassigned', 33, 'requires_action'),
    $intent('pi_switched', 33, 'requires_action'), $intent('pi_capture', 33, 'requires_capture'),
    $intent('pi_refused', 33, 'requires_action'), $intent('pi_action', 33, 'requires_action'),
];
$open = array_column($recent, null, 'id');
$open['pi_guest']->customer = null;
$open['pi_foreign']->customer = 'cus_another';
$open['pi_amount']->amount++;
$open['pi_currency']->currency = 'eur';
$open['pi_older']->created = App\Models\Invoice::find(33)->created_at->timestamp - 1;
$open['pi_partial']->amount_received = 100;
$events = [];
$GLOBALS['stripeHandler'] = function ($verb, $path, $data, $request) use ($stripe, $open, &$events) {
    if (!preg_match('#^/payment_intents/(pi_\w+)(/cancel)?$#', $path, $match)) return $stripe($verb, $path, $data, $request);
    $id = $match[1];
    $row = $open[$id];
    $events[$id][] = $verb;
    if ($verb === 'post') {
        check(isset($match[2]) && $data === ['cancellation_reason' => 'abandoned'] && DB::transactionLevel() === 0,
            'Move sends only cancellation outside the transfer transaction');
        if ($id === 'pi_refused') throw new StripeFixtureError(500);
        $row->status = 'canceled';
        if ($id === 'pi_confirm') throw new Illuminate\Http\Client\ConnectionException('Lost cancellation reply');
    } elseif ($id === 'pi_action' && $row->status === 'canceled') {
        throw new StripeFixtureError(503);
    } elseif ($id === 'pi_changed') $row->amount++;
    elseif ($id === 'pi_charging') $row->status = 'processing';
    elseif ($id === 'pi_changed_card') $row->metadata->billing_agreement_id = '1';
    elseif ($id === 'pi_reassigned') $row->customer = 'cus_another';
    elseif ($id === 'pi_switched') $row->metadata->ae_stripe_gateway = '1';
    return $row;
};
$before = payments();
$calls = count($GLOBALS['stripeCalls']);
$result = $gateway->moveFromBundled($staff->id);
$lists = array_values(array_filter(array_slice($GLOBALS['stripeCalls'], $calls), fn ($call) => $call[1] === '/payment_intents'));
same('Checkouts use only the existing three-day payment scan', [1, Move::last()->moved_at - 259200, Move::last()->moved_at],
    [count($lists), $lists[0][2]['created']['gte'] ?? null, $lists[0][2]['created']['lte'] ?? null]);
same('Only certain matches still open at the individual read get a cancellation, each followed by a read even on error',
    array_fill_keys(['pi_started', 'pi_confirm', 'pi_refused', 'pi_action'], ['get', 'post', 'get']),
    array_filter($events, fn ($steps) => in_array('post', $steps, true)));
check($result->failed && Move::last()->finished_at === null, 'A missing readback leaves the switch unfinished');
$sent = $events;
$result = $gateway->moveFromBundled($staff->id);
check(!$result->failed && Move::last()->finished_at !== null && $events === $sent,
    'Retry leaves cancelled and reviewed payments alone, including a confirmed failure');
foreach ($open as $id => $row) {
    $review = in_array($id, ['pi_guest', 'pi_foreign', 'pi_amount', 'pi_currency', 'pi_older', 'pi_partial', 'pi_changed', 'pi_reassigned', 'pi_refused'], true);
    same('Only uncertain matches and confirmed open checkouts get a single invoice review: ' . $id,
        (int) $review, $reviews((int) $row->metadata->invoice_id, $id));
}
// The customer can still finish a checkout Stripe refused to cancel. Even repeated delivery needs just one new alert.
$notified = count(notices());
$paid = $intent('pi_refused', 33, 'succeeded');
$gateway->webhook(eventRequest($paid));
$gateway->webhook(eventRequest($paid));
$amounts = App\Models\Audit::where('event', 'ae_stripe_payment_review')->where('auditable_id', 33)
    ->where('new_values->payment_intent_id', $paid->id)->orderBy('id')->get()->pluck('new_values.amount_minor')->all();
same('A later success alerts staff once more and leaves the unmarked payment for them to record', [[0, 2000], [$staff->id], false],
    [$amounts, array_column(array_slice(notices(), $notified), 'user_id'), isset(payments()['33:pi_refused'])]);
$gateway->undoMoveFromBundled();
check($open['pi_action']->status === 'canceled' && payments() === $before, 'Undo reopens no checkout and changes no payment');
$GLOBALS['stripeHandler'] = $stripe;
$recent = [];

// A move with no payments since: the command moves the cards of both sources, the removed one's without reading any card,
// and turns off only Stripe Gateway's webhook.
$calls = count($GLOBALS['stripeCalls']);
$nativeGateway->settings()->updateOrCreate(['key' => 'ae_stripe_dispute_scan'], ['encrypted' => true, 'value' => json_encode(['done' => 'live:acct_fixture'])]);
[$code, $lines] = $command(['--yes' => true]);
same('The command moves the live cards of both sources without reading them', [0, []],
    [$code, array_filter(array_slice($GLOBALS['stripeCalls'], $calls), fn ($call) => str_starts_with($call[1], '/payment_methods/'))]);
$posts = array_values(array_filter(array_slice($GLOBALS['stripeCalls'], $calls), fn ($call) => $call[0] === 'post'));
same('Only the endpoint at Stripe Gateway\'s exact address is turned off', [['/webhook_endpoints/we_bundled', ['disabled' => 'true']]],
    array_map(fn ($call) => [$call[1], $call[2]], $posts));
check(Gateway::withTrashed()->find($bundled->id)->trashed() && $owners() === array_fill(0, 4, $nativeGateway->id), 'Every card of both sources, the removed one too, is AE Stripe\'s');
same('After the move only AE Stripe is offered', [['AeStripe'], ['AeStripe']], $listed());
// The previous move finished its check. The new one must find cases opened in between.
$GLOBALS['stripeHandler'] = $disputes = fn ($verb, $path) => match ($path) {
    '/disputes' => ['has_more' => false, 'data' => [['id' => 'du_move', 'status' => 'needs_response']]],
    '/disputes/du_move' => ['id' => 'du_move', 'payment_intent' => 'pi_unread'],
    '/payment_intents/pi_unread' => throw new StripeFixtureError(404, ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing']]),
};
$calls = count($GLOBALS['stripeCalls']);
invoke($gateway, 'checkOpenDisputes'); invoke($gateway, 'checkOpenDisputes');
same('A new Move restarts the check and a missing payment keeps its dispute waiting',
    ['/disputes', '/disputes/du_move', '/payment_intents/pi_unread', '/disputes/du_move', '/payment_intents/pi_unread'],
    array_column(array_slice($GLOBALS['stripeCalls'], $calls), 1));
$GLOBALS['stripeHandler'] = $stripe;
same('A completed move leaves Invoices clear', '', trim($banner()));
same('The move count includes both sources and excludes removed cards', 3, Move::cardCount(Move::last()));
$page('resources.gateways');
check(str_contains($html = $banner(), $undoUrl) && !str_contains($html, 'action="' . $moveUrl . '"'),
    'Only Undo remains on Gateways while the switch can still be reversed');
// The banner's Undo, as the router hands it the signed-in user.
$undo = fn () => $gateway->pressUndoMove(tap(Request::create('/extensions/ae-stripe/move/undo', 'POST'), fn ($request) => $request->setUserResolver(fn () => auth()->user())));
auth()->login($owner);
rejects($undo, 'HTTP 403');
auth()->login($staff);
// A check that was already asking Stripe finishes only after Undo and the next Move.
$GLOBALS['stripeHandler'] = function ($verb, $path) use ($disputes, &$late) {
    if (!$late && $path === '/disputes/du_move') $late = Fiber::suspend();
    return $disputes($verb, $path);
};
$late = false;
$check = new Fiber(fn () => invoke($gateway, 'checkOpenDisputes'));
$check->start();
$GLOBALS['stripeHandler'] = $stripe;
$undo();
$notice = function () {
    $mailbox = app(\Filament\Notifications\NotificationMailbox::class);
    $mailbox->flush();
    return collect($mailbox->pull())->last();
};
same('Staff read that the undo is done', 'success', $notice()['status']);
check(!$bundled->fresh()->trashed() && Gateway::withTrashed()->find($retired->id)->trashed() && $owners() === [$bundled->id, $bundled->id, $retired->id, $bundled->id]
    && $endpoints[2]['status'] === 'enabled' && Move::last()->undone_at !== null, 'Undo puts each source back as it was, with its cards, and the webhook on');
same('After undo only Stripe Gateway is offered again', [['Stripe'], ['Stripe']], $listed());

// Stripe Gateway missed payments. The scan fails on its second page and a retry finishes. Nothing ties
// a payment Stripe Gateway took to an invoice here, so even one matching its open invoice is listed for staff and not recorded,
// once however often it is seen. A processing, recorded or marked payment, or one naming no invoice here, is not listed.
$recent = [$intent('pi_missed', 33, 'succeeded'), $intent('pi_inflight', 32, 'processing'), $intent('pi_past', 31, 'succeeded'),
    $intent('pi_ae', 33, 'succeeded', ['ae_stripe_gateway' => '1']), $intent('pi_elsewhere', 999, 'succeeded'), $intent('pi_refunded', 35, 'succeeded', [], 2000)];
$pageTwoFails = true;
$result = $gateway->moveFromBundled($staff->id);
$GLOBALS['stripeHandler'] = $disputes;
$check->resume(true);
$calls = count($GLOBALS['stripeCalls']);
invoke($gateway, 'checkOpenDisputes');
same('A fresh Move after Undo retries the waiting case and lists disputes again, whatever an earlier check saves',
    ['/disputes', '/disputes/du_move', '/payment_intents/pi_unread'],
    array_column(array_slice($GLOBALS['stripeCalls'], $calls), 1));
$GLOBALS['stripeHandler'] = $stripe;
check($result->failed && str_contains(implode(' ', $result->lines), 'invoice INV-35') && $reviews(33, 'pi_missed') === 1
    && str_contains($html = $banner(), 'action="' . $moveUrl . '"') && str_contains($html, $undoUrl), 'A failed scan keeps what it listed, with retry and Undo');
$page('invoice.resources.invoices');
check(str_contains($html = $banner(), $moveUrl) && !str_contains($html, $undoUrl), 'Invoices offers a retry but never Undo');
$pageTwoFails = false;
// Staff restore bundled delivery and pause AE Stripe before retrying the unfinished move.
$pending = Move::last();
$endpoints[2]['status'] = 'enabled';
$endpoints[0]['status'] = 'disabled';
$calls = count($GLOBALS['stripeCalls']);
same('A retry refuses a paused destination', 1, $command(['--yes' => true])[0]);
check(Move::last()->id === $pending->id && Move::last()->finished_at === null && $owners() === array_fill(0, 4, $nativeGateway->id)
    && !array_filter(array_slice($GLOBALS['stripeCalls'], $calls), fn ($call) => $call[0] === 'post'),
    'The transfer stands and the follow-up leaves bundled delivery on and the move unfinished');
$endpoints[0]['status'] = 'enabled';
$endpoints[0]['enabled_events'] = ['*'];
$calls = count($GLOBALS['stripeCalls']);
$gateway->pressMove(tap(Request::create($moveUrl, 'POST'), fn ($request) => $request->setUserResolver(fn () => auth()->user())));
check(str_contains($notice()['body'], 'INV-35') && Move::last()->finished_at !== null && $endpoints[2]['status'] === 'disabled'
    && [$reviews(33, 'pi_missed'), $reviews(35, 'pi_refunded')] === [1, 1] && !isset(payments()['33:pi_missed']) && !isset(payments()['35:pi_refunded'])
    && App\Models\Invoice::find(33)->status === 'pending', 'A retry finishes; a matching payment is listed once for staff, not recorded, and a second scan adds no review');
check(trim($html = $banner()) !== '' && !str_contains($html, $undoUrl) && trim($banner()) === '',
    'The successful retry shows its result once on Invoices, without Undo');
$page('resources.gateways');
$read = array_values(array_filter(array_slice($GLOBALS['stripeCalls'], $calls), fn ($call) => $call[1] === '/payment_intents'))[0][2];
same('The scan reads payments started in the 3 days before the move, nothing expanded', [Move::last()->moved_at - 259200, Move::last()->moved_at, null],
    [$read['created']['gte'], $read['created']['lte'], $read['expand'] ?? null]);
same('Payments Stripe Gateway recorded stay its own', [$bundled->id, $bundled->id],
    [DB::table('invoice_transactions')->where('transaction_id', 'pi_inflight')->value('gateway_id'), DB::table('invoice_transactions')->where('transaction_id', 'pi_past')->value('gateway_id')]);
check(str_contains($refusal(), 'Nothing to move'), 'With no source left, a finished move has nothing to repeat');

// A late webhook for the listed payment changes nothing. The next renewal settles through AE Stripe, from the same card and
// customer. The card from the old account is unknown to this one: its renewal declines through the usual path, which asks the
// customer for another.
$renewal = null;
$GLOBALS['stripeHandler'] = function ($verb, $path, $data) use ($intent, &$renewal) {
    if ($verb === 'post' && $path === '/payment_intents' && $data['payment_method'] === 'pm_stale') {
        throw new StripeFixtureError(400, ['error' => ['code' => 'resource_missing', 'type' => 'invalid_request_error', 'param' => 'payment_method']]);
    }
    if ($verb === 'post' && $path === '/payment_intents') return $renewal = (object) (['status' => 'requires_confirmation', 'amount_received' => 0,
        'confirmation_method' => 'manual', 'payment_method_types' => ['card'], 'latest_charge' => null, 'currency' => 'usd', 'id' => 'pi_renewal',
        'metadata' => (object) $data['metadata']] + $data);
    if ($verb === 'get' && $path === '/payment_intents/pi_renewal') return $renewal;
    if ($verb === 'get' && $path === '/payment_methods/pm_card') return nativeCard('pm_card');
    if ($verb === 'get' && $path === '/charges/ch_renewal') return StripeHttp::charge($renewal);
    if ($verb === 'post' && $path === '/payment_intents/pi_renewal/confirm') {
        return $renewal = (object) (['status' => 'succeeded', 'amount_received' => 2000, 'latest_charge' => 'ch_renewal'] + (array) $intent('pi_renewal', (int) $renewal->metadata->invoice_id, 'succeeded', (array) $renewal->metadata) + (array) $renewal);
    }
    throw new RuntimeException('Unexpected Stripe request: ' . $verb . ' ' . $path);
};
$gateway->webhook(eventRequest($intent('pi_missed', 33, 'succeeded')));
same('A webhook for the listed payment records nothing and adds no second review', [1, false, 'pending'],
    [$reviews(33, 'pi_missed'), isset(payments()['33:pi_missed']), App\Models\Invoice::find(33)->status]);
$service->update(['expires_at' => now()->addDays(2)]);
$staleService->update(['expires_at' => now()->addDays(2)]);
$calls = count($GLOBALS['stripeCalls']);
Artisan::call('app:cron-job');
$create = array_values(array_filter(array_slice($GLOBALS['stripeCalls'], $calls), fn ($call) => $call[1] === '/payment_intents'
    && ($call[2]['payment_method'] ?? null) === 'pm_card'))[0][2] ?? [];
check(($create['customer'] ?? null) === 'cus_owner' && ($create['payment_method'] ?? null) === 'pm_card'
    && (payments()[$service->invoices()->latest('invoices.id')->value('invoices.id') . ':pi_renewal']['gateway'] ?? null) === 'AeStripe',
    'Core renewal charges the moved card through AE Stripe: ' . json_encode(array_slice($GLOBALS['stripeCalls'], $calls)));
$stale = $staleService->invoices()->latest('invoices.id')->first();
check($stale && $stale->status === 'pending' && in_array(route('invoices.show', $stale), array_column(array_filter(notices(),
    fn ($notice) => $notice['title'] === 'Payment not completed'), 'url'), true) || !print(json_encode(notices())),
    'The old account\'s card declines at renewal through AE Stripe, and its customer is asked to choose another card');

// Once AE Stripe has recorded a payment, Undo is not available and says why.
[$code, $lines] = $command(['--undo' => true]);
same('Undo is refused once AE Stripe recorded a payment, and says why', [1, true], [$code, str_contains(implode(' ', $lines), 'AE Stripe has recorded a payment')]);
check(Gateway::withTrashed()->find($bundled->id)->trashed() && trim($banner()) === '', 'Stripe Gateway stays removed, and the banner is gone');
