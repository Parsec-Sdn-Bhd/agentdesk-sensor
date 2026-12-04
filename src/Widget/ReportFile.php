<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Widget;

/**
 * What the relay lets a widget report carry as a file. The accepted-type set is ONE constant: {@see self::SCRUBBABLE}. A file is scrubbed on the client's server before
 * it leaves it (BUSINESS_FLOWS A2): text is cleaned of personal-data patterns, an image has its metadata stripped (G1, option A). Every other type the hub's policy admits (pdf, Office files, zip) holds
 * personal data neither can reach, so the relay refuses it with the scrub failure rather than send it unscrubbed (fail closed).
 */
final class ReportFile
{
    /** Text the sensor's patterns can clean (`Scrubber::scrubFile`). */
    public const TEXT = ['txt', 'log', 'csv'];

    /** Images whose metadata `ImageStripper` removes (the user's ruling G1, option A, 2026-10-16). */
    public const IMAGE = ['jpg', 'png', 'gif', 'webp'];

    /** The extensions the relay will scrub and forward: one file per report, text cleaned or an image stripped; everything else is refused. */
    public const SCRUBBABLE = ['txt', 'log', 'csv', 'jpg', 'png', 'gif', 'webp'];

    /** The hub's whitelist: a type outside it is "not allowed", a type inside it but not scrubbable is a scrub failure. */
    public const WHITELIST = ['jpg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'log', 'zip'];

    public const MAX_BYTES = 10_485_760;

    /** The multipart body the relay reads: the file, the report (65,536) and the framing. */
    public const MAX_BODY_BYTES = 10_485_760 + 131_072;

    /** The cleaned name: no directory, no control byte, valid UTF-8, 1 to 255 bytes; null when none is left. */
    public static function cleanName(string $name): ?string
    {
        if (! mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return null;
        }
        $base = basename(str_replace('\\', '/', $name));

        return $base === '' || $base === '.' || $base === '..' || strlen($base) > 255 ? null : $base;
    }

    /**
     * The extension as the relay reads it: lower case, with `jpeg` as `jpg`: the ONE place the alias lives on this side. Every list above names `jpg` only; the stripper takes the canonical
     * name, and the bytes are still checked (a `.jpeg` that is not a JPEG fails the walk). The hub's twin is `AttachmentUploadPolicy::extension()`.
     */
    public static function extension(string $name): ?string
    {
        $dot = strrpos($name, '.');
        $extension = $dot === false ? null : strtolower(substr($name, $dot + 1));

        return $extension === 'jpeg' ? 'jpg' : $extension;
    }
}
