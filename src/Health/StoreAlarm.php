<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Health;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ONE fixed line in the host's log per hour however many requests, workers or drains hit the same broken store. The line is a constant sentence plus problem codes: no path, no user, no content.
 *
 * The rate limit is a marker INSIDE the store (`health-log.at`, its content the time of the last line, never its mtime), opened with a non-blocking lock so N workers at the hour boundary log once. A marker that is a
 * symlink or is owned by another user is refused. When no such marker is usable (the store is the thing that is broken) NO file is written anywhere, and in particular none in a shared directory such as the system temp
 * dir (a predictable path another user could pre-create or link to suppress the alarm): the scheduled command, which runs once a minute, logs when the minute of the hour is 00; php-fpm logs at most once per process.
 */
final class StoreAlarm
{
    public const EVERY_SECONDS = 3600;

    private static bool $said = false;

    /** @param  list<string>  $codes */
    public static function raise(string $root, array $codes, ?float $now = null, ?bool $cli = null): bool
    {
        try {
            $now ??= microtime(true);
            $cli ??= PHP_SAPI === 'cli';
            $verdict = self::marker($root, (int) $now);
            if ($verdict === false) {
                return false;
            }
            if ($verdict === null) {
                if ($cli ? gmdate('i', (int) $now) !== '00' : self::$said) {
                    return false;
                }
                self::$said = ! $cli || self::$said;
            }
            Log::warning('AgentDesk sensor: its disk store cannot be used by this user ('.implode(', ', array_filter($codes, fn (string $c): bool => preg_match('/^[a-z_]{1,32}$/D', $c) === 1)).'). Run `php artisan agentdesk-sensor:doctor`.');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** The append on the request path (or a drain) failed: the same line, with the one code that names it. */
    public static function writeFailed(string $dir): void
    {
        self::raise(dirname($dir) === '.' ? $dir : dirname($dir), ['store_unwritable']);
    }

    /** Forget this process's own memory (a test). */
    public static function reset(): void
    {
        self::$said = false;
    }

    /** @return bool|null true = claimed, may log; false = someone logged within the hour; null = no usable marker (log without a file) */
    private static function marker(string $root, int $now): ?bool
    {
        $path = $root.'/health-log.at';
        $before = @lstat($path);
        if ($before !== false && ((int) $before['mode'] & 0170000) !== 0100000) {
            return null; // a symlink, a directory, anything but a plain file
        }
        if ($before !== false && function_exists('posix_geteuid') && $before['uid'] !== posix_geteuid()) {
            return null; // another user's marker is not ours to trust or write
        }
        if ($before === false && (! is_dir($root) || is_link($root))) {
            return null;
        }
        $h = @fopen($path, 'c+');
        if ($h === false) {
            return null;
        }
        try {
            $after = fstat($h);
            if ($after === false || ($before !== false && ($after['ino'] !== $before['ino'] || $after['dev'] !== $before['dev']))) {
                return null; // swapped between the check and the open
            }
            if (! flock($h, LOCK_EX | LOCK_NB)) {
                return false; // another worker is claiming it right now
            }
            $last = (int) trim((string) stream_get_contents($h));
            if ($last > 0 && $last <= $now && $now - $last < self::EVERY_SECONDS) {
                return false;
            }
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, (string) $now);
            fflush($h);

            return true;
        } finally {
            fclose($h);
        }
    }
}
