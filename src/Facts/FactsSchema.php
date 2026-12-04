<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Facts;

use AgentDesk\Sensor\Health\StoreHealth;
use AgentDesk\Sensor\Metrics\RequestKeys;

/**
 * THE allowlist of the facts document (`POST /ingest/v4/facts`): every key that may leave the client, on every level, in one place. Closed: an unknown key, a wrong type or an out-of-bound value makes the
 * whole document invalid and it is never sent. The hub reuses this class, so the two sides cannot drift. Nothing here is free text except the normalised SQL (which the normaliser has already stripped of
 * every literal, and which this class re-checks for the characters a literal needs: a quote and a backslash).
 */
final class FactsSchema
{
    /** The allowlist: level => keys. A key not named here is refused. */
    public const KEYS = [
        'document' => ['sensor_version', 'contract_version', 'payload_type', 'document_id', 'instance', 'observed_at', 'versions', 'packages', 'health', 'scheduled_jobs', 'outside_services', 'slow_queries'],
        'versions' => ['php', 'framework', 'app'],
        'packages' => ['name', 'version'],
        'scheduled_jobs' => ['name', 'cron', 'last_run_at', 'duration_ms', 'outcome'],
        'outside_services' => ['host', 'window_start', 'window_seconds', 'calls', 'errors', 'p95_ms'],
        'slow_queries' => ['fingerprint', 'sql', 'count', 'max_ms', 'p95_ms', 'route', 'window_start', 'window_seconds'],
    ];

    public const MAX_PACKAGES = InstalledPackages::MAX;

    public const MAX_JOBS = 100;

    public const MAX_HOSTS = 50;

    public const MAX_QUERIES = 50;

    public const MAX_COUNT = 1_000_000_000;

    public const MAX_MS = 86_400_000;

    public const OUTCOMES = ['ok', 'failed', 'skipped'];

    public const JOB_NAME = '/^[A-Za-z0-9][A-Za-z0-9 ._:\\\\-]{0,63}$/D';

    public const CRON = '/^[A-Za-z0-9@*\/,?#\- ]{1,64}$/D';

    private const VERSION = '/^[A-Za-z0-9._+~-]{1,64}$/D';

    private const TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    private const IDENTIFIER = '/^[A-Za-z0-9._:\/-]{1,64}$/D';

    /** @param  array<string, mixed>  $doc  @return list<string> what is wrong with it, or nothing */
    public static function errors(array $doc): array
    {
        $e = [];
        self::closed($doc, 'document', 'document', $e);
        if (($doc['payload_type'] ?? null) !== 'facts') {
            $e[] = 'payload_type must be facts';
        }
        if (($doc['contract_version'] ?? null) !== 4) {
            $e[] = 'contract_version must be 4';
        }
        if (! self::text($doc['sensor_version'] ?? null, 32)) {
            $e[] = 'sensor_version invalid';
        }
        if (! is_string($doc['document_id'] ?? null) || preg_match(self::UUID, $doc['document_id']) !== 1) {
            $e[] = 'document_id must be a uuid v4';
        }
        if (array_key_exists('instance', $doc) && (! is_string($doc['instance']) || preg_match(self::IDENTIFIER, $doc['instance']) !== 1)) {
            $e[] = 'instance must be an identifier';
        }
        if (! self::time($doc['observed_at'] ?? null)) {
            $e[] = 'observed_at must be RFC3339 UTC';
        }
        $versions = $doc['versions'] ?? null;
        if (! is_array($versions) || array_is_list($versions) && $versions !== []) {
            $e[] = 'versions must be an object';
        } else {
            self::closed($versions, 'versions', 'versions', $e);
            foreach (['php', 'framework'] as $key) {
                if (! is_string($versions[$key] ?? null) || preg_match(self::VERSION, $versions[$key]) !== 1) {
                    $e[] = "versions.{$key} invalid";
                }
            }
            if (array_key_exists('app', $versions) && (! is_string($versions['app']) || preg_match(self::VERSION, $versions['app']) !== 1)) {
                $e[] = 'versions.app invalid';
            }
        }
        if (array_key_exists('packages', $doc)) {
            $rows = $doc['packages'];
            if (! is_array($rows) || ! array_is_list($rows) || count($rows) > self::MAX_PACKAGES) {
                $e[] = 'packages must be a list of at most '.self::MAX_PACKAGES;
            } else {
                foreach ($rows as $i => $row) {
                    if (! is_array($row) || array_is_list($row)) {
                        $e[] = "packages[{$i}] must be an object";

                        continue;
                    }
                    self::closed($row, 'packages', "packages[{$i}]", $e);
                    if (! is_string($row['name'] ?? null) || ! is_string($row['version'] ?? null) || ! InstalledPackages::fit($row['name'], $row['version'])) {
                        $e[] = "packages[{$i}] invalid";
                    }
                }
            }
        }
        if (array_key_exists('health', $doc)) {
            $health = $doc['health'];
            $codes = is_array($health) && array_keys($health) === ['codes'] ? $health['codes'] : null;
            if (! is_array($codes) || ! array_is_list($codes) || count($codes) > count(StoreHealth::CODES) || count(array_unique($codes)) !== count($codes) || array_diff($codes, StoreHealth::CODES) !== []) {
                $e[] = 'health invalid';
            }
        }
        foreach (['scheduled_jobs' => self::MAX_JOBS, 'outside_services' => self::MAX_HOSTS, 'slow_queries' => self::MAX_QUERIES] as $list => $max) {
            $rows = $doc[$list] ?? null;
            if (! is_array($rows) || ! array_is_list($rows) || count($rows) > $max) {
                $e[] = "{$list} must be a list of at most {$max}";

                continue;
            }
            foreach ($rows as $i => $row) {
                if (! is_array($row) || array_is_list($row)) {
                    $e[] = "{$list}[{$i}] must be an object";

                    continue;
                }
                self::closed($row, $list, "{$list}[{$i}]", $e);
                foreach (self::rowErrors($list, $row) as $problem) {
                    $e[] = "{$list}[{$i}].{$problem}";
                }
            }
        }

        return $e;
    }

