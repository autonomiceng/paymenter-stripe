<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{IntentFact, IntentRead};
use Paymenter\Extensions\Gateways\AeStripe\Cards\Customers;

/**
 * An invoice's payment attempt: its stored debit, its renewal schedule, and the one rule for what a Stripe read means
 * for it. Database only; it never calls Stripe. Every method but due() runs under the payment lock.
 */
final class Attempt
{
    public const MISSING = 'Stripe cannot find this payment. Restore access to its original Stripe account before releasing it.';
    public const LOST = 'Stripe returned a different payment ID. Link the verified payment before continuing.';
    private const TABLE = 'ae_stripe_attempts';
    /** The debit's columns as a schedule-only row holds them. agreement_id is the schedule's too and stays. */
    private const NONE = ['key' => null, 'state' => null, 'intent_id' => null, 'step' => null, 'sent_at' => null, 'card' => null,
        'customer' => null, 'amount_minor' => null, 'by_customer' => false, 'needs_auto_pay' => false, 'reason' => null,
        'request' => null, 'created_at' => null];
    private const SCHEDULE = ['renewal', 'retries', 'cutoff', 'due_at', 'authority'];

    private static function row($user, $invoice): ?object
    {
        return DB::table(self::TABLE)->where('invoice_id', $invoice->id)->where('user_id', $user->id)->first();
    }

