<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

/**
 * The metrics body, as a pure function: what is wrong with it, or nothing. Closed on every level: an unknown key refuses the whole
 * batch, `subject` and `instance` are identifiers only (no free text, so no personal data can ride in a name), and a value is a
 * finite number (a string, an array, INF and NaN are refused). The hub's ingest reuses this class, so the two sides cannot drift.
 */
final class MetricBatchSchema
{
    public const MAX_SAMPLES = 200;

    /** request-rollup entries per batch, buckets per entry and the largest count one entry may carry. */
    public const MAX_REQUESTS = 200;

    public const MAX_BUCKETS = 32;

    public const MAX_COUNT = 1_000_000_000;

    public const IDENTIFIER = '/^[A-Za-z0-9._:\/-]{1,64}$/D';

    private const TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/D';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    private const MAX_VALUE = 1.0e15;

    /** @param  array<string, mixed>  $batch  @return list<string> */
    public static function errors(array $batch): array
    {
        $errors = [];
        self::closed($batch, ['sensor_version', 'contract_version', 'payload_type', 'batch_id', 'instance', 'sampled_at', 'samples', 'dropped', 'requests'], 'batch', $errors);
        if (($batch['payload_type'] ?? null) !== 'metrics') {
            $errors[] = 'payload_type must be metrics';
        }
        if (($batch['contract_version'] ?? null) !== 4) {
            $errors[] = 'contract_version must be 4';
        }
        if (! is_string($batch['sensor_version'] ?? null) || $batch['sensor_version'] === '' || strlen($batch['sensor_version']) > 32) {
            $errors[] = 'sensor_version invalid';
        }
        if (! is_string($batch['batch_id'] ?? null) || preg_match(self::UUID, $batch['batch_id']) !== 1) {
            $errors[] = 'batch_id must be a uuid v4';
        }
        if (array_key_exists('instance', $batch) && ! self::identifier($batch['instance'])) {
            $errors[] = 'instance must be an identifier';
        }
        if (! self::time($batch['sampled_at'] ?? null)) {
            $errors[] = 'sampled_at must be RFC3339 UTC';
        }
        $samples = $batch['samples'] ?? null;
        // `samples` may be empty ONLY when the batch carries `requests`; without them the 1-200 rule is unchanged.
        $min = array_key_exists('requests', $batch) ? 0 : 1;
        if (! is_array($samples) || ! array_is_list($samples) || count($samples) < $min || count($samples) > self::MAX_SAMPLES) {
            $errors[] = 'samples must be a list of '.$min.'-'.self::MAX_SAMPLES;
            $samples = [];
        }
        if (array_key_exists('requests', $batch)) {
            self::requests($batch['requests'], $errors);
        }
        foreach ($samples as $i => $sample) {
            if (! is_array($sample)) {
                $errors[] = "samples.$i must be an object";

                continue;
            }
            self::sample($sample, "samples.$i", $errors);
        }
        if (array_key_exists('dropped', $batch)) {
            $d = $batch['dropped'];
            if (! is_array($d)) {
                $errors[] = 'dropped must be an object';
            } else {
                self::closed($d, ['count', 'window_start', 'window_end'], 'dropped', $errors);
                if (! is_int($d['count'] ?? null) || $d['count'] < 0) {
                    $errors[] = 'dropped.count must be a non-negative integer';
                }
                if (! self::time($d['window_start'] ?? null) || ! self::time($d['window_end'] ?? null)) {
                    $errors[] = 'dropped window must be RFC3339 UTC';
                }
            }
        }

        return $errors;
    }

