<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Payments;

use App\Models\Property;
use Paymenter\Extensions\Gateways\AeStripe\Stripe\{IntentFact, IntentRead};

/**
 * An invoice's payment attempt: its stored row, and the one rule for what a Stripe read means for it. Database only;
 * it never calls Stripe. Every method but due() runs under the payment lock.
 */
final class Attempt
{
    public const MISSING = 'Stripe cannot find this payment. Restore access to its original Stripe account before releasing it.';
    private const KEY = 'ae_stripe_checkout_';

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

    /** Rows for the recovery scan as [invoice id, property]: commands to retry and saved-card commands first, oldest first. */
    public static function due(int $limit): array
    {
        $rows = [];
        foreach (Property::where('key', 'like', self::KEY . '%')
            ->orderByRaw('CASE WHEN value LIKE ? OR (value LIKE ? AND value NOT LIKE ?) THEN 0 ELSE 1 END',
                ['%"retry":true%', '%"agreement_id":%', '%"agreement_id":null%'])
            ->orderBy('updated_at')->limit($limit)->get() as $property) {
            if (preg_match('/^' . self::KEY . '([0-9]+)$/', $property->key, $match)) $rows[] = [(int) $match[1], $property];
        }
        return $rows;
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
     * Applies the rule to the invoice's row. A read of the row's own intent also moves the row: funds on the way,
     * authentication owed, or a staff hold with its reason. A held row stays held until Stripe reports where the money ended.
     * Settlement posts a paid or declined read, and a release ends the row, after this.
     */
    public static function observe($user, $invoice, IntentFact $fact): Outcome
    {
        $outcome = self::rule($fact);
        $attempt = self::find($user, $invoice);
        if (!$attempt || !empty($attempt['renewal_only']) || $fact->id === null || ($attempt['intent'] ?? null) !== $fact->id) return $outcome;
        if (!empty($attempt['state'])) return in_array($outcome, [Outcome::Paid, Outcome::Declined, Outcome::Released], true) ? $outcome : Outcome::Hold;
        $sent = $attempt['confirmation'] ?? null;
        $write = match (true) {
            $outcome === Outcome::Hold => ['state' => 'reconcile', 'retry' => true, 'reason' => match (true) {
                $fact->intent === null && $fact->lost => self::MISSING,
                $fact->lost => 'Stripe returned a different payment ID. Link the verified payment before continuing.',
                default => 'Stripe received part of this payment. Check the funds before replacing it.',
            }],
            $outcome === Outcome::Funds && empty($attempt['funds_pending']) => ['funds_pending' => true, 'retry' => true],
            $outcome === Outcome::Action && $sent && $sent['phase'] !== 'observed' => ['confirmation' => ['phase' => 'observed'] + $sent],
            default => null,
        };
        if ($write) self::write($user, $invoice, array_replace($attempt, $write));
        return $outcome;
    }
}
