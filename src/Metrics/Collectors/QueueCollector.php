<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics\Collectors;

use AgentDesk\Sensor\Metrics\Collector;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Support\Facades\DB;

final class QueueCollector implements Collector
{
    /** @param  list<string>  $queues  the queues to read; empty means the connection's configured queue, with the failed count of the whole failer as before */
    public function __construct(private readonly Application $app, private readonly array $queues = []) {}

    public function collect(): array
    {
        $config = $this->app['config'];
        $connection = (string) $config->get('queue.default');
        $configured = (string) ($config->get("queue.connections.$connection.queue") ?: 'default');
        $out = [];
        foreach ($this->queues === [] ? [$configured] : $this->queues as $queue) {
            $this->read($config, $connection, $queue, $this->queues !== [], $out);
        }

        return $out;
    }

    /** @param  list<array{0: string, 1: ?string, 2: int|float}>  $out */
    private function read(Repository $config, string $connection, string $queue, bool $perQueue, array &$out): void
    {
        if ($connection !== 'sync' && $connection !== 'null') {
            $out[] = ['queue.depth', $queue, (int) $this->app['queue']->connection($connection)->size($queue)];
        }
        if ($config->get("queue.connections.$connection.driver") === 'database') {
            $table = (string) $config->get("queue.connections.$connection.table", 'jobs');
            $oldest = DB::connection($config->get("queue.connections.$connection.connection"))->table($table)->where('queue', $queue)->min('created_at');
            if (is_numeric($oldest)) {
                $out[] = ['queue.oldest_job_age_seconds', $queue, max(0, time() - (int) $oldest)];
            }
        }
        $failer = $this->app['queue.failer'];
        if ($failer instanceof CountableFailedJobProvider) {
            $out[] = ['queue.failed_jobs', $queue, $perQueue ? $failer->count($connection, $queue) : $failer->count()];
        }
    }
}
