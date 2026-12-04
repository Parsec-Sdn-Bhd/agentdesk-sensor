<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Facts;

use AgentDesk\Sensor\Metrics\RequestKeys;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event as ScheduledTask;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Throwable;

/**
 * The three listeners of the facts collector (registered ONLY when `facts.enabled` is on and the sensor is keyed: off, there is no listener and no cost). Each is one `try/catch (Throwable)` that swallows everything,
 * reads only what the fact needs and writes one line through {@see FactsRecorder}:
 *  - a query: the statement TEXT and its time (never the values bound to it), only above the threshold, normalised here ({@see SqlNormaliser}), at most CAP_PER_WINDOW per process per window (the sampling and memory bound);
 *  - a scheduler event: the command SIGNATURE without arguments (or the declared label, or `closure`), its cron expression, the time it ran, its duration and its outcome;
 *  - an HTTP client event: the lower-case host NAME ({@see OutsideHost}), the duration and whether it failed (a connection failure or a 5xx); the hub's own host is excluded.
 */
final class FactsCapture
{
    public const CAP_PER_WINDOW = 20;

    /** A started task not finished (a crash) must not grow this forever. */
    private const MAX_STARTED = 100;

    private int $window = 0;

    private int $inWindow = 0;

    /** @var array<int, float> */
    private array $started = [];

    public function __construct(private readonly FactsRecorder $recorder, private readonly int $slowMs, private readonly ?string $hubHost, private readonly array $hostsAllow = []) {}

    public function query(QueryExecuted $query): void
    {
        try {
            if ($query->time < $this->slowMs) {
                return;
            }
            $window = FactsRecorder::windowOf(microtime(true));
            if ($window !== $this->window) {
                $this->window = $window;
                $this->inWindow = 0;
            }
            if ($this->inWindow >= self::CAP_PER_WINDOW) {
                return;
            }
            $this->inWindow++;
            $sql = SqlNormaliser::normalise($query->sql, $query->connection->getDriverName());
            $this->recorder->record('q', ['f' => SqlNormaliser::fingerprint($sql), 's' => $sql, 'ms' => (int) round($query->time), 'r' => $this->route()]);
        } catch (Throwable) {
            // Never into a query.
        }
    }

    public function starting(ScheduledTaskStarting $event): void
    {
        try {
            if (count($this->started) >= self::MAX_STARTED) {
                $this->started = [];
            }
            $this->started[spl_object_id($event->task)] = microtime(true);
        } catch (Throwable) {
            // Never into the scheduler.
        }
    }

    public function finished(ScheduledTaskFinished $event): void
    {
        $exit = $event->task->exitCode;
        $this->job($event->task, is_int($exit) && $exit !== 0 ? 'failed' : 'ok', (int) round($event->runtime * 1000));
    }

    public function failed(ScheduledTaskFailed $event): void
    {
        $this->job($event->task, 'failed', null);
    }

    public function skipped(ScheduledTaskSkipped $event): void
    {
        $this->job($event->task, 'skipped', 0);
    }

    public function response(ResponseReceived $event): void
    {
        $total = $event->response->handlerStats()['total_time'] ?? null;
        $seconds = is_numeric($total) ? (float) $total : 0.0;
        $this->call($event->request->url(), (int) round($seconds * 1000), $event->response->status() >= 500);
    }

    public function connectionFailed(ConnectionFailed $event): void
    {
        $this->call($event->request->url(), 0, true);
    }

    /** The hub's own host (normalised: lower case, no trailing dot, no port) and its collapsed form: the sensor's own calls are never an outside service. */
    private function isHub(string $host): bool
    {
        if ($this->hubHost === null) {
            return false;
        }

        return $host === $this->hubHost || $host === OutsideHost::of('https://'.$this->hubHost.'/');
    }

    private function call(string $url, int $ms, bool $error): void
    {
        try {
            $host = OutsideHost::of($url, $this->hostsAllow);
            if ($host === null || $this->isHub($host)) {
                return;
            }
            $this->recorder->record('h', ['h' => $host, 'ms' => max(0, min(FactsSchema::MAX_MS, $ms)), 'e' => $error ? 1 : 0]);
        } catch (Throwable) {
            // Never into the host's HTTP call.
        }
    }

    private function job(ScheduledTask $task, string $outcome, ?int $ms): void
    {
        try {
            $id = spl_object_id($task);
            $began = $this->started[$id] ?? null;
            unset($this->started[$id]);
            $ms ??= $began === null ? 0 : (int) round((microtime(true) - $began) * 1000);
            $name = self::nameOf($task);
            $cron = $task->expression;
            $this->recorder->record('j', ['n' => $name, 'c' => $cron, 'at' => (int) ($began ?? microtime(true)), 'ms' => max(0, $ms), 'o' => $outcome]);
        } catch (Throwable) {
            // Never into the scheduler.
        }
    }

    /** The command signature WITHOUT arguments, or the declared label (`->name()`), or `closure`; never an argument, an option or a shell line. */
    public static function nameOf(ScheduledTask $task): string
    {
        $label = $task->description;
        if (is_string($label) && $label !== '') {
            return preg_match(FactsSchema::JOB_NAME, $label) === 1 ? $label : 'task'; // a declared label of an odd shape is not sent
        }
        if ($task instanceof CallbackEvent) {
            return 'closure';
        }
        // `'/usr/bin/php' 'artisan' name ...`: the php binary, then artisan, then the signature; any other shell line is just `command`.
        if (preg_match('/^(?:\'[^\']*php[0-9.]*\'|"[^"]*php[0-9.]*"|\S*php[0-9.]*)\s+[\'"]?artisan[\'"]?\s+([A-Za-z0-9_:.-]{1,100})(?:\s|$)/', (string) $task->command, $m) === 1) {
            return $m[1];
        }

        return 'command';
    }

    private function route(): ?string
    {
        try {
            $request = app()->bound('request') ? app('request') : null;
            $uri = $request?->route()?->uri();
            if (! is_string($uri)) {
                return null;
            }
            $template = RequestKeys::template($uri);

            return RequestKeys::route($template) ? $template : null;
        } catch (Throwable) {
            return null;
        }
    }
}
