<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Health;

use AgentDesk\Sensor\Contracts\Counter;
use Throwable;

/** Run by the scheduled commands: check the store as this user, heal what is safe, count and say it ONCE an hour when something is wrong. Never throws. */
final class StoreWatch
{
    public const COUNTER = 'store_unhealthy';

    public function __construct(private readonly StoreHealth $health, private readonly Counter $counter, private readonly string $root) {}

    /** @return list<string> the problems that remain after healing */
    public function run(): array
    {
        try {
            if ($this->health->problems() === []) {
                return [];
            }
            $this->health->heal();
            $problems = $this->afterHeal();
            if ($problems !== []) {
                $this->counter->increment(self::COUNTER);
                StoreAlarm::raise($this->root, $problems);
            }

            return $problems;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    private function afterHeal(): array
    {
        return $this->health->problems();
    }
}
