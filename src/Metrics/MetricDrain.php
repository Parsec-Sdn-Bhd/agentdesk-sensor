<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

use AgentDesk\Sensor\Buffer\RingBuffer;
use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Contracts\MetricsTransport;
use AgentDesk\Sensor\Sensor;
use Closure;
use Throwable;

/**
 * Sends queued metric batches, oldest first, from the flush command. It follows the event flusher's schedule (a halted or backing-off
 * sensor sends nothing) and never touches the event ring. A 2xx removes the batch (the `dropped` count it carried was moved into it when it was minted); a 429, 5xx or no
 * answer keeps it for the next run; a 426 (the hub's window has no major 4) drops it, counted as `metrics_dropped_contract`; any other 4xx (the hub does not take metrics yet, or refused the body) discards it and counts
 * `metrics_rejected`. Metrics are droppable: the bug-event path is unaffected by anything here.
 */
final class MetricDrain
{
    public const REJECTED = 'metrics_rejected';

    /** A hub whose contract window does not include 4 takes no metrics: the batch is dropped and counted under this name, and bug events are untouched. */
    public const CONTRACT = 'metrics_dropped_contract';

    private const PER_RUN = 10;

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(
        private readonly MetricBuffer $metrics,
        private readonly MetricsTransport $transport,
        private readonly RingBuffer $events,
        private readonly Counter $counter,
        ?Closure $clock = null,
        private readonly ?RequestsSupport $requests = null,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public function drain(): void
    {
        try {
            $state = $this->events->state();
            if ($state['halted_version'] === Sensor::VERSION || ($this->clock)() < $state['next_attempt_at']) {
                return;
            }
            foreach ($this->metrics->peek(self::PER_RUN) as ['name' => $name, 'batch' => $batch]) {
                $status = $this->transport->sendMetrics($batch)->status;
                $carriesRequests = array_key_exists('requests', $batch);
                if ($status >= 200 && $status < 300) {
                    $this->metrics->acknowledge($name);
                    if ($carriesRequests) {
                        $this->requests?->accepted();
                    }
                } elseif ($status === 426) {
                    $this->metrics->discard($name);
                    $this->counter->increment(self::CONTRACT);
                } elseif ($status === 0 || $status === 429 || $status >= 500) {
                    return;
                } else {
                    $this->metrics->discard($name);
                    $this->counter->increment(self::REJECTED);
                    if ($carriesRequests) {
                        // This hub does not take `requests` (an older hub, or it refused the body): no more request batches for an hour (RequestsSupport).
                        $this->requests?->refused();
                    }
                }
            }
        } catch (Throwable) {
            // Never into the host.
        }
    }
}
