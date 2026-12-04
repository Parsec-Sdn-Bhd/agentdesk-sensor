<?php

declare(strict_types=1);

namespace AgentDesk\Sensor;

use AgentDesk\Sensor\Buffer\ClosingReport;
use AgentDesk\Sensor\Buffer\CountsReport;
use AgentDesk\Sensor\Buffer\Flusher;
use AgentDesk\Sensor\Buffer\ReportBuffer;
use AgentDesk\Sensor\Buffer\ReportDrain;
use AgentDesk\Sensor\Buffer\RingBuffer;
use AgentDesk\Sensor\Capture\Breadcrumbs\BreadcrumbRing;
use AgentDesk\Sensor\Capture\CaptureException;
use AgentDesk\Sensor\Capture\Pipeline;
use AgentDesk\Sensor\Capture\RecordsRequests;
use AgentDesk\Sensor\Console\DoctorCommand;
use AgentDesk\Sensor\Console\FactsCommand;
use AgentDesk\Sensor\Console\FlushCommand;
use AgentDesk\Sensor\Console\SampleCommand;
use AgentDesk\Sensor\Console\VerifyCommand;
use AgentDesk\Sensor\Contracts\AttachmentRelayTransport;
use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Contracts\FactsTransport;
use AgentDesk\Sensor\Contracts\MetricsTransport;
use AgentDesk\Sensor\Contracts\RelayTransport;
use AgentDesk\Sensor\Contracts\ReportTransport;
use AgentDesk\Sensor\Contracts\Sink;
use AgentDesk\Sensor\Contracts\Transport;
use AgentDesk\Sensor\Counters\FileCounter;
use AgentDesk\Sensor\Facts\FactsAggregator;
use AgentDesk\Sensor\Facts\FactsCapture;
use AgentDesk\Sensor\Facts\FactsDrain;
use AgentDesk\Sensor\Facts\FactsRecorder;
use AgentDesk\Sensor\Facts\FactsSupport;
use AgentDesk\Sensor\Facts\InstalledPackages;
use AgentDesk\Sensor\Facts\OutsideHost;
use AgentDesk\Sensor\Health\StoreHealth;
use AgentDesk\Sensor\Health\StoreWatch;
use AgentDesk\Sensor\Metrics\Collectors\CacheCollector;
use AgentDesk\Sensor\Metrics\Collectors\DatabaseCollector;
use AgentDesk\Sensor\Metrics\Collectors\DiskCollector;
use AgentDesk\Sensor\Metrics\Collectors\ErrorRateCollector;
use AgentDesk\Sensor\Metrics\Collectors\LoadCollector;
use AgentDesk\Sensor\Metrics\Collectors\MemoryCollector;
use AgentDesk\Sensor\Metrics\Collectors\QueueCollector;
use AgentDesk\Sensor\Metrics\Collectors\SchedulerCollector;
use AgentDesk\Sensor\Metrics\Collectors\WorkerCollector;
use AgentDesk\Sensor\Metrics\MetricBuffer;
use AgentDesk\Sensor\Metrics\MetricDrain;
use AgentDesk\Sensor\Metrics\MetricTargets;
use AgentDesk\Sensor\Metrics\RequestAggregator;
use AgentDesk\Sensor\Metrics\RequestRecorder;
use AgentDesk\Sensor\Metrics\RequestsSupport;
use AgentDesk\Sensor\Metrics\Sampler;
use AgentDesk\Sensor\Metrics\Scope;
use AgentDesk\Sensor\Scrub\PiiRulesStore;
use AgentDesk\Sensor\Scrub\Scrubber;
use AgentDesk\Sensor\Sinks\HttpSink;
use AgentDesk\Sensor\Sinks\NullSink;
use AgentDesk\Sensor\Transport\ContractMajors;
use AgentDesk\Sensor\Transport\HttpTransport;
use AgentDesk\Sensor\Widget\ConfigCache;
use AgentDesk\Sensor\Wire\EventEncoder;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Hooks the host's exception handler. The hook is a `reportable` callback that does not stop the
 * host's own reporters, and everything it does is inside a try/catch: the sensor never raises into the host's error
 * path (AC4). The Pipeline is resolved at report time, so a rebound Scrubber, Sink or Counter is the one used.
 */
