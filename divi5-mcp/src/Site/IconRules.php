<?php
namespace Divi5Mcp\Site;

/** Rules for the site icon and logo attachments and for same-site logo URLs (pure). */
final class IconRules
{
    const MIN_ICON = 512;

    /** @return string|null why the attachment cannot be the site icon */
    public static function iconProblem(string $mime, int $width, int $height): ?string
    {
        if (strpos($mime, 'image/') !== 0) {
            return 'The site icon must be an image attachment.';
        }
        if ($mime === 'image/svg+xml') {
            return 'The site icon cannot be an SVG: WordPress needs a raster image (PNG, JPEG or WebP).';
        }
        if ($width <= 0 || $height <= 0) {
            return 'The size of the image is unknown, so it cannot be used as the site icon.';
        }
        if ($width !== $height) {
            return sprintf('The site icon must be square; this image is %d x %d pixels. WordPress requires a square image of at least %d x %d pixels.', $width, $height, self::MIN_ICON, self::MIN_ICON);
        }
        if ($width < self::MIN_ICON) {
            return sprintf('The site icon must be at least %d x %d pixels (WordPress requirement); this image is %d x %d.', self::MIN_ICON, self::MIN_ICON, $width, $height);
        }
        return null;
    }

    /** @return string|null why the attachment cannot be the logo (SVG is allowed) */
    public static function logoProblem(string $mime): ?string
    {
        return strpos($mime, 'image/') === 0 ? null : 'The logo must be an image attachment (SVG is allowed when it is in the media library).';
    }

    /** @return string|null the absolute URL when it is on this site (or "/path"), else null */
    public static function sameSiteUrl(string $url, string $home): ?string
    {
        $url = trim($url);
        $h = parse_url($home);
        if ($url === '' || !is_array($h) || !isset($h['host'])) {
            return null;
        }
        if ($url[0] === '/' && substr($url, 0, 2) !== '//') {
            return rtrim($home, '/') . $url;
        }
        $u = parse_url($url);
        if (!is_array($u) || !isset($u['scheme'], $u['host']) || !in_array(strtolower($u['scheme']), ['http', 'https'], true)
            || isset($u['user']) || isset($u['pass'])) {
            return null;
        }
        return strtolower($u['host']) === strtolower($h['host']) ? $url : null;
    }
}
