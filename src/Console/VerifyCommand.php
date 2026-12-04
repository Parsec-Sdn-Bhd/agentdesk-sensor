<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Console;

use AgentDesk\Sensor\Contracts\HandshakeTransport;
use AgentDesk\Sensor\Contracts\Transport;
use AgentDesk\Sensor\Sensor;
use AgentDesk\Sensor\Transport\Result;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * `agentdesk-sensor:verify`: run once after setting the env keys. It says hello to the hub (the handshake) and then sends ONE test event, directly and not through the buffer, so the hub's onboarding
 * Verify step can complete (it needs the test event to arrive after the handshake). It prints status lines only: never the key, never the endpoint. Exit code 1, with a plain reason, when a step fails.
 */
final class VerifyCommand extends Command
{
    protected $signature = 'agentdesk-sensor:verify';

    protected $description = 'Handshake with the AgentDesk hub and send one event marked as a test (stored, never a ticket); run once after setting the env keys';

    public function handle(): int
    {
        try {
            if (! config('agentdesk-sensor.endpoint') || ! config('agentdesk-sensor.api_key')) {
                return $this->failed('AGENTDESK_ENDPOINT and AGENTDESK_API_KEY must both be set.');
            }
            $transport = $this->laravel->make(Transport::class);
            if (! $transport instanceof HandshakeTransport) {
                return $this->failed('The configured transport cannot do a handshake.');
            }

            $handshake = $transport->handshake(Sensor::VERSION);
            if ($reason = $this->reason($handshake, 'handshake')) {
                return $this->failed($reason);
            }
            $this->info('Handshake accepted.');

            $sent = $transport->send(['sensor_version' => Sensor::VERSION, 'events' => [$this->testEvent()]]);
            if ($reason = $this->reason($sent, 'test event')) {
                return $this->failed($reason);
            }
            $rejected = $sent->body['data']['rejected'] ?? $sent->body['rejected'] ?? 0;
            if (is_numeric($rejected) && (int) $rejected > 0) {
                return $this->failed('The hub rejected the test event.');
            }
            $this->info('Test event accepted. Open the onboarding Verify step in the console.');

            return self::SUCCESS;
        } catch (Throwable) {
            return $this->failed('The verification could not finish.');
        }
    }

    /** @return array<string, mixed> the smallest event the hub's ingest rules accept, marked as a test (it never becomes a ticket) */
    private function testEvent(): array
    {
        return [
            'is_test' => true,
            'exception_class' => 'AgentDesk\\Sensor\\VerifyTestEvent',
            'environment_name' => (string) (config('agentdesk-sensor.environment') ?: $this->laravel->environment()),
            'release_version' => (string) (config('agentdesk-sensor.release_version') ?: 'unknown'),
            'occurred_at' => Carbon::now('UTC')->format('Y-m-d\TH:i:s.uP'),
            'sensor_event_id' => strtolower((string) Str::uuid()),
            'message' => 'AgentDesk sensor verification test event',
        ];
    }

    /** The plain reason a step failed, or null when it succeeded. */
    private function reason(Result $r, string $step): ?string
    {
        return match (true) {
            $r->status >= 200 && $r->status < 300 => null,
            $r->status === 0 => "The hub could not be reached for the {$step} (check AGENTDESK_ENDPOINT and the network).",
            $r->status === 401, $r->status === 403 => "The hub did not accept the API key for the {$step} (check AGENTDESK_API_KEY).",
            $r->status === 422 => "The hub refused the {$step}; update the sensor.",
            $r->status === 404 => 'The hub has no such address: check AGENTDESK_ENDPOINT is your tenant\'s address.',
            $r->status === 426 => "The hub does not support this sensor's contract version (AGENTDESK_CONTRACT); update the sensor.",
            $r->status === 429 => "The hub is rate limiting the {$step}; try again".($r->retryAfter !== null ? " in {$r->retryAfter} seconds." : ' shortly.'),
            default => "The hub answered the {$step} with an unexpected status ({$r->status}).",
        };
    }

    private function failed(string $reason): int
    {
        $this->error($reason);

        return self::FAILURE;
    }
}
