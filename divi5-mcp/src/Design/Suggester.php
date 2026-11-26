<?php
namespace Divi5Mcp\Design;

/**
 * Derives a design system suggestion from the colours and fonts that existing
 * Divi pages already use. Pure: it only looks at strings.
 */
final class Suggester
{
    const DEFAULT_PADDING = ['desktop' => '80px', 'tablet' => '60px', 'phone' => '40px'];
    const DEFAULT_CONTENT_WIDTH = '1200px';
    const DEFAULT_RADIUS = '8px';
    const MAX_COLORS = 200;

    /**
     * Counts the colours (as lowercase #rrggbb) in a block of serialized attributes.
     * Colours with transparency and references such as $variable(...)$ are skipped.
     *
     * @param array<string, int> $counts added to
     */
    public static function countColors(string $text, array &$counts): void
    {
        if (preg_match_all('/"(#[0-9a-fA-F]{6}|#[0-9a-fA-F]{3}|rgba?\([0-9 ,.]{5,30}\))"/', $text, $matches) < 1) {
            return;
        }
        foreach ($matches[1] as $raw) {
            $hex = self::toHex($raw);
            if ($hex === null) {
                continue;
            }
            if (!isset($counts[$hex]) && count($counts) >= self::MAX_COLORS) {
                continue;
            }
            $counts[$hex] = (isset($counts[$hex]) ? $counts[$hex] : 0) + 1;
        }
    }

    /**
     * Counts the font families named in a block of serialized attributes.
     *
     * @param array<string, int> $counts added to
     */
    public static function countFonts(string $text, array &$counts): void
    {
        if (preg_match_all('/"family":"([^"\\\\]{1,60})"/', $text, $matches) < 1) {
            return;
        }
        foreach ($matches[1] as $family) {
            $family = trim($family);
            if (!DesignValues::isFontName($family) || strtolower($family) === 'default') {
                continue;
            }
            $counts[$family] = (isset($counts[$family]) ? $counts[$family] : 0) + 1;
        }
    }

    /** "#abc" => "#aabbcc", "rgb(1, 2, 3)" => "#010203"; null for a colour with transparency or a bad value. */
    public static function toHex(string $raw): ?string
    {
        $raw = strtolower(trim($raw));
        if (preg_match('/^#([0-9a-f]{3})$/', $raw, $m) === 1) {
            return '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
        }
        if (preg_match('/^#[0-9a-f]{6}$/', $raw) === 1) {
            return $raw;
        }
        if (preg_match('/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*(?:,\s*([0-9.]+)\s*)?\)$/', $raw, $m) === 1) {
            if (isset($m[4]) && (float) $m[4] < 1) {
                return null;
            }
            if ((int) $m[1] > 255 || (int) $m[2] > 255 || (int) $m[3] > 255) {
                return null;
            }
            return sprintf('#%02x%02x%02x', (int) $m[1], (int) $m[2], (int) $m[3]);
        }
        return null;
    }

    /**
     * @param array<string, int> $colors #rrggbb => times used
     * @param array<string, int> $fonts family => times used
     * @return array<string, mixed> a design system (same shape as the stored one) with defaults for spacing
     */
    public static function suggest(array $colors, array $fonts): array
    {
        $system = [];

        $roles = self::colorRoles($colors);
        if (count($roles) > 0) {
            $system['colors'] = $roles;
        }

        arsort($fonts);
        $names = array_keys($fonts);
        if (count($names) > 0) {
            $system['fonts'] = ['heading' => (string) $names[0], 'body' => (string) (isset($names[1]) ? $names[1] : $names[0])];
        }

        $system['section_padding'] = self::DEFAULT_PADDING;
        $system['type_scale'] = DesignValues::TYPE_SCALE_DEFAULT;
        $system['content_width'] = self::DEFAULT_CONTENT_WIDTH;
        $system['radius'] = self::DEFAULT_RADIUS;
        return $system;
    }

    /**
     * @param array<string, int> $colors
     * @return array<string, string>
     */
    private static function colorRoles(array $colors): array
    {
        $items = [];
        foreach ($colors as $hex => $count) {
            $info = self::describe((string) $hex);
            if ($info !== null) {
                $items[] = ['hex' => (string) $hex, 'count' => (int) $count] + $info;
            }
        }
        usort($items, static function (array $a, array $b): int {
            return $b['count'] <=> $a['count'] ?: strcmp($a['hex'], $b['hex']);
        });

        $roles = [];
        $chromatic = array_values(array_filter($items, static function (array $i): bool {
            return $i['saturation'] >= 0.25 && $i['lightness'] >= 0.12 && $i['lightness'] <= 0.9;
        }));
        foreach (['primary', 'secondary', 'accent'] as $n => $role) {
            if (isset($chromatic[$n])) {
                $roles[$role] = $chromatic[$n]['hex'];
            }
        }
        $dark = self::first($items, static function (array $i): bool {
            return $i['lightness'] < 0.2;
        });
        if ($dark !== null) {
            $roles['dark'] = $dark;
        }
        $light = self::first($items, static function (array $i): bool {
            return $i['lightness'] > 0.92;
        });
        if ($light !== null) {
            $roles['light'] = $light;
        }
        $text = self::first($items, static function (array $i): bool {
            return $i['lightness'] < 0.35 && $i['saturation'] < 0.35;
        });
        if ($text !== null) {
            $roles['text'] = $text;
        }
        $muted = self::first($items, static function (array $i): bool {
            return $i['saturation'] < 0.25 && $i['lightness'] >= 0.35 && $i['lightness'] <= 0.7;
        });
        if ($muted !== null) {
            $roles['muted'] = $muted;
        }

        $ordered = [];
        foreach (DesignValues::COLOR_KEYS as $role) {
            if (isset($roles[$role])) {
                $ordered[$role] = $roles[$role];
            }
        }
        return $ordered;
    }

    /** @param array<int, array<string, mixed>> $items sorted most used first */
    private static function first(array $items, callable $test): ?string
    {
        foreach ($items as $item) {
            if ($test($item)) {
                return (string) $item['hex'];
            }
        }
        return null;
    }

    /** @return array{saturation: float, lightness: float}|null HSL saturation and lightness, 0 to 1 */
    private static function describe(string $hex): ?array
    {
        if (preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/', $hex, $m) !== 1) {
            return null;
        }
        $r = hexdec($m[1]) / 255;
        $g = hexdec($m[2]) / 255;
        $b = hexdec($m[3]) / 255;
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        $d = $max - $min;
        $s = $d == 0 ? 0.0 : $d / (1 - abs(2 * $l - 1));
        return ['saturation' => (float) $s, 'lightness' => (float) $l];
    }
}
