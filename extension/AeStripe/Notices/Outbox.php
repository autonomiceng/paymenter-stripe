<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Notices;

use App\Models\{EmailLog, Invoice, Notification, User};
use Illuminate\Support\Facades\{DB, Log, Mail, Queue};

/**
 * One notice per recipient, delivered after commit. Support can see when a notice was sent or skipped in sent_at.
 * A sent or skipped notice drops its words; a pending or failed one keeps them.
 */
final class Outbox
{
    private static function entries(array $identity)
    {
        return DB::table('ae_stripe_outbox')->where('source', $identity['source'])
            ->whereIn('kind', [$identity['kind'] . ':staff', $identity['kind'] . ':customer']);
    }

    public static function queued(array $identity): bool
    {
        return self::entries($identity)->exists();
    }

    /** Which of these events staff were told about, delivered or not. @return array<string, ?int> by source, when the first notice reached somebody, or null while none did */
    public static function staffTold(string $kind, iterable $sources): array
    {
        return DB::table('ae_stripe_outbox')->where('kind', $kind . ':staff')->whereIn('source', collect($sources)->map(strval(...)))->groupBy('source')
            ->selectRaw('source, min(case when state = ? then sent_at end) as told', [OutboxState::Sent->value])->pluck('told', 'source')->map(fn ($told): ?int => $told === null ? null : (int) $told)->all();
    }

    // Runs in the transaction recording the event. Delivery acquires only its own outbox row.
    public static function queuePaymentNotices(array $identity, array $notices): void
    {
        if (!$notices) return;
        self::storePaymentNotices($identity, $notices);
        DB::afterCommit(function () use ($identity) {
            foreach (self::entries($identity)->get(['id']) as $row) self::deliverPaymentNotices($row->id);
        });
    }

    /** Email only: the caller queues its own dashboard notice. */
    public static function queueMail(array $identity, array $notice): void
    {
        self::queuePaymentNotices($identity, [$notice]);
    }

    /** The same words on the dashboard and by email, which alone has room for `more`. Each is its own entry, so one can fail without the other. */
    public static function queueNoticeAndMail(array $identity, array $notice): void
    {
        self::queuePaymentNotices(['kind' => str_replace('_mail:', '_notice:', $identity['kind'])] + $identity, [$notice]);
        self::queueMail($identity, $notice);
    }

    private static function isMail(object $row): bool
    {
        return str_contains($row->kind, '_mail:');
    }

    /**
     * The email and its entry in Email logs, which every delivery starts and a rolled back one loses. A template that cannot
     * render may be why the email failed, so the failed entry falls back to the plain words.
     */
    private static function mail(User $recipient, array $notice, array $status = []): array
    {
        $mail = new NoticeMail($notice['title'], $notice['body'], $notice['url'], $notice['link_label'] ?? 'View invoice', $notice['more'] ?? '', $notice['held'] ?? false);
        $log = EmailLog::create($status + ['user_id' => $recipient->id, 'subject' => $notice['title'],
            'to' => $recipient->email, 'body' => $status ? rescue(fn () => $mail->render(), $mail->mail['body']) : $mail->render()]);
        $mail->email_log_id = $log->id;
        return [$mail, $log];
    }

    // Only an undelivered email comes here, and staff notices are never email, so a failed staff notice queues nothing.
    // Email logs keep the address and the error, so the notice opens that entry.
    private static function queueMailFailure(object $row, string $error): void
    {
        $notice = json_decode($row->payload, true);
        $customer = User::where('id', $row->recipient_id)->first();
        if (!$notice || !$customer) return;
        [, $log] = self::mail($customer, $notice, ['status' => 'failed', 'error' => $error]);
        self::queuePaymentNotices(['kind' => 'ae_stripe_mail_failed', 'source' => (string) $row->id],
            Staff::staffPaymentNotices('email', ['title' => 'Email failed', 'body' => $notice['title'], 'url' => url('/admin/email-logs/' . $log->id)]));
    }

