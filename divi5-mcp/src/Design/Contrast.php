<?php
namespace Divi5Mcp\Design;

/** WCAG relative luminance and contrast ratio of colours (hex or opaque rgb()/rgba()). Pure. */
final class Contrast
{
    /** @return float|null 0 (black) to 1 (white); null when the colour cannot be read */
    public static function luminance(string $color): ?float
    {
        $hex = Suggester::toHex($color);
        if ($hex === null) {
            return null;
        }
        $lin = [];
        foreach ([1, 3, 5] as $i) {
            $c = hexdec(substr($hex, $i, 2)) / 255;
            $lin[] = $c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4);
        }
        return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
    }

    /** @return float|null 1 (identical) to 21 (black on white); null when a colour cannot be read */
    public static function ratio(string $a, string $b): ?float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        if ($la === null || $lb === null) {
            return null;
        }
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** True when black text reads better on this background than white text (the two contrasts cross at 0.179). */
    public static function prefersDarkText(string $background): bool
    {
        $lum = self::luminance($background);
        return $lum !== null && $lum > 0.179;
    }

    /** "rgba(r, g, b, a)" from an opaque colour and an alpha (0 to 1); null when the colour cannot be read. */
    public static function withAlpha(string $color, float $alpha): ?string
    {
        $hex = Suggester::toHex($color);
        if ($hex === null) {
            return null;
        }
        $alpha = max(0.0, min(1.0, $alpha));
        return sprintf('rgba(%d, %d, %d, %s)', hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)), rtrim(rtrim(number_format($alpha, 2, '.', ''), '0'), '.'));
    }
}
