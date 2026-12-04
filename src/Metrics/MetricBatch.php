<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

use AgentDesk\Sensor\Sensor;

/** Builds the sensor contract v4 metrics body. A batch is minted once (its `batch_id` never changes) and resent unchanged. */
final class MetricBatch
{
    /**
     * @param  list<array{metric: string, subject?: string, scope: string, value: int|float, sampled_at: string}>  $samples
     * @param  array{count: int, window_start: string, window_end: string}|null  $dropped
     * @param  list<array<string, mixed>>|null  $requests  request-path rollup entries (the additive `requests` key)
     * @return array<string, mixed>
     */
    public static function build(array $samples, ?string $instance, ?array $dropped, string $sampledAt, ?array $requests = null): array
    {
        $batch = [
            'sensor_version' => Sensor::VERSION,
            'contract_version' => 4,
            'payload_type' => 'metrics',
            'batch_id' => self::uuid(),
        ];
        if ($instance !== null && preg_match(MetricBatchSchema::IDENTIFIER, $instance) === 1) {
            $batch['instance'] = $instance;
        }
        $batch['sampled_at'] = $sampledAt;
        $batch['samples'] = array_slice($samples, 0, MetricBatchSchema::MAX_SAMPLES);
        if ($dropped !== null && $dropped['count'] > 0) {
            $batch['dropped'] = $dropped;
        }
        if ($requests !== null) {
            $batch['requests'] = $requests;
        }

        return $batch;
    }

    public static function rfc(float $t): string
    {
        return gmdate('Y-m-d\TH:i:s', (int) $t).'Z';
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