    public static function storePaymentNotices(array $identity, array $notices): void
    {
        foreach ($notices as $notice) DB::table('ae_stripe_outbox')->insertOrIgnore([
            'kind' => $identity['kind'] . (isset($notice['staff_scope']) ? ':staff' : ':customer'),
            'source' => $identity['source'], 'recipient_id' => $notice['user_id'],
            'payload' => json_encode($notice, JSON_THROW_ON_ERROR), 'state' => OutboxState::Pending->value, 'attempts' => 0,
            'next_at' => time(), 'sent_at' => null,
        ]);
    }

    // The queued job contains only the durable recipient entry's id, never mail content or credentials.
    public static function deliverNoticeMail(int $id): void
    {
        self::deliverPaymentNotices($id, true);
    }

    public static function deliverPaymentNotices(int $id, bool $sendMail = false): void
    {
        try {
            DB::transaction(function () use ($id, $sendMail) {
                $row = DB::table('ae_stripe_outbox')->where('id', $id)->lockForUpdate()->first();
                if (!$row || OutboxState::from($row->state) !== OutboxState::Pending || $row->next_at > time()) return;
                $notice = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
                // An account notice (Auto Pay is on) belongs to no invoice; the recipient alone decides delivery.
                $isAccount = str_starts_with($row->kind, 'ae_stripe_auto_pay_');
                $isMail = self::isMail($row);
                if ($isMail && !$sendMail) {
                    // Put a retry behind other due notices while keeping it ready for the mail worker.
                    $now = time();
                    if ($row->next_at < $now) DB::table('ae_stripe_outbox')->where('id', $id)->update(['next_at' => $now]);
                    DB::afterCommit(fn () => Queue::push(new DeliverNoticeMail($id)));
                    return;
                }
                if ($sendMail && !$isMail) return;
                $recipient = User::find($row->recipient_id);
                $live = $recipient && !($isMail && config('settings.mail_disable'));
                if (isset($notice['staff_scope'])) {
                    $live = $live && Staff::canOpen($recipient, $notice['staff_scope']);
                } elseif (!$isAccount) $live = $live && isset($notice['invoice_id']) && Invoice::where('id', $notice['invoice_id'])
                    ->where('user_id', $row->recipient_id)->exists();
                if ($live) {
                    if ($isMail) {
                        [$mail, $log] = self::mail($recipient, $notice);
                        // This already runs in a queued job. Do not create a second deferred mail job.
                        Mail::to($recipient->email)->send($mail);
                        $log->update(['status' => 'sent', 'sent_at' => now()]);
                    } else Notification::create(array_diff_key($notice, ['staff_scope' => true, 'invoice_id' => true, 'link_label' => true, 'more' => true, 'held' => true]));
                }
                DB::table('ae_stripe_outbox')->where('id', $id)->update([
                    'state' => ($live ? OutboxState::Sent : OutboxState::Skipped)->value, 'sent_at' => time(), 'payload' => '{}',
                ]);
            });
        } catch (\Throwable $e) {
            report($e);
            try {
                DB::transaction(function () use ($id, $e) {
                    $row = DB::table('ae_stripe_outbox')->where('id', $id)->lockForUpdate()->first();
                    if (!$row || OutboxState::from($row->state) !== OutboxState::Pending || $row->next_at > time()) return;
                    $attempts = $row->attempts + 1;
                    $failed = $attempts >= 8;
                    DB::table('ae_stripe_outbox')->where('id', $id)->update([
                        'attempts' => $attempts, 'state' => ($failed ? OutboxState::Failed : OutboxState::Pending)->value,
                        'next_at' => time() + min(86400, 60 * 2 ** min($attempts - 1, 11)),
                    ]);
                    if (!$failed) return;
                    Log::error('AeStripe notice delivery failed', ['outbox_id' => $id, 'kind' => $row->kind]);
                    if (self::isMail($row)) self::queueMailFailure($row, $e->getMessage());
                });
            } catch (\Throwable $retryError) { report($retryError); }
        }
    }

    public static function retryPaymentNotices(): void
    {
        foreach (DB::table('ae_stripe_outbox')->where('state', OutboxState::Pending->value)->where('next_at', '<=', time())
            ->orderBy('next_at')->orderBy('id')->limit(100)->get(['id']) as $row) self::deliverPaymentNotices($row->id);
    }
}
