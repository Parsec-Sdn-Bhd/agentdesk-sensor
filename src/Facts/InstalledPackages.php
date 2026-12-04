<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Facts;

use Composer\InstalledVersions;
use Throwable;

/**
 * The host's installed Composer packages as `{name, version}`: the package NAME and its pretty version, nothing else. Never an install path, a reference hash or a source URL. The root package is left out; a name or a
 * version that is not the shape of one (a URL, a path, a credential, a long hash) is dropped; at most MAX; sorted by name. A version that is not a release shape (`dev-main`, a branch alias) is sent as the literal `dev`. Read from Composer's runtime data:
 * no file is parsed and no command runs.
 */
final class InstalledPackages
{
    public const MAX = 300;

    public const NAME = '/^[a-z0-9](?:[_.-]?[a-z0-9]+)*\/[a-z0-9](?:[_.-]?[a-z0-9]+)*$/D';

    /** A release: `v12.0.1`, `1.2`, `3.0.0-RC1`, `2.1.0-patch2`. Anything else (a `dev-*` branch, an alias, a hash) is the literal `dev`: a branch name never leaves the host. */
    public const RELEASE = '/^v?\d+(\.\d+){0,3}(-(alpha|beta|rc|p|patch)[.-]?\d*)?$/iD';

    public const DEV = 'dev';

    /** @return list<array{name: string, version: string}> */
    public static function list(): array
    {
        try {
            return self::fromRaw(InstalledVersions::getAllRawData());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<int, mixed>  $datasets  Composer's raw installed data (first = the app's own)
     * @return list<array{name: string, version: string}>
     */
    public static function fromRaw(array $datasets): array
    {
        $first = $datasets[0] ?? null;
        $root = is_array($first) && is_array($first['root'] ?? null) ? ($first['root']['name'] ?? null) : null;
        $out = [];
        foreach ($datasets as $set) {
            foreach (is_array($set) && is_array($set['versions'] ?? null) ? $set['versions'] : [] as $name => $info) {
                $version = is_array($info) ? ($info['pretty_version'] ?? null) : null;
                if (! is_string($name) || $name === $root || ! is_string($version) || ! self::fit($name, self::shape($version))) {
                    continue;
                }
                $out[$name] = ['name' => $name, 'version' => self::shape($version)];
            }
        }
        ksort($out);

        return array_slice(array_values($out), 0, self::MAX);
    }

    /** A release version as it is, anything else the literal `dev`. */
    public static function shape(string $version): string
    {
        return strlen($version) <= 64 && preg_match(self::RELEASE, $version) === 1 ? $version : self::DEV;
    }

    public static function fit(string $name, string $version): bool
    {
        return strlen($name) <= 100 && preg_match(self::NAME, $name) === 1 && ($version === self::DEV || (strlen($version) <= 64 && preg_match(self::RELEASE, $version) === 1));
    }
}
