<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

use AgentDesk\Sensor\Buffer\RingBuffer;
use Closure;
use Throwable;

/**
 * Metrics wait here, in their own bounded directory beside the event ring buffer. Metrics are droppable by design: a batch is
 * queued only while the event ring holds less than half its cap (the 50% pressure rule) and this queue has room (120 batches,
 * 2 hours); otherwise it is dropped and counted, and the count rides in the next batch as `dropped`. The count MOVES into a batch when the batch is minted ({@see take()}):
 * the buffer's counter is reset in the same locked step, so a count lives in exactly one place (the counter or one queued batch) and is reported once. This class never touches the
 * event ring, so a metric can never evict a bug event and an event never waits on a metric.
 */
final class MetricBuffer
{
    public const MAX_BATCHES = 120;

    public const MAX_AGE_SECONDS = 7200;

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(private readonly string $dir, ?Closure $clock = null)
    {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    /** @param  array<string, mixed>  $batch  @return bool true when queued, false when dropped (and counted) */
    public function offer(array $batch, RingBuffer $events): bool
    {
        try {
            $this->expire();
            if ($events->count() * 2 >= $events->capacity() || count($this->names()) >= self::MAX_BATCHES || ! $this->store($batch)) {
                $this->lose($batch);

                return false;
            }

            return true;
        } catch (Throwable) {
            $this->lose($batch);

            return false;
        }
    }

    /** @return list<array{name: string, batch: array<string, mixed>}> oldest first */
    public function peek(int $max): array
    {
        $out = [];
        foreach (array_slice($this->names(), 0, $max) as $name) {
            $batch = json_decode((string) @file_get_contents("{$this->dir}/q/{$name}.json"), true);
            if (is_array($batch)) {
                $out[] = ['name' => $name, 'batch' => $batch];
            } else {
                @unlink("{$this->dir}/q/{$name}.json");
            }
        }

        return $out;
    }

    /** The hub took the batch (2xx): remove it. The dropped count it carried was moved out of the counter when it was minted, so nothing else is subtracted. */
    public function acknowledge(string $name): void
    {
        @unlink("{$this->dir}/q/{$name}.json");
    }

    /** The hub refused the batch for good (a 4xx other than 429): remove it. The drops it carried never arrived, so they go back into the counter, and the batch itself is one more drop. */
    public function discard(string $name): void
    {
        $this->loseFile($name);
    }

    /**
     * Take what was dropped and not yet reported, and reset the counter in the same locked step: the caller puts it in the batch it is minting.
     *
     * @return array{count: int, window_start: string, window_end: string}|null
     */
    public function take(): ?array
    {
        return $this->mutateDropped(fn (?array $d): ?array => null);
    }

    /**
     * Put a taken count back (the batch it was meant for was never queued): the counts add and the window widens.
     *
     * @param  array{count: int, window_start: string, window_end: string}|null  $taken
     */
    public function restore(?array $taken): void
    {
        if ($taken === null) {
            return;
        }
        $this->mutateDropped(fn (?array $d): array => [
            'count' => ($d['count'] ?? 0) + $taken['count'],
            'window_start' => min($d['window_start'] ?? $taken['window_start'], $taken['window_start']),
            'window_end' => max($d['window_end'] ?? $taken['window_end'], $taken['window_end']),
        ]);
    }

    public function count(): int
    {
        return count($this->names());
    }

    /** @return array{count: int, window_start: string, window_end: string}|null  what was dropped and not yet reported */
    public function dropped(): ?array
    {
        return $this->readDropped();
    }

    public function addDropped(int $n): void
    {
        $now = MetricBatch::rfc(($this->clock)());
        $this->mutateDropped(fn (?array $d): array => [
            'count' => ($d['count'] ?? 0) + $n,
            'window_start' => $d['window_start'] ?? $now,
            'window_end' => $now,
        ]);
    }

    /**
     * @param  Closure(array{count: int, window_start: string, window_end: string}|null): (array{count: int, window_start: string, window_end: string}|null)  $change
     * @return array{count: int, window_start: string, window_end: string}|null what the counter held BEFORE the change
     */
    private function mutateDropped(Closure $change): ?array
    {
        try {
            if (! $this->ensure()) {
                return null;
            }
            $lock = @fopen("{$this->dir}/dropped.lock", 'c');
            if ($lock === false || ! flock($lock, LOCK_EX)) {
                return null;
            }
            try {
                $previous = $this->readDropped();
                $next = $change($previous);
                if ($next === null) {
                    @unlink("{$this->dir}/dropped.json");
                } else {
                    @file_put_contents("{$this->dir}/dropped.json", json_encode($next));
                }

                return $previous;
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } catch (Throwable) {
            // Never into the host.
            return null;
        }
    }

    /** A batch that is not going to be sent: its carried drops go back into the counter and it counts as one drop itself. @param  array<string, mixed>  $batch */
    private function lose(array $batch): void
    {
        $d = $batch['dropped'] ?? null;
        if (is_array($d) && is_int($d['count'] ?? null) && is_string($d['window_start'] ?? null) && is_string($d['window_end'] ?? null) && $d['count'] > 0) {
            $this->restore(['count' => $d['count'], 'window_start' => $d['window_start'], 'window_end' => $d['window_end']]);
        }
        $this->addDropped(1);
    }

    private function loseFile(string $name): void
    {
        $batch = json_decode((string) @file_get_contents("{$this->dir}/q/{$name}.json"), true);
        @unlink("{$this->dir}/q/{$name}.json");
        $this->lose(is_array($batch) ? $batch : []);
    }

    /** @return array{count: int, window_start: string, window_end: string}|null */
    private function readDropped(): ?array
    {
        $d = json_decode((string) @file_get_contents("{$this->dir}/dropped.json"), true);

        return is_array($d) && is_int($d['count'] ?? null) && is_string($d['window_start'] ?? null) && is_string($d['window_end'] ?? null) && $d['count'] > 0
            ? ['count' => $d['count'], 'window_start' => $d['window_start'], 'window_end' => $d['window_end']] : null;
    }

    /** @param  array<string, mixed>  $batch */
    private function store(array $batch): bool
    {
        if (! $this->ensure()) {
            return false;
        }
        $now = ($this->clock)();
        $name = sprintf('%016d%s', (int) ($now * 1_000_000), bin2hex(random_bytes(3)));
        $json = json_encode($batch, JSON_THROW_ON_ERROR);
        $tmp = "{$this->dir}/tmp/{$name}.tmp";
        if (@file_put_contents($tmp, $json) !== strlen($json) || ! @rename($tmp, "{$this->dir}/q/{$name}.json")) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /** Batches older than two hours are not worth sending: dropped, counted. */
    private function expire(): void
    {
        $cutoff = (int) ((($this->clock)() - self::MAX_AGE_SECONDS) * 1_000_000);
        foreach ($this->names() as $name) {
            if ((int) substr($name, 0, 16) < $cutoff) {
                $this->loseFile($name);
            }
        }
    }

    /** @return list<string> */
    private function names(): array
    {
        $files = is_dir("{$this->dir}/q") ? @scandir("{$this->dir}/q") : false;
        $names = [];
        foreach ($files ?: [] as $f) {
            if (str_ends_with($f, '.json')) {
                $names[] = substr($f, 0, -5);
            }
        }
        sort($names, SORT_STRING);

        return $names;
    }

    private function ensure(): bool
    {
        foreach (['', '/q', '/tmp'] as $sub) {
            if (! is_dir($this->dir.$sub) && ! @mkdir($this->dir.$sub, 0775, true) && ! is_dir($this->dir.$sub)) {
                return false;
            }
        }

        return true;
    }
}
