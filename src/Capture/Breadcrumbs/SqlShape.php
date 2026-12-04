<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Capture\Breadcrumbs;

/**
 * A SQL statement as a SHAPE: every literal replaced by `?`, so no value an end user typed can be in it. Pure and bounded: the input is cut BEFORE any regex runs (a
 * hostile 100 KB statement costs the same as a 4 KB one), and the result holds none of the characters the hub refuses (a quote, a backslash, a control character, a run of four digits): a digit run is
 * replaced even inside an identifier, a double quote around an identifier is dropped. A statement that cannot be reduced is no shape at all (empty string).
 */
final class SqlShape
{
    public const INPUT_MAX_BYTES = 4_000;

    public const MAX_BYTES = 200;

    public static function of(string $sql): string
    {
        $s = substr($sql, 0, self::INPUT_MAX_BYTES);
        $steps = [
            '~/\*.*?(?:\*/|\z)~s' => ' ',
            '~--[^\n]*~' => ' ',
            '~\'(?:[^\'\\\\]|\\\\.|\'\')*\'~s' => '?',
            '~\'.*~s' => '?', // an unterminated string: the rest is the string
            '~"~' => '',
            '~\b0x[0-9a-f]+~i' => '?',
            '~\d+~' => '?',
            '~\bIN\s*\(\s*(?:\?\s*,\s*)*\?\s*\)~i' => 'IN (?)',
            '~[\\\\\x00-\x1f\x7f\']+~' => ' ',
            '~\s+~' => ' ',
        ];
        foreach ($steps as $pattern => $replacement) {
            $s = preg_replace($pattern, $replacement, $s);
            if ($s === null) {
                return '';
            }
        }

        return mb_strcut(trim($s), 0, self::MAX_BYTES, 'UTF-8');
    }
}
