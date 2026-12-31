<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Gateways\AeStripe\Receipts\Ledger;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{IntentFact, IntentRead};
use Paymenter\Extensions\Gateways\AeStripe\Cards\Customers;

/**
 * Stores each invoice's debit and renewal schedule under the payment lock and interprets Stripe reads.
 * Database only. The recovery scan and the check for any payments read across invoices.
 */
final class Attempt
{
    public const MISSING = 'Stripe cannot find this payment. Restore access to its original Stripe account before releasing it.';
    public const LOST = 'Stripe returned a different payment ID. Link the verified payment before continuing.';
    private const TABLE = 'ae_stripe_attempts';
    private const RENEWALS = 'ae_stripe_renewals';

    /**
     * The invoice's stored debit, or null. The step counts claimed Confirms and the request holds the frozen
     * Create and Confirm bodies. A debit with no agreement_id is a payment form's.
     */
    public static function find($user, $invoice): ?object
    {
        $row = DB::table(self::TABLE)->where('invoice_id', $invoice->id)->where('user_id', $user->id)->first();
        if (!$row) return null;
        $row->state = AttemptState::from($row->state);
        $row->request = json_decode($row->request, true, flags: JSON_THROW_ON_ERROR);
        return $row;
    }

    /** A hold takes the debit out of ordinary commands, event posting and retries. Only resolution may finish it. */
    public static function inReview(?object $row, ?object $intent = null, ?string $requestKey = null): bool
    {
        return $row?->state === AttemptState::Hold && (!$intent || ($row->intent_id
            ? $row->intent_id === ($intent->id ?? null)
            : in_array($row->key, [$intent->metadata->ae_stripe_attempt ?? null, $requestKey], true)));
    }

    public static function forIntent(string $id): ?object
    {
        return DB::table(self::TABLE)->where('intent_id', $id)->first(['intent_id', 'invoice_id', 'customer']);
    }

    /** A payment awaiting its outcome takes precedence over a form the caller can cancel. */
    public static function cardPaymentBlocks(iterable $invoices): array
    {
        $invoices = collect($invoices)->keyBy('id');
        $attempts = DB::table(self::TABLE)->whereIntegerInRaw('invoice_id', $invoices->keys())
            ->get(['invoice_id', 'user_id', 'intent_id', 'state', 'sent_at'])->keyBy('invoice_id')
            ->filter(fn ($row, $id) => (int) $row->user_id === (int) $invoices[$id]->user_id)
            ->each(fn ($row) => $row->state = AttemptState::from($row->state));
        $waiting = $attempts->map(self::paymentBlock(...))->filter()->all();
        $cancel = $attempts->whereNotNull('sent_at')->except(array_keys($waiting))->map(fn () => true)->all();
        $refused = collect(Ledger::receiptPostingFactsFor($invoices))
            ->filter(fn ($facts, $id) => Rules::needsReview($attempts[$id] ?? null, $facts['hold']))->map(fn () => Rules::REVIEW)->all();
        // A caller retiring several forms can check every known refusal before it ends the first one.
        $protected = $attempts->map(fn ($row) => match ($row->state) {
            AttemptState::Hold => 'review',
            AttemptState::Funds => 'processing',
            default => Rules::awaitingConfirm($row) ? 'checking' : null,
        })->filter()->all();
        return compact('waiting', 'cancel', 'refused', 'protected');
    }

    /** Only a bank check or confirmed decline answers a live Confirm without taking funds. Settlement and verified cancellation end the row. */
    public static function paymentBlock(object $row): ?string
    {
        if ($row->sent_at === null || in_array($row->state, [AttemptState::Action, AttemptState::Declined], true)) return null;
        return $row->state === AttemptState::Funds ? 'processing' : 'checking';
    }

    /** A browser may complete a payment without another server request. Only a finished attempt leaves this set. */
    public static function awaitingPaymentInvoices(): \Illuminate\Database\Query\Builder
    {
        return DB::table(self::TABLE)->select('invoice_id');
    }

