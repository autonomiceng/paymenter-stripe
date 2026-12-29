<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use Illuminate\Console\Command;

final class ResolveChargeCommand extends Command
{
    protected $signature = 'ae-stripe:resolve-charge {invoice} {--intent= : Verified Stripe payment ID} {--no-charge-proof= : Evidence from Stripe request logs or support} {--checked-confirm-key= : Optional confirm key for the audit} {--accounted-proof= : Note about a verified refund or credit} {--refund-minor=0 : Confirm the excess to refund in minor units}';
    protected $description = 'Resolve a payment Stripe could not recover automatically';

    public function handle(): int
    {
        try {
            $row = Stripe\Settings::gatewayQuery()->firstOrFail();
            $gateway = ExtensionHelper::getExtension('gateway', 'AeStripe', $row->settings);
            $refund = $this->option('refund-minor') ?? '0';
            if ((string) (int) $refund !== $refund || (int) $refund < 0) throw new \App\Exceptions\DisplayException('Enter the refund as a whole number of minor units.');
            $result = $gateway->resolveChargeAttempt(Invoice::findOrFail($this->argument('invoice')), $this->option('intent'),
                $this->option('no-charge-proof') ?? '', $this->option('accounted-proof') ?? '', $this->option('checked-confirm-key') ?? '', (int) $refund);
            $this->info(match ($result) {
                'linked' => 'Open payment linked. It stays paused until canceled.',
                'paid' => 'Payment recorded on the invoice.',
                default => 'Payment review resolved. Any balance left stays unpaid for the customer to pay.',
            });
            return self::SUCCESS;
        } catch (\App\Exceptions\DisplayException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } catch (\Throwable $e) {
            Stripe\ErrorRead::report($e, 'charge resolution');
            $this->error('Payment review was not resolved (' . get_class($e) . '). Check the payment ID or proof in the original Stripe account.');
            return self::FAILURE;
        }
    }
}
