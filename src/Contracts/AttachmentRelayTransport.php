<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Contracts;

use AgentDesk\Sensor\Transport\Result;

/**
 * The widget relay's report WITH one scrubbed file (`POST /ingest/v{n}/tickets`, multipart). Like the other transports it never throws: no answer is a Result with status 0. The
 * bytes were scrubbed by the caller before they reach here, and nothing here writes them to disk or to the buffer.
 */
interface AttachmentRelayTransport
{
    /** @param  array<string, mixed>  $report  the whitelisted body; `$bytes` the scrubbed file */
    public function submitReportWithFile(array $report, string $idempotencyKey, string $filename, string $bytes): Result;
}
