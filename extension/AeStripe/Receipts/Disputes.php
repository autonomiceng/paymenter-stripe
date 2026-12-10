<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Receipts;

use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;
use Paymenter\Extensions\Gateways\AeStripe\AutoPay\{Account, Enrollment};
use Paymenter\Extensions\Gateways\AeStripe\Notices\Outbox;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Fees, PaymentLock, Settlement};
use Paymenter\Extensions\Gateways\AeStripe\Stripe\Money;

use App\Jobs\Server\{SuspendJob, UnsuspendJob};
use App\Models\{Invoice, Service};
use Illuminate\Support\Facades\DB;

/**
 * What a dispute does to the account. It runs once per new dispute state, inside the locked recording, so a replay
 * changes nothing. Open, or lost when open was never recorded, suspends what the payment bought, turns Auto Pay off and
 * emails the customer once. Won restores what open suspended; Auto Pay stays off. Lost records Stripe's dispute fee.
 */
final class Disputes
{
    /** On a service a dispute suspended; the value is that dispute's ledger key. */
    public const SUSPENDED = 'ae_stripe_dispute_suspended';

    /** @return array<string, string> labelled facts for the staff audit */
    public static function recorded($user, Invoice $current, object $dispute, string $key, ?string $previous, string $state, ?array $loss): array
    {
        $facts = $state === 'won' ? self::won($current, $key) : [];
        if ($state === 'open' || $state === 'lost' && $previous !== 'open') $facts = self::open($user, $current, $dispute, $key);
        if ($state === 'lost' && ($loss['amount_minor'] ?? 0) > 0 && ($fee = self::fee($dispute, $current->currency_code)) !== null) {
            Settlement::fee($current, $loss['key'], $fee);
            $facts['dispute_fee'] = $current->formattedTotal->format($fee);
        }
        return $facts;
    }

    private static function open($user, Invoice $current, object $dispute, string $key): array
    {
        $suspended = [];
        foreach (self::services($current) as $service) {
            // Suspending a domain does nothing at the registrar, and unsuspending one registers it again.
            if ($service->status !== Service::STATUS_ACTIVE || DomainsRenewal::isService($service)) continue;
            $service->update(['status' => Service::STATUS_SUSPENDED]);
            $service->properties()->updateOrCreate(['key' => self::SUSPENDED], ['value' => $key]);
            // After commit, so a rolled back recording suspends nothing. The dispute email replaces core's notice.
            DB::afterCommit(fn () => SuspendJob::dispatch($service, false));
            $suspended[] = $service->label;
        }
        $autoPay = Account::autoPayOn($user, lock: true);
        Enrollment::disableAutoPay($user);
        $stopped = array_filter([$suspended ? 'suspended ' . implode(', ', $suspended) : null, $autoPay ? 'turned off Auto Pay' : null]);
        $amount = $current->formattedTotal->format(Money::fromMinorUnits($dispute->amount, $current->currency_code));
        Outbox::queueMail(['kind' => 'ae_stripe_dispute_mail:open', 'source' => $key], [
            'user_id' => (int) $user->id, 'invoice_id' => (int) $current->id, 'title' => 'Payment disputed',
            'body' => 'You disputed your payment of ' . $amount . ' with your bank.'
                . ($stopped ? ' We ' . implode(' and ', $stopped) . '.' : '') . ' If this was a mistake, open a ticket.',
            'url' => route('tickets.create'), 'link_label' => 'Open a ticket']);
        return ['suspended' => implode(', ', $suspended) ?: 'None', 'auto_pay' => $autoPay ? 'Turned off' : 'Already off'];
    }

    /** Only services this dispute suspended and nobody has changed since. */
    private static function won(Invoice $current, string $key): array
    {
        $restored = [];
        foreach (self::services($current) as $service) {
            if (!$service->properties()->where('key', self::SUSPENDED)->where('value', $key)->delete()
                || $service->status !== Service::STATUS_SUSPENDED) continue;
            $service->update(['status' => Service::STATUS_ACTIVE]);
            DB::afterCommit(fn () => UnsuspendJob::dispatch($service));
            $restored[] = $service->label;
        }
        return $restored ? ['unsuspended' => implode(', ', $restored)] : [];
    }

    /** The services the disputed invoice bills, locked. An upgrade line names an upgrade, not a service. */
    private static function services(Invoice $current): array
    {
        $ids = [];
        foreach ($current->items as $item) {
            if ($item->reference_type === (new Service)->getMorphClass() && $item->reference_id) $ids[(int) $item->reference_id] = (int) $item->reference_id;
        }
        return PaymentLock::lockPaymentServices(array_values($ids));
    }

    /** Stripe's dispute fee in the invoice currency, from the balance transactions the dispute object carries. */
    private static function fee(object $dispute, string $currency): ?float
    {
        $balances = $dispute->balance_transactions ?? null;
        if (!is_array($balances) || !$balances) return null;
        $minor = 0;
        try {
            foreach ($balances as $balance) $minor += Money::toMinorUnits(Fees::paymentFeeAmount($balance, $currency), $currency);
        } catch (\InvalidArgumentException $e) {
            report($e);
            return null;
        }
        return Money::fromMinorUnits($minor, $currency);
    }
}
