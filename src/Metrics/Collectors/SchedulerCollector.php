<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics\Collectors;

use AgentDesk\Sensor\Metrics\Collector;

/** Running at all is the reading: the sampler is a scheduled command, so the batch's arrival is the scheduler's tick. */
final class SchedulerCollector implements Collector
{
    public function collect(): array
    {
        return [['scheduler.tick', null, 1]];
    }
}
