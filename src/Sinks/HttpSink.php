<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Sinks;

use AgentDesk\Sensor\Buffer\Flusher;
use AgentDesk\Sensor\Buffer\RingBuffer;
use AgentDesk\Sensor\Capture\Pipeline;
use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Contracts\Sink;
use Closure;
use Throwable;

/**
 * The installed sink: every event goes to the local buffer first (write-ahead) and is sent after the host's response and
 * from the scheduler. A send that fails leaves the event where it is, which is the end state, and the host's
 * error response never waits on the hub (the 50 ms). A buffer that cannot store the event (a full disk) drops
 * it and counts it; nothing is thrown (AC4).
 */
final class HttpSink implements Sink
{
    /**
     * @param  Closure(Closure): void  $afterResponse  the host's `terminating`
     * @param  Closure(): bool  $detaches  whether the SAPI lets the client go before `terminating` runs (see `detachesClient()`)
     */
    public function __construct(
        private readonly RingBuffer $buffer,
        private readonly Flusher $flusher,
        private readonly Counter $counter,
        private readonly Closure $afterResponse,
        private readonly Closure $detaches,
    ) {}

    /**
     * Laravel's `terminating` callbacks run after the response is sent only where the SAPI detaches the client: PHP-FPM
     * (`fastcgi_finish_request`) and LiteSpeed (`litespeed_finish_request`). Under mod_php, `artisan serve` or CGI the client
     * waits for them, so a flush there would hold the host's error response. Without a detaching SAPI nothing is
     * sent in the request and the per-minute scheduler alone drains the buffer.
     */
    public static function detachesClient(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    public function deliver(array $event): void
    {
        if (! $this->buffer->push($event)) {
            try {
                $this->counter->increment(Pipeline::DROPPED);
            } catch (Throwable) {
                // The counter must not become the outage.
            }

            return;
        }
        if (($this->detaches)()) {
            $this->flusher->scheduleAfterResponse($this->afterResponse);
        }
    }
}
