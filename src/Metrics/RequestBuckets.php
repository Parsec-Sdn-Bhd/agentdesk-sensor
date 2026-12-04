<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

/** the fixed, versioned latency bounds in ms. A COPY of the hub's `LatencyBuckets` (this package imports nothing from the hub); the hub's drift test asserts the two agree. */
final class RequestBuckets
{
    public const VERSION = 1;

    /** Upper bounds in ms, ascending; one more bucket than bounds (the open one). */
    public const BOUNDS_MS = [10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000];

    public static function count(): int
    {
        return count(self::BOUNDS_MS) + 1;
    }

    /** The zero-based bucket of a duration: the first bound that is >= it. */
    public static function indexOf(int $durationMs): int
    {
        foreach (self::BOUNDS_MS as $index => $bound) {
            if ($durationMs <= $bound) {
                return $index;
            }
        }

        return count(self::BOUNDS_MS);
    }
}