    /** The row's $columns, the shared agreement_id and its identity, $json decoded; null when $marker is null. */
    private static function view($user, $invoice, string $marker, array $columns, string $json): ?object
    {
        $row = self::row($user, $invoice);
        if ($row?->$marker === null) return null;
        $view = (object) array_intersect_key((array) $row, array_flip([...$columns, 'agreement_id', 'invoice_id', 'user_id']));
        $view->$json = json_decode($view->$json ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        return $view;
    }

    private static function save($user, $invoice, array $values): void
    {
        self::row($user, $invoice) ? self::move($invoice, $values)
            : DB::table(self::TABLE)->insert($values + ['invoice_id' => $invoice->id, 'user_id' => $user->id]);
    }

    /**
     * The invoice's stored debit, or null. state: prepared (reserved, no Confirm sent), sent (a Confirm waits for its
     * answer), action (the customer must authenticate), funds (on the way), retiring (its cancel is owed) or hold (staff
     * must check it, with reason). step counts the Confirms claimed; request holds the frozen Create and Confirm bodies.
     * A debit with no agreement_id is a payment form's.
     */
    public static function find($user, $invoice): ?object
    {
        return self::view($user, $invoice, 'state', array_keys(self::NONE), 'request');
    }

    /** Whether any invoice has a debit or a renewal schedule: this gateway has started taking payments. */
    public static function any(): bool
    {
        return DB::table(self::TABLE)->exists();
    }

    /** Whether the stored row is still the command a caller read: the same key at the same Confirm step. */
    public static function same(?object $row, ?object $command): bool
    {
        return $row && $command && $row->key === $command->key && $row->step === $command->step;
    }

    /** The idempotency key of the row's claimed Confirm, derived from the command key and step; null before any claim. */
    public static function confirmKey(object $row): ?string
    {
        return $row->step === null ? null : $row->key . ($row->step > 1 ? '_c2' : '_c');
    }

    /**
     * Invoice ids for the recovery scan: stored debits, oldest first, then renewal schedules, waiting ones first by
     * retry time. The scan reads each row again under the invoice owner's lock.
     */
    public static function due(int $limit): array
    {
        $ids = [];
        foreach ([DB::table(self::TABLE)->whereNotNull('state')->orderBy('created_at'),
            DB::table(self::TABLE)->whereNotNull('renewal')->orderByDesc('renewal')->orderBy('due_at')] as $rows) {
            foreach ($rows->limit($limit)->get() as $row) $ids[] = (int) $row->invoice_id;
        }
        return array_values(array_unique($ids));
    }

    /**
     * The invoice's automatic renewal, or null: renewal (active while its debit is live, waiting for due_at, or stopped),
     * retries, cutoff, agreement_id and the frozen authority. A row with no stored debit is a schedule only.
     */
    public static function schedule($user, $invoice): ?object
    {
        return self::view($user, $invoice, 'renewal', self::SCHEDULE, 'authority');
    }

    /** Whether the stored debit is the renewal's own. A customer's payment on the same invoice is not. */
    public static function automatic(?object $attempt, ?object $schedule): bool
    {
        return $attempt && $schedule && !$attempt->by_customer;
    }

    /** Records the automatic renewal a new debit belongs to. */
    public static function start($user, $invoice, object $schedule): void
    {
        self::save($user, $invoice, ['renewal' => $schedule->renewal, 'retries' => $schedule->retries, 'cutoff' => $schedule->cutoff,
            'agreement_id' => $schedule->agreement_id, 'authority' => json_encode($schedule->authority, JSON_THROW_ON_ERROR)]);
    }

    /** Moves the schedule to $renewal (active, waiting or stopped), with its retry count or next retry time when given. */
    public static function moveSchedule($invoice, string $renewal, ?int $retries = null, ?int $due = null): void
    {
        self::move($invoice, ['renewal' => $renewal] + array_filter(['retries' => $retries, 'due_at' => $due], fn ($value) => $value !== null));
    }

    private static function move($invoice, array $values): void
    {
        DB::table(self::TABLE)->where('invoice_id', $invoice->id)->update($values);
    }

    /**
     * Reserves a debit on the invoice's row and returns it. $debit: key, agreement_id, card, customer, amount_minor,
     * by_customer, needs_auto_pay and the Create body as request. The schedule stays; an idle form it replaces is dropped.
     */
    public static function admit($user, $invoice, array $debit): object
    {
        self::save($user, $invoice, ['state' => 'prepared', 'created_at' => time(),
            'request' => json_encode(['create' => $debit['request']], JSON_THROW_ON_ERROR)] + $debit + self::NONE);
        return self::find($user, $invoice);
    }

    /** Moves a command Stripe never created to a fresh key. Its inputs stay frozen. */
    public static function rekey($user, $invoice, string $key): object
    {
        $request = self::find($user, $invoice)->request;
        $request['create']['metadata']['ae_stripe_attempt'] = $key;
        self::move($invoice, ['key' => $key, 'created_at' => time(), 'request' => json_encode($request, JSON_THROW_ON_ERROR)]);
        return self::find($user, $invoice);
    }

    /**
     * Binds the command to its intent: the Create answer, a webhook that names the command, or a payment staff verified.
     * False when the row is no longer $command or holds another intent. A held row resumes as sent or unsent; the next
     * read says whether authentication is owed.
     */
    public static function bind($user, $invoice, object $command, string $intent): bool
    {
        $row = self::find($user, $invoice);
        if (!self::same($row, $command) || ($row->intent_id ?? $intent) !== $intent) return false;
        self::move($invoice, ['intent_id' => $intent] + ($row->state === 'hold' ? ['state' => $row->sent_at ? 'sent' : 'prepared', 'reason' => null] : []));
        return true;
    }

    /** An intent that names the unbound command, in its metadata or as its Create's request key, supplies the identity after a lost Create answer. */
    public static function bindNamedIntent($user, $invoice, $intent, ?string $requestKey = null): void
    {
        $attempt = self::find($user, $invoice);
        if ($attempt && $attempt->intent_id === null && in_array($attempt->key, [$intent->metadata->ae_stripe_attempt ?? null, $requestKey], true)
            && Customers::owns($user, $intent)) self::bind($user, $invoice, $attempt, $intent->id);
    }

    /**
     * The Confirm a caller may claim on the row for this read of its intent, or null. The owner key, from the reserving
     * request or recovery, claims the first; recovery may also replay a saved card's send that has no answer. With no
     * key, only an observed saved-card return claims the second, once Stripe asks for the Confirm again. A form's
     * token goes in its first send and is never replayed.
     */
    public static function step(?object $row, IntentFact $fact, ?string $owner, bool $token, bool $recovering): ?int
    {
        if (!$row || $fact->lost || $row->intent_id !== $fact->id) return null;
        $form = $row->agreement_id === null;
        if ($owner === null) return !$form && $row->state === 'action' && $row->step === 1 && $fact->read === IntentRead::NeedsConfirmation ? 2 : null;
        if ($row->key !== $owner) return null;
        return $row->state === 'prepared' && ($token || !$form) || $row->state === 'sent' && !$form && $recovering ? $row->step ?? 1 : null;
    }

    /** Claims the Confirm at $step with its frozen body and returns the row: the send now waits for its answer. */
    public static function claim($user, $invoice, int $step, array $confirm): object
    {
        $request = ['confirm' => $confirm] + self::find($user, $invoice)->request;
        self::move($invoice, ['state' => 'sent', 'step' => $step, 'sent_at' => time(), 'request' => json_encode($request, JSON_THROW_ON_ERROR)]);
        return self::find($user, $invoice);
    }

    /** The row's cancel is owed: no Confirm and no Domains renewal can use it. $reason: the refusal to tell once it ends. */
    public static function retire($invoice, ?string $reason = null): void
    {
        self::move($invoice, ['state' => 'retiring'] + ($reason === null ? [] : ['reason' => $reason]));
    }

    /** Staff must check the row. A hold is its one state: funds on the way and a retirement end with it. */
    public static function hold($invoice, string $reason): void
    {
        self::move($invoice, ['state' => 'hold', 'reason' => $reason]);
    }

    /**
     * The debit ended. The row stays only as a schedule on an invoice still owed: an active one stops, or waits again
     * with its slot back when the retry ended unfunded before its Confirm was sent.
     */
    public static function end($user, $invoice, bool $owed, bool $unfunded = false): void
    {
        $row = self::row($user, $invoice);
        if (!$row) return;
        if (!$owed || $row->renewal === null) DB::table(self::TABLE)->where('invoice_id', $invoice->id)->delete();
        else {
            $again = $unfunded && $row->step === null && $row->due_at !== null;
            self::move($invoice, self::NONE + ($row->renewal !== 'active' ? []
                : ['renewal' => $again ? 'waiting' : 'stopped', 'retries' => $row->retries - (int) $again]));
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

    /** Whether a Confirm still waiting for its answer uses one of the customer's saved-card copies ($copies: card => agreement id). */
    public static function sending($user, array $copies): bool
    {
        foreach (DB::table(self::TABLE)->where('user_id', $user->id)->where('state', 'sent')->get() as $row) {
            if ($row->card !== null && array_key_exists($row->card, $copies) || $row->agreement_id && in_array($row->agreement_id, $copies)) return true;
        }
        return false;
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
     * end a retirement, authentication owed on a sent Confirm, or a staff hold with its reason. A held row stays held
     * until Stripe reports where the money ended. Settlement posts a paid or declined read, and a release ends the row,
     * after this.
     */
    public static function observe($user, $invoice, IntentFact $fact): Outcome
    {
        $outcome = self::rule($fact);
        $row = self::find($user, $invoice);
        if (!$row || $fact->id === null || $row->intent_id !== $fact->id) return $outcome;
        if ($row->state === 'hold') return in_array($outcome, [Outcome::Paid, Outcome::Declined, Outcome::Released], true) ? $outcome : Outcome::Hold;
        if ($outcome === Outcome::Hold) self::hold($invoice, match (true) {
            $fact->intent === null && $fact->lost => self::MISSING,
            $fact->lost => self::LOST,
            default => 'Stripe received part of this payment. Check the funds before replacing it.',
        });
        elseif ($outcome === Outcome::Funds && $row->state !== 'funds') self::move($invoice, ['state' => 'funds', 'reason' => null]);
        elseif ($outcome === Outcome::Action && $row->state === 'sent') self::move($invoice, ['state' => 'action']);
        return $outcome;
    }
}
