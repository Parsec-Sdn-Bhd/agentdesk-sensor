<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Capture\Breadcrumbs;

/**
 * The last SQL shapes of the current request or job, in memory, one per process, bounded on every add: at most MAX_ENTRIES shapes of MAX_BYTES each and MAX_TOTAL_BYTES together, the
 * oldest dropped first. It records nothing unless the request began with the operator's setting on ({@see self::begin()}): a process that never called `begin(true)` is inactive and `add` is a no-op,
 * so the default, and any doubt, is off. A long-lived worker starts every request empty.
 */
final class BreadcrumbRing
{
    public const MAX_ENTRIES = 50;

    public const MAX_BYTES = SqlShape::MAX_BYTES;

    public const MAX_TOTAL_BYTES = 10_000;

    private bool $active = false;

    /** @var list<string> */
    private array $shapes = [];

    private int $total = 0;

    public function begin(bool $active): void
    {
        $this->active = $active;
        $this->shapes = [];
        $this->total = 0;
    }

    public function active(): bool
    {
        return $this->active;
    }

    public function add(string $sql): void
    {
        if (! $this->active) {
            return;
        }
        $shape = SqlShape::of($sql);
        if ($shape === '') {
            return;
        }
        $this->shapes[] = $shape;
        $this->total += strlen($shape);
        while ($this->shapes !== [] && (count($this->shapes) > self::MAX_ENTRIES || $this->total > self::MAX_TOTAL_BYTES)) {
            $this->total -= strlen((string) array_shift($this->shapes));
        }
    }

    /** @return list<string> */
    public function take(): array
    {
        return $this->shapes;
    }

    /**
     * The same bounds applied to a list that came back from the scrubber (a redaction mark can lengthen a line).
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function bounded(array $lines): array
    {
        $out = [];
        $total = 0;
        foreach (array_slice($lines, -self::MAX_ENTRIES) as $line) {
            $line = mb_strcut(trim($line), 0, self::MAX_BYTES, 'UTF-8');
            if ($line !== '') {
                $out[] = $line;
                $total += strlen($line);
            }
        }
        while ($out !== [] && $total > self::MAX_TOTAL_BYTES) {
            $total -= strlen((string) array_shift($out));
        }

        return $out;
    }
}
