<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Health;

use Closure;
use Throwable;

/**
 * the sensor's disk store is shared by TWO unix users in a typical install (php-fpm writes request windows, the scheduler's `schedule:run` drains them). When the scheduler's user cannot read, rename or
 * delete what fpm wrote, the drain exits 0 and the metrics sampler keeps ticking: the hub sees a healthy sensor with no request telemetry. This class makes that LOUD. It is a pure check of the store as the CURRENT user,
 * and it returns problem codes only: no path, no user name, no file content ever leaves it (uids appear in the doctor's own output, never in a log line or a metric).
 *
 * Codes: `store_missing` (the root cannot be created), `store_unwritable` (a store directory this user cannot write), `store_foreign` (a store entry owned by another uid that this user cannot write or remove),
 * `drain_stale` (window files wait and the drain marker is old: no drain is running as anyone), `windows_stuck` (window files older than their maximum life that this user could not remove).
 */
final class StoreHealth
{
    /** The store's directories under the sensor root (the root itself is checked first). */
    public const DIRS = ['requests', 'metrics', 'buffer', 'facts'];

    /** The closed list of problem codes: the only health vocabulary that ever leaves the host. */
    public const CODES = ['drain_stale', 'store_foreign', 'store_missing', 'store_unwritable', 'windows_stuck'];

    public const MARKER_STALE_SECONDS = 1800;

    /** A window file this old and still there means the drain is not removing it. */
    public const WINDOW_STUCK_SECONDS = 3 * 3600;

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(private readonly string $root, ?Closure $clock = null, private readonly ?int $uid = null)
    {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public function uid(): int
    {
        return $this->uid ?? (function_exists('posix_geteuid') ? posix_geteuid() : (int) @fileowner(sys_get_temp_dir()));
    }

    /** @return list<string> the problem codes, sorted and unique; empty when the store is healthy (or does not exist yet) */
    public function problems(): array
    {
        try {
            return array_keys($this->inspect()['problems']);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array{problems: array<string, true>, dirs: array<string, array{exists: bool, owner: int|null, mode: string|null, writable: bool, files: int, oldest_age: int|null}>, marker_age: int|null}
     */
    public function inspect(): array
    {
        $now = ($this->clock)();
        $problems = [];
        $dirs = [];
        if (! is_dir($this->root)) {
            $parent = dirname($this->root);

            return ['problems' => is_dir($parent) && ! @is_writable($parent) ? ['store_missing' => true] : [], 'dirs' => [], 'marker_age' => null];
        }
        foreach (['.', ...self::DIRS] as $name) {
            $path = $name === '.' ? $this->root : $this->root.'/'.$name;
            if (! is_dir($path)) {
                $dirs[$name] = ['exists' => false, 'owner' => null, 'mode' => null, 'writable' => false, 'files' => 0, 'oldest_age' => null];

                continue;
            }
            $writable = $this->canWrite($path);
            $files = 0;
            $oldest = null;
            foreach (@scandir($path) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $full = $path.'/'.$entry;
                if (is_file($full)) {
                    $files++;
                    $age = (int) ($now - (int) @filemtime($full));
                    $oldest = $oldest === null ? $age : max($oldest, $age);
                    if (! @is_readable($full) && ! $this->owns($full)) {
                        $problems['store_foreign'] = true;
                    }
                }
            }
            if (! $writable) {
                $problems[$this->owns($path) || $this->ownerOf($path) === null ? 'store_unwritable' : 'store_foreign'] = true;
            }
            $dirs[$name] = ['exists' => true, 'owner' => $this->ownerOf($path), 'mode' => substr(sprintf('%o', (int) @fileperms($path)), -4), 'writable' => $writable, 'files' => $files, 'oldest_age' => $oldest];
        }
        $marker = @filemtime($this->root.'/requests/.drained');
        $markerAge = $marker === false ? null : (int) ($now - $marker);
        $waiting = $dirs['requests']['files'] - ($marker === false ? 0 : 1);
        if ($waiting > 0 && ($markerAge === null || $markerAge > self::MARKER_STALE_SECONDS)) {
            $problems['drain_stale'] = true;
        }
        if (($dirs['requests']['oldest_age'] ?? 0) > self::WINDOW_STUCK_SECONDS && $dirs['requests']['files'] > 1) {
            $problems['windows_stuck'] = true;
        }
        ksort($problems);

        return ['problems' => $problems, 'dirs' => $dirs, 'marker_age' => $markerAge];
    }

    /**
     * Self-heal, narrowly: on what THIS user owns, add the OWNER's own missing read/write/search bits (u+rwx on a directory, u+rw on a file). Never a group or other bit, never a chown, never a symlink (lstat, inode compared after; the residual race needs a writer inside the store directory, see addOwnerBits): nothing wider than 0700/0660
     * is ever produced by this method. What another user owns is left alone (the doctor says so).
     *
     * @return int how many entries were fixed
     */
    public function heal(): int
    {
        $fixed = 0;
        try {
            if (! is_dir($this->root)) {
                return 0;
            }
            foreach (['.', ...self::DIRS] as $name) {
                $path = $name === '.' ? $this->root : $this->root.'/'.$name;
                if (is_link($path) || ! is_dir($path) || ! $this->owns($path)) {
                    continue;
                }
                $fixed += $this->addOwnerBits($path, 0700);
                foreach (@scandir($path) ?: [] as $entry) {
                    $full = $path.'/'.$entry;
                    if ($entry !== '.' && $entry !== '..' && ! is_link($full) && is_file($full) && $this->owns($full)) {
                        $fixed += $this->addOwnerBits($full, 0600);
                    }
                }
            }
        } catch (Throwable) {
            // Never into the host.
        }

        return $fixed;
    }

    /**
     * lstat first (a link, or an entry another user owns, is never touched) and compare the inode after the chmod. PHP has no fchmod, so the window between the check and the chmod cannot be closed: an attacker who can already
     * write inside the store directory could swap the entry for a link in it. The effect is bounded to adding the OWNER's own rw(x) bits to something this user owns (a link's target must also be ours for the owner bits to
     * matter); no group or other bit is ever set, and the swap is detected afterwards and counted as not fixed.
     */
    private function addOwnerBits(string $path, int $bits): int
    {
        $before = @lstat($path);
        if ($before === false || ((int) $before['mode'] & 0170000) === 0120000 || $before['uid'] !== $this->uid()) {
            return 0;
        }
        $mode = (int) $before['mode'] & 07777;
        if (($mode & $bits) === $bits) {
            return 0;
        }
        if (! @chmod($path, $mode | $bits)) {
            return 0;
        }
        clearstatcache(true, $path);

        return ! is_link($path) && @fileinode($path) === $before['ino'] ? 1 : 0;
    }

    private function ownerOf(string $path): ?int
    {
        $uid = @fileowner($path);

        return $uid === false ? null : $uid;
    }

    private function owns(string $path): bool
    {
        return $this->ownerOf($path) === $this->uid();
    }

    /** Whether the CURRENT user can write the directory: the mode bits against this uid and the owner, group and other classes (and root can). */
    private function canWrite(string $path): bool
    {
        if ($this->uid === null) {
            return @is_writable($path);
        }
        // A fixed uid (a test) cannot use the process's own permissions: judge by the mode bits.
        $mode = (int) @fileperms($path);
        if ($this->uid === 0) {
            return true;
        }

        return $this->owns($path) ? ($mode & 0200) !== 0 : ($mode & 0002) !== 0;
    }
}
