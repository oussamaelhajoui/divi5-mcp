<?php
namespace Divi5Mcp\Perf;

use Divi5Mcp\Layout\ModuleNames;
use Divi5Mcp\Layout\Node;

/** Offline performance hints from a layout: images, fonts, video, animation, size. No request, no WordPress. Pure. */
final class LayoutHints
{
    const VIDEO_MODULES = ['divi/video', 'divi/fullwidth-video', 'divi/video-slider', 'divi/fullwidth-video-slider'];
    const MAX_MODULES = 150;
    const MAX_FONTS = 2;
    const MAX_ANIMATIONS = 5;

    /**
     * @param Node[] $roots
     * @return array<string, mixed>
     */
    public static function analyze(array $roots): array
    {
        $s = ['modules' => 0, 'images' => [], 'fonts' => [], 'videoModules' => 0, 'bgVideos' => 0, 'animations' => 0, 'bgImages' => [], 'firstImage' => null];
        self::walk($roots, $s);

        $missing = 0;
        foreach ($s['images'] as $img) {
            if (!$img['has_dimensions']) {
                $missing++;
            }
        }
        $fonts = array_values(array_unique($s['fonts']));
        sort($fonts);
        $above = $s['firstImage'];

        $hints = [];
        if ($missing > 0) {
            $hints[] = ['id' => 'images_without_dimensions', 'severity' => 'warn', 'message' => sprintf('%d of %d images declare no width and height in the layout, which can cause layout shift (CLS).', $missing, count($s['images'])), 'fix' => 'Set a width and height on the image modules with update_module, or import images at their display size.'];
        }
        if (count($fonts) > self::MAX_FONTS) {
            $hints[] = ['id' => 'many_fonts', 'severity' => 'warn', 'message' => sprintf('%d font families are used (%s); every family is an extra download.', count($fonts), implode(', ', $fonts)), 'fix' => 'Reduce to a heading font and a body font in the design system (set_design_system).'];
        }
        if ($s['bgVideos'] > 0 || $s['videoModules'] > 0) {
            $hints[] = ['id' => 'video', 'severity' => $s['bgVideos'] > 0 ? 'warn' : 'info', 'message' => sprintf('%d video module(s) and %d background video(s). Videos, especially autoplaying backgrounds, are the heaviest part of a page.', $s['videoModules'], $s['bgVideos']), 'fix' => 'Prefer a poster image and load the video on click; avoid background video on mobile-first pages.'];
        }
        if ($s['animations'] > self::MAX_ANIMATIONS) {
            $hints[] = ['id' => 'many_animations', 'severity' => 'info', 'message' => sprintf('%d animations on one page. Animations on the first screen delay LCP and shift layout.', $s['animations']), 'fix' => 'Remove animations from the first section and keep the rest subtle.'];
        }
        if ($s['modules'] > self::MAX_MODULES) {
            $hints[] = ['id' => 'many_modules', 'severity' => 'warn', 'message' => sprintf('%d modules; a large layout creates a large DOM.', $s['modules']), 'fix' => 'Merge sections and use fewer, richer modules.'];
        }
        if ($above !== null) {
            $hints[] = ['id' => 'above_the_fold_image', 'severity' => 'info', 'message' => 'The likely above-the-fold image is ' . $above['src'] . ' (' . $above['kind'] . '). It is probably the LCP element.', 'fix' => 'Make sure it is an optimised WebP of at most about 1600 px wide (import_media) and is not lazy loaded (exclude it in the cache plugin).'];
        }

        return [
            'module_count' => $s['modules'],
            'image_count' => count($s['images']),
            'images' => array_slice($s['images'], 0, 15),
            'images_missing_dimensions' => $missing,
            'background_image_count' => count($s['bgImages']),
            'font_families' => $fonts,
            'font_family_count' => count($fonts),
            'video_module_count' => $s['videoModules'],
            'background_video_count' => $s['bgVideos'],
            'animation_count' => $s['animations'],
            'likely_above_the_fold_image' => $above,
            'hints' => $hints,
            'note' => 'Read from the layout only (no request). Declared sizes are what the attributes hold; Divi may add sizes when it renders.',
        ];
    }

