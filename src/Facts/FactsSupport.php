<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Facts;

use Closure;
use Throwable;

/**
 * Whether the hub takes the facts document, learned from its refusal (404 or 426 from an older hub, or any 4xx but 429): remembered for a day, then ONE document probes again. Also when the last document left, so a
 * quiet client still sends its versions once a day. State is one small file; every method is silent.
 */
final class FactsSupport
{
    public const REPROBE_SECONDS = 86_400;

    public const HEARTBEAT_SECONDS = 86_400;

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(private readonly string $path, ?Closure $clock = null)
    {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    /** A time in the state file that is ahead of the clock (a clock that jumped forward and came back, or a hand edit) counts as no time at all: the state heals itself. */
    private function past(string $key): ?float
    {
        $at = $this->state()[$key] ?? null;

        return is_numeric($at) && (float) $at <= ($this->clock)() ? (float) $at : null;
    }

    public function allowed(): bool
    {
        $at = $this->past('refused_at');

        return $at === null || ($this->clock)() - $at > self::REPROBE_SECONDS;
    }

    public function heartbeatDue(): bool
    {
        $at = $this->past('sent_at');

        return $at === null || ($this->clock)() - $at >= self::HEARTBEAT_SECONDS;
    }

    /** Ask nothing for $seconds (the shared halt rule has not spoken yet but the key was refused). */
    public function backoff(int $seconds): void
    {
        $this->write(['refused_at' => ($this->clock)() - self::REPROBE_SECONDS + $seconds, 'sent_at' => $this->state()['sent_at'] ?? null, 'warned_at' => $this->state()['warned_at'] ?? null, 'health' => $this->lastHealth()]);
    }

    public function refused(): void
    {
        $this->write(['refused_at' => ($this->clock)(), 'sent_at' => $this->state()['sent_at'] ?? null, 'health' => $this->lastHealth()]);
    }

    /** True after the first call: the one local warning is said once a day. */
    public function warned(): bool
    {
        $at = $this->past('warned_at');
        if ($at !== null && ($this->clock)() - $at < 86_400) {
            return true;
        }
        $this->write($this->state() + ['warned_at' => ($this->clock)()]);

        return false;
    }

    /** @param  list<string>|null  $health  the codes the delivered document carried; null = it carried none, keep what was last told */
    public function sent(?array $health = null): void
    {
        $this->write(['sent_at' => ($this->clock)(), 'warned_at' => $this->state()['warned_at'] ?? null, 'health' => $health === null ? $this->lastHealth() : implode(',', $health)]);
    }

    /** The health codes the hub was last told, comma-joined ('' = told it is healthy, null = never told). */
    public function lastHealth(): ?string
    {
        $h = $this->state()['health'] ?? null;

        return is_string($h) ? $h : null;
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $state = json_decode((string) @file_get_contents($this->path), true);

        return is_array($state) ? $state : [];
    }

    /** @param  array<string, mixed>  $state */
    private function write(array $state): void
    {
        try {
            $dir = dirname($this->path);
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                return;
            }
            @file_put_contents($this->path, (string) json_encode($state));
        } catch (Throwable) {
            // Never into the host.
        }
    }
}
