<?php

namespace Paymenter\Extensions\Gateways\AeStripe\Move;

use Illuminate\Support\Str;

/** What a move or its undo did, in the words staff read on the result screen and in the command. */
final class Result
{
    public function __construct(
        public readonly string $title,
        /** One sentence for each thing done, then each follow-up that failed with its fix. */
        public readonly array $lines,
        /** A follow-up failed; the move itself stands. */
        public readonly bool $failed = false,
    ) {}

    public static function count(int $number, string $noun): string
    {
        return $number . ' ' . Str::plural($noun, $number);
    }
}
