<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Facts;

/**
 * A SQL statement as text with EVERY literal removed, for the slow-query fact. Input is the statement text only: the sensor never reads the values bound to a query, and a test scans this directory for the words that would.
 *
 * Fail closed: a tokenizer that meets anything it does not fully understand (an unterminated string or comment, a control character, invalid UTF-8, an unknown driver, a backslash whose meaning depends on a server
 * setting, any punctuation outside the known set) returns `<VERB> unparsed` for the WHOLE statement. The output holds no quote, no backslash and no control character
 * (the last line of defence checks it), keeps identifiers, and replaces numbers, strings (with `''`, backslash, `E''`, `X''`, `B''`, `N''`, `U&''`, `_charset''` and `$tag$..$tag$` forms), hex, `TRUE`/`FALSE`/`NULL`
 * and positional `$1` parameters by `?`. `IN (...)` lists and `VALUES` rows collapse to one `?` group.
 *
 * Double-quoted tokens: on mysql, mariadb and sqlite EVERY one is a literal (`?`; SQLite falls back to a string where no such column exists, so its quoted identifiers are given up for privacy); on pgsql and sqlsrv it is an identifier when name-shaped, else `?`. An unknown driver is not scanned at all.
 */
final class SqlNormaliser
{
    public const OUTPUT_MAX = 2000;

    /** A longer statement is not scanned at all (a hostile 1 MB statement costs the same as a small one). */
    public const INPUT_MAX = 50_000;

