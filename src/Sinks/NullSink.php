<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Sinks;

use AgentDesk\Sensor\Contracts\Sink;

/** The default until a transport is installed: delivers nothing. */
final class NullSink implements Sink
{
    public function deliver(array $event): void {}
}
