<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Widget;

use Throwable;

/**
 * The hub's `GET /ingest/v{n}/config` allows 60 requests a minute per installation, and every page view that mounts the widget asks the relay, so a 200 answer is kept for
 * 60 seconds in one small file. Only a 200 is ever kept (an error or a refusal is asked again), and only the two keys the widget reads.
 */
final class ConfigCache
{
    public const TTL_SECONDS = 60;

    public function __construct(private readonly string $path, private readonly \Closure $clock) {}

    /** @return array{locale: string, widget_enabled: bool}|null */
    public function get(): ?array
    {
        try {
            $stored = is_file($this->path) ? json_decode((string) @file_get_contents($this->path), true) : null;
            if (is_array($stored) && is_numeric($stored['at'] ?? null) && ($this->clock)() - (float) $stored['at'] < self::TTL_SECONDS && ($stored['at'] <= ($this->clock)())) {
                return self::shape($stored['data'] ?? null);
            }
        } catch (Throwable) {
            // A cache that cannot be read is a miss.
        }

        return null;
    }

    /** @param  array<string, mixed>|null  $data */
    public function put(?array $data): void
    {
        try {
            $data = self::shape($data);
            $dir = dirname($this->path);
            if ($data === null || (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir))) {
                return;
            }
            $tmp = $this->path.'.'.bin2hex(random_bytes(4)).'.tmp';
            $json = json_encode(['at' => ($this->clock)(), 'data' => $data], JSON_THROW_ON_ERROR);
            if (@file_put_contents($tmp, $json) !== strlen($json) || ! @rename($tmp, $this->path)) {
                @unlink($tmp);
            }
        } catch (Throwable) {
            // A cache that cannot be written is a miss next time.
        }
    }

    /** @return array{locale: string, widget_enabled: bool}|null the two keys the widget reads, or null when the value is not that shape */
    public static function shape(mixed $data): ?array
    {
        if (! is_array($data) || ! in_array($data['locale'] ?? null, ['en', 'ms'], true) || ! is_bool($data['widget_enabled'] ?? null)) {
            return null;
        }

        return ['locale' => $data['locale'], 'widget_enabled' => $data['widget_enabled']];
    }
}
