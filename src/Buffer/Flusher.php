<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Buffer;

use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Contracts\RelayTransport;
use AgentDesk\Sensor\Contracts\Transport;
use AgentDesk\Sensor\Scrub\PiiRulesStore;
use AgentDesk\Sensor\Sensor;
use AgentDesk\Sensor\Transport\HttpTransport;
use AgentDesk\Sensor\Wire\EventEncoder;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Drains the buffer to the hub, oldest first, with each event's own `occurred_at` (it was stored encoded, never
 * rewritten). It runs after the host's response and from the scheduler, never inside a request that is still being
 * answered, and is bounded: at most BATCH events a request (the hub's per-request cap) and a time budget a run.
 *
 * Statuses: 2xx delivers the batch except the indices the hub names as rejected (`data.errors`), which are
 * discarded and counted; 422 means the whole batch was refused (discard and count it); 413 halves the batch and a single
 * event that is too large is discarded and counted; 429, 408, 5xx and no answer keep the events and back off (honouring
 * Retry-After up to the cap); 401 and 403 keep them, raise an alarm once and probe at the backed-off cadence; 426 stops
 * sending until the sensor's version changes, with an alarm once; any other 4xx discards and counts the batch.
 */
final class Flusher
{
    /** The ingest contract's cap: at most 100 events a request (more is a 422 malformed_payload). */
    public const BATCH = 100;

    /** After the host's response: a few batches, so a worker is not held for long. */
    public const AFTER_RESPONSE_BUDGET_SECONDS = 10;

    /** From the scheduler's command: it runs alone, once a minute. */
    public const COMMAND_BUDGET_SECONDS = 50;

    public const REJECTED = 'rejected_events';

    public const UPGRADE_REQUIRED = 'upgrade_required';

    private bool $scheduled = false;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var Closure(string): void */
    private readonly Closure $alarm;

    /**
     * @param  Closure(): float|null  $clock
     * @param  Closure(): float|null  $random  [0, 1] for the jitter; the Backoff default when null
     * @param  Closure(string): void|null  $alarm  receives the alarm's message; the host's log (critical) by default
     */
    public function __construct(
        private readonly RingBuffer $buffer,
        private readonly Transport $transport,
        private readonly Counter $counter,
        private readonly string $lockPath,
        ?Closure $clock = null,
        private readonly ?Closure $random = null,
        ?Closure $alarm = null,
        private readonly string $version = Sensor::VERSION,
        private readonly ?ClosingReport $closing = null,
        private readonly ?ReportDrain $reports = null,
        private readonly ?CountsReport $counts = null,
        private readonly ?PiiRulesStore $piiRules = null,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
        $this->alarm = $alarm ?? function (string $message): void {
            Log::critical($message);
        };
    }

    /**
     * Registers one flush for after the response. The flag is cleared when it runs, so a long-lived worker schedules the
     * next one too.
     *
     * @param  Closure(Closure): void  $afterResponse  the host's `terminating`
     */
    public function scheduleAfterResponse(Closure $afterResponse): void
    {
        if ($this->scheduled) {
            return;
        }
        $this->scheduled = true;
        $afterResponse(function (): void {
            $this->scheduled = false;
            try {
                $this->flushIfDue(self::AFTER_RESPONSE_BUDGET_SECONDS);
            } catch (Throwable) {
                // Never into the host.
            }
        });
    }

    /** Flushes if the schedule says it is time and the sensor is not stopped by a 426. */
    public function flushIfDue(int $budgetSeconds): void
    {
        $state = $this->buffer->state();
        if ($state['halted_version'] === $this->version || ($this->clock)() < $state['next_attempt_at']) {
            // Events are not due (or stopped by a 426); the widget reports keep their own schedule.
            if ($this->reports !== null) {
                $this->withLock($budgetSeconds, false);
            }

            return;
        }
        $this->flush($budgetSeconds);
    }

    public function flush(int $budgetSeconds): void
    {
        $this->withLock($budgetSeconds, true);
    }

    /** The one lock of a flush; the widget reports are drained on every path out of it, after the events (or alone when events are not due). */
    private function withLock(int $budgetSeconds, bool $events): void
    {
        $lock = @fopen($this->lockPath, 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        try {
            if ($events) {
                $this->flushEvents($budgetSeconds);
                $state = $this->buffer->state();
                // Same gate as the counts report: a halted or backing-off sensor adds no call that would wait for the same refusal.
                if ($this->piiRules !== null && $this->transport instanceof RelayTransport && $state['halted_version'] !== $this->version && ($this->clock)() >= $state['next_attempt_at']) {
                    $this->piiRules->refreshIfStale($this->transport); // the flush's own hub call; the capture path only reads the file
                }
            }
        } finally {
            try {
                $this->reports?->drain($budgetSeconds);
                // The hub answers events: a halted or backing-off sensor does not add a call that would wait for the same refusal.
                $state = $this->buffer->state();
                if ($state['halted_version'] !== $this->version && ($this->clock)() >= $state['next_attempt_at']) {
                    $this->counts?->send();
                }
            } catch (Throwable) {
                // Never into the host, and never into the events' lock release below.
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Runs under the flush lock. */
    private function flushEvents(int $budgetSeconds): void
    {
        $this->buffer->enforce();
        $this->closing?->startOfFlush();
        $started = ($this->clock)();
        $size = self::BATCH;
        $sent = false;
        while (! $sent || ($this->clock)() - $started + HttpTransport::TIMEOUT_SECONDS <= $budgetSeconds) {
            $entries = $this->buffer->peek($size);
            if ($entries === []) {
                $this->closeWindow();

                return;
            }
            $sent = true;
            $result = $this->transport->send((new EventEncoder)->batch(array_column($entries, 'event')));
            $ids = array_column($entries, 'id');
            $status = $result->status;
            if ($status >= 200 && $status < 300) {
                $this->delivered($ids, $result->body);
                $size = self::BATCH;
                if ($this->deferred($result->body)) {
                    return;
                }
            } elseif ($status === 413 && count($ids) > 1) {
                $size = intdiv(count($ids), 2);
            } elseif ($status === 422 || $status === 413 || ($status >= 400 && $status < 500 && ! in_array($status, [401, 403, 408, 426, 429], true))) {
                $this->discard($ids);
            } elseif ($status === 426) {
                $this->halt();

                return;
            } else {
                if (in_array($status, [401, 403], true)) {
                    $this->raise('unauthorized', 'AgentDesk sensor: the hub refused the API key (401/403); events are kept and retried.');
                }
                $this->backOff($result->retryAfter);

                return;
            }
        }
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, mixed>|null  $body  `{data: {accepted, rejected, errors: [{index, code}]}}`
     */
    private function delivered(array $ids, ?array $body): void
    {
        $rejected = [];
        // The receiver's envelope: {data: {accepted, rejected, errors: [{index, code}]}}.
        foreach ((array) ($body['data']['errors'] ?? []) as $error) {
            $index = is_array($error) ? ($error['index'] ?? null) : null;
            if (is_int($index) && isset($ids[$index])) {
                $rejected[$index] = $ids[$index];
            }
        }
        $this->buffer->acknowledge(array_values(array_diff_key($ids, $rejected)));
        $this->discard(array_values($rejected));
        $this->buffer->mutate(function (array &$meta): void {
            $meta['attempt'] = 0;
            $meta['next_attempt_at'] = 0.0;
            $meta['halted_version'] = null;
            $meta['alarms'] = [];
        });
    }

    /**
     * a 2xx whose `data.buffer_until` is a valid RFC 3339 UTC instant still ahead means the hub is in a maintenance window it has announced. What it accepted was acknowledged as usual; the sensor
     * makes its NEXT call at that instant or after the backoff cap, whichever is first (the cap is the existing 300 s), so it calls less often, never not at all, and the buffer drains within five minutes of the window's close. A value that is
     * not a string, not that format, or not in the future is ignored (the key is optional and an older hub never sends it).
     *
     * @param  array<string, mixed>|null  $body
     */
    private function deferred(?array $body): bool
    {
        $until = $body['data']['buffer_until'] ?? null;
        if (! is_string($until)) {
            return false;
        }
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $until, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if ($at === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return false;
        }
        $now = ($this->clock)();
        $wait = (float) $at->getTimestamp() - $now;
        if ($wait <= 0.0) {
            return false;
        }
        $this->buffer->mutate(function (array &$meta) use ($now, $wait): void {
            $meta['next_attempt_at'] = $now + min($wait, (float) Backoff::CAP_SECONDS);
        });

        return true;
    }

    /** @param  list<string>  $ids */
    private function discard(array $ids): void
    {
        $this->buffer->discard($ids);
        foreach ($ids as $unused) {
            $this->count(self::REJECTED);
        }
    }

    private function halt(): void
    {
        $this->count(self::UPGRADE_REQUIRED);
        $this->raise('upgrade_required', 'AgentDesk sensor: the hub requires a newer contract (426); sending is stopped until the sensor package is upgraded.');
        $version = $this->version;
        $this->buffer->mutate(function (array &$meta) use ($version): void {
            $meta['halted_version'] = $version;
        });
    }

    /**
     * The buffer is empty: the closing report (A3), if a failure window or an eviction is owed one. An answer that
     * is not a delivery is routed as an events answer is: 426 halts, 401/403 alarm, the rest back off.
     */
    private function closeWindow(): void
    {
        $result = $this->closing?->send();
        if ($result === null) {
            return;
        }
        if ($result->status === 426) {
            $this->halt();
        } else {
            if (in_array($result->status, [401, 403], true)) {
                $this->raise('unauthorized', 'AgentDesk sensor: the hub refused the API key (401/403); events are kept and retried.');
            }
            $this->backOff($result->retryAfter);
        }
    }

    private function backOff(?int $retryAfter): void
    {
        $this->closing?->openWindow();
        $now = ($this->clock)();
        $this->buffer->mutate(function (array &$meta) use ($now, $retryAfter): void {
            $meta['attempt'] = (int) $meta['attempt'] + 1;
            $delay = Backoff::delay((int) $meta['attempt'], $this->random);
            if ($retryAfter !== null) {
                $delay = max($delay, (float) min($retryAfter, Backoff::CAP_SECONDS));
            }
            $meta['next_attempt_at'] = $now + $delay;
        });
    }

    /** Raises an alarm once until a delivery succeeds. */
    private function raise(string $kind, string $message): void
    {
        $raised = false;
        $this->buffer->mutate(function (array &$meta) use ($kind, &$raised): void {
            if (! in_array($kind, $meta['alarms'], true)) {
                $meta['alarms'][] = $kind;
                $raised = true;
            }
        });
        if ($raised) {
            try {
                ($this->alarm)($message);
            } catch (Throwable) {
                // An alarm that cannot be raised must not become the outage.
            }
        }
    }

    private function count(string $name): void
    {
        try {
            $this->counter->increment($name);
        } catch (Throwable) {
            // The counter must not become the outage either.
        }
    }
}
