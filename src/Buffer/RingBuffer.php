<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Buffer;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * The local ring buffer (A3): at most 10,000 events or 48 hours, whichever binds first, the
 * oldest evicted first. It is transient send state only (AC3): an entry is the wire event the pipeline built and the time
 * it was buffered, nothing else.
 *
 * One file per event, written to `tmp/` and renamed into `events/` under a name that sorts in push order
 * (`<microseconds><pid><random>`), so a push is one atomic write and takes NO lock: a bug event is never
 * dropped, and a lock that is held must not lose one (a counter may lose an increment; the buffer may not lose an event).
 * The cap and the age are enforced by whoever holds `meta.lock`: the flusher always, and a push at most once every
 * ENFORCE_INTERVAL_SECONDS and only if the lock is free (LOCK_NB). Between enforcements the buffer can exceed the cap by
 * the events pushed since. Eviction is the only way an event is lost on purpose; it is counted, with the window it
 * covers, for the overflow report (`overflow()`).
 *
 * `push()` never throws and returns false when the event could not be stored (a full disk, an unwritable path): the
 * caller counts it and carries on (AC4). `meta.json` is written by temp file and rename, so a read needs no lock.
 */
final class RingBuffer
{
    public const MAX_EVENTS = 10_000;

    public const MAX_AGE_SECONDS = 172_800;

    public const ENFORCE_INTERVAL_SECONDS = 2;

