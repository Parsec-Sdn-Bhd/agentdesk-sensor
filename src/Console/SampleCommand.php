<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Console;

use AgentDesk\Sensor\Health\StoreWatch;
use AgentDesk\Sensor\Metrics\RequestAggregator;
use AgentDesk\Sensor\Metrics\Sampler;
use Illuminate\Console\Command;

/** `agentdesk-sensor:sample`: the scheduler's metric reading (once a minute; the configured interval decides whether this minute takes one). */
final class SampleCommand extends Command
{
    protected $signature = 'agentdesk-sensor:sample';

    protected $description = 'Take one AgentDesk sensor metrics sample and queue it for the hub';

    public function handle(Sampler $sampler, RequestAggregator $requests, StoreWatch $watch): int
    {
        // before anything is drained, say (once an hour) if this user cannot use the store, and heal what is safe.
        $watch->run();
        // the closed request windows are folded every minute, whatever the sample interval is; it never throws.
        $requests->drain();
        $path = storage_path('agentdesk-sensor/last-sample');
        $interval = max(60, min(300, (int) config('agentdesk-sensor.metrics.interval', 60)));
        $last = is_file($path) ? (int) @file_get_contents($path) : 0;
        if (time() - $last < $interval - 5) {
            return self::SUCCESS;
        }
        @mkdir(dirname($path), 0775, true);
        @file_put_contents($path, (string) time());
        $sampler->sample();

        return self::SUCCESS;
    }
}
