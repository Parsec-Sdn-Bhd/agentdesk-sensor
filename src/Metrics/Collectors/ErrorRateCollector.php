<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics\Collectors;

use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Metrics\Collector;
use Closure;

/** Captured errors per minute: the change in the capture counter since the last sample. The first sample has no baseline and reports nothing. */
final class ErrorRateCollector implements Collector
{
    public function __construct(private readonly Counter $counter, private readonly string $statePath, private readonly Closure $clock) {}

    public function collect(): array
    {
        $now = ($this->clock)();
        $value = $this->counter->value('captured_events');
        $prev = json_decode((string) @file_get_contents($this->statePath), true);
        @file_put_contents($this->statePath, json_encode(['at' => $now, 'value' => $value]));
        if (! is_array($prev) || ! is_numeric($prev['at'] ?? null) || ! is_int($prev['value'] ?? null) || $now - (float) $prev['at'] < 1 || $value < $prev['value']) {
            return [];
        }

        return [['errors.per_minute', null, round(($value - $prev['value']) / (($now - (float) $prev['at']) / 60), 2)]];
    }
}
