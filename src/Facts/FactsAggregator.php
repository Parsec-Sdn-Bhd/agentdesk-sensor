<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Facts;

use AgentDesk\Sensor\Health\StoreHealth;
use AgentDesk\Sensor\Metrics\MetricBatch;
use AgentDesk\Sensor\Sensor;
use Closure;
use Throwable;

/**
 * Folds ONE closed window of the facts recorder's files into one facts document, off the request path (the scheduled command). A window is closed once its end plus the grace has passed; a window older than the
 * recorder's life is deleted unread. Every line is re-validated against {@see FactsSchema} (a line that fails is dropped, never the document), and the finished document is validated whole before it is returned.
 * Bounds: at most MAX_TRACKED distinct keys and MAX_SAMPLES latencies per key are held while folding.
 */
final class FactsAggregator
{
    private const MAX_TRACKED = 200;

    private const MAX_SAMPLES = 1000;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @param  Closure(): array<string, string>  $versions */
    public function __construct(
        private readonly FactsRecorder $recorder,
        private readonly Closure $versions,
        private readonly ?string $instance,
        ?Closure $clock = null,
        /** @var list<string> */
        private readonly array $hostsAllow = [],
        /** @var (Closure(): list<array{name: string, version: string}>)|null the installed packages; null = not sent */
        private readonly ?Closure $packages = null,
        /** @var (Closure(): list<string>)|null the sensor's own store-health problem codes; null = not reported */
        private readonly ?Closure $health = null,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    /** @return array<string, mixed>|null the next document, or null when there is nothing to say */
    public function next(bool $heartbeatDue, ?string $lastHealth = null): ?array
    {
        try {
            $now = ($this->clock)();
            $this->recorder->drained($now);
            $window = $this->oldestClosed($now);
            // Built from memory, never from the store's files: a store that cannot be used must still be able to say so.
            $codes = $this->health === null ? null : $this->codes();
            $healthDue = $codes !== null && implode(',', $codes) !== ($lastHealth ?? '');
            if ($window === null && ! $heartbeatDue && ! $healthDue) {
                return null;
            }
            $doc = $this->document($window, $now, $heartbeatDue);
            if ($codes !== null && ($heartbeatDue || $healthDue)) {
                $doc['health'] = ['codes' => $codes];
            }

            return FactsSchema::errors($doc) === [] ? $doc : null; // a document the schema refuses is never sent
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<string> */
    private function codes(): array
    {
        try {
            return array_values(array_intersect(StoreHealth::CODES, ($this->health)()));
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array{start: int, files: list<string>}|null */
    private function oldestClosed(float $now): ?array
    {
        $dir = $this->recorder->dir();
        $byStart = [];
        foreach (is_dir($dir) ? (@scandir($dir) ?: []) : [] as $name) {
            if (preg_match('/^[qhj]-\d+\.log\.d$/D', $name) === 1) {
                // A file a crashed fold left half way: gone after ten minutes.
                if ($now - (int) @filemtime("{$dir}/{$name}") > 600) {
                    @unlink("{$dir}/{$name}");
                }

                continue;
            }
            if (preg_match('/^[qhj]-\d+\.log$/D', $name) !== 1) {
                continue;
            }
            $start = $this->startOf("{$dir}/{$name}");
            if ($start === null || $now - $start > FactsRecorder::MAX_AGE_SECONDS + FactsRecorder::WINDOW_SECONDS) {
                @unlink("{$dir}/{$name}");
            } elseif ($start + FactsRecorder::WINDOW_SECONDS + FactsRecorder::CLOSE_GRACE_SECONDS <= $now) {
                $byStart[$start][] = $name;
            }
        }
        if ($byStart === []) {
            return null;
        }
        ksort($byStart);
        $start = array_key_first($byStart);

        return ['start' => $start, 'files' => $byStart[$start]];
    }

    private function startOf(string $path): ?int
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        $head = (string) fgets($fh, 32);
        fclose($fh);

        return preg_match('/^#(\d{1,12})$/D', rtrim($head)) === 1 ? (int) substr(rtrim($head), 1) : null;
    }

    /** @param  array{start: int, files: list<string>}|null  $window  @return array<string, mixed> */
    private function document(?array $window, float $now, bool $heartbeatDue): array
    {
        $jobs = [];
        $hosts = [];
        $queries = [];
        $startText = MetricBatch::rfc($window['start'] ?? FactsRecorder::windowOf($now));
        foreach ($window['files'] ?? [] as $name) {
            $path = $this->recorder->dir().'/'.$name;
            $draining = $path.'.d';
            if (! @rename($path, $draining)) {
                continue; // another runner has it
            }
            foreach (@file($draining, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $row = $line[0] === '#' ? null : json_decode($line, true);
                if (! is_array($row)) {
                    continue;
                }
                match ($name[0]) {
                    'q' => $this->foldQuery($queries, $row, $startText),
                    'h' => $this->foldHost($hosts, $row),
                    default => $this->foldJob($jobs, $row),
                };
            }
            @unlink($draining);
        }
        $doc = [
            'sensor_version' => Sensor::VERSION,
            'contract_version' => 4,
            'payload_type' => 'facts',
            'document_id' => self::uuid(),
        ];
        if ($this->instance !== null) {
            $doc['instance'] = $this->instance;
        }
        $doc['observed_at'] = MetricBatch::rfc($now);
        $doc['versions'] = ($this->versions)();
        if ($heartbeatDue && $this->packages !== null) {
            $doc['packages'] = ($this->packages)(); // the list rides on the daily document only
        }
        $doc['scheduled_jobs'] = $this->jobRows($jobs);
        $doc['outside_services'] = $this->hostRows($this->collapse($hosts), $startText);
        $doc['slow_queries'] = $this->queryRows($queries, $startText);

        return $doc;
    }

    /** @param  array<string, array{sql: string, route: string|null, ms: list<int>, count: int, max: int}>  $queries  @param  array<mixed>  $r */
    private function foldQuery(array &$queries, array $r, string $startText): void
    {
        $f = $r['f'] ?? null;
        $s = $r['s'] ?? null;
        $ms = $r['ms'] ?? null;
        $route = $r['r'] ?? null;
        if (! is_string($f) || ! is_string($s) || ! is_int($ms) || ($route !== null && ! is_string($route)) || hash('sha256', $s) !== $f) {
            return;
        }
        $probe = ['fingerprint' => $f, 'sql' => $s, 'count' => 1, 'max_ms' => $ms, 'p95_ms' => $ms, 'route' => $route, 'window_start' => $startText, 'window_seconds' => FactsRecorder::WINDOW_SECONDS];
        if (FactsSchema::rowErrors('slow_queries', $probe) !== []) {
            return;
        }
        $key = $f.'|'.($route ?? '');
        if (! isset($queries[$key]) && count($queries) >= self::MAX_TRACKED) {
            return;
        }
        $queries[$key] ??= ['sql' => $s, 'route' => $route, 'ms' => [], 'count' => 0, 'max' => 0];
        $queries[$key]['count']++;
        $queries[$key]['max'] = max($queries[$key]['max'], $ms);
        if (count($queries[$key]['ms']) < self::MAX_SAMPLES) {
            $queries[$key]['ms'][] = $ms;
        }
    }

    /** @param  array<string, array{ms: list<int>, calls: int, errors: int}>  $hosts  @param  array<mixed>  $r */
    private function foldHost(array &$hosts, array $r): void
    {
        $h = $r['h'] ?? null;
        $ms = $r['ms'] ?? null;
        $err = $r['e'] ?? null;
        if (! is_string($h) || ! is_int($ms) || ! is_int($err) || ($err !== 0 && $err !== 1) || ! OutsideHost::valid($h)) {
            return;
        }
        if (! in_array($h, $this->hostsAllow, true)) {
            $h = OutsideHost::deep($h); // a line that was not collapsed on the way in is collapsed here
        }
        if (! isset($hosts[$h]) && count($hosts) >= self::MAX_TRACKED) {
            return;
        }
        $hosts[$h] ??= ['ms' => [], 'calls' => 0, 'errors' => 0];
        $hosts[$h]['calls']++;
        $hosts[$h]['errors'] += $err;
        if (count($hosts[$h]['ms']) < self::MAX_SAMPLES) {
            $hosts[$h]['ms'][] = max(0, min(FactsSchema::MAX_MS, $ms));
        }
    }

    /** @param  array<string, array<string, mixed>>  $jobs  @param  array<mixed>  $r */
    private function foldJob(array &$jobs, array $r): void
    {
        $name = $r['n'] ?? null;
        $cron = $r['c'] ?? null;
        $at = $r['at'] ?? null;
        $ms = $r['ms'] ?? null;
        if (! is_string($name) || ! is_string($cron) || ! is_int($at) || ! is_int($ms)) {
            return;
        }
        $row = ['name' => $name, 'cron' => $cron, 'last_run_at' => MetricBatch::rfc((float) $at), 'duration_ms' => max(0, min(FactsSchema::MAX_MS, $ms)), 'outcome' => $r['o'] ?? null];
        if (FactsSchema::rowErrors('scheduled_jobs', $row) !== []) {
            return;
        }
        if (! isset($jobs[$name]) && count($jobs) >= self::MAX_TRACKED || isset($jobs[$name]) && $jobs[$name]['_at'] > $at) {
            return;
        }
        $jobs[$name] = $row + ['_at' => $at];
    }

    /** @param  array<string, array<string, mixed>>  $jobs  @return list<array<string, mixed>> */
    private function jobRows(array $jobs): array
    {
        ksort($jobs);
        $rows = [];
        foreach (array_slice($jobs, 0, FactsSchema::MAX_JOBS) as $row) {
            unset($row['_at']);
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * More than MAX_SUBDOMAINS distinct hosts under one parent in a window are one `*.parent` (the install's allowlist is never collapsed).
     *
     * @param  array<string, array{ms: list<int>, calls: int, errors: int}>  $hosts
     * @return array<string, array{ms: list<int>, calls: int, errors: int}>
     */
    private function collapse(array $hosts): array
    {
        $under = [];
        foreach ($hosts as $host => $_) {
            if (! str_starts_with((string) $host, '*.') && ! in_array((string) $host, $this->hostsAllow, true)) {
                $under[OutsideHost::parentOf((string) $host)][] = (string) $host;
            }
        }
        foreach ($under as $parent => $names) {
            if (count($names) <= OutsideHost::MAX_SUBDOMAINS || ! OutsideHost::valid($parent)) {
                continue;
            }
            $hosts[$parent] ??= ['ms' => [], 'calls' => 0, 'errors' => 0];
            foreach ($names as $name) {
                $hosts[$parent]['calls'] += $hosts[$name]['calls'];
                $hosts[$parent]['errors'] += $hosts[$name]['errors'];
                $hosts[$parent]['ms'] = array_slice([...$hosts[$parent]['ms'], ...$hosts[$name]['ms']], 0, self::MAX_SAMPLES);
                unset($hosts[$name]);
            }
        }

        return $hosts;
    }

    /** @param  array<string, array{ms: list<int>, calls: int, errors: int}>  $hosts  @return list<array<string, mixed>> */
    private function hostRows(array $hosts, string $startText): array
    {
        uasort($hosts, fn (array $a, array $b): int => $b['calls'] <=> $a['calls']);
        $rows = [];
        foreach (array_slice($hosts, 0, FactsSchema::MAX_HOSTS, true) as $host => $h) {
            $rows[] = ['host' => (string) $host, 'window_start' => $startText, 'window_seconds' => FactsRecorder::WINDOW_SECONDS, 'calls' => $h['calls'], 'errors' => $h['errors'], 'p95_ms' => self::p95($h['ms'])];
        }

        return $rows;
    }

    /** @param  array<string, array{sql: string, route: string|null, ms: list<int>, count: int, max: int}>  $queries  @return list<array<string, mixed>> */
    private function queryRows(array $queries, string $startText): array
    {
        uasort($queries, fn (array $a, array $b): int => $b['max'] <=> $a['max']);
        $rows = [];
        foreach (array_slice($queries, 0, FactsSchema::MAX_QUERIES) as $q) {
            $rows[] = [
                'fingerprint' => hash('sha256', $q['sql']), 'sql' => $q['sql'], 'count' => $q['count'], 'max_ms' => $q['max'], 'p95_ms' => min($q['max'], self::p95($q['ms'])),
                'route' => $q['route'], 'window_start' => $startText, 'window_seconds' => FactsRecorder::WINDOW_SECONDS,
            ];
        }

        return $rows;
    }

    /** Nearest rank. @param  list<int>  $values */
    public static function p95(array $values): int
    {
        if ($values === []) {
            return 0;
        }
        sort($values);

        return $values[max(0, (int) ceil(0.95 * count($values)) - 1)];
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);
        $h = bin2hex($b);

        return substr($h, 0, 8).'-'.substr($h, 8, 4).'-'.substr($h, 12, 4).'-'.substr($h, 16, 4).'-'.substr($h, 20);
    }
}
