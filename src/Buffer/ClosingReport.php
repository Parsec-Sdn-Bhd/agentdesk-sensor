<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Buffer;

use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Contracts\ReportTransport;
use AgentDesk\Sensor\Transport\Result;
use Illuminate\Support\Str;
use Throwable;

/**
 * On the sensor: after an outage the hub is told, once, how many buffered events were drained and, if the
 * ring buffer evicted any, how many and over what window (`POST /ingest/v{n}/buffer-report`), so a gap is reported and never
 * silent. The drain itself is the Flusher's (oldest first, each event's own `occurred_at`).
 *
 * The report belongs to a FAILURE WINDOW, not to every flush (a healthy sensor delivers every event it buffers and has
 * nothing to report):
 * - the first failure opens the window: the pending-report slot is created with a fresh `report_id` (a UUIDv7) and the
 *   drained count restarts, so it counts only what is delivered after the failure; a healthy flush that finds no slot
 *   restarts the count, so ordinary traffic never accumulates into a report;
 * - once the buffer is empty the slot is filled from the buffer's own counters in ONE locked step (the drained count and
 *   the eviction count and window move into the slot and out of the counters), so a crash between the two loses nothing
 *   and counts nothing twice; a slot with nothing in it is dropped;
 * - the slot is then sent. The `report_id` never changes, so a retry after a lost answer is the same report and the hub
 *   records it once. 2xx clears the slot; 422 (the report itself is refused) discards and counts it; every other failure
 *   (no answer, 401/403, 408, 426, 429, 5xx) keeps it and is the Flusher's to back off or halt on.
 */
final class ClosingReport
{
    public const REJECTED = 'rejected_reports';

    public function __construct(
        private readonly RingBuffer $buffer,
        private readonly ReportTransport $transport,
        private readonly Counter $counter,
    ) {}

    /** At the start of a flush: with no failure window open and no backoff running, the drained count restarts. */
    public function startOfFlush(): void
    {
        if ($this->buffer->pendingReport() === null && (int) $this->buffer->state()['attempt'] === 0) {
            $this->buffer->resetDrainedCount();
        }
    }

    /** A failed send: the first one opens the window. */
    public function openWindow(): void
    {
        $this->buffer->mutate(function (array &$meta): void {
            if (! is_array($meta['pending_report'] ?? null)) {
                $meta['pending_report'] = ['report_id' => (string) Str::uuid7(), 'payload' => []];
                $meta['drained_count'] = 0;
            }
        });
    }

    /**
     * With the buffer empty: fills the slot, sends it and disposes of it as the answer says.
     *
     * @return Result|null the answer when the report must be retried or the hub cannot take it (the flusher routes it);
     *                     null when nothing was owed, or the report was delivered or discarded
     */
    public function send(): ?Result
    {
        // Nothing owed (the common, healthy case): no lock, no write.
        if ($this->buffer->pendingReport() === null && $this->buffer->overflow() === null) {
            return null;
        }
        $this->buffer->mutate(function (array &$meta): void {
            $pending = $meta['pending_report'] ?? null;
            // The window has an owner (a failure was seen) or the buffer evicted events with none open (a gap on its own).
            if (is_array($pending) && ($pending['payload'] ?? []) !== []) {
                return;
            }
            $overflow = (int) $meta['dropped_count'] > 0 && is_string($meta['window_start']) && is_string($meta['window_end']);
            $drained = (int) $meta['drained_count'];
            if (! is_array($pending) && ! $overflow) {
                return;
            }
            $payload = [];
            if ($drained > 0 && is_array($pending)) {
                $payload['drained_count'] = $drained;
            }
            if ($overflow) {
                $payload += ['dropped_count' => (int) $meta['dropped_count'], 'window_start' => $meta['window_start'], 'window_end' => $meta['window_end']];
            }
            if ($payload === []) {
                $meta['pending_report'] = null;
                $meta['drained_count'] = 0;

                return;
            }
            $meta['pending_report'] = ['report_id' => is_array($pending) ? $pending['report_id'] : (string) Str::uuid7(), 'payload' => $payload];
            $meta['drained_count'] = 0;
            $meta['dropped_count'] = 0;
            $meta['window_start'] = null;
            $meta['window_end'] = null;
        });

        $report = $this->buffer->pendingReport();
        if ($report === null || $report['payload'] === []) {
            return null;
        }
        try {
            $result = $this->transport->report(['report_id' => $report['report_id']] + $report['payload']);
        } catch (Throwable) {
            return new Result(0);
        }
        if ($result->status >= 200 && $result->status < 300) {
            $this->buffer->clearPendingReport();

            return null;
        }
        if ($result->status === 422 || ($result->status >= 400 && $result->status < 500 && ! in_array($result->status, [401, 403, 408, 426, 429], true))) {
            $this->buffer->clearPendingReport();
            $this->count();

            return null;
        }

        return $result;
    }

    private function count(): void
    {
        try {
            $this->counter->increment(self::REJECTED);
        } catch (Throwable) {
            // The counter must not become the outage.
        }
    }
}
