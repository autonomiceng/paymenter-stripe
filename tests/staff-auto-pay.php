<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// Staff set the Auto Pay card: only a card of that customer, never turning Auto Pay on, keeping the customer's consent.
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, Notification, Service};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Session};
use Paymenter\Extensions\Gateways\AeStripe\{AeStripe, ExtensionLocks};
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\Enrollment;

(function () use ($user, $gateway) {
$oldChoices = DB::$tables['ae_stripe_auto_pay'] ?? [];
$oldAgreements = ExtensionHelper::$agreements;
$oldProperties = $user->props->values;
$oldEnabled = Gateway::$enabled;
$oldBundled = Gateway::$bundled;
$oldBundledEnabled = Gateway::$bundledEnabled;
$oldService = Service::$row;
$oldAuth = Auth::$id;
Gateway::$enabled = true;
Gateway::$bundled = Gateway::$bundledEnabled = false;
Auth::$id = 7;
$gatewayId = Gateway::where('extension', 'AeStripe')->firstOrFail()->id;
$card = fn (int $id, int $owner = 7) => ['id' => $id, 'user_id' => $owner, 'gateway_id' => $gatewayId, 'external_reference' => 'pm_staff_' . $id, 'deleted_at' => null];
ExtensionHelper::$agreements = ['pm_staff_81' => $card(81), 'pm_staff_82' => $card(82), 'pm_staff_83' => $card(83, 8)];
$agreement = fn (int $id) => BillingAgreement::where('id', $id)->first() ?? (object) ['id' => $id];
$service = new Service;
$service->subscription_id = null;
$service->plan->type = 'recurring';
$service->billing_agreement_id = null;
Service::$row = $service;

// Earlier files restore the user's properties, so the Auto Pay count restarts; start from an empty outbox too.
$oldOutbox = DB::$tables['ae_stripe_outbox'] ?? [];
DB::$tables['ae_stripe_outbox'] = [];
$mails = fn (string $kind) => array_values(array_filter(DB::$tables['ae_stripe_outbox'] ?? [],
    fn ($row) => $row['kind'] === 'ae_stripe_auto_pay_mail:' . $kind . ':customer' && $row['recipient_id'] == 7));
$onBefore = count($mails('on'));
$audited = fn (string $event) => array_values(array_filter(\App\Models\Audit::$rows, fn ($row) => $row['event'] === 'ae_stripe_auto_pay_' . $event && $row['auditable_id'] === 7));
$auditsBefore = [count($audited('consent')), count($audited('off'))];

// Off, without the customer's agreement: staff only save the card choice. Nothing is charged and no service is linked.
$result = $gateway->staffSetAutoPayCard($user, $agreement(81), 5);
check($result === ['enabled' => false, 'turned_on' => false, 'services' => 0] && $gateway->autoPayDefault($user) === null
    && $gateway->autoPayCard($user) === 81 && $service->billing_agreement_id === null,
    'Staff cannot turn Auto Pay on; with it off they only pick the card');

// Another customer's card is refused and changes nothing.
rejects(fn () => $gateway->staffSetAutoPayCard($user, $agreement(83), 5), 'HTTP 403');
check($gateway->autoPayCard($user) === 81, 'Another customer\'s card cannot become the Auto Pay card');

// On (the customer's own consent): staff move it to another of the customer's cards. Consent version and time stay.
$gateway->saveAutoPayDefault(new Request(['enabled' => true, 'agreement_id' => 81, 'consent' => true, 'version' => AeStripe::AUTO_PAY_CONSENT]));
// The words changed since: the older consent still counts, and keeps the version the customer saw.
foreach (DB::$tables['ae_stripe_auto_pay'] as &$row) if ($row['user_id'] == 7) $row['consent_version'] = 'auto_pay_account_v2';
unset($row);
$before = $gateway->autoPayDefault($user);
same('A consent in older words keeps Auto Pay on', 'auto_pay_account_v2', $before['version'] ?? null);
$notices = fn () => array_filter(Notification::$rows, fn ($notice) => $notice['user_id'] === 7);
$shown = count($notices());
$result = $gateway->staffSetAutoPayCard($user, $agreement(82), 5);
$after = $gateway->autoPayDefault($user);
check($result['enabled'] === true && $after['agreement_id'] === 82 && $service->billing_agreement_id === 82,
    'With Auto Pay on, staff move renewals to the chosen card');
check($after['accepted_at'] === $before['accepted_at'] && $after['version'] === $before['version']
    && $after['card_set_by'] === 5 && is_int($after['card_set_at']), 'The customer\'s consent stays and the record names the staff member');
$cardMail = $mails('card');
check(count($cardMail) === 1 && count($mails('on')) === $onBefore + 1, 'A staff card change sends one card-changed email, not another Auto Pay is on email');
same('A staff card change shows the customer one dashboard notice', $shown + 1, count($notices()));
rejects(fn () => $gateway->staffSetAutoPayCard($user, $agreement(83), 5), 'HTTP 403');
check($gateway->autoPayDefault($user)['agreement_id'] === 82 && $service->billing_agreement_id === 82,
    'A refused card leaves Auto Pay on the current card');
$gateway->saveAutoPayDefault(new Request(['enabled' => false]));

// Off, with the customer's agreement on the call: Auto Pay turns on, consent recorded as by phone via the staff member.
$onBefore = count($mails('on'));
$result = $gateway->staffSetAutoPayCard($user, $agreement(81), 6, customerAgreed: true);
$record = $gateway->autoPayDefault($user);
check($result['enabled'] === true && $result['turned_on'] === true && $record['agreement_id'] === 81 && $service->billing_agreement_id === 81
    && $record['version'] === AeStripe::AUTO_PAY_CONSENT && $record['consent_via'] === 'phone' && $record['consent_staff'] === 6
    && abs($record['accepted_at'] - time()) < 5, 'With the customer\'s agreement on the call, staff turn Auto Pay on and the consent names the call and staff member');
check(count($mails('on')) === $onBefore + 1, 'A phone turn-on sends the existing Auto Pay is on email');
rejects(fn () => $gateway->staffSetAutoPayCard($user, $agreement(83), 6, customerAgreed: true), 'HTTP 403');
$gateway->saveAutoPayDefault(new Request(['enabled' => false]));

// Staff acting as the customer turn Auto Pay on, with the switch or with a payment that settles after they stopped: the
// consent names the staff member, as by phone. The customer's own next consent names nobody.
$switchOn = fn () => $gateway->saveAutoPayDefault(new Request(['enabled' => true, 'agreement_id' => 81, 'consent' => true, 'version' => AeStripe::AUTO_PAY_CONSENT]));
$named = [];
foreach (['switch', 'payment'] as $way) {
    Session::put('impersonating', 7); Session::put(Auth::getName(), 6);
    if ($way === 'switch') $switchOn();
    else $paid = (object) invoke($gateway, 'autoPayIntentConsent', $user, true);
    Session::forget('impersonating'); Session::forget(Auth::getName());
    if ($way === 'payment') ExtensionLocks::user(7, fn () => Enrollment::enableFromPayment($user, 'pm_staff_81', $paid));
    $named[$way] = $gateway->autoPayDefault($user)['consent_staff'] ?? null;
    $gateway->saveAutoPayDefault(new Request(['enabled' => false]));
}
$switchOn();
$named['customer'] = $gateway->autoPayDefault($user)['consent_staff'] ?? null;
$gateway->saveAutoPayDefault(new Request(['enabled' => false]));
same('A consent given while staff act as the customer names the staff member', ['switch' => 6, 'payment' => 6, 'customer' => null], $named);

// Off clears the account's row, and the audit log still names every consent, the card staff moved it to and who acted.
$kept = array_slice($audited('consent'), $auditsBefore[0]);
same('Every consent outlives Off, with its words, card, staff and who acted', [
    [81, AeStripe::AUTO_PAY_CONSENT, null, null, 7], [82, 'auto_pay_account_v2', null, 5, 5], [81, AeStripe::AUTO_PAY_CONSENT, 6, null, 6],
    [81, AeStripe::AUTO_PAY_CONSENT, 6, null, 6], [81, AeStripe::AUTO_PAY_CONSENT, 6, null, 6], [81, AeStripe::AUTO_PAY_CONSENT, null, null, 7],
], array_map(fn ($row) => [...array_map(fn ($key) => $row['new_values'][$key], ['card_id', 'consent_version', 'consent_staff_id', 'card_set_by']), $row['user_id']], $kept));
// Each Off keeps the consent it ended and who turned it off. Another Off, by staff acting as the customer, ends nothing.
Session::put('impersonating', 7); Session::put(Auth::getName(), 6);
$gateway->saveAutoPayDefault(new Request(['enabled' => false]));
$ended = array_slice($audited('off'), $auditsBefore[1]);
same('One entry for each consent that ended', [82, 81, 81, 81, 81], array_map(fn ($row) => $row['old_values']['card_id'], $ended));
$switchOn(); $gateway->saveAutoPayDefault(new Request(['enabled' => false]));
Session::forget('impersonating'); Session::forget(Auth::getName());
$last = $audited('off'); $last = end($last);
same('Off names the customer, or the staff member acting as the customer', [7, 6, ['reason' => 'turned_off']], [$ended[0]['user_id'], $last['user_id'], $last['new_values']]);
check(autoPayRow($user)['consented_at'] === null && $kept[1]['new_values']['consented_at'] === $before['accepted_at'],
    'A card staff moved keeps the time the customer agreed');
// The card of a consent is gone: a pick by staff ends it in their name, whoever is signed in.
$switchOn();
ExtensionHelper::$agreements['pm_staff_81']['deleted_at'] = '2026-11-01 00:00:00';
$gateway->staffSetAutoPayCard($user, $agreement(82), 5);
$last = $audited('off');
same('A card staff pick after a removal names them', [5, 81], [end($last)['user_id'], end($last)['old_values']['card_id']]);
ExtensionHelper::$agreements['pm_staff_81']['deleted_at'] = null;

// On through a service linked on its own, with no account record: a card pick without agreement is refused, links stay.
$service->billing_agreement_id = 81;
rejects(fn () => $gateway->staffSetAutoPayCard($user, $agreement(82), 5), 'HTTP 409');
check($service->billing_agreement_id === 81 && $gateway->autoPayDefault($user) === null,
    'A card pick without agreement never leaves linked services charging the old card unseen');
$service->billing_agreement_id = null;
Gateway::$enabled = false;
rejects(fn () => $gateway->staffSetAutoPayCard($user, $agreement(81), 6, customerAgreed: true), 'HTTP 409');
check($gateway->autoPayDefault($user) === null, 'Auto Pay cannot be turned on by phone while card payments are paused');

DB::$tables['ae_stripe_outbox'] = $oldOutbox;
DB::$tables['ae_stripe_auto_pay'] = $oldChoices;
ExtensionHelper::$agreements = $oldAgreements;
$user->props->values = $oldProperties;
Gateway::$enabled = $oldEnabled;
Gateway::$bundled = $oldBundled;
Gateway::$bundledEnabled = $oldBundledEnabled;
Service::$row = $oldService;
Auth::$id = $oldAuth;
})();
