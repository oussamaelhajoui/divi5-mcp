<?php
namespace Divi5Mcp\Wp;

/** The rules import_media enforces, free of WordPress calls so they can be tested. */
final class MediaRules
{
    const GENERIC_TOKENS = ['image', 'img', 'photo', 'foto', 'picture', 'afbeelding', 'untitled', 'download', 'unsplash', 'pexels', 'pixabay', 'stock', 'dsc', 'screenshot', 'file', 'copy', 'final'];
    const FILENAME_RULE = 'Use a descriptive name of what is in the picture, lowercase words separated by hyphens, at least 2 words and 8 characters, for example "witte-marmeren-badkamer-tegels". Generic names such as "image-1", "photo", "dsc-0042", "screenshot" or a stock site name are refused.';
    const MAX_IMAGE_BYTES = 15728640;
    const MAX_VIDEO_BYTES = 62914560;
    const MAX_IMAGE_MEGAPIXELS = 50;
    const MIN_WIDTH = 320;
    const MAX_WIDTH = 2560;
    const DEFAULT_WIDTH = 1920;
    const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/avif' => 'avif'];
    const VIDEO_TYPES = ['video/webm' => 'webm', 'video/mp4' => 'mp4'];
    /** Video input accepted only to be converted to WebM (MP4 is also kept as a fallback). */
    const CONVERTIBLE_VIDEO_TYPES = ['video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/x-m4v' => 'm4v'];

    /** @return string|null why the URL may not be fetched, null when it may */
    public static function urlProblem(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '"url" must be a complete http or https address, for example "https://example.com/photo.jpg".';
        }
        if (!in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            return '"url" must use http or https, not "' . $parts['scheme'] . '".';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return '"url" may not contain a user name or password.';
        }
        $host = strtolower(trim((string) $parts['host'], '[]'));
        if ($host === 'localhost' || substr($host, -10) === '.localhost' || $host === '') {
            return 'Addresses on this server (localhost) cannot be imported.';
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return 'Addresses in a private or reserved network range cannot be imported; use a public image URL.';
        }
        return null;
    }

    /**
     * How many bytes to accept while downloading: one more than the limit of the kind the URL
     * suggests (by its file extension), so a download that hits the cap can be recognised as too
     * large. When the kind is unknown the larger (video) limit applies and the type is checked afterwards.
     */
    public static function downloadLimit(string $url): int
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $imageExts = array_merge(array_values(self::IMAGE_TYPES), ['jpeg']);
        if ($ext !== '' && in_array($ext, $imageExts, true)) {
            return self::MAX_IMAGE_BYTES + 1;
        }
        return self::MAX_VIDEO_BYTES + 1;
    }

    /** True when a picture of this size has more pixels than may be processed. */
    public static function tooManyPixels(int $width, int $height): bool
    {
        return $width > 0 && $height > 0 && ($width * $height) > self::MAX_IMAGE_MEGAPIXELS * 1000000;
    }

    /** @return string|null why the (already sanitize_title-d) file name is refused */
    public static function filenameProblem(string $slug): ?string
    {
        $words = array_values(array_filter(explode('-', $slug), static function (string $w): bool {
            return $w !== '';
        }));
        if (strlen($slug) < 8 || count($words) < 2) {
            return 'The "filename" "' . $slug . '" is too short or has fewer than 2 words. ' . self::FILENAME_RULE;
        }
        $meaningful = false;
        foreach ($words as $word) {
            if (!in_array($word, self::GENERIC_TOKENS, true) && !ctype_digit($word)) {
                $meaningful = true;
                break;
            }
        }
        if (!$meaningful) {
            return 'The "filename" "' . $slug . '" only consists of generic words or numbers. ' . self::FILENAME_RULE;
        }
        return null;
    }

    /** @return string|null why the alt text is refused */
    public static function altProblem(string $alt, string $slug): ?string
    {
        $alt = trim($alt);
        $length = function_exists('mb_strlen') ? mb_strlen($alt) : strlen($alt);
        if ($length < 8) {
            return '"alt" must be a real description of the media of at least 8 characters (it is used for accessibility and SEO), for example "Witte marmeren tegels in een moderne badkamer".';
        }
        if (strtolower($alt) === strtolower(str_replace('-', ' ', $slug))) {
            return '"alt" may not just repeat the file name. Describe what can be seen, for example "Witte marmeren tegels in een moderne badkamer".';
        }
        return null;
    }

    /** "witte-marmeren-tegels" => "Witte marmeren tegels" */
    public static function humanize(string $slug): string
    {
        $text = trim(str_replace('-', ' ', $slug));
        return $text === '' ? $text : strtoupper(substr($text, 0, 1)) . substr($text, 1);
    }

    /** A GIF with more than one image frame (several graphic control extensions followed by an image). */
    public static function isAnimatedGif(string $bytes): bool
    {
        return preg_match_all('/\x00\x21\xF9\x04.{4}\x00[\x2C\x21]/s', $bytes) > 1;
    }

    /** @return int|null the validated max_width */
    public static function maxWidth($value): int
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_WIDTH;
        }
        if (!is_numeric($value) || (int) $value < self::MIN_WIDTH || (int) $value > self::MAX_WIDTH) {
            throw new \InvalidArgumentException('"max_width" must be a number from ' . self::MIN_WIDTH . ' to ' . self::MAX_WIDTH . ' (default ' . self::DEFAULT_WIDTH . ').');
        }
        return (int) $value;
    }
}
