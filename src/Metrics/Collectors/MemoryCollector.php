<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics\Collectors;

use AgentDesk\Sensor\Metrics\Collector;

/** Linux only (/proc/meminfo; the container's own limit when a cgroup v2 limit is set). Elsewhere nothing is reported. */
final class MemoryCollector implements Collector
{
    public function __construct(private readonly string $meminfo = '/proc/meminfo', private readonly string $cgroupDir = '/sys/fs/cgroup') {}

    public function collect(): array
    {
        $max = trim((string) @file_get_contents("{$this->cgroupDir}/memory.max"));
        $current = trim((string) @file_get_contents("{$this->cgroupDir}/memory.current"));
        if (ctype_digit($max) && ctype_digit($current)) {
            return [['memory.used_bytes', null, (int) $current], ['memory.total_bytes', null, (int) $max]];
        }
        $info = (string) @file_get_contents($this->meminfo);
        if (preg_match('/^MemTotal:\s+(\d+) kB/m', $info, $t) !== 1 || preg_match('/^MemAvailable:\s+(\d+) kB/m', $info, $a) !== 1) {
            return [];
        }

        return [['memory.used_bytes', null, ((int) $t[1] - (int) $a[1]) * 1024], ['memory.total_bytes', null, (int) $t[1] * 1024]];
    }
}
