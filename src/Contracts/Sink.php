<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Contracts;

/**
 * Where a scrubbed, wire-encoded event goes. The transport, ring buffer, backoff and drain (A3) implement this
 * contract; this package ships none of them. An implementation may throw: the pipeline drops the event and counts it.
 */
interface Sink
{
    /** @param  array<string, mixed>  $event  one event of the ingest contract's batch */
    public function deliver(array $event): void;
}
