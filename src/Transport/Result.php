<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Transport;

/** What one batch send came to: the HTTP status (0 when no response arrived), `Retry-After` in seconds, and a JSON body if there was one. */
final class Result
{
    /** @param  array<string, mixed>|null  $body */
    public function __construct(
        public readonly int $status,
        public readonly ?int $retryAfter = null,
        public readonly ?array $body = null,
    ) {}
}
