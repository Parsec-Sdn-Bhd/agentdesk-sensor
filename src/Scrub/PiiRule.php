<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Scrub;

/**
 * One of a client's own PII scrub rules: `field_name` (a key-name fragment redacted like `password`) or `value_pattern` (a regular expression applied to every string). Rules ADD to the
 * built-in patterns and never switch one off. The hub checks a rule with {@see self::problem()} before storing it and the sensor re-checks every rule it receives, so the one definition of "a usable
 * rule" is this class; a rule that fails is dropped on its own, never the whole list.
 */
final class PiiRule
{
    public const KINDS = ['field_name', 'value_pattern'];

    public const MAX_PATTERN = 200;

    /** A key fragment of fewer normalised characters would redact almost every key. */
    public const MIN_FIELD_NAME = 3;

    /** Active rules a client may hold (bounds the config body and the scrub cost). */
    public const MAX_RULES = 50;

    /** One probe's allowance. A rule that needs longer than this on a probe is refused. */
    public const PROBE_BUDGET_MS = 25;

    /** Backtracking allowance during the probe and the scrub (the JIT ignores `pcre.backtrack_limit`, so it is switched off for both). */
    public const BACKTRACK_LIMIT = 100_000;

    /**
     * The probe strings, each a classic worst case for a nested or overlapping quantifier: a long run of one letter ending in a character that fails, a long run of digits, a run of `a@` pairs, a run of
     * letter-letter-space triples, and a run of hyphens. Each is 1 KiB, the sensor's own cap on a value.
     *
     * @return list<string>
     */
    public static function probes(): array
    {
        return [str_repeat('a', 1023).'!', str_repeat('1', 1023).'x', str_repeat('a@', 512), str_repeat('ab ', 341).'!', str_repeat('-', 1023).'!'];
    }

    /**
     * Ordinary code paths (a frame's file) and plain prose a value rule must leave alone: the longest is 1 KiB, the sensor's own cap on a value, and ends in `.php`, the shape on which a
     * nested quantifier blows up. A rule that changes one, or cannot finish on one, is refused.
     *
     * @return list<string>
     */
    public static function codePaths(): array
    {
        return [
            '/var/www/html/app/Http/Controllers/OrderController.php',
            'vendor/laravel/framework/src/Illuminate/Foundation/Http/Kernel.php',
            '/home/forge/site.example.com/app/Models/User.php',
            '/var/www/'.str_repeat('app/', 250).'Foo.php',
        ];
    }

    /** @return list<string> */
    public static function prose(): array
    {
        return ['The request could not be completed because the record was not found.', 'Undefined array key "name" while reading the file', 'SQLSTATE connection refused after 3 attempts'];
    }

    public function __construct(public readonly string $kind, public readonly string $pattern) {}

    /** @return self|null a usable rule from one decoded `{kind, pattern}` entry, or null */
    public static function fromArray(mixed $entry): ?self
    {
        if (! is_array($entry) || ! is_string($entry['kind'] ?? null) || ! is_string($entry['pattern'] ?? null) || self::problem($entry['kind'], $entry['pattern']) !== null) {
            return null;
        }

        return new self($entry['kind'], $entry['pattern']);
    }

    /** @return list<self> every usable rule of a decoded list, at most {@see self::MAX_RULES}; anything else is dropped */
    public static function listFrom(mixed $entries): array
    {
        $rules = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            $rule = self::fromArray($entry);
            if ($rule !== null && count($rules) < self::MAX_RULES) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /** @return string|null why a rule is not usable: `kind`, `length`, `encoding`, `too_short`, `not_compilable`, `matches_empty`, `too_slow`, `matches_code_path` or `matches_prose`; null when it is */
    public static function problem(string $kind, string $pattern): ?string
    {
        if (! in_array($kind, self::KINDS, true)) {
            return 'kind';
        }
        if ($pattern === '' || strlen($pattern) > self::MAX_PATTERN || trim($pattern) === '') {
            return 'length';
        }
        if (str_contains($pattern, "\0") || ! mb_check_encoding($pattern, 'UTF-8')) {
            return 'encoding';
        }
        if ($kind === 'field_name') {
            return strlen(Scrubber::normalised($pattern)) < self::MIN_FIELD_NAME ? 'too_short' : null;
        }

        return self::regexProblem(self::regex($pattern));
    }

    /** The delimited expression. The delimiter is a control character, so no pattern needs escaping to hold it. */
    public static function regex(string $pattern): string
    {
        return "\x01".$pattern."\x01u";
    }

    public function expression(): string
    {
        return self::regex($this->pattern);
    }

    /** The normalised fragment of a `field_name` rule, the form a key is compared in. */
    public function fragment(): string
    {
        return Scrubber::normalised($this->pattern);
    }

    private static function regexProblem(string $expression): ?string
    {
        return self::guarded(function () use ($expression): ?string {
            if (@preg_match($expression, '') === false) {
                return 'not_compilable';
            }
            if (preg_match($expression, '') === 1) {
                return 'matches_empty'; // it would put a mark between every character
            }
            foreach (self::probes() as $probe) {
                $started = hrtime(true);
                $result = @preg_replace($expression, Scrubber::REDACTED, $probe);
                if ($result === null || (hrtime(true) - $started) / 1_000_000 > self::PROBE_BUDGET_MS) {
                    return 'too_slow';
                }
            }

            foreach ([['matches_code_path', self::codePaths()], ['matches_prose', self::prose()]] as [$problem, $samples]) {
                foreach ($samples as $sample) {
                    $started = hrtime(true);
                    $result = @preg_replace($expression, Scrubber::REDACTED, $sample);
                    if ($result === null || (hrtime(true) - $started) / 1_000_000 > self::PROBE_BUDGET_MS) {
                        return 'too_slow'; // a rule that cannot finish on an ordinary path is the one that blinds capture (spike S8)
                    }
                    if ($result !== $sample) {
                        return $problem;
                    }
                }
            }

            return null;
        });
    }

    /**
     * Runs $work with the JIT off and the backtrack limit low, so a catastrophic expression ends in an error instead of a hang, and puts both back.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function guarded(callable $work): mixed
    {
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', (string) self::BACKTRACK_LIMIT);
        try {
            return $work();
        } finally {
            ini_set('pcre.jit', $jit === false ? '1' : $jit);
            ini_set('pcre.backtrack_limit', $limit === false ? '1000000' : $limit);
        }
    }
}