    private const VERBS = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'WITH', 'CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'SHOW', 'EXPLAIN', 'PRAGMA', 'SET', 'CALL', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE', 'LOCK', 'UNLOCK', 'VACUUM', 'ANALYZE', 'COPY', 'MERGE', 'VALUES', 'TABLE'];

    private const IDENT_START = '/[A-Za-z_\x80-\xff]/';

    private const IDENT_CHAR = '/[A-Za-z0-9_$\x80-\xff]/';

    private const PUNCT = '(),;.*+-/%=<>!|&^~:[]@?';

    /** @var array<string, string> */
    private const MODES = ['mysql' => 'mysql', 'mariadb' => 'mysql', 'pgsql' => 'pgsql', 'sqlite' => 'sqlite', 'sqlsrv' => 'sqlsrv'];

    public static function normalise(string $sql, string $driver): string
    {
        $mode = self::MODES[strtolower($driver)] ?? null;
        $verb = self::verbOf($sql);
        if ($mode === null || strlen($sql) > self::INPUT_MAX || preg_match('//u', $sql) !== 1) {
            return $verb.' unparsed';
        }
        // FAIL CLOSED across readings. Whether a backslash escapes a quote (NO_BACKSLASH_ESCAPES, standard_conforming_strings) and whether a double quote is a string or an identifier (ANSI_QUOTES) are server settings the
        // statement does not carry: tokenize under EVERY reading that applies and require the same output. A statement that RAN is valid under the true reading, so a reading that finds an unterminated string or comment
        // is not it (ignored); readings that all succeed and differ, or a construct whose meaning is ambiguous (`false`), make the whole statement not understood.
        $outs = [];
        foreach (self::readings($sql, $mode) as $bs) {
            $r = self::scan($sql, $mode, $bs);
            if ($r === false) {
                return $verb.' unparsed';
            }
            if ($r !== null) {
                $outs[$r] = true;
            }
        }
        $out = count($outs) === 1 ? (string) array_key_first($outs) : null;
        if ($out === null) {
            return $verb.' unparsed';
        }
        $out = self::collapse(trim((string) preg_replace('/ {2,}/', ' ', $out)));
        if (! self::safe($out)) {
            return $verb.' unparsed';
        }

        return mb_strcut($out, 0, self::OUTPUT_MAX, 'UTF-8');
    }

    /** The last line of defence: a normalised text holds no quote, backslash or control character. */
    public static function safe(string $out): bool
    {
        return $out !== '' && preg_match('/[\'"`\\\\\x00-\x08\x0b-\x1f\x7f]/', $out) !== 1;
    }

    /**
     * The readings of the backslash that can change the tokens of this statement: escapes a quote (MySQL by default, PostgreSQL with standard_conforming_strings off) or does not (NO_BACKSLASH_ESCAPES, PostgreSQL's default).
     * ANSI_QUOTES needs no reading of its own: a double-quoted token under it is delimited as it is with no backslash escape, which the second reading already is.
     *
     * @return list<bool>
     */
    private static function readings(string $sql, string $mode): array
    {
        return ($mode === 'mysql' || $mode === 'pgsql') && str_contains($sql, '\\') ? [true, false] : [false];
    }

    public static function fingerprint(string $normalised): string
    {
        return hash('sha256', $normalised);
    }

    private static function verbOf(string $sql): string
    {
        if (preg_match('/^[\s(]*([A-Za-z]{2,10})\b/', substr($sql, 0, 200), $m) === 1 && in_array(strtoupper($m[1]), self::VERBS, true)) {
            return strtoupper($m[1]);
        }

        return 'UNKNOWN';
    }

    private static function collapse(string $s): string
    {
        $s = preg_replace('/\b(IN)\s*\(\s*\?(?:\s*,\s*\?)*\s*\)/i', '$1 (?)', $s) ?? $s;
        $row = '\(\s*\?(?:\s*,\s*\?)*\s*\)';
        $s = preg_replace('/\b(VALUES)\s*('.$row.')(?:\s*,\s*'.$row.')+/i', '$1 $2', $s) ?? $s;

        return $s;
    }

    /** @return string|null the statement without literals, or null when it is not understood */
    private static function scan(string $sql, string $mode, bool $backslash): string|false|null
    {
        $n = strlen($sql);
        $i = 0;
        $out = '';
        while ($i < $n) {
            $c = $sql[$i];
            if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r") {
                $out .= ' ';
                $i++;

                continue;
            }
            if (ord($c) < 0x20 || $c === "\x7f") {
                return null;
            }
            if ($c === '-' && ($sql[$i + 1] ?? '') === '-' || $c === '#' && $mode === 'mysql') {
                // MySQL: `--` is a comment only before whitespace, a control character or the end; otherwise it is two operators and what follows is code: not understood.
                if ($c === '-' && $mode === 'mysql' && $i + 2 < $n && ord($sql[$i + 2]) > 0x20 && $sql[$i + 2] !== "\x7f") {
                    return false;
                }
                $e = strpos($sql, "\n", $i);
                $end = $e === false ? $n : $e;
                // A line comment ends at \n; some servers also end it at a bare \r. A bare \r inside one is not understood.
                if (preg_match('/\r(?!\n)/', substr($sql, $i, ($e === false ? $n : $e + 1) - $i)) === 1) {
                    return false;
                }
                $i = $end;
                $out .= ' ';

                continue;
            }
            if ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
                // MySQL's executable comments (`/*! */`, MariaDB `/*M! */`) hold CODE: not understood.
                if ($mode === 'mysql' && (($sql[$i + 2] ?? '') === '!' || substr($sql, $i + 2, 2) === 'M!')) {
                    return false;
                }
                $i = self::comment($sql, $i, $mode === 'pgsql' || $mode === 'sqlsrv');
                if ($i < 0) {
                    return null;
                }
                $out .= ' ';

                continue;
            }
            if ($c === "'") {
                $i = self::string($sql, $i, $backslash && ($mode === 'mysql' || $mode === 'pgsql'));
                if ($i < 0) {
                    return null;
                }
                $out .= '?';

                continue;
            }
            if ($c === '"') {
                if ($mode === 'mysql' || $mode === 'sqlite') {
                    // Privacy over usefulness: MySQL reads it as a string and SQLite falls back to one, so on both every double-quoted token is a literal. pgsql and sqlsrv: an identifier under the name rule.
                    $i = self::string($sql, $i, $backslash && $mode === 'mysql', '"');
                    if ($i < 0) {
                        return null;
                    }
                    $out .= '?';
                } else {
                    $name = self::quoted($sql, $i, '"');
                    if ($name === null) {
                        return null;
                    }
                    $out .= $name[0];
                    $i = $name[1];
                }

                continue;
            }
            if ($c === '`') {
                if ($mode !== 'mysql') {
                    return null;
                }
                $name = self::quoted($sql, $i, '`');
                if ($name === null) {
                    return null;
                }
                $out .= $name[0];
                $i = $name[1];

                continue;
            }
            if ($c === '$' && $mode === 'pgsql') {
                if (preg_match('/\G\$(\d+)/A', $sql, $m, 0, $i) === 1) {
                    $out .= '?';
                    $i += strlen($m[0]);

                    continue;
                }
                if (preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*)?\$/A', $sql, $m, 0, $i) === 1) {
                    $close = strpos($sql, $m[0], $i + strlen($m[0]));
                    if ($close === false) {
                        return null;
                    }
                    $i = $close + strlen($m[0]);
                    $out .= '?';

                    continue;
                }

                return null;
            }
            if (ctype_digit($c) || $c === '.' && ctype_digit($sql[$i + 1] ?? '') && ! self::afterWord($out)) {
                if (self::afterWord($out) && ctype_digit($c)) {
                    // `t1` is an identifier and was consumed whole below; a digit right after a word with no space is `a.1`-like: not understood.
                    return null;
                }
                preg_match('/\G(?:\d+(?:\.\d*)?(?:[eE][+-]?\d+)?|\.\d+(?:[eE][+-]?\d+)?)[A-Za-z0-9_\x80-\xff]*/A', $sql, $m, 0, $i);
                if (($m[0] ?? '') === '') {
                    return null;
                }
                $i += strlen($m[0]);
                if (($sql[$i] ?? '') === '$') {
                    return false; // a number glued to a `$` (a dollar quote? an identifier?) is not understood
                }
                $out .= '?';

                continue;
            }
            if (preg_match(self::IDENT_START, $c) === 1) {
                $j = $i;
                while ($j < $n && preg_match(self::IDENT_CHAR, $sql[$j]) === 1) {
                    $j++;
                }
                $word = substr($sql, $i, $j - $i);
                $next = $sql[$j] ?? '';
                // A string prefix (E'..' X'..' B'..' N'..' U&'..' _utf8'..'): the prefix goes with the literal.
                if ($next === "'" && preg_match('/^(?:[EeXxBbNn]|_[A-Za-z0-9]{1,16})$/D', $word) === 1) {
                    $esc = ($mode === 'pgsql' && ($word === 'E' || $word === 'e')) ? true : ($backslash && ($mode === 'mysql' || $mode === 'pgsql'));
                    $i = self::string($sql, $j, $esc);
                    if ($i < 0) {
                        return null;
                    }
                    $out .= '?';

                    continue;
                }
                if (($word === 'U' || $word === 'u') && $next === '&' && ($sql[$j + 1] ?? '') === "'") {
                    $i = self::string($sql, $j + 1, false);
                    if ($i < 0) {
                        return null;
                    }
                    $out .= '?';

                    continue;
                }
                if (strlen($word) > 64) {
                    return null;
                }
                $out .= preg_match('/^(?:TRUE|FALSE|NULL)$/Di', $word) === 1 ? '?' : $word;
                $i = $j;

                continue;
            }
            if (str_contains(self::PUNCT, $c)) {
                $out .= $c;
                $i++;

                continue;
            }

            return null;
        }

        return $out;
    }

    private static function afterWord(string $out): bool
    {
        $last = substr($out, -1);

        return $last !== '' && preg_match('/[A-Za-z0-9_$\x80-\xff]/', $last) === 1;
    }

    /** @return int the offset after the comment, or -1 when it never ends */
    private static function comment(string $sql, int $at, bool $nested): int
    {
        $depth = 0;
        $n = strlen($sql);
        $i = $at;
        while ($i < $n) {
            $two = substr($sql, $i, 2);
            if ($two === '/*' && ($nested || $depth === 0)) {
                $depth++;
                $i += 2;
            } elseif ($two === '*/') {
                $depth--;
                $i += 2;
                if ($depth === 0) {
                    return $i;
                }
            } else {
                $i++;
            }
        }

        return -1;
    }

    /** @return int the offset after the closing quote, or -1 when the string never ends */
    private static function string(string $sql, int $at, bool $backslash, string $q = "'"): int
    {
        $n = strlen($sql);
        $i = $at + 1;
        while ($i < $n) {
            $c = $sql[$i];
            if ($backslash && $c === '\\') {
                $i += 2;
            } elseif ($c === $q) {
                if (($sql[$i + 1] ?? '') === $q) {
                    $i += 2;
                } else {
                    return $i + 1;
                }
            } else {
                $i++;
            }
        }

        return -1;
    }

    /** @return array{0: string, 1: int}|null a quoted name without its quotes (`?` when it is not [A-Za-z0-9_.$]{1,64}: a dynamic name can carry data) and the offset after it; null when it never ends */
    private static function quoted(string $sql, int $at, string $q): ?array
    {
        $n = strlen($sql);
        $i = $at + 1;
        while ($i < $n) {
            if ($sql[$i] === $q) {
                if (($sql[$i + 1] ?? '') === $q) {
                    $i += 2;

                    continue;
                }
                $name = substr($sql, $at + 1, $i - $at - 1);

                return [preg_match('/^[A-Za-z0-9_.$]{1,64}$/D', $name) === 1 ? $name : '?', $i + 1];
            }
            $i++;
        }

        return null;
    }
}
