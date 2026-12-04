<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Scrub;

use AgentDesk\Sensor\Widget\ReportFile;

/**
 * Strips an image of everything but the image: jpg, png, gif and webp, by an ALLOW-LIST walk of the file's own segments or chunks. It does not
 * decode or re-encode (the sensor needs only PHP ^8.2 and no image extension, a re-encode is lossy and flattens animation): the pixel data is copied byte for byte, every segment it does not
 * recognise as part of the picture is dropped, and anything malformed, truncated or of an unexpected shape fails closed (`ImageStripFailed`), so a new kind of metadata block is dropped by default.
 *
 *  - JPEG kept: SOI, SOFn, DHT, DAC, DQT, DRI, DNL, SOS with its entropy-coded data, EOI, a JFIF APP0 with NO thumbnail, an Adobe APP14 (12 bytes: the 7 bytes after "Adobe" are version, two flag words and the colour transform, kept as they are). DROPPED: EXIF and XMP (APP1), the ICC profile (APP2, its
 *    description is free text), APP3 to APP13 (Photoshop, IPTC), APP15, COM, JPGn, a JFIF APP0 with a thumbnail and every JFXX extension, every byte after EOI.
 *  - PNG kept: IHDR, PLTE, tRNS, IDAT, IEND and the fixed-size numeric chunks gAMA, cHRM, sRGB, sBIT, bKGD, acTL, fcTL, fdAT, each CRC verified (kept chunks are passed through unmodified, never recomputed).
 *    DROPPED: tEXt, zTXt, iTXt, eXIf, iCCP, tIME, pHYs, sPLT, hIST and every other chunk; every byte after IEND.
 *  - GIF kept: header, screen and colour tables, image data, the Graphic Control Extension, ONE NETSCAPE2.0 block in its exact 19-byte shape (any repeat is dropped; its two loop-count bytes are numbers and are kept as they are). DROPPED: comment, plain-text and every other application extension; every byte after the trailer.
 *  - WebP kept: VP8, VP8L, VP8X (its ICC, EXIF and XMP flag bits cleared), ALPH, ANIM, ANMF (its sub-chunks filtered the same way). DROPPED: EXIF, XMP, ICCP and every other chunk; the RIFF size is rewritten.
 * What it does NOT touch: the picture itself (a face, text in a screenshot); the colour profile is dropped, so colours may shift slightly. The hub holds a twin of this class (`WidgetImageStripper`) and
 * only verifies; a twin test runs both on the same fixtures.
 */
final class ImageStripper
{
    /** One source for the cap: the file limit of the relay. */
    public const MAX_BYTES = ReportFile::MAX_BYTES;

    /** Every loop is bounded by this many steps as well as by the length. */
    private const MAX_STEPS = 200_000;

    private const JPEG_SOF = [0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF];

    private const PNG_KEPT = ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND', 'gAMA', 'cHRM', 'sRGB', 'sBIT', 'bKGD', 'acTL', 'fcTL', 'fdAT'];

