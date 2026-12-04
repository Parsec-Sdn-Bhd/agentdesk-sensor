<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Capture;

/**
 * The sensor's own fingerprint of an event: SHA-256 over the exception class, the normalised
 * message and the top application frame, computed on the SCRUBBED message. It is the same function the hub's version 1
 * uses (a drift test in the Sensor suite holds the two equal), and it is kept on the captured event only: the wire
 * encoder omits it, because the hub always computes its own and counts a supplied one.
 * A copy, not an import: the package imports nothing from `App\`.
 */
final class LocalFingerprint
{
    /** @param  array<int, mixed>|null  $stackFrames */
    public static function of(string $exceptionClass, ?string $message, ?array $stackFrames): string
    {
        $encoded = '';
        foreach ([$exceptionClass, self::normalise((string) $message), self::topApplicationFrame($stackFrames ?? [])] as $part) {
            $encoded .= strlen($part).':'.$part;
        }

        return hash('sha256', $encoded);
    }

    public static function normalise(string $message): string
    {
        return (string) preg_replace(
            [
                '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i',
                '/\b\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?/',
                '/"[^"]*"|\'[^\']*\'/',
                '#(?<![\w.])/[^\s:]+#',
                '/\d+/',
            ],
            ['{uuid}', '{timestamp}', '{string}', '{path}', '{n}'],
            $message,
        );
    }

    /** @param  array<int, mixed>  $stackFrames */
    public static function topApplicationFrame(array $stackFrames): string
    {
        foreach ($stackFrames as $frame) {
            $file = is_array($frame) && is_string($frame['file'] ?? null) ? $frame['file'] : null;
            if ($file === null || preg_match('#(^|/)vendor/#', $file) === 1) {
                continue;
            }
            $class = is_string($frame['class'] ?? null) ? $frame['class'].'::' : '';
            $function = is_string($frame['function'] ?? null) ? $frame['function'] : '';

            return $file.'|'.$class.$function;
        }

        return '';
    }
}
