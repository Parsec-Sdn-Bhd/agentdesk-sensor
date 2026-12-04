<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

/**
 * The CLOSED list of metrics the sensor may send (sensor contract v4). A name outside it is refused by the schema, so a
 * collector cannot grow the payload by accident. Each metric belongs to one monitor type the hub files it under, and to a
 * scope family: `host` metrics say host|container, `db` metrics say co_located|remote.
 */
final class MetricCatalog
{
    public const HOST_SCOPES = ['host', 'container'];

    public const DB_SCOPES = ['co_located', 'remote'];

    /** @var array<string, array{type: string, scopes: list<string>}> */
    public const METRICS = [
        'queue.depth' => ['type' => 'queue', 'scopes' => self::HOST_SCOPES],
        'queue.oldest_job_age_seconds' => ['type' => 'queue', 'scopes' => self::HOST_SCOPES],
        'queue.failed_jobs' => ['type' => 'queue', 'scopes' => self::HOST_SCOPES],
        'worker.heartbeat_age_seconds' => ['type' => 'workers', 'scopes' => self::HOST_SCOPES],
        'scheduler.tick' => ['type' => 'scheduler', 'scopes' => self::HOST_SCOPES],
        'cache.reachable' => ['type' => 'cache', 'scopes' => self::HOST_SCOPES],
        'cache.latency_ms' => ['type' => 'cache', 'scopes' => self::HOST_SCOPES],
        'errors.per_minute' => ['type' => 'error_rate', 'scopes' => self::HOST_SCOPES],
        'load.1m' => ['type' => 'cpu_load', 'scopes' => self::HOST_SCOPES],
        'load.5m' => ['type' => 'cpu_load', 'scopes' => self::HOST_SCOPES],
        'load.15m' => ['type' => 'cpu_load', 'scopes' => self::HOST_SCOPES],
        'memory.used_bytes' => ['type' => 'memory', 'scopes' => self::HOST_SCOPES],
        'memory.total_bytes' => ['type' => 'memory', 'scopes' => self::HOST_SCOPES],
        'disk.used_bytes' => ['type' => 'disk', 'scopes' => self::HOST_SCOPES],
        'disk.free_bytes' => ['type' => 'disk', 'scopes' => self::HOST_SCOPES],
        // Host agent additions. The SCHEMA widens only: no sensor collector sends these (the host agent does, over the host route).
        'cpu.used_percent' => ['type' => 'cpu_usage', 'scopes' => self::HOST_SCOPES],
        'cpu.iowait_percent' => ['type' => 'cpu_usage', 'scopes' => self::HOST_SCOPES],
        'swap.used_percent' => ['type' => 'swap', 'scopes' => self::HOST_SCOPES],
        'load.per_core_1m' => ['type' => 'cpu_load', 'scopes' => self::HOST_SCOPES],
        'filesystem.used_percent' => ['type' => 'disk', 'scopes' => self::HOST_SCOPES],
        'filesystem.inodes_used_percent' => ['type' => 'disk', 'scopes' => self::HOST_SCOPES],
        'disk.read_bytes_per_s' => ['type' => 'disk_io', 'scopes' => self::HOST_SCOPES],
        'disk.write_bytes_per_s' => ['type' => 'disk_io', 'scopes' => self::HOST_SCOPES],
        'disk.busy_percent' => ['type' => 'disk_io', 'scopes' => self::HOST_SCOPES],
        'network.in_bytes_per_s' => ['type' => 'network', 'scopes' => self::HOST_SCOPES],
        'network.out_bytes_per_s' => ['type' => 'network', 'scopes' => self::HOST_SCOPES],
        'db.ping_ms' => ['type' => 'db_health', 'scopes' => self::DB_SCOPES],
        'db.connections' => ['type' => 'db_health', 'scopes' => self::DB_SCOPES],
        'db.size_bytes' => ['type' => 'db_health', 'scopes' => self::DB_SCOPES],
    ];

    public static function has(string $metric): bool
    {
        return isset(self::METRICS[$metric]);
    }
}