    /** @throws ImageStripFailed */
    public static function strip(string $bytes, string $extension): string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new ImageStripFailed('the image is empty or over the limit');
        }
        $out = self::walk($bytes, $extension);
        if (self::walk($out, $extension) !== $out) {
            throw new ImageStripFailed('the stripped image is not stable under a second pass');
        }

        return $out;
    }

    private static function walk(string $bytes, string $extension): string
    {
        return match ($extension) {
            'jpg' => self::jpeg($bytes),
            'png' => self::png($bytes),
            'gif' => self::gif($bytes),
            'webp' => self::webp($bytes),
            default => throw new ImageStripFailed('not an image type'),
        };
    }

    private static function jpeg(string $b): string
    {
        $n = strlen($b);
        if ($n < 4 || ! str_starts_with($b, "\xFF\xD8")) {
            throw new ImageStripFailed('not a jpeg');
        }
        $out = "\xFF\xD8";
        $i = 2;
        $frame = false;
        $scan = false;
        $steps = 0;
        while (true) {
            if (++$steps > self::MAX_STEPS || $i + 1 >= $n || $b[$i] !== "\xFF") {
                throw new ImageStripFailed('a jpeg marker is missing or the file is truncated');
            }
            $fill = 0;
            while ($i + 1 < $n && $b[$i + 1] === "\xFF") {
                $i++;
                if (++$fill > self::MAX_STEPS) {
                    throw new ImageStripFailed('too many fill bytes');
                }
            }
            if ($i + 1 >= $n) {
                throw new ImageStripFailed('truncated');
            }
            $m = ord($b[$i + 1]);
            $i += 2;
            if ($m === 0xD9) {
                if (! $frame || ! $scan) {
                    throw new ImageStripFailed('a jpeg without a frame and a scan');
                }

                return $out."\xFF\xD9";
            }
            if ($m === 0x00 || $m === 0x01 || $m === 0xD8 || ($m >= 0xD0 && $m <= 0xD7)) {
                throw new ImageStripFailed('a marker that cannot stand here');
            }
            if ($i + 2 > $n) {
                throw new ImageStripFailed('truncated');
            }
            $length = (ord($b[$i]) << 8) | ord($b[$i + 1]);
            $end = $i + $length;
            if ($length < 2 || $end > $n) {
                throw new ImageStripFailed('a jpeg segment runs past the end');
            }
            $data = substr($b, $i + 2, $length - 2);
            $segment = "\xFF".chr($m).substr($b, $i, $length);
            $keep = false;
            if (in_array($m, self::JPEG_SOF, true)) {
                $keep = true;
                $frame = true;
            } elseif (in_array($m, [0xC4, 0xCC, 0xDB, 0xDD, 0xDC], true)) {
                $keep = true;
            } elseif ($m === 0xDA) {
                $keep = true;
                $scan = true;
            } elseif ($m === 0xE0) {
                $keep = strlen($data) === 14 && str_starts_with($data, "JFIF\0") && $data[12] === "\0" && $data[13] === "\0";
            } elseif ($m === 0xEE) {
                $keep = strlen($data) === 12 && str_starts_with($data, 'Adobe');
            } elseif (! (($m >= 0xE1 && $m <= 0xED) || $m === 0xEF || $m === 0xFE || ($m >= 0xF0 && $m <= 0xFD))) {
                throw new ImageStripFailed('a jpeg segment this stripper does not know');
            }
            if ($m !== 0xDA) {
                $out .= $keep ? $segment : '';
                $i = $end;

                continue;
            }
            // The scan: entropy-coded data up to the next marker that is not a stuffed zero, a restart or a fill byte.
            $j = $end;
            $inScan = 0;
            while (true) {
                if (++$inScan > self::MAX_STEPS) {
                    throw new ImageStripFailed('too many scan steps');
                }
                $p = strpos($b, "\xFF", $j);
                if ($p === false || $p + 1 >= $n) {
                    throw new ImageStripFailed('a jpeg scan without an end');
                }
                $next = ord($b[$p + 1]);
                if ($next === 0x00 || ($next >= 0xD0 && $next <= 0xD7)) {
                    $j = $p + 2;
                } elseif ($next === 0xFF) {
                    $j = $p + 1;
                } else {
                    break;
                }
            }
            $out .= $segment.substr($b, $end, $p - $end);
            $i = $p;
        }
    }

    private static function png(string $b): string
    {
        $n = strlen($b);
        $signature = "\x89PNG\r\n\x1A\n";
        if ($n < 8 + 12 || ! str_starts_with($b, $signature)) {
            throw new ImageStripFailed('not a png');
        }
        $out = $signature;
        $i = 8;
        $first = true;
        $data = false;
        for ($steps = 0; $steps < self::MAX_STEPS; $steps++) {
            if ($i + 12 > $n) {
                throw new ImageStripFailed('a png chunk is truncated');
            }
            $length = unpack('N', $b, $i)[1];
            $type = substr($b, $i + 4, 4);
            if ($length > $n - $i - 12 || preg_match('/\A[A-Za-z]{4}\z/', $type) !== 1) {
                throw new ImageStripFailed('a png chunk is malformed');
            }
            if ($first && ($type !== 'IHDR' || $length !== 13)) {
                throw new ImageStripFailed('a png must start with IHDR');
            }
            $first = false;
            if (! in_array($type, self::PNG_KEPT, true) && ctype_upper($type[0])) {
                throw new ImageStripFailed('a png critical chunk this stripper does not know');
            }
            if (in_array($type, self::PNG_KEPT, true)) {
                $payload = substr($b, $i + 8, $length);
                if (unpack('N', $b, $i + 8 + $length)[1] !== crc32($type.$payload)) {
                    throw new ImageStripFailed('a png chunk has a bad CRC');
                }
                if (! self::pngSizeOk($type, $length)) {
                    throw new ImageStripFailed('a png chunk has a size it cannot have');
                }
                $out .= substr($b, $i, 12 + $length);
                $data = $data || $type === 'IDAT';
            }
            $i += 12 + $length;
            if ($type === 'IEND') {
                if ($length !== 0 || ! $data) {
                    throw new ImageStripFailed('a png without image data');
                }

                return $out;
            }
        }
        throw new ImageStripFailed('too many png chunks');
    }

    private static function pngSizeOk(string $type, int $length): bool
    {
        return match ($type) {
            'IHDR' => $length === 13,
            'IEND' => $length === 0,
            'PLTE' => $length % 3 === 0 && $length >= 3 && $length <= 768,
            'tRNS' => $length <= 256,
            'gAMA' => $length === 4,
            'cHRM' => $length === 32,
            'sRGB' => $length === 1,
            'sBIT' => $length >= 1 && $length <= 4,
            'bKGD' => in_array($length, [1, 2, 6], true),
            'acTL' => $length === 8,
            'fcTL' => $length === 26,
            'fdAT' => $length >= 4,
            default => true,
        };
    }

    private static function gif(string $b): string
    {
        $n = strlen($b);
        if ($n < 14 || ! in_array(substr($b, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            throw new ImageStripFailed('not a gif');
        }
        $i = 13;
        if ((ord($b[10]) & 0x80) !== 0) {
            $i += 3 * (1 << ((ord($b[10]) & 7) + 1));
        }
        if ($i >= $n) {
            throw new ImageStripFailed('truncated');
        }
        $out = substr($b, 0, $i);
        $images = 0;
        $loop = false;
        for ($steps = 0; $steps < self::MAX_STEPS; $steps++) {
            if ($i >= $n) {
                throw new ImageStripFailed('a gif without a trailer');
            }
            $code = ord($b[$i]);
            if ($code === 0x3B) {
                if ($images === 0) {
                    throw new ImageStripFailed('a gif without an image');
                }

                return $out.';';
            }
            if ($code === 0x2C) {
                if ($i + 10 > $n) {
                    throw new ImageStripFailed('truncated');
                }
                $j = $i + 10;
                if ((ord($b[$i + 9]) & 0x80) !== 0) {
                    $j += 3 * (1 << ((ord($b[$i + 9]) & 7) + 1));
                }
                $j = self::gifBlocks($b, $j + 1);
                $out .= substr($b, $i, $j - $i);
                $images++;
                $i = $j;

                continue;
            }
            if ($code !== 0x21 || $i + 2 >= $n) {
                throw new ImageStripFailed('a gif block this stripper does not know');
            }
            $label = ord($b[$i + 1]);
            if ($label === 0xF9) {
                if ($i + 8 > $n || $b[$i + 2] !== "\x04" || $b[$i + 7] !== "\0") {
                    throw new ImageStripFailed('a malformed graphic control extension');
                }
                $out .= substr($b, $i, 8);
                $i += 8;

                continue;
            }
            if ($label === 0xFF && ! $loop && $i + 19 <= $n && $b[$i + 2] === "\x0B" && substr($b, $i + 3, 11) === 'NETSCAPE2.0' && substr($b, $i + 14, 2) === "\x03\x01" && $b[$i + 18] === "\0") {
                $out .= substr($b, $i, 19);
                $loop = true;
                $i += 19;

                continue;
            }
            $i = self::gifBlocks($b, $i + 2);
        }
        throw new ImageStripFailed('too many gif blocks');
    }

    /** The index after the sub-blocks that start at $j, up to and including their zero terminator. */
    private static function gifBlocks(string $b, int $j): int
    {
        $n = strlen($b);
        for ($steps = 0; $steps < self::MAX_STEPS; $steps++) {
            if ($j >= $n) {
                throw new ImageStripFailed('a gif sub-block is truncated');
            }
            $size = ord($b[$j]);
            $j += 1 + $size;
            if ($size === 0) {
                return $j;
            }
            if ($j > $n) {
                throw new ImageStripFailed('a gif sub-block runs past the end');
            }
        }
        throw new ImageStripFailed('too many gif sub-blocks');
    }

    private static function webp(string $b): string
    {
        $n = strlen($b);
        if ($n < 20 || ! str_starts_with($b, 'RIFF') || substr($b, 8, 4) !== 'WEBP') {
            throw new ImageStripFailed('not a webp');
        }
        $end = unpack('V', $b, 4)[1] + 8;
        if ($end > $n || $end < 20 || ($end & 1) !== 0) {
            throw new ImageStripFailed('the webp size is wrong');
        }
        $body = '';
        $image = false;
        $i = 12;
        for ($steps = 0; $i < $end; $steps++) {
            if ($steps >= self::MAX_STEPS || $i + 8 > $end) {
                throw new ImageStripFailed('a webp chunk is truncated');
            }
            $fourcc = substr($b, $i, 4);
            $size = unpack('V', $b, $i + 4)[1];
            $next = $i + 8 + $size + ($size & 1);
            if ($next > $end) {
                throw new ImageStripFailed('a webp chunk runs past the end');
            }
            $payload = substr($b, $i + 8, $size);
            $i = $next;
            switch ($fourcc) {
                case 'VP8X':
                    if ($size !== 10) {
                        throw new ImageStripFailed('a malformed VP8X');
                    }
                    $payload = chr(ord($payload[0]) & ~(0x20 | 0x08 | 0x04)).substr($payload, 1);
                    break;
                case 'VP8 ':
                case 'VP8L':
                    $image = true;
                    break;
                case 'ALPH':
                    break;
                case 'ANIM':
                    if ($size !== 6) {
                        throw new ImageStripFailed('a malformed ANIM');
                    }
                    break;
                case 'ANMF':
                    if ($size < 16) {
                        throw new ImageStripFailed('a malformed ANMF');
                    }
                    $payload = substr($payload, 0, 16).self::webpFrame(substr($payload, 16));
                    $image = true;
                    break;
                default:
                    continue 2;
            }
            $length = strlen($payload);
            $body .= $fourcc.pack('V', $length).$payload.(($length & 1) === 1 ? "\0" : '');
        }
        if (! $image) {
            throw new ImageStripFailed('a webp without image data');
        }

        return 'RIFF'.pack('V', 4 + strlen($body)).'WEBP'.$body;
    }

    /** The sub-chunks of one animation frame: ALPH, VP8 and VP8L are kept, any other dropped; at most 16. */
    private static function webpFrame(string $frame): string
    {
        $n = strlen($frame);
        $out = '';
        $i = 0;
        for ($steps = 0; $i < $n; $steps++) {
            if ($steps >= 16 || $i + 8 > $n) {
                throw new ImageStripFailed('a webp frame is malformed');
            }
            $fourcc = substr($frame, $i, 4);
            $size = unpack('V', $frame, $i + 4)[1];
            $next = $i + 8 + $size + ($size & 1);
            if ($next > $n) {
                throw new ImageStripFailed('a webp frame chunk runs past the end');
            }
            if (in_array($fourcc, ['ALPH', 'VP8 ', 'VP8L'], true)) {
                $out .= substr($frame, $i, $next - $i);
            }
            $i = $next;
        }

        return $out;
    }
}