    /** A temp file this old is the debris of a process that died between write and rename. */
    private const STALE_TMP_SECONDS = 3600;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @param  Closure(): float|null  $clock  seconds since the epoch, `microtime(true)` by default */
    public function __construct(
        private readonly string $dir,
        ?Closure $clock = null,
        private readonly int $maxEvents = self::MAX_EVENTS,
        private readonly int $maxAgeSeconds = self::MAX_AGE_SECONDS,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    /** @param  array<string, mixed>  $event  a wire event (EventEncoder::event) */
    public function push(array $event): bool
    {
        try {
            if (! $this->ensureDirectories()) {
                return false;
            }
            $now = ($this->clock)();
            $name = sprintf('%016d%07d%s', (int) ($now * 1_000_000), (int) getmypid(), bin2hex(random_bytes(3)));
            $json = json_encode(['event' => $event, 'buffered_at' => self::rfc($now)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $tmp = "{$this->dir}/tmp/{$name}.tmp";
            if (@file_put_contents($tmp, $json) !== strlen($json) || ! @rename($tmp, "{$this->dir}/events/{$name}.json")) {
                @unlink($tmp);

                return false;
            }
        } catch (Throwable) {
            return false;
        }
        try {
            if ($now - (float) $this->state()['enforced_at'] >= self::ENFORCE_INTERVAL_SECONDS) {
                $this->mutate(function (array &$meta): void {
                    $this->enforceUnder($meta);
                }, false);
            }
        } catch (Throwable) {
            // Enforcement is the flusher's job too; a failure here loses nothing.
        }

        return true;
    }

    /**
     * The oldest events first, up to $max, each with the id `acknowledge()` takes.
     *
     * @return list<array{id: string, event: array<string, mixed>, buffered_at: string}>
     */
    public function peek(int $max): array
    {
        $entries = [];
        $corrupt = [];
        foreach (array_slice($this->names(), 0, max(0, $max)) as $name) {
            $decoded = json_decode(self::read("{$this->dir}/events/{$name}.json"), true);
            if (is_array($decoded) && is_array($decoded['event'] ?? null) && is_string($decoded['buffered_at'] ?? null)) {
                $entries[] = ['id' => $name, 'event' => $decoded['event'], 'buffered_at' => $decoded['buffered_at']];
            } else {
                $corrupt[] = $name;
            }
        }
        if ($corrupt !== []) {
            $this->mutate(function (array &$meta) use ($corrupt): void {
                foreach ($corrupt as $name) {
                    $this->evict($name, $meta);
                }
            });
        }

        return $entries;
    }

    /**
     * Removes the delivered events and counts them as drained.
     *
     * @param  list<string>  $ids
     */
    public function acknowledge(array $ids): void
    {
        $removed = 0;
        foreach ($ids as $id) {
            if (@unlink("{$this->dir}/events/{$id}.json")) {
                $removed++;
            }
        }
        if ($removed > 0) {
            $this->mutate(function (array &$meta) use ($removed): void {
                $meta['drained_count'] = (int) $meta['drained_count'] + $removed;
            });
        }
    }

    /**
     * Removes events the hub refused: they leave the buffer without counting as drained.
     *
     * @param  list<string>  $ids
     */
    public function discard(array $ids): void
    {
        foreach ($ids as $id) {
            @unlink("{$this->dir}/events/{$id}.json");
        }
    }

    /** Applies the cap and the age now, as the flusher does before it sends. */
    public function enforce(): void
    {
        $this->mutate(function (array &$meta): void {
            $this->enforceUnder($meta);
        });
    }

    /** @param  array<string, mixed>  $meta  held under `meta.lock` */
    private function enforceUnder(array &$meta): void
    {
        $names = $this->names();
        $now = ($this->clock)();
        $excess = max(0, count($names) - $this->maxEvents);
        foreach ($names as $i => $name) {
            // A maximum age: exactly 48 hours is still held, only strictly older is evicted (whole microseconds, so no float edge).
            $tooOld = (int) round($now * 1_000_000) - (int) substr($name, 0, 16) > $this->maxAgeSeconds * 1_000_000;
            if ($i >= $excess && ! $tooOld) {
                break;
            }
            $this->evict($name, $meta);
        }
        $meta['enforced_at'] = $now;
        foreach (glob("{$this->dir}/tmp/*.tmp") ?: [] as $stale) {
            if ($now - (int) @filemtime($stale) > self::STALE_TMP_SECONDS) {
                @unlink($stale);
            }
        }
    }

    /** The event cap this buffer enforces (the metrics' 50% pressure rule is measured against it). */
    public function capacity(): int
    {
        return $this->maxEvents;
    }

    public function count(): int
    {
        return count($this->names());
    }

    /** @return array{dropped_count: int, window_start: string, window_end: string}|null what eviction lost since the last report was acknowledged */
    public function overflow(): ?array
    {
        $meta = $this->state();
        if ((int) $meta['dropped_count'] === 0 || ! is_string($meta['window_start']) || ! is_string($meta['window_end'])) {
            return null;
        }

        return ['dropped_count' => (int) $meta['dropped_count'], 'window_start' => $meta['window_start'], 'window_end' => $meta['window_end']];
    }

    public function acknowledgeOverflow(): void
    {
        $this->mutate(function (array &$meta): void {
            $meta['dropped_count'] = 0;
            $meta['window_start'] = null;
            $meta['window_end'] = null;
        });
    }

    /** Events delivered since the count was last reset (never discards or evictions). */
    public function drainedCount(): int
    {
        return (int) $this->state()['drained_count'];
    }

    public function resetDrainedCount(): void
    {
        $this->mutate(function (array &$meta): void {
            $meta['drained_count'] = 0;
        });
    }

    /** @return array{report_id: string, payload: array<string, mixed>}|null the one report waiting to be sent, kept across restarts */
    public function pendingReport(): ?array
    {
        $pending = $this->state()['pending_report'];

        return is_array($pending) && is_string($pending['report_id'] ?? null) && is_array($pending['payload'] ?? null)
            ? ['report_id' => $pending['report_id'], 'payload' => $pending['payload']]
            : null;
    }

    /** @param  array{report_id: string, payload: array<string, mixed>}  $report */
    public function setPendingReport(array $report): void
    {
        $this->mutate(function (array &$meta) use ($report): void {
            $meta['pending_report'] = ['report_id' => $report['report_id'], 'payload' => $report['payload']];
        });
    }

    public function clearPendingReport(): void
    {
        $this->mutate(function (array &$meta): void {
            $meta['pending_report'] = null;
        });
    }

    /**
     * The send schedule and the alarms already raised, read without a lock.
     *
     * @return array{dropped_count: int, window_start: ?string, window_end: ?string, attempt: int, next_attempt_at: float, halted_version: ?string, drained_count: int, pending_report: mixed, enforced_at: float, alarms: list<string>}
     */
    public function state(): array
    {
        $decoded = json_decode(self::read("{$this->dir}/meta.json"), true);

        return self::normalise(is_array($decoded) ? $decoded : []);
    }

    /**
     * Runs $change on the meta under `meta.lock` and saves it. Blocking for the flusher; a push passes false and is simply
     * skipped when the lock is held.
     *
     * @param  Closure(array<string, mixed>&): void  $change
     */
    public function mutate(Closure $change, bool $blocking = true): bool
    {
        if (! $this->ensureDirectories()) {
            return false;
        }
        $lock = @fopen("{$this->dir}/meta.lock", 'c');
        if ($lock === false) {
            return false;
        }
        try {
            if (! flock($lock, LOCK_EX | ($blocking ? 0 : LOCK_NB))) {
                return false;
            }
            $meta = $this->state();
            $change($meta);
            $json = json_encode($meta, JSON_THROW_ON_ERROR);
            $tmp = "{$this->dir}/tmp/meta-".bin2hex(random_bytes(4)).'.tmp';
            if (@file_put_contents($tmp, $json) === strlen($json) && @rename($tmp, "{$this->dir}/meta.json")) {
                return true;
            }
            @unlink($tmp);

            return false;
        } catch (Throwable) {
            return false;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return list<string> the event file names (without `.json`), oldest first */
    private function names(): array
    {
        $files = is_dir("{$this->dir}/events") ? @scandir("{$this->dir}/events") : false;
        if ($files === false) {
            return [];
        }
        $names = [];
        foreach ($files as $file) {
            if (str_ends_with($file, '.json')) {
                $names[] = substr($file, 0, -5);
            }
        }
        sort($names, SORT_STRING);

        return $names;
    }

    /** @param  array<string, mixed>  $meta */
    private function evict(string $name, array &$meta): void
    {
        $decoded = json_decode(self::read("{$this->dir}/events/{$name}.json"), true);
        $occurred = is_array($decoded) && is_string($decoded['event']['occurred_at'] ?? null) ? $decoded['event']['occurred_at'] : null;
        $at = self::normaliseTime($occurred) ?? self::rfc(self::pushedAt($name));
        if (@unlink("{$this->dir}/events/{$name}.json")) {
            $meta['dropped_count'] = (int) $meta['dropped_count'] + 1;
            $meta['window_start'] = is_string($meta['window_start']) && $meta['window_start'] <= $at ? $meta['window_start'] : $at;
            $meta['window_end'] = is_string($meta['window_end']) && $meta['window_end'] >= $at ? $meta['window_end'] : $at;
        }
    }

    private function ensureDirectories(): bool
    {
        foreach (["{$this->dir}/events", "{$this->dir}/tmp"] as $path) {
            if (! is_dir($path) && ! @mkdir($path, 0775, true) && ! is_dir($path)) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<string, mixed>  $meta */
    private static function normalise(array $meta): array
    {
        return [
            'dropped_count' => (int) ($meta['dropped_count'] ?? 0),
            'window_start' => is_string($meta['window_start'] ?? null) ? $meta['window_start'] : null,
            'window_end' => is_string($meta['window_end'] ?? null) ? $meta['window_end'] : null,
            'attempt' => (int) ($meta['attempt'] ?? 0),
            'next_attempt_at' => (float) ($meta['next_attempt_at'] ?? 0.0),
            'halted_version' => is_string($meta['halted_version'] ?? null) ? $meta['halted_version'] : null,
            'drained_count' => (int) ($meta['drained_count'] ?? 0),
            'pending_report' => $meta['pending_report'] ?? null,
            'enforced_at' => (float) ($meta['enforced_at'] ?? 0.0),
            'alarms' => array_values(array_filter((array) ($meta['alarms'] ?? []), 'is_string')),
        ];
    }

    /** A file's contents, or '' when it is not there (a first run has no meta; a racing flusher may have removed an entry): no warning raised. */
    private static function read(string $path): string
    {
        return is_file($path) ? (string) @file_get_contents($path) : '';
    }

    private static function pushedAt(string $name): float
    {
        return (int) substr($name, 0, 16) / 1_000_000;
    }

    public static function rfc(float $seconds): string
    {
        $micro = (int) round(($seconds - floor($seconds)) * 1_000_000);

        return (new DateTimeImmutable('@'.(int) floor($seconds)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s').sprintf('.%06dZ', min($micro, 999_999));
    }

    private static function normaliseTime(?string $time): ?string
    {
        if ($time === null) {
            return null;
        }
        try {
            return (new DateTimeImmutable($time))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        } catch (Throwable) {
            return null;
        }
    }
}
