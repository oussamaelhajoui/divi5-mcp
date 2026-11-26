<?php
namespace Divi5Mcp\Media;

/**
 * Builds the ffmpeg argument lists (pure). Everything except the two file paths is fixed; the only caller-chosen values
 * are max_width (1-1920, a number) and the quality preset (web|high, mapped to a fixed CRF). Paths are single list
 * elements: the list is executed without a shell, and commandLine() (for logs) quotes them with escapeshellarg.
 *
 * The input is constrained to one local file: "-protocol_whitelist file" before "-i" and a "file:" prefix on the path, so
 * a crafted container (an HLS/concat/SDP playlist inside the "video") cannot make ffmpeg open http, ftp, tcp or other
 * inputs. The output size is capped (-fs) and the encoder threads limited. The caller creates the output files (wp_tempnam).
 */
final class FfmpegCommand
{
    const BINARY = 'ffmpeg';
    const MAX_WIDTH = 1920;
    /** Time limit for the video conversion. */
    const TIMEOUT_SECONDS = 120;
    /** Time limit for one poster frame. */
    const POSTER_TIMEOUT_SECONDS = 20;
    /** Everything (video, poster, poster retry) together. */
    const TOTAL_SECONDS = 150;
    /** No ffmpeg run is started with less time than this left. */
    const MIN_SECONDS = 3;
    const MAX_INPUT_BYTES = 62914560;
    /** Output size cap (-fs), the same as the video upload limit. */
    const MAX_OUTPUT_BYTES = 62914560;
    const THREADS = 2;
    const CRF = ['web' => 33, 'high' => 28];

    /** @param mixed $value @throws \InvalidArgumentException */
    public static function quality($value): string
    {
        if ($value === null || $value === '') {
            return 'web';
        }
        if (!is_string($value) || !isset(self::CRF[$value])) {
            throw new \InvalidArgumentException('"quality" must be "web" or "high" (default "web").');
        }
        return $value;
    }

    public static function width(int $maxWidth): int
    {
        return max(2, min(self::MAX_WIDTH, $maxWidth));
    }

    /**
     * Seconds a run may take: the cap of that run, but never more than what is left of the total budget. 0 means "do not
     * start" (less than MIN_SECONDS left).
     */
    public static function timeLeft(float $startedAt, float $now, int $cap): int
    {
        $left = (int) floor(self::TOTAL_SECONDS - max(0.0, $now - $startedAt));
        $seconds = min($cap, $left);
        return $seconds >= self::MIN_SECONDS ? $seconds : 0;
    }

    /** @return string[] the arguments (program first) that convert $in to WebM (VP9 + Opus) at $out */
    public static function video(string $in, string $out, int $maxWidth, string $quality = 'web'): array
    {
        self::assertPath($in);
        self::assertOutput($out);
        $crf = self::CRF[isset(self::CRF[$quality]) ? $quality : 'web'];
        return [
            self::BINARY, '-nostdin', '-y', '-loglevel', 'error',
            '-protocol_whitelist', 'file', '-i', 'file:' . $in,
            '-map', '0:v:0', '-map', '0:a:0?', '-map_metadata', '-1',
            '-vf', self::scale($maxWidth),
            '-c:v', 'libvpx-vp9', '-crf', (string) $crf, '-b:v', '0', '-row-mt', '1', '-deadline', 'good', '-cpu-used', '5',
            '-c:a', 'libopus', '-b:a', '96k',
            '-threads', (string) self::THREADS, '-fs', (string) self::MAX_OUTPUT_BYTES,
            '-f', 'webm',
            $out,
        ];
    }

    /** @return string[] the arguments that write the frame at $at seconds of $in as a PNG to $out */
    public static function poster(string $in, string $out, int $maxWidth, int $at = 1): array
    {
        self::assertPath($in);
        self::assertOutput($out);
        return [
            self::BINARY, '-nostdin', '-y', '-loglevel', 'error',
            '-protocol_whitelist', 'file', '-ss', (string) max(0, min(60, $at)),
            '-i', 'file:' . $in,
            '-frames:v', '1',
            '-vf', self::scale($maxWidth),
            '-threads', (string) self::THREADS, '-fs', (string) self::MAX_OUTPUT_BYTES,
            '-f', 'image2', '-c:v', 'png', '-update', '1',
            $out,
        ];
    }

    /** A shell-quoted rendering of an argument list, for log lines only. @param string[] $argv */
    public static function commandLine(array $argv): string
    {
        $parts = [];
        foreach ($argv as $arg) {
            $parts[] = preg_match('#^[A-Za-z0-9_@%+=:,./-]+$#', $arg) === 1 ? $arg : escapeshellarg($arg);
        }
        return implode(' ', $parts);
    }

    private static function scale(int $maxWidth): string
    {
        // Even width and height (VP9 needs them), never enlarged. The comma is escaped for the filter graph.
        return 'scale=trunc(min(' . self::width($maxWidth) . '\\,iw)/2)*2:-2';
    }

    private static function assertPath(string $path): void
    {
        if ($path === '' || $path[0] === '-' || preg_match('/[\x00\r\n]/', $path) === 1) {
            throw new \InvalidArgumentException('Unusable file path for ffmpeg.');
        }
    }

    /** The output is a plain file path too: no "-option" and nothing that reads as a URL ("pipe:1", "http://...", "tcp://..."). */
    private static function assertOutput(string $path): void
    {
        self::assertPath($path);
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]+:#', $path) === 1) {
            throw new \InvalidArgumentException('Unusable output path for ffmpeg.');
        }
    }
}
