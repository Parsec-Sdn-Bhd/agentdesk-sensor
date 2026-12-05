<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics\Collectors;

use Illuminate\Support\Facades\Cache;
use RunResq\Sensor\Metrics\Collector;

/** The age of the last worker loop, from the key the `Looping` listener writes. No key, no sample: absent is not 0. */
final class WorkerCollector implements Collector
{
    public const KEY = 'runresq-sensor:worker-heartbeat';

    public function collect(): array
    {
        $at = Cache::get(self::KEY);

        return is_numeric($at) ? [['worker.heartbeat_age_seconds', null, max(0, time() - (int) $at)]] : [];
    }
}
