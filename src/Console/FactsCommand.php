<?php

declare(strict_types=1);

namespace RunResq\Sensor\Console;

use Illuminate\Console\Command;
use RunResq\Sensor\Facts\FactsDrain;
use RunResq\Sensor\Health\StoreWatch;
use Throwable;

/** `runresq-sensor:facts`: the scheduler's facts delivery (once a minute, only when `facts.enabled`); it never fails and writes nothing to the host's log. */
final class FactsCommand extends Command
{
    protected $signature = 'runresq-sensor:facts';

    protected $description = 'Send the next RunRESQ sensor facts document (jobs, outside services, slow queries) to the hub';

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
