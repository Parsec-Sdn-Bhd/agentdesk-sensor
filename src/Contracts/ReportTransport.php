<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Contracts;

use AgentDesk\Sensor\Transport\Result;

/** Sends the closing buffer report (`POST /ingest/v{n}/buffer-report`). Like Transport, it never throws: no answer is a Result with status 0. */
interface ReportTransport
{
    /** @param  array{report_id: string, drained_count?: int, dropped_count?: int, window_start?: string, window_end?: string, capture_failed_count?: int, rejected_count?: int}  $report */
    public function report(array $report): Result;
}
