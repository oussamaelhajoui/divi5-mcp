<?php
namespace Divi5Mcp\Wp;

/** What this server can do with media: WebP, image editor, ffmpeg, upload size. */
final class MediaProbe
{
    const TRANSIENT = 'divi5_mcp_ffmpeg';
    const TTL = 3600;

    /** @return array{webp_supported: bool, image_editor: ?string, ffmpeg: array, upload_max_bytes: ?int, import_limits: array} */
    public static function info(): array
    {
        $webp = false;
        $editor = null;
        try {
            $webp = (bool) wp_image_editor_supports(['mime_type' => 'image/webp']);
            if (function_exists('_wp_image_editor_choose')) {
                $class = _wp_image_editor_choose($webp ? ['mime_type' => 'image/webp'] : []);
                $editor = is_string($class) && $class !== '' ? $class : null;
            }
        } catch (\Throwable $e) {
            // reported as unsupported
        }
        $max = null;
        try {
            $max = (int) wp_max_upload_size();
        } catch (\Throwable $e) {
            // unknown
        }
        return [
            'webp_supported' => $webp,
            'image_editor' => $editor,
            'ffmpeg' => self::ffmpeg(),
            'upload_max_bytes' => $max,
            'import_limits' => [
                'image_max_bytes' => MediaRules::MAX_IMAGE_BYTES,
                'video_max_bytes' => MediaRules::MAX_VIDEO_BYTES,
                'image_max_megapixels' => MediaRules::MAX_IMAGE_MEGAPIXELS,
            ],
        ];
    }

    /** @return array{available: bool, version: ?string, reason: ?string} cached for an hour */
    public static function ffmpeg(): array
    {
        $cached = get_transient(self::TRANSIENT);
        if (is_array($cached) && isset($cached['available'])) {
            return $cached;
        }
        $result = ['available' => false, 'version' => null, 'reason' => 'exec is disabled on this server'];
        try {
            if (function_exists('exec') && !self::isDisabled('exec', (string) ini_get('disable_functions'))) {
                $out = [];
                $code = 1;
                exec('ffmpeg -version 2>&1', $out, $code);
                $result = self::interpret($out, (int) $code);
            }
        } catch (\Throwable $e) {
            $result = ['available' => false, 'version' => null, 'reason' => 'ffmpeg not found'];
        }
        set_transient(self::TRANSIENT, $result, self::TTL);
        return $result;
    }

    public static function isDisabled(string $function, string $disableFunctions): bool
    {
        $list = array_map('trim', explode(',', strtolower($disableFunctions)));
        return in_array(strtolower($function), $list, true);
    }

    /**
     * @param string[] $output
     * @return array{available: bool, version: ?string, reason: ?string}
     */
    public static function interpret(array $output, int $exitCode): array
    {
        $first = isset($output[0]) ? trim((string) $output[0]) : '';
        if ($exitCode === 0 && $first !== '') {
            return ['available' => true, 'version' => substr($first, 0, 120), 'reason' => null];
        }
        return ['available' => false, 'version' => null, 'reason' => 'ffmpeg not found'];
    }
}
