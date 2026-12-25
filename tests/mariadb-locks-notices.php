<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: payment notices, their retries and staff reviews in two sessions at once.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Gateways\AeStripe\Receipts\EntryKind;

$cases += [
    'notice-retry-scope' => ['seed' => function () {
        customerInvoice(7, 591); customerInvoice(8, 592);
        foreach (['ae_stripe_attempt_review', 'ae_stripe_payment_refused', 'ae_stripe_access_refused', 'ae_stripe_payment_review',
            'ae_stripe_fee_review', 'ae_stripe_receipt_return', 'ae_stripe_receipt_reversal'] as $event) {
            pendingNotice($event);
        }
    }, 'pause' => '/^insert into `notifications`/', 'a' => function ($gateway) {
        invoke($gateway, 'retryReceiptReturns'); invoke($gateway, 'retryPaymentFees');
        check(DB::table('notifications')->count() === 0, 'Receipt and fee schedulers leave queued notices to charge recovery');
        // Paused collection still delivers retained notices.
        App\Models\Gateway::where('extension', 'AeStripe')->update(['enabled' => false]);
        $gateway->retryChargeAttempts(); $gateway->retryChargeAttempts();
        return 'retried';
    }, 'b' => fn ($gateway) => settle($gateway, 592),
    'check' => fn () => DB::table('ae_stripe_outbox')->count() === 7 && noticeCount('ae_stripe_attempt_review', true) === 1
        && DB::table('ae_stripe_outbox')->where('state', 'sent')->count() === 6
        // The seeded role can open invoices, but must not receive a gateway-access notice.
        && DB::table('ae_stripe_outbox')->where('kind', 'ae_stripe_access_refused:staff')->where('recipient_id', 7)->value('state') === 'skipped'
        && DB::table('notifications')->count() === 6 && Invoice::find(592)->status === 'paid'],
    'notice-retry-fairness' => ['seed' => function () {
        customerInvoice(7, 591); customerInvoice(8, 592);
        foreach (range(1, 101) as $unused) pendingNotice('ae_stripe_attempt_review');
    }, 'pause' => '/^insert into `notifications`/', 'a' => function ($gateway) {
        $attempted = [];
        App\Models\Notification::created(function ($notice) use (&$attempted) {
            $attempted[] = $notice->title;
            throw new RuntimeException('Inbox still unavailable');
        });
        invoke($gateway, 'retryPaymentNotices');
        check(count($attempted) === 100, 'The first failing batch is bounded to 100 notices');
        pendingNotice('ae_stripe_attempt_review', 'New payment notice');
        invoke($gateway, 'retryPaymentNotices');
        check(count($attempted) === 102 && in_array('New payment notice', $attempted, true),
            '101 persistently failing notices cannot starve a new notice');
        $pending = DB::table('ae_stripe_outbox')->get();
        check($pending->every(fn ($row) => $row->state === 'pending' && $row->next_at > time()), 'Every failed delivery retains a future retry time');
        invoke($gateway, 'retryPaymentNotices');
        check(count($attempted) === 102, 'Notices in backoff are not attempted again before their retry time');
        dueNotices();
        invoke($gateway, 'retryPaymentNotices');
        check(count($attempted) === 202, 'Due failures get another bounded batch after their retry time');
        return 'retried';
    }, 'b' => fn ($gateway) => settle($gateway, 592),
    'check' => fn () => noticeCount('ae_stripe_attempt_review', false) === 102
        && DB::table('notifications')->count() === 0 && Invoice::find(592)->status === 'paid'],
    'refusal-events' => ['seed' => function () {
        customerInvoice(7, 591); customerInvoice(8, 592);
    }, 'pause' => '/^insert into `notifications`/', 'a' => function ($gateway) {
        $fail = true;
        App\Models\Notification::created(function () use (&$fail) {
            if ($fail) { $fail = false; throw new RuntimeException('First refusal delivery interrupted'); }
        });
        foreach (['first', 'second'] as $event) {
            seedCheckoutCommand((object) ['id' => 591, 'user' => User::find(7)], ['key' => 'checkout_' . $event, 'state' => 'hold']);
            $gateway->resolveChargeAttempt(Invoice::find(591), null, 'Verified no charge in the original account');
            if ($event === 'first') check(noticeCount('ae_stripe_payment_refused', false) === 1, 'Failed refusal delivery retains its own retry marker');
        }
        dueNotices();
        invoke($gateway, 'retryPaymentNotices');
        invoke($gateway, 'retryPaymentNotices');
        return 'resolved';
    }, 'b' => fn ($gateway) => settle($gateway, 592),
    'check' => fn () => App\Models\Audit::where('event', 'ae_stripe_attempt_resolved')->count() === 2
        && DB::table('audits')->where('event', 'ae_stripe_payment_refused')->count() === 2
        && noticeCount('ae_stripe_payment_refused', true) === 2
        && DB::table('notifications')->where('user_id', 7)->where('title', 'Payment not completed')->count() === 2
        && Invoice::find(591)->status === 'pending' && Invoice::find(592)->status === 'paid'],
    // Real recipient foreign keys and a full retry batch expose deleted users blocking later notices.
    'deleted-notice-recipients' => ['seed' => function () {
        customerInvoice(7, 591); customerInvoice(8, 592);
        $deleted = User::forceCreate(['id' => 98, 'first_name' => 'Former', 'last_name' => 'Staff',
            'email' => 'former@example.test', 'password' => 'synthetic']);
        foreach (array_merge(array_fill(0, 100, [98]), [[98, 7], [8]]) as $recipients) {
            pendingNotice('ae_stripe_attempt_review', recipients: $recipients);
        }
        $deleted->delete();
    }, 'pause' => '/^insert into `notifications`/', 'a' => function ($gateway) {
        invoke($gateway, 'retryPaymentNotices');
        check(noticeCount('ae_stripe_attempt_review', true) === 100,
            'Deleted-only recipients complete the first retry batch');
        invoke($gateway, 'retryPaymentNotices');
        invoke($gateway, 'retryPaymentNotices');
        return 'retried';
    }, 'b' => fn ($gateway) => settle($gateway, 592),
    'check' => fn () => DB::table('notifications')->orderBy('user_id')->pluck('user_id')->all() === [7, 8]
        && noticeCount('ae_stripe_attempt_review', true) === 102
        && Invoice::find(592)->status === 'paid'],
    'staff-reversal-notice-retry' => ['seed' => function () use ($gateway) {
        customerInvoice(7, 561); customerInvoice(8, 562);
        invoiceStaff();
        settle($gateway, 561);
    }, 'waits' => true, 'pause' => '/^insert into `notifications`/', 'a' => function ($gateway) {
        $GLOBALS['pauses'] = []; $down = true;
        App\Models\Notification::created(function () use (&$down) { if ($down) throw new RuntimeException('Delivery failed'); });
        invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 're_561', 'payment_intent' => 'pi_561'], EntryKind::Refund);
        check(DB::table('notifications')->count() === 0 && noticeCount('ae_stripe_receipt_reversal', false) === 1, 'Notice rollback retains the committed reversal and pending notice');
        dueNotices();
        $down = false;
        pauseBefore('/^insert into `notifications`/');
        invoke($gateway, 'retryPaymentNotices');
        return 'retried';
    }, 'b' => function ($gateway) {
        invoke($gateway, 'retryPaymentNotices');
        invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 're_561', 'payment_intent' => 'pi_561'], EntryKind::Refund);
        return 'retried';
    }, 'check' => fn () => DB::table('ae_stripe_receipt_entries')->count() === 1 && DB::table('notifications')->count() === 2
        && noticeCount('ae_stripe_receipt_reversal', true) === 1],
    'staff-reversals' => ['seed' => function () use ($gateway) {
        customerInvoice(7, 561); customerInvoice(8, 562);
        invoiceStaff();
        settle($gateway, 561); settle($gateway, 562);
    }, 'pause' => '/^insert into `notifications`/',
    'a' => fn ($gateway) => invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 're_561', 'payment_intent' => 'pi_561'], EntryKind::Refund) ?? 'recorded',
    'b' => fn ($gateway) => invoke($gateway, 'recordReceiptReversalEvent', (object) ['id' => 're_562', 'payment_intent' => 'pi_562'], EntryKind::Refund) ?? 'recorded',
    'check' => fn () => DB::table('ae_stripe_receipt_entries')->count() === 2 && DB::table('audits')->where('event', 'ae_stripe_receipt_reversal')->count() === 2
        && DB::table('notifications')->count() === 4], 'staff-attempt-review' => ['seed' => function () {
        customerInvoice(7, 571); customerInvoice(8, 572);
        invoiceStaff();
        foreach ([7 => 571, 8 => 572] as $user => $invoice) {
            seedCheckoutCommand((object) ['id' => $invoice, 'user' => User::find($user)], [
                'key' => 'checkout_' . $invoice, 'state' => 'hold', 'reason' => 'Verify the original payment']);
        }
    }, 'pause' => '/^insert into `notifications`/', 'a' => fn ($gateway) => invoke($gateway, 'sendAttemptReview', Invoice::find(571)) ?? 'reviewed',
    'b' => fn ($gateway) => invoke($gateway, 'sendAttemptReview', Invoice::find(572)) ?? 'reviewed',
    'check' => fn () => DB::table('audits')->where('event', 'ae_stripe_attempt_review')->count() === 2
        && DB::table('notifications')->where('title', 'Stripe payment needs review')->count() === 4],
];