    /** Whether any invoice has a debit or a renewal schedule: this gateway has started taking payments. */
    public static function any(): bool
    {
        return DB::table(self::TABLE)->exists() || DB::table(self::RENEWALS)->exists();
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
     * Invoice ids for the recovery scan, the longest untried first, so no debit or renewal schedule keeps another out.
     * Among rows tried together, debits that need a customer or staff go last, and waiting schedules go by retry time.
     * The scan reads each row again under the invoice owner's lock.
     */
    public static function due(int $limit): array
    {
        $due = [];
        foreach ([DB::table(self::TABLE)->orderBy('tried_at')->orderByRaw('state in (?, ?)', [AttemptState::Action->value, AttemptState::Hold->value])
                ->orderBy('created_at'),
            DB::table(self::RENEWALS)->orderByRaw('case when state = ? and due_at <= ? and tried_at < ? then 0 else 1 end',
                [RenewalState::Waiting->value, time(), time() - 300])
                ->orderBy('tried_at')->orderByDesc('state')->orderBy('due_at')] as $rows) {
            foreach ($rows->limit($limit)->get(['invoice_id', 'tried_at']) as $row) $due[] = $row;
        }
        usort($due, fn ($a, $b) => $a->tried_at <=> $b->tried_at);
        return array_values(array_unique(array_map(fn ($row) => (int) $row->invoice_id, $due)));
    }

    /** The debits on hold for staff, oldest first: nobody knows whether they took money. */
    public static function held(): \Illuminate\Support\Collection
    {
        return DB::table(self::TABLE)->where('state', AttemptState::Hold->value)->orderBy('created_at')->get(['key', 'invoice_id', 'user_id', 'amount_minor', 'intent_id', 'request', 'created_at']);
    }

    /** The renewals Auto Pay won't try again whose invoice is still open, by invoice, each with the payment whose failure ended it, if one did. */
    public static function stopped(): \Illuminate\Support\Collection
    {
        return DB::table(self::RENEWALS . ' as renewal')->join('invoices', fn ($join) => $join->on('invoices.id', 'renewal.invoice_id')->on('invoices.user_id', 'renewal.user_id'))
            ->where('renewal.state', RenewalState::Stopped->value)->where('invoices.status', 'pending')->orderBy('renewal.invoice_id')->pluck('renewal.authority', 'renewal.invoice_id')
            ->map(fn (string $authority): ?string => json_decode($authority, true)['failed_intent_sha256'] ?? null);
    }

    /** The scan is about to try this invoice, so it goes behind every other one, whatever comes of it. */
    public static function tried(int $invoiceId): void
    {
        foreach ([self::TABLE, self::RENEWALS] as $table) DB::table($table)->where('invoice_id', $invoiceId)->update(['tried_at' => time()]);
    }

    /** The invoice's automatic renewal with its frozen authority, or null. */
    public static function schedule($user, $invoice): ?object
    {
        $row = DB::table(self::RENEWALS)->where('invoice_id', $invoice->id)->where('user_id', $user->id)->first();
        if (!$row) return null;
        $row->state = RenewalState::from($row->state);
        $row->authority = json_decode($row->authority, true, flags: JSON_THROW_ON_ERROR);
        return $row;
    }

    /** Whether the stored debit is the renewal's own. A customer's payment on the same invoice is not. */
    public static function automatic(?object $attempt, ?object $schedule): bool
    {
        return $attempt && $schedule && !$attempt->by_customer;
    }

    /**
     * Whether the invoice's owner started this payment on a page: a payment form, or a saved card they chose. A saved card
     * staff charged has no return address, and an ended debit answers no.
     */
    public static function startedByOwner(string $intentId): bool
    {
        $row = DB::table(self::TABLE)->where('intent_id', $intentId)->where('by_customer', true)->first(['agreement_id', 'request']);
        return $row && ($row->agreement_id === null || isset(json_decode($row->request, true)['confirm']['return_url']));
    }

    /** Records the automatic renewal a new debit belongs to. */
    public static function start($user, $invoice, object $schedule): void
    {
        DB::table(self::RENEWALS)->insert(['invoice_id' => $invoice->id, 'user_id' => $user->id,
            'due_at' => $schedule->due_at ?? null, 'state' => $schedule->state->value, 'retries' => $schedule->retries, 'cutoff' => $schedule->cutoff,
            'agreement_id' => $schedule->agreement_id, 'authority' => json_encode($schedule->authority, JSON_THROW_ON_ERROR)]);
    }

    /** Changes the state, keeping the retry count and due time unless supplied. */
    public static function moveSchedule($invoice, RenewalState $state, ?int $retries = null, ?int $due = null, ?array $authority = null): void
    {
        $values = ['state' => $state->value];
        if ($retries !== null) $values['retries'] = $retries;
        if ($due !== null) $values['due_at'] = $due;
        if ($authority !== null) $values['authority'] = json_encode($authority, JSON_THROW_ON_ERROR);
        DB::table(self::RENEWALS)->where('invoice_id', $invoice->id)->update($values);
    }

    private static function move($invoice, array $values): void
    {
        DB::table(self::TABLE)->where('invoice_id', $invoice->id)->update($values);
    }

    /**
     * Reserves a debit on the invoice's row and returns it. $debit: key, agreement_id, card, customer, amount_minor,
     * by_customer, needs_auto_pay and the Create body as request. The schedule stays; an idle form it replaces is dropped.
     */
    public static function admit($user, $invoice, array $debit, array $confirm = []): object
    {
        $previous = DB::table(self::TABLE)->where('invoice_id', $invoice->id)->where('user_id', $user->id);
        if ($previous->exists()) $previous->delete();
        $request = ['create' => $debit['request']];
        if ($confirm) $request['confirm'] = $confirm;
        DB::table(self::TABLE)->insert(['invoice_id' => $invoice->id, 'user_id' => $user->id, 'state' => AttemptState::Prepared->value,
            'created_at' => time(), 'request' => json_encode($request, JSON_THROW_ON_ERROR)] + $debit);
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
     * Binding never changes the state. In particular, a held payment cannot resume sending.
     */
    public static function bind($user, $invoice, object $command, string $intent): bool
    {
        $row = self::find($user, $invoice);
        if (!self::same($row, $command) || ($row->intent_id ?? $intent) !== $intent) return false;
        self::move($invoice, ['intent_id' => $intent]);
        return true;
    }

    /** Called under the payment lock. A second reviewer can only read the outcome of the first cancellation. */
    public static function claimCancellation($invoice, object $held): void
    {
        if (isset($held->request['cancel_requested_at'])) Rules::paymentPending('Cancellation requested. Check Stripe again for the result.');
        self::move($invoice, ['request' => json_encode($held->request + ['cancel_requested_at' => time()], JSON_THROW_ON_ERROR)]);
    }

    /** An intent that names the unbound command, in its metadata or as its Create's request key, supplies the identity after a lost Create answer. */
    public static function bindNamedIntent($user, $invoice, $intent, ?string $requestKey = null): void
    {
        $attempt = self::find($user, $invoice);
        if ($attempt && !self::inReview($attempt) && $attempt->intent_id === null && in_array($attempt->key, [$intent->metadata->ae_stripe_attempt ?? null, $requestKey], true)
            && Customers::owns($user, $intent)) self::bind($user, $invoice, $attempt, $intent->id);
    }

    /**
     * The Confirm a caller may claim on the row for this read of its intent, or null. The owner key, from the reserving
     * request or recovery, claims the first; recovery may also replay a saved card's send that has no answer. With no
     * key, only a saved card's passed bank check claims the second. A form's token goes in its first send and is never
     * replayed.
     */
    public static function step(?object $row, IntentFact $fact, ?string $owner, bool $token, bool $recovering): ?int
    {
        if (!$row || self::inReview($row) || $fact->lost || $row->intent_id !== $fact->id) return null;
        $form = $row->agreement_id === null;
        if ($owner === null) return self::authenticated($row, $fact) ? 2 : null;
        if ($row->key !== $owner) return null;
        return $row->state === AttemptState::Prepared && ($token || !$form) || $row->state === AttemptState::Sent && !$form && $recovering ? $row->step ?? 1 : null;
    }

    /** A saved card's bank check that passed: its first Confirm asked for one, and Stripe now asks for the Confirm again. */
    public static function authenticated(object $row, IntentFact $fact): bool
    {
        return $row->agreement_id !== null && $row->state === AttemptState::Action && $row->step === 1
            && $row->intent_id === $fact->id && $fact->read === IntentRead::NeedsConfirmation;
    }

    /** Claims the Confirm at $step with its frozen body and returns the row: the send now waits for its answer. */
    public static function claim($user, $invoice, int $step, array $confirm): object
    {
        $request = ['confirm' => $confirm] + self::find($user, $invoice)->request;
        self::move($invoice, ['state' => AttemptState::Sent->value, 'step' => $step, 'sent_at' => time(), 'request' => json_encode($request, JSON_THROW_ON_ERROR)]);
        return self::find($user, $invoice);
    }

    /** The row's cancel is owed: no Confirm and no Domains renewal can use it. $reason: the refusal to tell once it ends. */
    public static function retire($invoice, ?string $reason = null): void
    {
        self::move($invoice, ['state' => AttemptState::Retiring->value] + ($reason === null ? [] : ['reason' => $reason]));
    }

    /** Staff must check the row. A hold is its one state: funds on the way and a retirement end with it. */
    public static function hold($invoice, string $reason): void
    {
        self::move($invoice, ['state' => AttemptState::Hold->value, 'reason' => $reason]);
    }

    /**
     * End the debit and keep the schedule while the invoice is owed. An active schedule stops unless an
     * unfunded retry ended before its Confirm was sent, in which case it waits again with its slot back.
     */
    public static function end($user, $invoice, bool $owed, bool $unfunded = false, ?Outcome $verified = null): void
    {
        $debit = self::find($user, $invoice);
        if (self::inReview($debit) && !in_array($verified, [Outcome::Paid, Outcome::Released], true)) Rules::paymentReconcileMessage();
        if ($debit) DB::table(self::TABLE)->where('invoice_id', $invoice->id)->delete();
        $schedule = self::schedule($user, $invoice);
        if (!$schedule) return;
        if (!$owed) {
            DB::table(self::RENEWALS)->where('invoice_id', $invoice->id)->delete();
        } elseif (self::inReview($debit)) {
            self::moveSchedule($invoice, RenewalState::Stopped);
        } elseif ($schedule->state === RenewalState::Active) {
            $again = $unfunded && $debit?->step === null && $schedule->due_at !== null;
            self::moveSchedule($invoice, $again ? RenewalState::Waiting : RenewalState::Stopped, max(0, $schedule->retries - (int) $again));
        }
    }

    /**
     * The customer's latest word on Auto Pay stops every retry still waiting on their open invoices. Rows are found
     * with a plain read and changed by primary key, so no range other customers insert into is locked.
     */
    public static function stopWaiting($user): void
    {
        foreach (DB::table(self::RENEWALS)->where('user_id', $user->id)->where('state', RenewalState::Waiting->value)->get(['invoice_id']) as $row) {
            DB::table(self::RENEWALS)->where('invoice_id', $row->invoice_id)->where('state', RenewalState::Waiting->value)
                ->update(['state' => RenewalState::Stopped->value]);
        }
    }

    /** Whether a Confirm still waiting for its answer uses one of the customer's saved-card copies ($copies: card => agreement id). */
    public static function sending($user, array $copies): bool
    {
        foreach (DB::table(self::TABLE)->where('user_id', $user->id)->where('state', AttemptState::Sent->value)->get(['card', 'agreement_id']) as $row) {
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
     * A declined form stays open until cancellation. Only a direct answer can mark it declined with the failed
     * payment. A webhook can describe an earlier Confirm, before another tab tried the same intent again.
     */
    public static function observe($user, $invoice, IntentFact $fact, bool $directDecline = false): Outcome
    {
        $outcome = self::rule($fact);
        $row = self::find($user, $invoice);
        if (!$row || $fact->id === null || $row->intent_id !== $fact->id) return $outcome;
        // A late read of the first bank prompt cannot reopen it over the Confirm that followed it.
        if ($outcome === Outcome::Action && $row->step === 2 && $fact->confirmStep !== 2 && Rules::awaitingConfirm($row)) return Outcome::Pending;
        if (self::inReview($row)) return $outcome === Outcome::Released ? Outcome::Released : Outcome::Hold;
        if ($outcome === Outcome::Hold) self::hold($invoice, match (true) {
            $fact->intent === null && $fact->lost => self::MISSING,
            $fact->lost => self::LOST,
            default => 'Stripe received part of this payment. Check the funds before replacing it.',
        });
        elseif ($directDecline && $outcome === Outcome::Declined && $row->agreement_id === null
            && in_array($row->state, [AttemptState::Sent, AttemptState::Action, AttemptState::Funds], true)) self::move($invoice, ['state' => AttemptState::Declined->value]);
        elseif ($outcome === Outcome::Pending && $row->state === AttemptState::Declined) self::move($invoice, ['state' => AttemptState::Sent->value]);
        elseif ($outcome === Outcome::Funds && $row->state !== AttemptState::Funds) self::move($invoice, ['state' => AttemptState::Funds->value, 'reason' => null]);
        elseif ($outcome === Outcome::Action && in_array($row->state, [AttemptState::Sent, AttemptState::Declined], true)) self::move($invoice, ['state' => AttemptState::Action->value]);
        return $outcome;
    }
}
