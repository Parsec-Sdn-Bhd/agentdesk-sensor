<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Console;

use AgentDesk\Sensor\Buffer\Flusher;
use AgentDesk\Sensor\Contracts\MetricsTransport;
use AgentDesk\Sensor\Contracts\Transport;
use AgentDesk\Sensor\Facts\FactsRecorder;
use AgentDesk\Sensor\Metrics\MetricDrain;
use Illuminate\Console\Command;

/** `agentdesk-sensor:flush`: the scheduler's retry (once a minute), so buffered events leave without a new error to trigger it. */
final class FlushCommand extends Command
{
    protected $signature = 'agentdesk-sensor:flush';

    protected $description = 'Send buffered AgentDesk sensor events to the hub when a retry is due';

    public function handle(Flusher $flusher): int
    {
        $flusher->flushIfDue(Flusher::COMMAND_BUDGET_SECONDS);
        // Metrics leave after the events and never delay them; a transport that cannot carry them sends none.
        if ($this->laravel->make(Transport::class) instanceof MetricsTransport) {
            $this->laravel->make(MetricDrain::class)->drain();
        }

        // Facts turned off: whatever they left on the disk goes (one is_dir while there is nothing to remove).
        if (! (bool) config('agentdesk-sensor.facts.enabled', false) && is_dir(storage_path('agentdesk-sensor/facts'))) {
            $this->laravel->make(FactsRecorder::class)->purge(storage_path('agentdesk-sensor/facts-pending.json'), storage_path('agentdesk-sensor/facts-support.json'));
        }

        return self::SUCCESS;
    }
}
