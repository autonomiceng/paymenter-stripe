<?php

namespace Paymenter\Extensions\Gateways\AeStripe;

/** Bound the ID lists in display queries and return matches by model ID in input order. */
final class DisplayBatch
{
    public const SIZE = 50;

    public static function read(iterable $models, callable $read): array
    {
        $result = [];
        foreach (collect($models)->keyBy('id')->chunk(self::SIZE) as $batch) {
            $rows = $read($batch);
            foreach ($batch as $id => $_) {
                if (isset($rows[$id])) $result[$id] = $rows[$id];
            }
        }
        return $result;
    }
}
