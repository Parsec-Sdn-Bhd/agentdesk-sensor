<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics\Collectors;

use AgentDesk\Sensor\Metrics\Collector;

/** The configured mounts, each as `name => path`. The subject is the NAME, never the path. A mount that cannot be read is left out. */
final class DiskCollector implements Collector
{
    /** @param  string|array<string, string>  $mounts  one path (the name is `app`) or `name => path` */
    public function __construct(private readonly string|array $mounts) {}

    public function collect(): array
    {
        $out = [];
        foreach (is_string($this->mounts) ? ['app' => $this->mounts] : $this->mounts as $name => $path) {
            $total = @disk_total_space($path);
            $free = @disk_free_space($path);
            if ($total === false || $free === false) {
                continue;
            }
            $out[] = ['disk.used_bytes', (string) $name, (int) ($total - $free)];
            $out[] = ['disk.free_bytes', (string) $name, (int) $free];
        }

        return $out;
    }
}
