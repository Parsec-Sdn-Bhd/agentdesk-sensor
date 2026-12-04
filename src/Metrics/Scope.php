<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

/** Where the sampler is running (host or container) and whether the database is on the same machine. Evidence only: /.dockerenv, cgroup, KUBERNETES_SERVICE_HOST, the DB host. */
final class Scope
{
    public static function host(): string
    {
        if (is_file('/.dockerenv') || (string) getenv('KUBERNETES_SERVICE_HOST') !== '') {
            return 'container';
        }
        $cgroup = is_readable('/proc/1/cgroup') ? (string) @file_get_contents('/proc/1/cgroup') : '';

        return preg_match('/docker|kubepods|containerd/', $cgroup) === 1 ? 'container' : 'host';
    }

    public static function database(?string $dbHost): string
    {
        $h = strtolower(trim((string) $dbHost));

        return in_array($h, ['', 'localhost', '127.0.0.1', '::1'], true) || str_starts_with($h, '/') ? 'co_located' : 'remote';
    }
}
