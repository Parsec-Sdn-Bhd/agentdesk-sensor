<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

/**
 * The queues and mounts the sampler reads ("per queue", "per configured mount"). A name is an identifier, never a path, and
 * at most {@see self::MAX} of each are read. An entry that is not usable is dropped and counted in the second element, so a typo costs
 * one entry and a sampler failure count, never the whole reading. Nothing is discovered: only what the install names is read.
 */
final class MetricTargets
{
    public const MAX = 20;

    /**
     * @param  string|list<string>|null  $raw  `emails,default` or a list; null or empty means the connection's own queue
     * @return array{0: list<string>, 1: int} [queue names, dropped entries]; empty names means "the configured queue, as before"
     */
    public static function queues(string|array|null $raw): array
    {
        $names = [];
        $dropped = 0;
        foreach (self::entries($raw) as $entry) {
            if (preg_match(MetricBatchSchema::IDENTIFIER, $entry) !== 1 || in_array($entry, $names, true) || count($names) >= self::MAX) {
                $dropped++;

                continue;
            }
            $names[] = $entry;
        }

        return [$names, $dropped];
    }

    /**
     * @param  string|list<string>|null  $raw  `app=/var/www,data=/var/data` or a list of `name=path`; null or empty means `app` at $default
     * @return array{0: array<string, string>, 1: int} [name => path, dropped entries]
     */
    public static function mounts(string|array|null $raw, string $default): array
    {
        $mounts = [];
        $dropped = 0;
        $entries = self::entries($raw);
        foreach ($entries as $entry) {
            [$name, $path] = array_pad(array_map('trim', explode('=', $entry, 2)), 2, '');
            if (preg_match(MetricBatchSchema::IDENTIFIER, $name) !== 1 || $path === '' || isset($mounts[$name]) || count($mounts) >= self::MAX) {
                $dropped++;

                continue;
            }
            $mounts[$name] = $path;
        }

        return [$mounts === [] && $entries === [] ? ['app' => $default] : $mounts, $dropped];
    }

    /** @return list<string> */
    private static function entries(string|array|null $raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_filter(array_map(fn (mixed $v): string => trim((string) $v), $items), fn (string $v): bool => $v !== ''));
    }
}
