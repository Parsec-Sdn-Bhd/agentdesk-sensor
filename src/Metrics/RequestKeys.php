<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Metrics;

/**
 * what a request rollup key may be, checked on the client before anything leaves it. A COPY of the hub's `RequestKeyRules` (the hub's drift test runs both over one corpus). The route is a
 * TEMPLATE (`/orders/{id}`), never a literal URL; the host is a lowercase hostname, never an IP literal; the class is one of four.
 */
final class RequestKeys
{
    public const ROUTE_MAX = 160;

    public const HOST_MAX = 120;

    public const STATUS_CLASSES = ['2xx', '3xx', '4xx', '5xx'];

    private const SEGMENT = '(?:[A-Za-z0-9_.~-]{1,64}|\{[a-z_]{1,32}\})';

    /**
     * A router uri (`orders/{userId}/items/{item?}`) as a key: a leading slash, and each `{param}` as lower snake case without an optional mark or a digit (`{user_id}`). A literal segment is left as it is
     * (and refused by {@see self::route()} when it looks like an id).
     */
    public static function template(string $uri): string
    {
        $route = '/'.ltrim($uri, '/');

        return (string) preg_replace_callback('/\{([^}]*)\}/', function (array $m): string {
            $name = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', rtrim($m[1], '?')));
            $name = trim((string) preg_replace('/[^a-z_]+/', '_', $name), '_');

            return '{'.substr($name === '' ? 'param' : $name, 0, 32).'}';
        }, $route);
    }

    public static function route(mixed $route): bool
    {
        if (! is_string($route) || strlen($route) > self::ROUTE_MAX) {
            return false;
        }
        if ($route === '/') {
            return true;
        }
        if (preg_match('#^(?:/'.self::SEGMENT.')+$#D', $route) !== 1) {
            return false;
        }
        foreach (explode('/', substr($route, 1)) as $segment) {
            if (preg_match('/^(?:[0-9]+|[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}|[0-9a-fA-F]{16,})$/D', $segment) === 1) {
                return false;
            }
        }

        return true;
    }

    public static function host(mixed $host): bool
    {
        return is_string($host) && strlen($host) <= self::HOST_MAX
            && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host) === 1
            && preg_match('/^[0-9]+(?:\.[0-9]+){3}$/D', $host) !== 1;
    }

    /** The class of an HTTP status, or null outside 200 to 599. */
    public static function classOf(int $status): ?string
    {
        return $status >= 200 && $status <= 599 ? intdiv($status, 100).'xx' : null;
    }
}
