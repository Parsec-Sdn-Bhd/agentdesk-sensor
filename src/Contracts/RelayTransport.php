<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Contracts;

use AgentDesk\Sensor\Transport\Result;

/** The widget relay's two calls to the hub (`POST /ingest/v{n}/tickets`, `GET /ingest/v{n}/config`). Like Transport, it never throws: no answer is a Result with status 0. */
interface RelayTransport
{
    /** @param  array<string, mixed>  $report  the whitelisted body; `$idempotencyKey` is a uuid the hub dedupes on */
    public function submitReport(array $report, string $idempotencyKey): Result;

    public function config(): Result;
}
