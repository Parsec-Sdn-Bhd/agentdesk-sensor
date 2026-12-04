<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

use AgentDesk\Sensor\Buffer\RingBuffer;
use AgentDesk\Sensor\Contracts\Counter;
use Closure;
use Throwable;

/**
 * Takes one reading of every monitor type and queues it as a metrics batch (never in a request: this runs from the scheduler, with
 * `withoutOverlapping`). Every collector runs inside its own try/catch, so a failing one costs its own metrics and a count
 * (`sampler_failures`), never the others, and a whole-run guard means nothing here can raise into the host. The total time budget is
 * checked between collectors.
 */
final class Sampler
{
    public const BUDGET_SECONDS = 5;

    public const FAILURES = 'sampler_failures';

    public const BUDGET_EXCEEDED = 'sampler_budget_exceeded';

    public const DROPPED = 'metrics_dropped';

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param  list<Collector>  $collectors
     * @param  Closure(): string  $hostScope
     * @param  Closure(): string  $dbScope
     */
    public function __construct(
        private readonly array $collectors,
        private readonly MetricBuffer $metrics,
        private readonly RingBuffer $events,
        private readonly Counter $counter,
        private readonly ?string $instance,
        private readonly Closure $hostScope,
        private readonly Closure $dbScope,
        ?Closure $clock = null,
        private readonly int $budgetSeconds = self::BUDGET_SECONDS,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public function sample(): void
    {
        $pending = null;
        try {
            $started = ($this->clock)();
            $at = MetricBatch::rfc($started);
            $samples = [];
            foreach ($this->collectors as $collector) {
                if (($this->clock)() - $started >= $this->budgetSeconds) {
                    $this->count(self::BUDGET_EXCEEDED);

                    break;
                }
                try {
                    foreach ($collector->collect() as [$metric, $subject, $value]) {
                        if (! MetricCatalog::has($metric)) {
                            continue;
                        }
                        $sample = ['metric' => $metric];
                        if ($subject !== null) {
                            $sample['subject'] = $subject;
                        }
                        $sample['scope'] = str_starts_with($metric, 'db.') ? ($this->dbScope)() : ($this->hostScope)();
                        $sample['value'] = $value;
                        $sample['sampled_at'] = $at;
                        $samples[] = $sample;
                    }
                } catch (Throwable) {
                    $this->count(self::FAILURES);
                }
            }
            if ($samples === []) {
                return;
            }
            // The drops move out of the counter into this batch (one locked step); until the buffer has the batch, a failure puts them back.
            $taken = $this->metrics->take();
            $pending = $taken;
            $batch = MetricBatch::build($samples, $this->instance, $taken, $at);
            if (MetricBatchSchema::errors($batch) !== []) {
                $this->count(self::FAILURES);

                return;
            }
            $queued = $this->metrics->offer($batch, $this->events);
            $pending = null;
            if (! $queued) {
                $this->count(self::DROPPED);
            }
        } catch (Throwable) {
            $this->count(self::FAILURES);
        } finally {
            $this->metrics->restore($pending);
        }
    }

    private function count(string $name): void
    {
        try {
            $this->counter->increment($name);
        } catch (Throwable) {
            // The counter must not become the outage.
        }
    }
}
