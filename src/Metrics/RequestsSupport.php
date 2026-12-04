<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

use AgentDesk\Sensor\Transport\ContractMajors;
use Closure;
use Throwable;

/**
 * Whether the hub takes the metrics body's `requests` key, learned from its refusal (this package has no handshake call; the contract has no discovery, as for {@see ContractMajors}):
 * a hub that refuses a batch carrying `requests` with a 4xx other than 429 and 426 is remembered as not taking it for {@see self::REPROBE_SECONDS}, and no `requests` batch is minted meanwhile; after that ONE batch probes
 * again. Hub first is the deployment order, so a refusal is rare; it costs one request batch an hour, never a sample (a `requests` batch carries none).
 */
final class RequestsSupport
{
    public const REPROBE_SECONDS = 3600;

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(private readonly string $path, ?Closure $clock = null)
    {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public function allowed(): bool
    {
        $state = json_decode((string) @file_get_contents($this->path), true);

        return ! is_array($state) || ! is_numeric($state['refused_at'] ?? null) || ($this->clock)() - (float) $state['refused_at'] > self::REPROBE_SECONDS;
    }

    public function refused(): void
    {
        try {
            $dir = dirname($this->path);
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                return;
            }
            @file_put_contents($this->path, (string) json_encode(['refused_at' => ($this->clock)()]));
        } catch (Throwable) {
            // Never into the host.
        }
    }

    public function accepted(): void
    {
        @unlink($this->path);
    }
}
