<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use Illuminate\Console\Command;

/** The banner's Move and Undo from the console, with the same summary and words. */
final class MoveCommand extends Command
{
    protected $signature = 'ae-stripe:move {--yes : Move without asking first} {--undo : Undo the last move while undo is open}';
    protected $description = 'Move saved cards from the bundled Stripe gateway to AE Stripe and remove it, or undo that move';

    public function handle(): int
    {
        try {
            // Without a row the gateway reads no settings: Move refuses first because AE Stripe is not enabled.
            $gateway = ExtensionHelper::getExtension('gateway', 'AeStripe', Stripe\Settings::gatewayQuery()->first()?->settings ?? []);
            if (!$this->option('undo') && $plan = Move\Plan::read()) {
                foreach ($plan->lines() as $line) $this->line($line);
                if (!$this->option('yes') && !$this->confirm('Move to AE Stripe now?')) return self::FAILURE;
            }
            $result = $this->option('undo') ? $gateway->undoMoveFromBundled() : $gateway->moveFromBundled();
            $this->info($result->title . '.');
            foreach ($result->lines as $line) $this->line($line);
            return $result->failed ? self::FAILURE : self::SUCCESS;
        } catch (DisplayException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
