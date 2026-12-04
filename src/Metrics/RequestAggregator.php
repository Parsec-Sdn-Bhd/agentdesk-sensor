<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

use AgentDesk\Sensor\Buffer\RingBuffer;
use AgentDesk\Sensor\Contracts\Counter;
use Closure;
use Throwable;

/**
 * folds the CLOSED 5-minute window files the request path appended to ({@see RequestRecorder}) into `requests` metric batches. It runs from the sampler's scheduled command, never on a request.
 * A window is closed once its end plus {@see self::GRACE_SECONDS} has passed. The file is renamed to `.draining` first (atomic: a second runner finds nothing), folded to (route, class) -> bucket counts, each key
 * normalised and checked by {@see RequestKeys} (a refused key is counted, never sent), and sent as at most {@see self::MAX_BATCHES_PER_WINDOW} batches of {@see MetricBatchSchema::MAX_REQUESTS} entries through
 * the metric queue's own rules (the 50% pressure rule and the 120-batch cap are unchanged: a dropped batch is counted there). A window file older than the queue's batch life is deleted unread.
 */
final class RequestAggregator
{
    public const GRACE_SECONDS = RequestRecorder::CLOSE_GRACE_SECONDS;

    public const MAX_BATCHES_PER_WINDOW = 3;

    public const KEYS_REFUSED = 'requests_keys_refused';

    public const SERIES_DROPPED = 'requests_series_dropped';

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(
        private readonly RequestRecorder $recorder,
        private readonly MetricBuffer $metrics,
        private readonly RingBuffer $events,
        private readonly Counter $counter,
        private readonly RequestsSupport $support,
        private readonly ?string $instance,
        private readonly ?string $host,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public function drain(): void
    {
        try {
            $now = ($this->clock)();
            $this->recorder->drained($now);
            $dir = $this->recorder->dir();
            foreach (is_dir($dir) ? (@scandir($dir) ?: []) : [] as $name) {
                if (preg_match('/^\d+\.(log|draining)$/D', $name) !== 1) {
                    continue;
                }
                $start = $this->startOf("{$dir}/{$name}");
                if ($start === null || $now - $start > MetricBuffer::MAX_AGE_SECONDS + RequestRecorder::WINDOW_SECONDS) {
                    @unlink("{$dir}/{$name}"); // unreadable, or older than the queue's batch life: deleted unread
                } elseif ($start + RequestRecorder::WINDOW_SECONDS + self::GRACE_SECONDS <= $now) {
                    $this->window($dir, $name);
                }
            }
        } catch (Throwable) {
            // Never into the host.
        }
    }

    /** The window a slot file holds: its first line, `#<start>`. */
    private function startOf(string $file): ?int
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return null;
        }
        $first = fgets($handle, 32);
        fclose($handle);

        return is_string($first) && preg_match('/^#(\d+)\n$/D', $first, $m) === 1 ? (int) $m[1] : null;
    }

    private function window(string $dir, string $name): void
    {
        $draining = $dir.'/'.substr($name, 0, (int) strpos($name, '.')).'.draining';
        if (str_ends_with($name, '.log') && ! @rename("{$dir}/{$name}", $draining)) {
            return;
        }
        $start = $this->startOf($draining);
        if ($start === null) {
            @unlink($draining);

            return;
        }
        $series = [];
        $refused = [];
        $handle = @fopen($draining, 'rb');
        if ($handle === false) {
            return;
        }
        while (($line = fgets($handle)) !== false) {
            if ($line[0] === '#') {
                continue;
            }
            $parts = explode("\t", rtrim($line, "\n"));
            if (count($parts) !== 3 || ! ctype_digit($parts[2]) || (int) $parts[2] >= RequestBuckets::count()) {
                continue;
            }
            $route = RequestKeys::template($parts[0]);
            if (! RequestKeys::route($route) || ! in_array($parts[1], RequestKeys::STATUS_CLASSES, true)) {
                $refused[$parts[0]] = true;

                continue;
            }
            $series[$route."\t".$parts[1]] ??= array_fill(0, RequestBuckets::count(), 0);
            $series[$route."\t".$parts[1]][(int) $parts[2]]++;
        }
        fclose($handle);
        for ($i = count($refused); $i > 0; $i--) {
            $this->counter->increment(self::KEYS_REFUSED);
        }
        $at = MetricBatch::rfc((float) $start);
        $entries = [];
        foreach ($series as $key => $counts) {
            [$route, $class] = explode("\t", $key);
            $entries[] = ['route' => $route] + ($this->host !== null && RequestKeys::host($this->host) ? ['host' => $this->host] : []) + [
                'status_class' => $class, 'window_start' => $at, 'bucket_version' => RequestBuckets::VERSION, 'counts' => $counts];
        }
        $chunks = array_chunk($entries, MetricBatchSchema::MAX_REQUESTS);
        for ($i = count($chunks) - 1; $i >= self::MAX_BATCHES_PER_WINDOW; $i--) {
            for ($n = count($chunks[$i]); $n > 0; $n--) {
                $this->counter->increment(self::SERIES_DROPPED);
            }
        }
        if ($this->support->allowed()) {
            foreach (array_slice($chunks, 0, self::MAX_BATCHES_PER_WINDOW) as $chunk) {
                $this->offer($chunk);
            }
        }
        @unlink($draining);
    }

    /** @param  list<array<string, mixed>>  $entries */
    private function offer(array $entries): void
    {
        $taken = $this->metrics->take();
        $batch = MetricBatch::build([], $this->instance, $taken, MetricBatch::rfc(($this->clock)()), $entries);
        if (MetricBatchSchema::errors($batch) !== []) {
            $this->metrics->restore($taken);

            return;
        }
        // The drops moved into this batch; `offer` puts them back itself when it cannot queue it.
        $this->metrics->offer($batch, $this->events);
    }
}
