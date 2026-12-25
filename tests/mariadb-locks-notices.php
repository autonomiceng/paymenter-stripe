<?php
// Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
// MariaDB lock cases: a deleted staff member's queued notices never block the notices behind them.
// Loaded by tests/mariadb-locks.php, which runs every case.
use App\Models\{Invoice, User};
use Illuminate\Support\Facades\DB;

$cases += [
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
];
