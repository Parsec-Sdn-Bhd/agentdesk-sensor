<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Transport;

use Closure;
use Throwable;

/**
 * Which ingest contract major the hub accepts, learned from its 426s (the contract has no discovery call): bug events must never depend on the order a hub and a sensor were
 * deployed in. The transport tries the configured major first and steps down to the next (never below the floor, 3) on a 426, then remembers what worked in one small file. A
 * remembered LOWER major is trusted for ten minutes and then the higher one is tried again, so a hub whose window moves up is picked up without a restart. Metrics (major 4 only) are
 * allowed only while 4 is not known to be refused.
 */
final class ContractMajors
{
    public const FLOOR = 3;

    public const REPROBE_SECONDS = 600;

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(private readonly string $path, private readonly int $configured, ?Closure $clock = null)
    {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    /** @return list<int> the majors to try, best guess first */
    public function order(): array
    {
        $all = range(max($this->configured, self::FLOOR), self::FLOOR);
        $known = $this->known();

        return $known !== null && $known < $all[0] ? [$known, ...array_values(array_diff($all, [$known]))] : $all;
    }

    public function accepted(int $major): void
    {
        $this->write($major);
    }

    /** Whether a metrics batch (major 4) may be sent now: not while a lower major is the known answer and has not gone stale. */
    public function metricsAllowed(): bool
    {
        $known = $this->known();

        return $this->configured >= 4 && ($known === null || $known >= 4);
    }

    /** The remembered major while it is fresh and lower than the configured one, else null. */
    private function known(): ?int
    {
        $state = json_decode((string) @file_get_contents($this->path), true);
        if (! is_array($state) || ! is_int($state['major'] ?? null) || ! is_numeric($state['at'] ?? null)) {
            return null;
        }
        // A file from an older sensor or a hand edit never takes the sensor below the floor: the hub has no route for it.
        if ($state['major'] < self::FLOOR) {
            return null;
        }
        if ($state['major'] < $this->configured && ($this->clock)() - (float) $state['at'] > self::REPROBE_SECONDS) {
            return null;
        }

        return $state['major'];
    }

    private function write(int $major): void
    {
        try {
            $known = json_decode((string) @file_get_contents($this->path), true);
            // A higher major that keeps working does not refresh the clock of a lower one, and the lower one is stamped when first learned.
            if (is_array($known) && ($known['major'] ?? null) === $major && $major < $this->configured && ($this->clock)() - (float) ($known['at'] ?? 0) <= self::REPROBE_SECONDS) {
                return;
            }
            $dir = dirname($this->path);
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                return;
            }
            $tmp = $this->path.'.'.bin2hex(random_bytes(3)).'.tmp';
            if (@file_put_contents($tmp, (string) json_encode(['major' => $major, 'at' => ($this->clock)()])) === false || ! @rename($tmp, $this->path)) {
                @unlink($tmp);
            }
        } catch (Throwable) {
            // Never into the host.
        }
    }
}
