<?php

declare(strict_types=1);

namespace RunResq\Sensor\Console;

use Illuminate\Console\Command;
use RunResq\Sensor\Buffer\Flusher;
use RunResq\Sensor\Contracts\MetricsTransport;
use RunResq\Sensor\Contracts\Transport;
use RunResq\Sensor\Facts\FactsRecorder;
use RunResq\Sensor\Metrics\MetricDrain;

/** `runresq-sensor:flush`: the scheduler's retry (once a minute), so buffered events leave without a new error to trigger it. */
final class FlushCommand extends Command
{
    protected $signature = 'runresq-sensor:flush';

    protected $description = 'Send buffered RunRESQ sensor events to the hub when a retry is due';

    public function handle(Flusher $flusher): int
    {
        $flusher->flushIfDue(Flusher::COMMAND_BUDGET_SECONDS);
        // Metrics leave after the events and never delay them; a transport that cannot carry them sends none.
        if ($this->laravel->make(Transport::class) instanceof MetricsTransport) {
            $this->laravel->make(MetricDrain::class)->drain();
        }

        // Facts turned off: whatever they left on the disk goes (one is_dir while there is nothing to remove).
        if (! (bool) config('runresq-sensor.facts.enabled', false) && is_dir(storage_path('runresq-sensor/facts'))) {
            $this->laravel->make(FactsRecorder::class)->purge(storage_path('runresq-sensor/facts-pending.json'), storage_path('runresq-sensor/facts-support.json'));
        }

        return self::SUCCESS;
    }
}
