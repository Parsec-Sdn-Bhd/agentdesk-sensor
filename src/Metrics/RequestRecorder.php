<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Health\StoreAlarm;
use Closure;

/**
 * the request path's ONE write. It APPENDS one short line (`route TAB class TAB bucket`) to the file of the current 5-minute window: no batch, no read of the file, no scan of anything,
 * no lock (a line under PIPE_BUF is appended whole). It touches neither the event ring nor the metric queue; the aggregator ({@see RequestAggregator}) folds closed windows later, off the request path.
 *
 * The client's TOTAL disk use is bounded two ways. (c) With no drain for {@see self::STALE_SECONDS} (no scheduler on the client) `record` does nothing: one stat of the marker `.drained` that
 * {@see RequestAggregator::drain} touches, and the drop is counted. (a) The files are named by SLOT, `(start / 300) % SLOTS`, so there are never more than SLOTS of them; the first line of a file is `#<start>`,
 * and a window that finds its slot's file older than the window truncates it (the old window is lost, never grown into).
 *
 * The client's disk is protected: a window file holds at most {@see self::MAX_FILE_BYTES}; past it the line is NOT appended and `requests_dropped` is counted (one stat, no read). The route is the router's TEMPLATE,
 * never the path; the line holds a bucket index, not the duration.
 */
final class RequestRecorder
{
    public const WINDOW_SECONDS = 300;

    /** Chosen: about 330,000 lines of 25 bytes, a little over 1,000 requests a second for one window. */
    public const MAX_FILE_BYTES = 8 * 1024 * 1024;

    public const DROPPED = 'requests_dropped';

    /** No drain for this long and the request path stops writing: two hours, equal to the sensor's own batch life (a test pins the equality; this file may not name the queue). */
    public const STALE_SECONDS = 7200;

    /** A window is closed once its end plus this has passed; the aggregator folds only closed windows. */
    public const CLOSE_GRACE_SECONDS = 30;

    /** The slot count: the stale life plus the drain grace plus one window, rounded up, plus one. A window's file is never reused before it could have been folded. */
    public const SLOTS = (self::STALE_SECONDS + self::CLOSE_GRACE_SECONDS + self::WINDOW_SECONDS - (self::STALE_SECONDS + self::CLOSE_GRACE_SECONDS + self::WINDOW_SECONDS) % self::WINDOW_SECONDS) / self::WINDOW_SECONDS + 1;

    public const MARKER = '.drained';

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(private readonly string $dir, private readonly Counter $counter, ?Closure $clock = null)
    {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public static function windowOf(float $at): int
    {
        return (int) (floor($at / self::WINDOW_SECONDS) * self::WINDOW_SECONDS);
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public static function slotOf(int $start): int
    {
        return intdiv($start, self::WINDOW_SECONDS) % self::SLOTS;
    }

    /** The scheduled drain's mark that it is alive (its own clock, so a test clock holds). */
    public function drained(float $at): void
    {
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0775, true) && ! is_dir($this->dir)) {
            return;
        }
        @touch($this->dir.'/'.self::MARKER, (int) $at);
    }

    /** @return bool whether the line was appended */
    public function record(string $route, string $class, int $durationMs): bool
    {
        $now = ($this->clock)();
        $marker = $this->dir.'/'.self::MARKER;
        $drained = @filemtime($marker);
        if ($drained === false) {
            $this->drained($now); // the first request starts the two hours
        } elseif ($now - $drained > self::STALE_SECONDS) {
            $this->counter->increment(self::DROPPED);

            return false;
        }
        $start = self::windowOf($now);
        $file = $this->dir.'/'.self::slotOf($start).'.log';
        clearstatcache(true, $file);
        $stat = @stat($file);
        $line = $route."\t".$class."\t".RequestBuckets::indexOf($durationMs)."\n";
        if ($stat !== false && $stat['mtime'] >= $start) {
            if ($stat['size'] >= self::MAX_FILE_BYTES) {
                $this->counter->increment(self::DROPPED);

                return false;
            }
            if (@file_put_contents($file, $line, FILE_APPEND) !== false) {
                return true;
            }
        }

        // No file, or the slot still holds a window from before this one: begin it afresh, header first.
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0775, true) && ! is_dir($this->dir)) {
            StoreAlarm::writeFailed($this->dir);

            return false;
        }
        if (@file_put_contents($file, "#{$start}\n".$line) === false) {
            StoreAlarm::writeFailed($this->dir); // the one fixed line an hour, never a request's problem

            return false;
        }

        return true;
    }
}
