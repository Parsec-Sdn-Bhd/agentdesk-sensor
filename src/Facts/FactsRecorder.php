<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Facts;

use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Health\StoreAlarm;
use Closure;
use Throwable;

/**
 * The facts listeners' ONE write: append one JSON line to the file of the current 5-minute window and kind (`q` slow query, `h` outside host call, `j` scheduled job). Same idiom as the request recorder: no read, no lock,
 * files named by SLOT so there are never more than SLOTS per kind, a file past MAX_FILE_BYTES takes no more lines (counted), and with no drain for STALE_SECONDS (no scheduler) it records nothing (counted).
 * The line holds only what {@see FactsSchema} allows (the caller builds it from already-safe values); the aggregator re-validates every line it reads.
 */
final class FactsRecorder
{
    public const WINDOW_SECONDS = 300;

    public const SLOTS = 14;

    public const MAX_FILE_BYTES = 1_048_576;

    public const STALE_SECONDS = 7200;

    /** A window older than this is deleted unread. */
    public const MAX_AGE_SECONDS = 3600;

    public const CLOSE_GRACE_SECONDS = 30;

    public const MARKER = '.drained';

    public const DROPPED = 'facts_dropped';

    public const KINDS = ['q', 'h', 'j'];

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(private readonly string $dir, private readonly Counter $counter, ?Closure $clock = null)
    {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public static function windowOf(float $at): int
    {
        return (int) (floor($at / self::WINDOW_SECONDS) * self::WINDOW_SECONDS);
    }

    public function drained(float $at): void
    {
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0775, true) && ! is_dir($this->dir)) {
            return;
        }
        @touch($this->dir.'/'.self::MARKER, (int) $at);
    }

    /** Facts are off: nothing of theirs stays on the client's disk (window files, the marker, the pending document and the support memory). */
    public function purge(string ...$also): void
    {
        foreach (is_dir($this->dir) ? (@scandir($this->dir) ?: []) : [] as $name) {
            if ($name !== '.' && $name !== '..' && is_file($this->dir.'/'.$name)) {
                @unlink($this->dir.'/'.$name);
            }
        }
        @rmdir($this->dir);
        foreach ($also as $file) {
            @unlink($file);
        }
    }

    /** @param  array<string, int|string|null>  $row */
    public function record(string $kind, array $row): bool
    {
        try {
            if (! in_array($kind, self::KINDS, true)) {
                return false;
            }
            $now = ($this->clock)();
            $drained = @filemtime($this->dir.'/'.self::MARKER);
            if ($drained === false) {
                $this->drained($now);
            } elseif ($now - $drained > self::STALE_SECONDS) {
                $this->counter->increment(self::DROPPED);

                return false;
            }
            $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
            $start = self::windowOf($now);
            $file = $this->dir.'/'.$kind.'-'.(intdiv($start, self::WINDOW_SECONDS) % self::SLOTS).'.log';
            clearstatcache(true, $file);
            $stat = @stat($file);
            if ($stat !== false && $stat['mtime'] >= $start) {
                if ($stat['size'] >= self::MAX_FILE_BYTES) {
                    $this->counter->increment(self::DROPPED);

                    return false;
                }
                if (@file_put_contents($file, $line, FILE_APPEND) !== false) {
                    return true;
                }
            }
            if (! is_dir($this->dir) && ! @mkdir($this->dir, 0775, true) && ! is_dir($this->dir)) {
                StoreAlarm::writeFailed($this->dir);

                return false;
            }
            if (@file_put_contents($file, "#{$start}\n".$line) === false) {
                StoreAlarm::writeFailed($this->dir);

                return false;
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
