<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Facts;

use AgentDesk\Sensor\Metrics\RequestKeys;

/**
 * The only thing the sensor keeps of an outbound HTTP call's address: the lower-case host NAME. No scheme, port, userinfo, path or query; no IP literal (any form); a name that is internal or private by rule
 * (a single label, or one of the reserved internal suffixes) is dropped, because it describes the client's own network, not an outside service.
 */
final class OutsideHost
{
    private const INTERNAL_SUFFIXES = ['localhost', 'local', 'localdomain', 'internal', 'intranet', 'lan', 'home', 'corp', 'private', 'test', 'invalid', 'example', 'svc', 'cluster', 'docker', 'host', 'home.arpa', 'in-addr.arpa', 'ip6.arpa'];

    /** A host with more labels than this, or with more distinct subdomains of one parent in a window than {@see self::MAX_SUBDOMAINS}, is sent as `*.parent` (a per-user or per-tenant name can carry data). */
    public const MAX_LABELS = 3;

    public const MAX_SUBDOMAINS = 20;

    /** @param  list<string>  $allow  hosts the install vouches for: never collapsed */
    public static function of(string $url, array $allow = []): ?string
    {
        $parts = parse_url(trim($url));
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;
        if (! is_string($host)) {
            return null;
        }
        $host = self::checked(strtolower(rtrim($host, '.')));
        if ($host === null) {
            return null;
        }
        if (in_array($host, $allow, true)) {
            return $host;
        }
        $labels = explode('.', $host);

        return count($labels) > self::MAX_LABELS ? self::deep($host) : $host;
    }

    /** More than MAX_LABELS labels: `*.` and the LAST three, so no inner label (a per-user name) survives. Idempotent on a result. */
    public static function deep(string $host): string
    {
        $labels = explode('.', ltrim($host, '*.'));

        return count($labels) > self::MAX_LABELS ? '*.'.implode('.', array_slice($labels, -self::MAX_LABELS)) : $host;
    }

    /** `*.` and the host without its first label. */
    public static function parentOf(string $host): string
    {
        return '*.'.substr($host, (int) strpos($host, '.') + 1);
    }

    /** Whether a host (or a `*.parent`) as stored in a line or a document is one the sensor could have produced. */
    public static function valid(string $host): bool
    {
        if (str_starts_with($host, '*.')) {
            $rest = substr($host, 2);

            return substr_count($rest, '.') >= 1 && self::checked($rest) === $rest;
        }

        return self::checked($host) === $host;
    }

    private static function checked(string $host): ?string
    {
        if (! str_contains($host, '.') || ! RequestKeys::host($host)) {
            return null; // a single label, an IP literal (v4, v6, bracketed), or not a hostname
        }
        if (preg_match('/^[0-9a-f.:x]+$/D', $host) === 1 && preg_match('/^\d[\d.x]*$/D', $host) === 1) {
            return null;
        }
        if (preg_match('/(?:^|[.\-])\d{1,3}[.\-]\d{1,3}[.\-]\d{1,3}[.\-]\d{1,3}(?:[.\-]|$)/', $host) === 1) {
            return null; // an IP address written into a name (10.0.0.1.nip.io)
        }
        $labels = explode('.', $host);
        if (preg_match('/^\d+$/D', end($labels)) === 1) {
            return null; // a numeric last label is never a TLD: a dotted or shortened IP
        }
        foreach (self::INTERNAL_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return null;
            }
        }

        return $host;
    }
}
