<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Buffer;

use AgentDesk\Sensor\Capture\Pipeline;
use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Contracts\ReportTransport;
use AgentDesk\Sensor\Widget\RelayController;
use Illuminate\Support\Str;
use Throwable;

/**
 * tells the hub, on the `buffer-report` call the sensor already makes, how many events it could not deliver (`undelivered_count`), how many values it redacted whole on a scrub failure (`redacted_count`), how many widget reports the relay could not capture
 * (`capture_failed_reports`) and how many it acknowledged and then discarded because the hub refused them at drain (`discarded_reports`),
 * so an operator can see a client application losing reporters' reports. The local counters only ever rise; this keeps what was already
 * reported and sends the difference, under one `report_id` kept until the hub takes it (a retry is the same report; the hub records it once).
 *
 * A field is sent only when non-zero. A 2xx clears the slot; a refusal of the report itself (a 4xx other than 401, 403, 408, 426, 429) discards it
 * and counts it in a counter this class never reports (no loop against a hub that cannot take the field); every other failure keeps it for the
 * next flush. It never throws. If the host's disk is gone the slot cannot be written either: the relay's log line is then the only trace.
 */
final class CountsReport
{
    public const REFUSED = 'counts_reports_refused';

    /** counter name => the wire field */
    public const FIELDS = [
        RelayController::CAPTURE_FAILED => 'capture_failed_count',
        ReportDrain::DISCARDED => 'rejected_count',
        Pipeline::DROPPED => 'undelivered_count', // events the sensor could not deliver
        Pipeline::REDACTED => 'redacted_count', // values redacted whole because scrubbing them failed
    ];

    /** The hub's `integer` ceiling. */
    private const MAX = 2147483647;

    public function __construct(
        private readonly string $path,
        private readonly ReportTransport $transport,
        private readonly Counter $counter,
    ) {}

    public function send(): void
    {
        try {
            $report = $this->slot();
            if ($report === null) {
                return;
            }
            $result = $this->transport->report(['report_id' => $report['report_id']] + $report['payload']);
            if ($result->status >= 200 && $result->status < 300) {
                $this->write(fn (array &$state) => $state['pending'] = null);
            } elseif ($result->status >= 400 && $result->status < 500 && ! in_array($result->status, [401, 403, 408, 426, 429], true)) {
                $this->write(fn (array &$state) => $state['pending'] = null);
                $this->counter->increment(self::REFUSED);
            }
        } catch (Throwable) {
            // Never into the host, and never into the flush.
        }
    }

    /** @return array{report_id: string, payload: array<string, int>}|null the report owed, opening one from the counters' new increments */
    private function slot(): ?array
    {
        $report = null;
        $this->write(function (array &$state) use (&$report): void {
            if (is_array($state['pending'] ?? null)) {
                $report = $state['pending'];

                return;
            }
            $payload = [];
            foreach (self::FIELDS as $name => $field) {
                $value = $this->counter->value($name);
                $seen = (int) ($state['reported'][$name] ?? 0);
                $delta = $value >= $seen ? $value - $seen : $value;
                $state['reported'][$name] = $value;
                if ($delta > 0) {
                    $payload[$field] = min($delta, self::MAX);
                }
            }
            if ($payload !== []) {
                $report = $state['pending'] = ['report_id' => (string) Str::uuid7(), 'payload' => $payload];
            }
        });

        return $report;
    }

    /** @param  callable(array<string, mixed>): mixed  $change */
    private function write(callable $change): void
    {
        $dir = dirname($this->path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }
        $handle = @fopen($this->path, 'c+');
        if ($handle === false) {
            return;
        }
        try {
            if (flock($handle, LOCK_EX)) {
                $state = json_decode((string) stream_get_contents($handle), true);
                $state = is_array($state) ? $state : [];
                $change($state);
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, (string) json_encode($state));
                fflush($handle);
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
