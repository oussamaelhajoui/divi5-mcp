<?php
namespace Divi5Mcp\Media;

/**
 * Reads the RIFF container of a WebP file to tell whether it carries metadata (EXIF, which can hold GPS
 * coordinates, or XMP). Pure: no WordPress calls, no image decoding, only chunk headers are read.
 *
 * A file that cannot be parsed as a WebP container is "unknown", and unknown is never trusted: hasMetadata() is true.
 */
final class WebpInfo
{
    const FLAG_ANIMATION = 0x02;
    const FLAG_XMP = 0x04;
    const FLAG_EXIF = 0x08;
    const FLAG_ALPHA = 0x10;
    const FLAG_ICC = 0x20;

    /**
     * @return array{exif: bool, xmp: bool, icc: bool, animated: bool, trailing: bool, chunks: string[]}|null null when malformed
     */
    public static function inspect(string $bytes): ?array
    {
        $length = strlen($bytes);
        return self::walk(static function (int $offset, int $count) use ($bytes): string {
            return (string) substr($bytes, $offset, $count);
        }, $length);
    }

    /** Same as inspect() for a file on disk; reads only the chunk headers. */
    public static function inspectFile(string $path): ?array
    {
        $size = @filesize($path);
        $handle = $size === false ? false : @fopen($path, 'rb');
        if ($handle === false || $size === false) {
            return null;
        }
        try {
            return self::walk(static function (int $offset, int $count) use ($handle): string {
                if (@fseek($handle, $offset) !== 0) {
                    return '';
                }
                $data = $count > 0 ? @fread($handle, $count) : '';
                return is_string($data) ? $data : '';
            }, (int) $size);
        } finally {
            fclose($handle);
        }
    }

    /** True when the file has EXIF or XMP, has bytes after the end of its RIFF container, or cannot be parsed (then it is not trusted). */
    public static function hasMetadata(string $bytes): bool
    {
        return self::flagged(self::inspect($bytes));
    }

    public static function fileHasMetadata(string $path): bool
    {
        return self::flagged(self::inspectFile($path));
    }

    /**
     * The same image without EXIF and XMP chunks (and without their flags in VP8X); everything else, the colour
     * profile included, is kept byte for byte. Null when the file is malformed.
     */
    public static function stripMetadata(string $bytes): ?string
    {
        $chunks = self::chunks($bytes);
        if ($chunks === null) {
            return null;
        }
        $body = 'WEBP';
        foreach ($chunks as $chunk) {
            list($fourcc, $payload) = $chunk;
            if ($fourcc === 'EXIF' || $fourcc === 'XMP ') {
                continue;
            }
            if ($fourcc === 'VP8X') {
                $payload[0] = chr(ord($payload[0]) & ~(self::FLAG_EXIF | self::FLAG_XMP) & 0xFF);
            }
            $body .= $fourcc . pack('V', strlen($payload)) . $payload . (strlen($payload) % 2 === 1 ? "\0" : '');
        }
        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    /** @param array<string, mixed>|null $info */
    private static function flagged(?array $info): bool
    {
        return $info === null || $info['exif'] || $info['xmp'] || !empty($info['trailing']);
    }

    /**
     * @param callable(int, int): string $read reads $count bytes at $offset (shorter when the file ends)
     * @return array{exif: bool, xmp: bool, icc: bool, animated: bool, trailing: bool, chunks: string[]}|null
     */
    private static function walk(callable $read, int $length): ?array
    {
        if ($length < 12) {
            return null;
        }
        $head = $read(0, 12);
        if (strlen($head) < 12 || substr($head, 0, 4) !== 'RIFF' || substr($head, 8, 4) !== 'WEBP') {
            return null;
        }
        $riff = (int) unpack('V', substr($head, 4, 4))[1];
        if ($riff < 4 || $riff + 8 > $length) {
            return null;
        }
        $end = $riff + 8;

        // Bytes after the declared end of the container are never read, so they are not trusted either.
        $out = ['exif' => false, 'xmp' => false, 'icc' => false, 'animated' => false, 'trailing' => $length > $end, 'chunks' => []];
        $image = false;
        $offset = 12;
        $guard = 0;
        while ($offset < $end) {
            if ($offset + 8 > $end || ++$guard > 100000) {
                return null;
            }
            $header = $read($offset, 8);
            if (strlen($header) < 8) {
                return null;
            }
            $fourcc = substr($header, 0, 4);
            $size = (int) unpack('V', substr($header, 4, 4))[1];
            if ($offset + 8 + $size > $end) {
                return null;
            }
            $out['chunks'][] = $fourcc;
            if ($fourcc === 'VP8X') {
                if ($size < 10) {
                    return null;
                }
                $flags = ord($read($offset + 8, 1));
                $out['exif'] = $out['exif'] || ($flags & self::FLAG_EXIF) !== 0;
                $out['xmp'] = $out['xmp'] || ($flags & self::FLAG_XMP) !== 0;
                $out['icc'] = $out['icc'] || ($flags & self::FLAG_ICC) !== 0;
                $out['animated'] = ($flags & self::FLAG_ANIMATION) !== 0;
            } elseif ($fourcc === 'EXIF') {
                $out['exif'] = true;
            } elseif ($fourcc === 'XMP ') {
                $out['xmp'] = true;
            } elseif ($fourcc === 'ICCP') {
                $out['icc'] = true;
            } elseif ($fourcc === 'VP8 ' || $fourcc === 'VP8L' || $fourcc === 'ANMF') {
                $image = true;
            }
            $offset += 8 + $size + ($size % 2);
        }
        return $image ? $out : null;
    }

    /** @return array<int, array{0: string, 1: string}>|null [fourcc, payload] per chunk, in order */
    private static function chunks(string $bytes): ?array
    {
        if (self::inspect($bytes) === null) {
            return null;
        }
        $chunks = [];
        $offset = 12;
        $end = (int) unpack('V', substr($bytes, 4, 4))[1] + 8;
        while ($offset + 8 <= $end) {
            $fourcc = substr($bytes, $offset, 4);
            $size = (int) unpack('V', substr($bytes, $offset + 4, 4))[1];
            $chunks[] = [$fourcc, (string) substr($bytes, $offset + 8, $size)];
            $offset += 8 + $size + ($size % 2);
        }
        return $chunks;
    }
}
