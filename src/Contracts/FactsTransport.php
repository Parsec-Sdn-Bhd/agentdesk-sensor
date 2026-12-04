<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Contracts;

use AgentDesk\Sensor\Transport\Result;

/** Sends one facts document (`POST /ingest/v4/facts`). It never throws: an unreachable hub is a Result with status 0. */
interface FactsTransport
{
    /** @param  array<string, mixed>  $document */
    public function sendFacts(array $document): Result;
}
