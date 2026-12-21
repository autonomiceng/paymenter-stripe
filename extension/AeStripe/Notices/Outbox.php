<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Notices;

use App\Mail\SystemMail;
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

    // Runs in the transaction recording the event. Delivery acquires only its own outbox row.
    public static function queuePaymentNotices(array $identity, array $notices): void
    {
        if (!$notices) return;
        self::storePaymentNotices($identity, $notices);
        DB::afterCommit(function () use ($identity) {
            foreach (self::entries($identity)->get() as $row) self::deliverPaymentNotices($row->id);
        });
    }

    /** Email only: the caller queues its own dashboard notice. */
    public static function queueMail(array $identity, array $notice): void
    {
        self::queuePaymentNotices($identity, [$notice]);
    }

    /** The same words on the dashboard and by email. Each is its own entry, so one can fail without the other. */
    public static function queueNoticeAndMail(array $identity, array $notice): void
    {
        self::queuePaymentNotices(['kind' => str_replace('_mail:', '_notice:', $identity['kind'])] + $identity, [$notice]);
        self::queueMail($identity, $notice);
    }

    private static function isMail(object $row): bool
    {
        return str_contains($row->kind, '_mail:');
    }

    // Only an undelivered email comes here, and staff notices are never email, so a failed staff notice queues nothing.
    private static function queueMailFailure(object $row): void
    {
        $notice = json_decode($row->payload, true);
        $customer = User::where('id', $row->recipient_id)->first();
        if (!$notice || !$customer) return;
        $invoice = isset($notice['invoice_id']) ? Invoice::where('id', $notice['invoice_id'])->first() : null;
        self::queuePaymentNotices(['kind' => 'ae_stripe_mail_failed', 'source' => (string) $row->id],
            Staff::staffPaymentNotices($invoice ? 'invoice' : 'customer', [
                'title' => 'Customer email failed',
                'url' => $invoice ? Staff::adminInvoiceUrl($invoice) : url('/admin/users/' . $customer->id . '/edit'),
                'body' => ($invoice ? 'Invoice ' . Staff::invoiceLabel($invoice) . '. ' : '') . 'We could not email "' . $notice['title'] . '" to '
                    . (trim((string) $customer->name) ?: $customer->email) . '. Check the mail settings, then contact the customer.',
            ]));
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
    public static function deliverReturnMail(int $id): void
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
                    // Acceptance by the queue does not complete delivery. A lost enqueue keeps this entry pending.
                    DB::afterCommit(fn () => Queue::push(new DeliverReturnMail($id)));
                    return;
                }
                if ($sendMail && !$isMail) return;
                $live = false;
                foreach (User::whereIn('id', [$row->recipient_id])->get() as $recipient) $live = true;
                if ($isMail && config('settings.mail_disable')) $live = false;
                if (isset($notice['staff_scope'])) {
                    $audience = array_map(fn ($staff) => (int) $staff->id, Staff::noticeStaff($notice['staff_scope']));
                    $live = $live && in_array((int) $row->recipient_id, $audience, true);
                } elseif (!$isAccount) $live = $live && isset($notice['invoice_id']) && Invoice::where('id', $notice['invoice_id'])
                    ->where('user_id', $row->recipient_id)->exists();
                if ($live) {
                    $linkLabel = $notice['link_label'] ?? 'Open invoice';
                    unset($notice['staff_scope'], $notice['invoice_id'], $notice['link_label']);
                    if ($isMail) {
                        $mail = new SystemMail(['subject' => $notice['title'], 'body' => '<p>' . e($notice['body'])
                            . '</p><p><a href="' . e($notice['url']) . '">' . e($linkLabel) . '</a></p>']);
                        $log = EmailLog::create(['user_id' => $recipient->id, 'subject' => $notice['title'],
                            'to' => $recipient->email, 'body' => $mail->render()]);
                        $mail->email_log_id = $log->id;
                        // This already runs in a queued job. Do not create a second deferred mail job.
                        Mail::to($recipient->email)->send($mail);
                        $log->update(['status' => 'sent', 'sent_at' => now()]);
                    } else Notification::create($notice);
                }
                DB::table('ae_stripe_outbox')->where('id', $id)->update([
                    'state' => ($live ? OutboxState::Sent : OutboxState::Skipped)->value, 'sent_at' => time(), 'payload' => '{}',
                ]);
            });
        } catch (\Throwable $e) {
            report($e);
            try {
                DB::transaction(function () use ($id) {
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
                    if (self::isMail($row)) self::queueMailFailure($row);
                });
            } catch (\Throwable $retryError) { report($retryError); }
        }
    }

    public static function retryPaymentNotices(): void
    {
        foreach (DB::table('ae_stripe_outbox')->where('state', OutboxState::Pending->value)->where('next_at', '<=', time())
            ->orderBy('next_at')->orderBy('id')->limit(100)->get() as $row) self::deliverPaymentNotices($row->id);
    }
}
