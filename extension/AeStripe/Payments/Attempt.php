<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use App\Models\Property;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{IntentFact, IntentRead};

/**
 * An invoice's payment attempt: its stored debit, its renewal schedule, and the one rule for what a Stripe read means
 * for it. Database only; it never calls Stripe. Every method but due() runs under the payment lock.
 */
final class Attempt
{
    public const MISSING = 'Stripe cannot find this payment. Restore access to its original Stripe account before releasing it.';
    private const KEY = 'ae_stripe_checkout_';
    private const TABLE = 'ae_stripe_attempts';

    public static function find($user, $invoice): ?array
    {
        $stored = $user->properties()->where('key', self::KEY . $invoice->id)->first()?->value;
        return $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public static function write($user, $invoice, array $attempt): void
    {
        $user->properties()->updateOrCreate(['key' => self::KEY . $invoice->id], ['value' => json_encode($attempt, JSON_THROW_ON_ERROR)]);
    }

    public static function delete($user, $invoice): void
    {
        $user->properties()->where('key', self::KEY . $invoice->id)->delete();
    }

    /**
     * Invoice ids for the recovery scan: commands to retry and saved-card commands first, oldest first, then renewal
     * schedules, waiting ones first. The scan reads each row again under the invoice owner's lock.
     */
    public static function due(int $limit): array
    {
        $ids = [];
        foreach (Property::where('key', 'like', self::KEY . '%')
            ->orderByRaw('CASE WHEN value LIKE ? OR (value LIKE ? AND value NOT LIKE ?) THEN 0 ELSE 1 END',
                ['%"retry":true%', '%"agreement_id":%', '%"agreement_id":null%'])
            ->orderBy('updated_at')->limit($limit)->get() as $property) {
            if (preg_match('/^' . self::KEY . '([0-9]+)$/', $property->key, $match)) $ids[] = (int) $match[1];
        }
        foreach (DB::table(self::TABLE)->orderByDesc('renewal')->orderBy('due_at')->limit($limit)->get() as $row) $ids[] = (int) $row->invoice_id;
        return array_values(array_unique($ids));
    }

    /**
     * The invoice's automatic renewal, or null: renewal (active while its debit is live, waiting for due_at, or stopped),
     * retries, cutoff, agreement_id and the frozen authority. A row with no stored debit is a schedule only.
     */
    public static function schedule($user, $invoice): ?object
    {
        $row = DB::table(self::TABLE)->where('invoice_id', $invoice->id)->where('user_id', $user->id)->first();
        if ($row) $row->authority = json_decode($row->authority ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        return $row;
    }

    /** Whether the stored debit is the renewal's own. A customer's payment on the same invoice is not. */
    public static function automatic(?array $attempt, ?object $schedule): bool
    {
        return $attempt && $schedule && empty($attempt['customer_payment']);
    }

    /** Records the automatic renewal a new debit belongs to. */
    public static function start($user, $invoice, object $schedule): void
    {
        DB::table(self::TABLE)->insert(['invoice_id' => $invoice->id, 'user_id' => $user->id, 'renewal' => $schedule->renewal,
            'retries' => $schedule->retries, 'cutoff' => $schedule->cutoff, 'agreement_id' => $schedule->agreement_id,
            'authority' => json_encode($schedule->authority, JSON_THROW_ON_ERROR)]);
    }

    /** Changes the schedule's state, retry count or next retry time. */
    public static function move($invoice, array $values): void
    {
        DB::table(self::TABLE)->where('invoice_id', $invoice->id)->update($values);
    }

    /**
     * The debit ended. Its schedule stays only while the invoice is still owed: an active one stops, or waits again with
     * its slot back when the retry ended before its Confirm was sent.
     */
    public static function rest($user, $invoice, bool $owed, bool $unsent): void
    {
        $schedule = self::schedule($user, $invoice);
        if ($schedule && !$owed) DB::table(self::TABLE)->where('invoice_id', $invoice->id)->delete();
        elseif ($schedule?->renewal === 'active') {
            $again = $unsent && $schedule->due_at !== null;
            self::move($invoice, ['renewal' => $again ? 'waiting' : 'stopped', 'retries' => $schedule->retries - (int) $again]);
        }
    }

    /**
     * The customer's latest word on Auto Pay stops every retry still waiting on their open invoices. Rows are found
     * with a plain read and changed by primary key, so no range other customers insert into is locked.
     */
    public static function stopWaiting($user): void
    {
        foreach (DB::table(self::TABLE)->where('user_id', $user->id)->where('renewal', 'waiting')->get() as $row) {
            DB::table(self::TABLE)->where('invoice_id', $row->invoice_id)->where('renewal', 'waiting')->update(['renewal' => 'stopped']);
        }
    }

    /** The outcome rule: what one Stripe read means, whatever the row holds. */
    public static function rule(IntentFact $fact): Outcome
    {
        return match (true) {
            $fact->lost => Outcome::Hold,
            $fact->read === IntentRead::Unknown => Outcome::Pending,
            $fact->read === IntentRead::Succeeded => Outcome::Paid,
            $fact->read->fundsPending() => Outcome::Funds,
            $fact->received > 0 => Outcome::Hold,
            $fact->read === IntentRead::NeedsAction => Outcome::Action,
            $fact->read === IntentRead::Canceled => Outcome::Released,
            $fact->read === IntentRead::NeedsPaymentMethod && ($fact->error || $fact->refused) => Outcome::Declined,
            default => Outcome::Pending,
        };
    }

    /**
     * Applies the rule to the invoice's row. A read of the row's own intent also moves the row: funds on the way, which
     * end a retirement, authentication owed, or a staff hold with its reason. A held row stays held until Stripe reports
     * where the money ended. Settlement posts a paid or declined read, and a release ends the row, after this.
     */
    public static function observe($user, $invoice, IntentFact $fact): Outcome
    {
        $outcome = self::rule($fact);
        $attempt = self::find($user, $invoice);
        if (!$attempt || $fact->id === null || ($attempt['intent'] ?? null) !== $fact->id) return $outcome;
        if (!empty($attempt['state'])) return in_array($outcome, [Outcome::Paid, Outcome::Declined, Outcome::Released], true) ? $outcome : Outcome::Hold;
        $sent = $attempt['confirmation'] ?? null;
        $write = match (true) {
            $outcome === Outcome::Hold => self::held($attempt, match (true) {
                $fact->intent === null && $fact->lost => self::MISSING,
                $fact->lost => 'Stripe returned a different payment ID. Link the verified payment before continuing.',
                default => 'Stripe received part of this payment. Check the funds before replacing it.',
            }),
            $outcome === Outcome::Funds && empty($attempt['funds_pending']) => ['funds_pending' => true, 'retry' => true] + array_diff_key($attempt, ['retire' => true, 'reason' => true]),
            $outcome === Outcome::Action && $sent && $sent['phase'] !== 'observed' => ['confirmation' => ['phase' => 'observed'] + $sent] + $attempt,
            default => null,
        };
        if ($write) self::write($user, $invoice, $write);
        return $outcome;
    }

    /** The row bound to its verified intent, no longer held. It resumes as sent or unsent; the next read says whether authentication is owed. */
    public static function linked(array $attempt, string $intent): array
    {
        if (isset($attempt['confirmation'])) $attempt['confirmation']['phase'] = 'sending';
        return array_replace($attempt, ['intent' => $intent, 'state' => null, 'reason' => null, 'retry' => true]);
    }

    /** The row as a staff hold with its reason. A hold is the row's one state: funds on the way and a retirement end with it. */
    public static function held(array $attempt, string $reason): array
    {
        return ['state' => 'reconcile', 'reason' => $reason, 'retry' => true] + array_diff_key($attempt, ['funds_pending' => true, 'retire' => true]);
    }
}
