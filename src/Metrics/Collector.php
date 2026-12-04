<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

/** One monitor type's reading. It may throw: the Sampler isolates it. A metric it cannot read is left out, never reported as 0. */
interface Collector
{
    /** @return list<array{0: string, 1: ?string, 2: int|float}> [metric, subject, value] */
    public function collect(): array;
}
