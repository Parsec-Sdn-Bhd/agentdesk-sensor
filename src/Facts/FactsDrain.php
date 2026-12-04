<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Facts;

use AgentDesk\Sensor\Buffer\RingBuffer;
use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Contracts\FactsTransport;
use AgentDesk\Sensor\Sensor;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends the next facts document from the scheduled command. It follows the event flusher's schedule (a halted or backing-off sensor sends nothing) and never touches the event ring. One document is held in
 * `pending` until the hub answers: a 2xx removes it; a 429, 5xx or no answer keeps it for the next run; a 413 or 422 drops that document only (counted, one fixed local warning, no content); a 401 keeps it for the shared halt rule; a 404, 426 or any other 4xx (an older hub) discards it, counts `facts_rejected`, and the sensor
 * stops for a day ({@see FactsSupport}). Nothing throws and the host's error path never sees a facts failure; the one thing written to the host's log is a fixed line, once a day, when the hub drops a document (413, 422).
 */
final class FactsDrain
{
    public const REJECTED = 'facts_rejected';

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(
        private readonly FactsAggregator $aggregator,
        private readonly FactsTransport $transport,
        private readonly FactsSupport $support,
        private readonly RingBuffer $events,
        private readonly Counter $counter,
        private readonly string $pendingPath,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public function drain(): void
    {
        try {
            $state = $this->events->state();
            if ($state['halted_version'] === Sensor::VERSION || ($this->clock)() < $state['next_attempt_at'] || ! $this->support->allowed()) {
                return;
            }
            $doc = $this->pending() ?? $this->aggregator->next($this->support->heartbeatDue(), $this->support->lastHealth());
            if ($doc === null) {
                return;
            }
            $this->keep($doc);
            $status = $this->transport->sendFacts($doc)->status;
            if ($status >= 200 && $status < 300) {
                @unlink($this->pendingPath);
                $codes = $doc['health']['codes'] ?? null;
                $this->support->sent(is_array($codes) ? array_values(array_filter($codes, 'is_string')) : null);
            } elseif ($status === 413 || $status === 422) {
                // The hub refused THIS document: drop it only, count it, say so once locally with no content, and keep sending.
                @unlink($this->pendingPath);
                $this->counter->increment(self::REJECTED);
                if (! $this->support->warned()) {
                    Log::warning('AgentDesk sensor: the hub refused a facts document and it was dropped.');
                }
            } elseif ($status === 401) {
                // A refused key: the shared halt rule (the flusher's) owns the stop; until it speaks keep the document and ask again in an hour, not every minute.
                $this->support->backoff(3600);
            } elseif ($status !== 0 && $status !== 429 && $status < 500) {
                @unlink($this->pendingPath);
                $this->counter->increment(self::REJECTED);
                $this->support->refused();
            }
        } catch (Throwable) {
            // Never into the host.
        }
    }

    /** @return array<string, mixed>|null */
    private function pending(): ?array
    {
        $doc = json_decode((string) @file_get_contents($this->pendingPath), true);
        if (is_array($doc) && FactsSchema::errors($doc) === []) {
            return $doc;
        }
        @unlink($this->pendingPath);

        return null;
    }

    /** @param  array<string, mixed>  $doc */
    private function keep(array $doc): void
    {
        $dir = dirname($this->pendingPath);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }
        @file_put_contents($this->pendingPath, (string) json_encode($doc, JSON_UNESCAPED_SLASHES));
    }
}
