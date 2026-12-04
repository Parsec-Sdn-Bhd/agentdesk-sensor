<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Console;

use AgentDesk\Sensor\Facts\FactsDrain;
use AgentDesk\Sensor\Health\StoreWatch;
use Illuminate\Console\Command;
use Throwable;

/** `agentdesk-sensor:facts`: the scheduler's facts delivery (once a minute, only when `facts.enabled`); it never fails and writes nothing to the host's log. */
final class FactsCommand extends Command
{
    protected $signature = 'agentdesk-sensor:facts';

    protected $description = 'Send the next AgentDesk sensor facts document (jobs, outside services, slow queries) to the hub';

    public function handle(): int
    {
        try {
            $this->laravel->make(StoreWatch::class)->run();
            $this->laravel->make(FactsDrain::class)->drain();
        } catch (Throwable) {
            // Never into the host.
        }

        return self::SUCCESS;
    }
}
