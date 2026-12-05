<?php

declare(strict_types=1);

namespace RunResq\Sensor\Contracts;

use RunResq\Sensor\Transport\Result;

/** Sends one metrics batch (`MetricBatch::build()`'s envelope, `payload_type: metrics`) on the events route. It never throws: an unreachable hub is a Result with status 0. */
interface MetricsTransport
{
    /** @param  array<string, mixed>  $batch */
    public function sendMetrics(array $batch): Result;
}
