<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use Illuminate\Console\Command;

final class BackfillOutboxCommand extends Command
{
    protected $signature = 'ae-stripe:backfill-outbox';
    protected $description = 'Copy pending Stripe notices into the outbox';

    public function handle(): int
    {
        (new AeStripe)->backfillPaymentNotices();
        $this->info('Pending Stripe notices copied. Repeating this command is safe.');
        return self::SUCCESS;
    }
}
