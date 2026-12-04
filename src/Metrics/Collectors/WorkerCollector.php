<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics\Collectors;

use AgentDesk\Sensor\Metrics\Collector;
use Illuminate\Support\Facades\Cache;

/** The age of the last worker loop, from the key the `Looping` listener writes. No key, no sample: absent is not 0. */
final class WorkerCollector implements Collector
{
    public const KEY = 'agentdesk-sensor:worker-heartbeat';

    public function collect(): array
    {
        $at = Cache::get(self::KEY);

        return is_numeric($at) ? [['worker.heartbeat_age_seconds', null, max(0, time() - (int) $at)]] : [];
    }
}