    /**
     * @param Node[] $nodes
     * @param array<string, mixed> $s
     */
    private static function walk(array $nodes, array &$s): void
    {
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                self::html($node->raw, $s);
                continue;
            }
            $name = (string) $node->name;
            if (ModuleNames::isModule($name) && $name !== 'divi/placeholder') {
                $s['modules']++;
            }
            if (in_array($name, self::VIDEO_MODULES, true)) {
                $s['videoModules']++;
            }
            if ($node->attrs !== null) {
                $attrs = json_decode((string) json_encode($node->attrs), true);
                if (is_array($attrs)) {
                    self::attrs($attrs, [], $s);
                }
            }
            if (!ModuleNames::isModule($name)) {
                foreach ($node->inner as $piece) {
                    if (is_string($piece)) {
                        self::html($piece, $s);
                    }
                }
            }
            self::walk($node->children, $s);
        }
    }

    /**
     * @param mixed $value
     * @param string[] $keys
     * @param array<string, mixed> $s
     */
    private static function attrs($value, array $keys, array &$s): void
    {
        if (!is_array($value)) {
            if (is_string($value)) {
                self::stringValue($value, $keys, $s);
            }
            return;
        }
        $last = count($keys) > 0 ? $keys[count($keys) - 1] : '';
        if (isset($value['src']) && is_string($value['src']) && trim($value['src']) !== '' && !self::isVideoFile($value['src'])) {
            $has = self::dim($value, 'width') && self::dim($value, 'height');
            self::addImage($s, trim($value['src']), $has, 'image module');
        }
        if ($last === 'image' && isset($value['url']) && is_string($value['url']) && trim($value['url']) !== '' && in_array('background', $keys, true)) {
            $s['bgImages'][] = trim($value['url']);
            if ($s['firstImage'] === null) {
                $s['firstImage'] = ['src' => trim($value['url']), 'kind' => 'background image'];
            }
        }
        if (($last === 'animation' || ($last === 'value' && in_array('animation', $keys, true))) && isset($value['style']) && is_string($value['style']) && $value['style'] !== '' && $value['style'] !== 'none') {
            $s['animations']++;
        }
        if ($last === 'video' && is_array($value) && in_array('background', $keys, true) && (!empty($value['mp4']) || !empty($value['webm']))) {
            $s['bgVideos']++;
        }
        foreach ($value as $key => $child) {
            self::attrs($child, array_merge($keys, [(string) $key]), $s);
        }
    }

    /** @param string[] $keys @param array<string, mixed> $s */
    private static function stringValue(string $value, array $keys, array &$s): void
    {
        $last = strtolower(count($keys) > 0 ? $keys[count($keys) - 1] : '');
        if (in_array($last, ['family', 'fontfamily', 'font-family'], true)) {
            $f = trim($value);
            if ($f !== '' && strtolower($f) !== 'default' && strpos($f, '$') !== 0 && strpos($f, 'var(') !== 0) {
                $s['fonts'][] = $f;
            }
        }
        if (stripos($value, '<img') !== false) {
            self::html($value, $s);
        }
    }

    /** @param array<string, mixed> $s */
    private static function html(string $html, array &$s): void
    {
        if (stripos($html, '<img') === false) {
            return;
        }
        if (preg_match_all('/<img\b[^>]*>/i', $html, $m)) {
            foreach ($m[0] as $tag) {
                if (preg_match('/\bsrc\s*=\s*["\']([^"\']+)["\']/i', $tag, $src)) {
                    $has = preg_match('/\bwidth\s*=\s*["\']?\d/i', $tag) === 1 && preg_match('/\bheight\s*=\s*["\']?\d/i', $tag) === 1;
                    self::addImage($s, $src[1], $has, 'inline image');
                }
            }
        }
    }

    /** @param array<string, mixed> $s */
    private static function addImage(array &$s, string $src, bool $hasDimensions, string $kind): void
    {
        $s['images'][] = ['src' => $src, 'has_dimensions' => $hasDimensions];
        if ($s['firstImage'] === null) {
            $s['firstImage'] = ['src' => $src, 'kind' => $kind];
        }
    }

    /** @param array<string, mixed> $value */
    private static function dim(array $value, string $key): bool
    {
        return isset($value[$key]) && (is_int($value[$key]) || is_float($value[$key]) || (is_string($value[$key]) && preg_match('/^\s*\d+(\.\d+)?\s*(px)?\s*$/', $value[$key]) === 1)) && (float) $value[$key] > 0;
    }

    private static function isVideoFile(string $src): bool
    {
        return preg_match('/\.(mp4|webm|ogv|mov|mp3|ogg)(\?.*)?$/i', $src) === 1;
    }
}