    /**
     * the request-path rollup entries, SHAPE only (the hub judges a key and the bucket count against its own rules and refuses an entry alone, never the batch). The route and host are bounded
     * strings; the window is on a 5-minute boundary; a count is a non-negative integer.
     *
     * @param  array<mixed>  $errors
     */
    private static function requests(mixed $requests, array &$errors): void
    {
        if (! is_array($requests) || ! array_is_list($requests) || $requests === [] || count($requests) > self::MAX_REQUESTS) {
            $errors[] = 'requests must be a list of 1-'.self::MAX_REQUESTS;

            return;
        }
        foreach ($requests as $i => $r) {
            if (! is_array($r)) {
                $errors[] = "requests.$i must be an object";

                continue;
            }
            self::closed($r, ['route', 'host', 'status_class', 'window_start', 'bucket_version', 'counts'], "requests.$i", $errors);
            if (! is_string($r['route'] ?? null) || $r['route'] === '' || strlen($r['route']) > 160) {
                $errors[] = "requests.$i.route invalid";
            }
            if (array_key_exists('host', $r) && (! is_string($r['host']) || $r['host'] === '' || strlen($r['host']) > 120)) {
                $errors[] = "requests.$i.host invalid";
            }
            if (! is_string($r['status_class'] ?? null) || strlen($r['status_class']) > 8) {
                $errors[] = "requests.$i.status_class invalid";
            }
            $start = $r['window_start'] ?? null;
            if (! self::time($start) || strtotime($start) === false || strtotime($start) % 300 !== 0 || str_contains($start, '.')) {
                $errors[] = "requests.$i.window_start must be a 5-minute boundary";
            }
            if (! is_int($r['bucket_version'] ?? null) || $r['bucket_version'] < 1) {
                $errors[] = "requests.$i.bucket_version invalid";
            }
            $counts = $r['counts'] ?? null;
            if (! is_array($counts) || ! array_is_list($counts) || $counts === [] || count($counts) > self::MAX_BUCKETS) {
                $errors[] = "requests.$i.counts must be a list of 1-".self::MAX_BUCKETS;
            } else {
                foreach ($counts as $n) {
                    if (! is_int($n) || $n < 0 || $n > self::MAX_COUNT) {
                        $errors[] = "requests.$i.counts must be non-negative integers";

                        break;
                    }
                }
            }
        }
    }

    /** @param  array<string, mixed>  $sample  @param  list<string>  $errors */
    private static function sample(array $sample, string $at, array &$errors): void
    {
        self::closed($sample, ['metric', 'subject', 'scope', 'value', 'sampled_at'], $at, $errors);
        $metric = $sample['metric'] ?? null;
        if (! is_string($metric) || ! MetricCatalog::has($metric)) {
            $errors[] = "$at.metric is not in the catalog";
        } elseif (! in_array($sample['scope'] ?? null, MetricCatalog::METRICS[$metric]['scopes'], true)) {
            $errors[] = "$at.scope invalid for $metric";
        }
        if (array_key_exists('subject', $sample) && ! self::identifier($sample['subject'])) {
            $errors[] = "$at.subject must be an identifier";
        }
        $v = $sample['value'] ?? null;
        if ((! is_int($v) && ! is_float($v)) || ! is_finite((float) $v) || abs((float) $v) > self::MAX_VALUE) {
            $errors[] = "$at.value must be a finite number";
        }
        if (! self::time($sample['sampled_at'] ?? null)) {
            $errors[] = "$at.sampled_at must be RFC3339 UTC";
        }
    }

    /** @param  array<mixed>  $body  @param  list<string>  $allowed  @param  list<string>  $errors */
    private static function closed(array $body, array $allowed, string $at, array &$errors): void
    {
        foreach (array_keys($body) as $key) {
            if (! in_array($key, $allowed, true)) {
                $errors[] = "$at has an unknown key";
            }
        }
    }

    private static function identifier(mixed $v): bool
    {
        return is_string($v) && preg_match(self::IDENTIFIER, $v) === 1;
    }

    private static function time(mixed $v): bool
    {
        return is_string($v) && preg_match(self::TIME, $v) === 1
            && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) && (int) substr($v, 11, 2) < 24 && (int) substr($v, 14, 2) < 60 && (int) substr($v, 17, 2) < 60;
    }
}
