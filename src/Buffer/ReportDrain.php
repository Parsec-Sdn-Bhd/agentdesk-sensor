<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Buffer;

use AgentDesk\Sensor\Contracts\Counter;
use AgentDesk\Sensor\Contracts\RelayTransport;
use AgentDesk\Sensor\Sensor;
use AgentDesk\Sensor\Transport\HttpTransport;
use Closure;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivers the buffered widget reports to `POST /ingest/v{n}/tickets` (A3), oldest first, each with the Idempotency-Key it was acknowledged under, so a replay
 * after a lost answer returns the first reference and never a second ticket. It runs inside the Flusher's lock on every path of a flush, with its OWN schedule.
 *
 * Statuses, per report: 2xx delivered; 429 keeps THAT report (not before Retry-After, capped) and goes on to the next, so one reporter's bucket never holds the
 * others back; 408, 5xx, a redirect and no answer keep everything and back off (the hub is down); 401 and 403 keep it, raise an alarm once and back off; 426 stops until
 * the package's version changes; any other 4xx discards the report and counts it in `rejected_reports` (the hub will never take it). A report older than 48 hours is
 * discarded and counted in `expired_reports`. The reporter's address and the original submission time ride in the body (`reporter_address`, `submitted_at`).
 */
final class ReportDrain
{
    public const REJECTED = 'rejected_reports';

    /** Widget reports acknowledged and then discarded on a hub 4xx; the count {@see CountsReport} tells the hub (ClosingReport shares REJECTED, so this is its own). */
    public const DISCARDED = 'discarded_reports';

    public const EXPIRED = 'expired_reports';

    public const ONE_RUN = 1000;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var Closure(string): void */
    private readonly Closure $alarm;

    /**
     * @param  Closure(): float|null  $clock
     * @param  Closure(): float|null  $random  [0, 1] for the jitter
     * @param  Closure(string): void|null  $alarm
     */
    public function __construct(
        private readonly ReportBuffer $buffer,
        private readonly RelayTransport $transport,
        private readonly Counter $counter,
        ?Closure $clock = null,
        private readonly ?Closure $random = null,
        ?Closure $alarm = null,
        private readonly string $version = Sensor::VERSION,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
        $this->alarm = $alarm ?? function (string $message): void {
            Log::critical($message);
        };
    }

    public function drain(int $budgetSeconds): void
    {
        $state = $this->buffer->state();
        if ($state['halted_version'] === $this->version || ($this->clock)() < $state['next_attempt_at']) {
            return;
        }
        for ($i = $this->buffer->expire(); $i > 0; $i--) {
            $this->count(self::EXPIRED);
        }
        $started = ($this->clock)();
        foreach ($this->buffer->peek(self::ONE_RUN) as $entry) {
            $now = ($this->clock)();
            if ($entry['retry_at'] !== null && $entry['retry_at'] > $now) {
                continue;
            }
            if ($now - $started + HttpTransport::TIMEOUT_SECONDS > $budgetSeconds) {
                return;
            }
            $body = $this->decrypted($entry) + ['submitted_at' => $entry['submitted_at']];
            if ($entry['reporter_address'] !== null) {
                $body['reporter_address'] = $entry['reporter_address'];
            }
            $result = $this->transport->submitReport($body, $entry['idempotency_key']);
            $status = $result->status;
            if ($status >= 200 && $status < 300) {
                $this->buffer->remove($entry['id']);
                $this->buffer->mutate(function (array &$meta): void {
                    $meta['attempt'] = 0;
                    $meta['next_attempt_at'] = 0.0;
                    $meta['halted_version'] = null;
                    $meta['alarms'] = [];
                });
            } elseif ($status === 429) {
                $this->buffer->retryNotBefore($entry['id'], ($this->clock)() + max(Backoff::START_SECONDS, min($result->retryAfter ?? 0, Backoff::CAP_SECONDS)));
            } elseif ($status === 426) {
                $this->count('upgrade_required');
                $this->raise('upgrade_required', 'AgentDesk sensor: the hub requires a newer contract (426); widget reports are kept until the package is upgraded.');
                $version = $this->version;
                $this->buffer->mutate(function (array &$meta) use ($version): void {
                    $meta['halted_version'] = $version;
                });

                return;
            } elseif ($status >= 400 && $status < 500 && ! in_array($status, [401, 403, 408], true)) {
                $this->buffer->remove($entry['id']);
                $this->count(self::REJECTED);
                $this->count(self::DISCARDED);
            } else {
                if (in_array($status, [401, 403], true)) {
                    $this->raise('unauthorized', 'AgentDesk sensor: the hub refused the API key (401/403); widget reports are kept and retried.');
                }
                $this->backOff($result->retryAfter);

                return;
            }
        }
    }

    /**
     * The body as the hub takes it: the encrypted contact email opened. An email that cannot be opened (the application key changed) is left out and the report still goes: the
     * ticket was promised, the reply address is the part that is lost. The warning names the entry by a hash, never by its contents.
     *
     * @param  array{id: string, body: array<string, string>}  $entry
     * @return array<string, string>
     */
    private function decrypted(array $entry): array
    {
        $body = $entry['body'];
        if (! array_key_exists(ReportBuffer::ENCRYPTED_EMAIL, $body)) {
            return $body;
        }
        $sealed = $body[ReportBuffer::ENCRYPTED_EMAIL];
        unset($body[ReportBuffer::ENCRYPTED_EMAIL]);
        try {
            $body['contact_email'] = app(StringEncrypter::class)->decryptString((string) $sealed);
        } catch (Throwable) {
            try {
                Log::warning('agentdesk.relay.contact_email_unreadable', ['entry' => substr(hash('sha256', $entry['id']), 0, 12)]);
            } catch (Throwable) {
                // A log that cannot be written must not become the outage.
            }
        }

        return $body;
    }

    private function backOff(?int $retryAfter): void
    {
        $now = ($this->clock)();
        $this->buffer->mutate(function (array &$meta) use ($now, $retryAfter): void {
            $meta['attempt'] = (int) $meta['attempt'] + 1;
            $delay = Backoff::delay((int) $meta['attempt'], $this->random);
            if ($retryAfter !== null) {
                $delay = max($delay, (float) min($retryAfter, Backoff::CAP_SECONDS));
            }
            $meta['next_attempt_at'] = $now + $delay;
        });
    }

    private function raise(string $kind, string $message): void
    {
        $raised = false;
        $this->buffer->mutate(function (array &$meta) use ($kind, &$raised): void {
            if (! in_array($kind, $meta['alarms'], true)) {
                $meta['alarms'][] = $kind;
                $raised = true;
            }
        });
        if ($raised) {
            try {
                ($this->alarm)($message);
            } catch (Throwable) {
                // An alarm that cannot be raised must not become the outage.
            }
        }
    }

    private function count(string $name): void
    {
        try {
            $this->counter->increment($name);
        } catch (Throwable) {
            // The counter must not become the outage either.
        }
    }
}