    /** One list row: what is wrong with it (the aggregator drops a bad line, never the whole document). @param  array<string, mixed>  $r  @return list<string> */
    public static function rowErrors(string $list, array $r): array
    {
        $e = [];
        if ($list === 'scheduled_jobs') {
            if (! is_string($r['name'] ?? null) || preg_match(self::JOB_NAME, $r['name']) !== 1) {
                $e[] = 'name invalid';
            }
            if (! is_string($r['cron'] ?? null) || preg_match(self::CRON, $r['cron']) !== 1) {
                $e[] = 'cron invalid';
            }
            self::need(self::time($r['last_run_at'] ?? null), 'last_run_at', $e);
            self::need(self::int($r['duration_ms'] ?? null, self::MAX_MS), 'duration_ms', $e);
            self::need(in_array($r['outcome'] ?? null, self::OUTCOMES, true), 'outcome', $e);

            return $e;
        }
        self::need(self::time($r['window_start'] ?? null), 'window_start', $e);
        self::need(self::int($r['window_seconds'] ?? null, 3600, 1), 'window_seconds', $e);
        if ($list === 'outside_services') {
            self::need(is_string($r['host'] ?? null) && OutsideHost::valid($r['host']), 'host', $e);
            self::need(self::int($r['calls'] ?? null, self::MAX_COUNT, 1), 'calls', $e);
            self::need(self::int($r['errors'] ?? null, self::MAX_COUNT) && ($r['errors'] ?? 0) <= ($r['calls'] ?? 0), 'errors', $e);
            self::need(self::int($r['p95_ms'] ?? null, self::MAX_MS), 'p95_ms', $e);

            return $e;
        }
        self::need(is_string($r['fingerprint'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $r['fingerprint']) === 1, 'fingerprint', $e);
        self::need(is_string($r['sql'] ?? null) && strlen($r['sql']) >= 1 && strlen($r['sql']) <= SqlNormaliser::OUTPUT_MAX && preg_match('/[\'"`\\\\\x00-\x08\x0b-\x1f\x7f]/', $r['sql']) !== 1 && preg_match('//u', $r['sql']) === 1, 'sql', $e);
        self::need(self::int($r['count'] ?? null, self::MAX_COUNT, 1), 'count', $e);
        self::need(self::int($r['max_ms'] ?? null, self::MAX_MS), 'max_ms', $e);
        self::need(self::int($r['p95_ms'] ?? null, self::MAX_MS) && ($r['p95_ms'] ?? 0) <= ($r['max_ms'] ?? 0), 'p95_ms', $e);
        self::need(($r['route'] ?? null) === null || RequestKeys::route($r['route']), 'route', $e);
        self::need(array_key_exists('route', $r), 'route', $e);

        return $e;
    }

    /** @param  array<mixed>  $value  @param  list<string>  $errors */
    private static function closed(array $value, string $level, string $where, array &$errors): void
    {
        foreach (array_keys($value) as $key) {
            if (! in_array($key, self::KEYS[$level], true)) {
                $errors[] = "{$where}: unknown key ".(is_string($key) ? substr(preg_replace('/[^A-Za-z0-9_.-]/', '?', $key) ?? '', 0, 40) : (string) $key);
            }
        }
    }

    /** @param  list<string>  $errors */
    private static function need(bool $ok, string $what, array &$errors): void
    {
        if (! $ok) {
            $errors[] = "{$what} invalid";
        }
    }

    private static function int(mixed $v, int $max, int $min = 0): bool
    {
        return is_int($v) && $v >= $min && $v <= $max;
    }

    private static function text(mixed $v, int $max): bool
    {
        return is_string($v) && $v !== '' && strlen($v) <= $max;
    }

    private static function time(mixed $v): bool
    {
        return is_string($v) && preg_match(self::TIME, $v) === 1;
    }
}
