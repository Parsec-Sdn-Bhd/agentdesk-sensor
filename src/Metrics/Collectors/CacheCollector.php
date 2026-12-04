<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics\Collectors;

use AgentDesk\Sensor\Metrics\Collector;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class CacheCollector implements Collector
{
    public function collect(): array
    {
        $started = hrtime(true);
        try {
            $key = 'agentdesk-sensor:probe';
            Cache::put($key, 'x', 60);
            $ok = Cache::get($key) === 'x';
        } catch (Throwable) {
            return [['cache.reachable', null, 0]];
        }
        $ms = round((hrtime(true) - $started) / 1_000_000, 2);

        return $ok ? [['cache.reachable', null, 1], ['cache.latency_ms', null, $ms]] : [['cache.reachable', null, 0]];
    }
}
