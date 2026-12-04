<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Contracts;

use AgentDesk\Sensor\Transport\Result;

/** `POST /ingest/v{n}/handshake`: tells the hub this installation's sensor is alive (onboarding Verify). It never throws: a failure to reach the hub is a Result with status 0. */
interface HandshakeTransport
{
    public function handshake(string $sensorVersion): Result;
}
