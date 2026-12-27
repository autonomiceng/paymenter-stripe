<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Stripe;

/** One run of a scheduled step. Each step has its own, so none waits for another to succeed. */
final class Turn
{
    /** Seconds a run may start rows for. Paymenter's other scheduled tasks wait behind it, and the next run goes on. */
    public const SECONDS = 20;

    /** The rows the run has time for. A row it starts is finished: a payment is never left between its claim and its send. */
    public static function rows(iterable $rows): \Generator
    {
        $started = time();
        foreach ($rows as $row) {
            if (time() - $started >= self::SECONDS) return;
            yield $row;
        }
    }
}
