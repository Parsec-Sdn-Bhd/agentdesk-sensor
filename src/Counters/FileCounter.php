<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Counters;

use AgentDesk\Sensor\Contracts\Counter;
use Throwable;

/**
 * Counters in one small JSON file under the host's storage path, updated under an exclusive lock. It runs in the
 * host's error path, so it never throws and never waits: an unwritable file loses the increment (the
 * counter has the same property) and a held lock is skipped rather than waited for.
 */
final class FileCounter implements Counter
{
    public function __construct(private readonly string $path) {}

    public function increment(string $name): void
    {
        try {
            $dir = dirname($this->path);
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                return;
            }
            $handle = @fopen($this->path, 'c+');
            if ($handle === false) {
                return;
            }
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $counts = json_decode((string) stream_get_contents($handle), true);
                $counts = is_array($counts) ? $counts : [];
                $counts[$name] = (int) ($counts[$name] ?? 0) + 1;
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, (string) json_encode($counts));
                fflush($handle);
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        } catch (Throwable) {
            // Never into the host's error path.
        }
    }

    public function value(string $name): int
    {
        $counts = is_file($this->path) ? json_decode((string) @file_get_contents($this->path), true) : null;

        return is_array($counts) ? (int) ($counts[$name] ?? 0) : 0;
    }
}