final class SensorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/agentdesk-sensor.php', 'agentdesk-sensor');

        // The client's own PII rules: read from a file the flush refreshes; the capture path never asks the hub.
        $this->app->singleton(PiiRulesStore::class, fn ($app): PiiRulesStore => new PiiRulesStore($app->storagePath('agentdesk-sensor/pii-rules.json'), fn (): float => microtime(true)));
        $this->app->bind(Scrubber::class, fn ($app): Scrubber => new Scrubber(rules: $app->make(PiiRulesStore::class)->rules()));
        // Keyed (an endpoint and an API key configured): the write-ahead buffer and the transport. Not yet keyed: nothing is sent.
        $this->app->singleton(RingBuffer::class, fn ($app): RingBuffer => new RingBuffer($app['config']->get('agentdesk-sensor.buffer_path') ?: $app->storagePath('agentdesk-sensor/buffer')));
        $this->app->singleton(ContractMajors::class, fn ($app): ContractMajors => new ContractMajors($app->storagePath('agentdesk-sensor/contract-major.json'), (int) $app['config']->get('agentdesk-sensor.contract_major')));
        $this->app->singleton(Transport::class, fn ($app): Transport => new HttpTransport(
            (string) $app['config']->get('agentdesk-sensor.endpoint'),
            (string) $app['config']->get('agentdesk-sensor.api_key'),
            (int) $app['config']->get('agentdesk-sensor.contract_major'),
            $app->make(ContractMajors::class),
        ));
        // The widget relay: the same transport and key, a second buffer for the reports (a full one refuses, it never evicts).
        $this->app->singleton(RelayTransport::class, function ($app): RelayTransport {
            $transport = $app->make(Transport::class);

            return $transport instanceof RelayTransport ? $transport : new HttpTransport(
                (string) $app['config']->get('agentdesk-sensor.endpoint'),
                (string) $app['config']->get('agentdesk-sensor.api_key'),
                (int) $app['config']->get('agentdesk-sensor.contract_major'),
                $app->make(ContractMajors::class),
            );
        });
        $this->app->singleton(AttachmentRelayTransport::class, function ($app): AttachmentRelayTransport {
            $transport = $app->make(Transport::class);

            return $transport instanceof AttachmentRelayTransport ? $transport : new HttpTransport(
                (string) $app['config']->get('agentdesk-sensor.endpoint'),
                (string) $app['config']->get('agentdesk-sensor.api_key'),
                (int) $app['config']->get('agentdesk-sensor.contract_major'),
                $app->make(ContractMajors::class),
            );
        });
        $this->app->singleton(ReportBuffer::class, function ($app): ReportBuffer {
            $max = $app['config']->get('agentdesk-sensor.widget.report_buffer_max');

            return new ReportBuffer(
                ($app['config']->get('agentdesk-sensor.buffer_path') ?: $app->storagePath('agentdesk-sensor/buffer')).'/reports',
                max: is_int($max) && $max >= 1 && $max <= 10_000 ? $max : ReportBuffer::MAX_REPORTS,
            );
        });
        $this->app->singleton(ConfigCache::class, fn ($app): ConfigCache => new ConfigCache($app->storagePath('agentdesk-sensor/widget-config.json'), fn (): float => microtime(true)));
        // The closing buffer report needs a transport that can send it; a bound Transport that cannot sends events only.
        $this->app->singleton(Flusher::class, function ($app): Flusher {
            $buffer = $app->make(RingBuffer::class);
            $transport = $app->make(Transport::class);

            return new Flusher(
                $buffer,
                $transport,
                $app->make(Counter::class),
                ($app['config']->get('agentdesk-sensor.buffer_path') ?: $app->storagePath('agentdesk-sensor/buffer')).'/flush.lock',
                closing: $transport instanceof ReportTransport ? new ClosingReport($buffer, $transport, $app->make(Counter::class)) : null,
                reports: $transport instanceof RelayTransport ? new ReportDrain($app->make(ReportBuffer::class), $transport, $app->make(Counter::class)) : null,
                piiRules: $app->make(PiiRulesStore::class),
                counts: $transport instanceof ReportTransport ? new CountsReport($app->storagePath('agentdesk-sensor/counts-report.json'), $transport, $app->make(Counter::class)) : null,
            );
        });
        // The metrics sampler (sensor contract v4): its own bounded queue beside the ring buffer, never inside it.
        $this->app->singleton(MetricBuffer::class, fn ($app): MetricBuffer => new MetricBuffer($app->storagePath('agentdesk-sensor/metrics')));
        $this->app->singleton(Sampler::class, function ($app): Sampler {
            $instance = $app['config']->get('agentdesk-sensor.metrics.instance');
            // What the install names: queues by name, mounts as name=path (the NAME is the subject). A bad entry is dropped and counted.
            [$queues, $badQueues] = MetricTargets::queues($app['config']->get('agentdesk-sensor.metrics.queues'));
            [$mounts, $badMounts] = MetricTargets::mounts($app['config']->get('agentdesk-sensor.metrics.mounts'), $app->basePath());
            for ($i = $badQueues + $badMounts; $i > 0; $i--) {
                $app->make(Counter::class)->increment(Sampler::FAILURES);
            }
            $dbHost = $app['config']->get('database.connections.'.$app['config']->get('database.default').'.host');

            return new Sampler(
                [
                    new QueueCollector($app, $queues), new WorkerCollector, new SchedulerCollector, new CacheCollector,
                    new ErrorRateCollector($app->make(Counter::class), $app->storagePath('agentdesk-sensor/error-rate.json'), fn (): float => microtime(true)),
                    new LoadCollector, new MemoryCollector, new DiskCollector($mounts), new DatabaseCollector,
                ],
                $app->make(MetricBuffer::class),
                $app->make(RingBuffer::class),
                $app->make(Counter::class),
                is_string($instance) && $instance !== '' ? $instance : null,
                fn (): string => Scope::host(),
                fn (): string => Scope::database(is_string($dbHost) ? $dbHost : null),
            );
        });
        // the request path appends to window files here; the sampler's command folds the closed ones into `requests` batches.
        $this->app->singleton(RequestRecorder::class, fn ($app): RequestRecorder => new RequestRecorder($app->storagePath('agentdesk-sensor/requests'), $app->make(Counter::class)));
        $this->app->singleton(RequestsSupport::class, fn ($app): RequestsSupport => new RequestsSupport($app->storagePath('agentdesk-sensor/requests-support.json')));
        $this->app->singleton(RequestAggregator::class, function ($app): RequestAggregator {
            $instance = $app['config']->get('agentdesk-sensor.metrics.instance');
            $host = parse_url((string) $app['config']->get('app.url'), PHP_URL_HOST);

            return new RequestAggregator(
                $app->make(RequestRecorder::class), $app->make(MetricBuffer::class), $app->make(RingBuffer::class), $app->make(Counter::class), $app->make(RequestsSupport::class),
                is_string($instance) && $instance !== '' ? $instance : null,
                is_string($host) ? strtolower($host) : null,
            );
        });
        $this->app->singleton(MetricDrain::class, fn ($app): MetricDrain => new MetricDrain(
            $app->make(MetricBuffer::class),
            $app->make(MetricsTransport::class),
            $app->make(RingBuffer::class),
            $app->make(Counter::class),
            requests: $app->make(RequestsSupport::class),
        ));
        $this->app->singleton(MetricsTransport::class, function ($app): MetricsTransport {
            $transport = $app->make(Transport::class);

            return $transport instanceof MetricsTransport ? $transport : new HttpTransport(
                (string) $app['config']->get('agentdesk-sensor.endpoint'),
                (string) $app['config']->get('agentdesk-sensor.api_key'),
                (int) $app['config']->get('agentdesk-sensor.contract_major'),
                $app->make(ContractMajors::class),
            );
        });
        // whether THIS user can use the disk store (php-fpm and the scheduler must share it).
        $this->app->singleton(StoreHealth::class, fn ($app): StoreHealth => new StoreHealth($app->storagePath('agentdesk-sensor')));
        $this->app->singleton(StoreWatch::class, fn ($app): StoreWatch => new StoreWatch($app->make(StoreHealth::class), $app->make(Counter::class), $app->storagePath('agentdesk-sensor')));
        // App facts: its own window files, support memory and pending document, beside and never inside the metric queue.
        $this->app->singleton(FactsRecorder::class, fn ($app): FactsRecorder => new FactsRecorder($app->storagePath('agentdesk-sensor/facts'), $app->make(Counter::class)));
        $this->app->singleton(FactsSupport::class, fn ($app): FactsSupport => new FactsSupport($app->storagePath('agentdesk-sensor/facts-support.json')));
        $this->app->singleton(FactsAggregator::class, function ($app): FactsAggregator {
            $instance = $app['config']->get('agentdesk-sensor.metrics.instance');
            $release = $app['config']->get('agentdesk-sensor.release_version');

            return new FactsAggregator($app->make(FactsRecorder::class), function () use ($app, $release): array {
                $versions = ['php' => PHP_VERSION, 'framework' => $app->version()];
                if (is_string($release) && preg_match('/^[A-Za-z0-9._+~-]{1,64}$/D', $release) === 1) {
                    $versions['app'] = $release;
                }

                return $versions;
            }, is_string($instance) && $instance !== '' && preg_match(Metrics\MetricBatchSchema::IDENTIFIER, $instance) === 1 ? $instance : null, null, self::hostsAllow($app['config']->get('agentdesk-sensor.facts.hosts_allow')), (bool) $app['config']->get('agentdesk-sensor.facts.packages', true) ? InstalledPackages::list(...) : null, fn (): array => $app->make(StoreHealth::class)->problems());
        });
        $this->app->singleton(FactsTransport::class, function ($app): FactsTransport {
            $transport = $app->make(Transport::class);

            return $transport instanceof FactsTransport ? $transport : new HttpTransport(
                (string) $app['config']->get('agentdesk-sensor.endpoint'),
                (string) $app['config']->get('agentdesk-sensor.api_key'),
                (int) $app['config']->get('agentdesk-sensor.contract_major'),
                $app->make(ContractMajors::class),
            );
        });
        $this->app->singleton(FactsDrain::class, fn ($app): FactsDrain => new FactsDrain(
            $app->make(FactsAggregator::class), $app->make(FactsTransport::class), $app->make(FactsSupport::class), $app->make(RingBuffer::class), $app->make(Counter::class),
            $app->storagePath('agentdesk-sensor/facts-pending.json'),
        ));
        // Overridable (a test, a host that knows better): whether the SAPI detaches the client before `terminating` runs.
        $this->app->bind('agentdesk-sensor.detaches', fn (): \Closure => HttpSink::detachesClient(...));
        $this->app->bind(Sink::class, fn ($app): Sink => $app['config']->get('agentdesk-sensor.endpoint') && $app['config']->get('agentdesk-sensor.api_key')
            ? new HttpSink($app->make(RingBuffer::class), $app->make(Flusher::class), $app->make(Counter::class), fn (\Closure $callback) => $app->terminating($callback), $app->make('agentdesk-sensor.detaches'))
            : new NullSink);
        $this->app->singleton(Counter::class, fn ($app): Counter => new FileCounter($app->storagePath('agentdesk-sensor/counters.json')));
        $this->app->bind(Pipeline::class, fn ($app): Pipeline => new Pipeline(
            new CaptureException,
            $app->make(Scrubber::class),
            new EventEncoder(self::stringOrNull($app['config']->get('agentdesk-sensor.release_commit'))),
            $app->make(Sink::class),
            $app->make(Counter::class),
            (string) ($app['config']->get('agentdesk-sensor.environment') ?? $app->environment()),
            $app['config']->get('agentdesk-sensor.release_version'),
            $app->basePath(),
            $app->make(BreadcrumbRing::class),
            self::stringOrNull($app['config']->get('agentdesk-sensor.metrics.instance')),
            self::stringOrNull($app['config']->get('agentdesk-sensor.fingerprint_key')),
        ));
        $this->app->singleton(BreadcrumbRing::class, fn (): BreadcrumbRing => new BreadcrumbRing);
    }

    /** @return list<string> the install's vouched-for outside hosts: valid names only, at most 50 */
    private static function hostsAllow(mixed $value): array
    {
        $names = is_array($value) ? $value : explode(',', is_string($value) ? $value : '');
        $out = [];
        foreach ($names as $name) {
            $name = strtolower(trim((string) $name));
            if (OutsideHost::valid($name) && ! str_starts_with($name, '*.')) {
                $out[] = $name;
            }
        }

        return array_slice(array_values(array_unique($out)), 0, 50);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    public function boot(): void
    {
        $this->bootScheduledFlush();
        $this->loadRoutesFrom(__DIR__.'/../routes/widget.php');
        try {
            if (! $this->app['config']->get('agentdesk-sensor.enabled', true)) {
                return;
            }
            $handler = $this->app->make(ExceptionHandler::class);
            if (! $handler instanceof Handler) {
                return;
            }
            $handler->reportable(function (Throwable $e): void {
                try {
                    $request = $this->app->bound('request') ? $this->app->make('request') : null;
                    $this->app->make(Pipeline::class)->handle($e, $this->app->runningInConsole() && ! $this->app->runningUnitTests() ? null : $request);
                } catch (Throwable) {
                    // Never into the host's error path.
                }
            });
        } catch (Throwable) {
            // A host whose handler cannot be hooked runs without the sensor, not without itself.
        }
    }

    /** The scheduler's per-minute retry; the host must run `schedule:run` for buffered events to leave without a new error. */
    private function bootScheduledFlush(): void
    {
        try {
            if ($this->app->runningInConsole()) {
                $this->commands([FlushCommand::class, SampleCommand::class, FactsCommand::class, DoctorCommand::class, VerifyCommand::class]);
            }
            $this->bootMetrics();
            $this->bootBreadcrumbs();
            $this->bootFacts();
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('agentdesk-sensor:flush')->everyMinute()->withoutOverlapping(5);
                if ($this->metricsOn()) {
                    $schedule->command('agentdesk-sensor:sample')->everyMinute()->withoutOverlapping(5);
                }
                if ($this->factsOn()) {
                    $schedule->command('agentdesk-sensor:facts')->everyMinute()->withoutOverlapping(5);
                }
            });
        } catch (Throwable) {
            // A host whose scheduler cannot take the command runs without the retry, not without itself.
        }
    }

    /**
     * a request or job begins with the ring on only when the operator's flag file says so (one `is_file`); the query listener returns at once on an inactive ring. Never into the host's own path.
     */
    private function bootBreadcrumbs(): void
    {
        if (! (bool) $this->app['config']->get('agentdesk-sensor.enabled', true)) {
            return;
        }
        $begin = function (): void {
            try {
                $this->app->make(BreadcrumbRing::class)->begin($this->app->make(PiiRulesStore::class)->breadcrumbsEnabled());
            } catch (Throwable) {
                // Off, never an error.
            }
        };
        // The ring is also emptied and switched off when the unit of work ends (and between queue loops): an exception raised BEFORE routing in a long-lived worker must not find the previous request's shapes.
        $end = function (): void {
            try {
                $this->app->make(BreadcrumbRing::class)->begin(false);
            } catch (Throwable) {
                // Never into the host.
            }
        };
        $events = $this->app['events'];
        $events->listen(RouteMatched::class, $begin);
        $events->listen(JobProcessing::class, $begin);
        foreach ([RequestHandled::class, 'Laravel\Octane\Events\RequestTerminated', JobProcessed::class, Looping::class] as $over) {
            $events->listen($over, $end);
        }
        $events->listen(QueryExecuted::class, function (QueryExecuted $query): void {
            try {
                $ring = $this->app->make(BreadcrumbRing::class);
                if ($ring->active()) {
                    $ring->add($query->sql);
                }
            } catch (Throwable) {
                // Never into a query.
            }
        });
    }

    private function factsOn(): bool
    {
        $c = $this->app['config'];

        return (bool) $c->get('agentdesk-sensor.enabled', true) && (bool) $c->get('agentdesk-sensor.facts.enabled', false)
            && $c->get('agentdesk-sensor.endpoint') && $c->get('agentdesk-sensor.api_key');
    }

    /** App facts: the listeners exist ONLY when the install turned them on and keyed the sensor; off, nothing is registered and nothing runs. */
    private function bootFacts(): void
    {
        if (! $this->factsOn()) {
            return;
        }
        $slow = (int) $this->app['config']->get('agentdesk-sensor.facts.slow_query_ms', 500);
        $hub = parse_url((string) $this->app['config']->get('agentdesk-sensor.endpoint'), PHP_URL_HOST);
        $capture = new FactsCapture($this->app->make(FactsRecorder::class), max(50, min(60_000, $slow)), is_string($hub) ? rtrim(strtolower($hub), '.') : null, self::hostsAllow($this->app['config']->get('agentdesk-sensor.facts.hosts_allow')));
        $events = $this->app['events'];
        $events->listen(QueryExecuted::class, $capture->query(...));
        $events->listen(ScheduledTaskStarting::class, $capture->starting(...));
        $events->listen(ScheduledTaskFinished::class, $capture->finished(...));
        $events->listen(ScheduledTaskFailed::class, $capture->failed(...));
        $events->listen(ScheduledTaskSkipped::class, $capture->skipped(...));
        $events->listen(ResponseReceived::class, $capture->response(...));
        $events->listen(ConnectionFailed::class, $capture->connectionFailed(...));
    }

    private function metricsOn(): bool
    {
        $c = $this->app['config'];

        return (bool) $c->get('agentdesk-sensor.enabled', true) && (bool) $c->get('agentdesk-sensor.metrics.enabled', true)
            && $c->get('agentdesk-sensor.endpoint') && $c->get('agentdesk-sensor.api_key');
    }

    /** The worker heartbeat: a queue worker's loop writes one cache key, at most every 15 seconds, and a failure to write is the worker's own business, not an error. */
    private function bootMetrics(): void
    {
        if (! $this->metricsOn()) {
            return;
        }
        if ((bool) $this->app['config']->get('agentdesk-sensor.requests.enabled', true) && (! $this->app->runningInConsole() || $this->app->runningUnitTests())) {
            // a global TERMINABLE middleware; its work is after the response and never throws.
            $kernel = $this->app->make(Kernel::class);
            if ($kernel instanceof HttpKernel) {
                $kernel->pushMiddleware(RecordsRequests::class);
            }
        }
        $last = 0.0;
        $this->app['events']->listen(Looping::class, function () use (&$last): void {
            try {
                $now = microtime(true);
                if ($now - $last >= 15) {
                    $last = $now;
                    Cache::put(WorkerCollector::KEY, (int) $now, 600);
                }
            } catch (Throwable) {
                // Never into the worker loop.
            }
        });
    }
}
