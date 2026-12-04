<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Capture\Breadcrumbs;

use Illuminate\Foundation\Application;

/** five closed facts about the runtime, built once per process. No config value, environment variable, path or host name. */
final class EnvironmentSnapshot
{
    public const VALUE_MAX = 32;

    /** @var array<string, string>|null */
    private static ?array $built = null;

    /** @return array<string, string> */
    public static function get(): array
    {
        return self::$built ??= [
            'php' => self::clean(PHP_VERSION),
            'framework' => self::clean(Application::VERSION),
            'sapi' => self::clean(PHP_SAPI),
            'os' => self::clean(PHP_OS_FAMILY),
            'memory_limit' => self::clean((string) ini_get('memory_limit')),
        ];
    }

    private static function clean(string $value): string
    {
        $value = substr((string) preg_replace('/[^A-Za-z0-9._:+ -]/', '', $value), 0, self::VALUE_MAX);

        return $value === '' ? 'unknown' : $value;
    }
}
