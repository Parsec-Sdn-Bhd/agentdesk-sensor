<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Contracts;

use AgentDesk\Sensor\Transport\Result;

/** Sends one ingest batch (`EventEncoder::batch()`'s envelope). It never throws: a failure to reach the hub is a Result with status 0. */
interface Transport
{
    /** @param  array{sensor_version: string, events: list<array<string, mixed>>}  $batch */
    public function send(array $batch): Result;
}
