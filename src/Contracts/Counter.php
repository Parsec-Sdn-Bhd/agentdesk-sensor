<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Contracts;

/** A local counter (`dropped_events`). It lives on the client; nothing here reaches the hub. */
interface Counter
{
    public function increment(string $name): void;

    public function value(string $name): int;
}
