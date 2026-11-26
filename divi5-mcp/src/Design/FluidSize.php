<?php
namespace Divi5Mcp\Design;

/**
 * Fluid sizes as Divi's documentation recommends them: clamp(min, preferred, max), with the preferred value a line
 * through (phone viewport, phone size) and (desktop viewport, desktop size), in rem + vw. Pure.
 */
final class FluidSize
{
    const ROOT_PX = 16;
    const PHONE_VW = 375;
    const DESKTOP_VW = 1440;

    /** px of a "NNpx" or "NNrem" length, or null for any other unit. */
    public static function toPx(string $length): ?float
    {
        if (preg_match('/^\s*(\d{1,4}(?:\.\d{1,4})?)(px|rem)\s*$/', $length, $m) !== 1) {
            return null;
        }
        return $m[2] === 'rem' ? (float) $m[1] * self::ROOT_PX : (float) $m[1];
    }

    /**
     * clamp() from the phone size to the desktop size, or null when either is not px/rem.
     * Equal sizes give the plain rem value.
     */
    public static function clamp(string $phone, string $desktop, int $phoneVw = self::PHONE_VW, int $desktopVw = self::DESKTOP_VW): ?string
    {
        $p = self::toPx($phone);
        $d = self::toPx($desktop);
        if ($p === null || $d === null || $desktopVw <= $phoneVw) {
            return null;
        }
        if (abs($p - $d) < 0.001) {
            return self::num($d / self::ROOT_PX) . 'rem';
        }
        $slope = ($d - $p) / ($desktopVw - $phoneVw);
        $intercept = $p - $slope * $phoneVw;
        $vw = self::num($slope * 100);
        $rem = self::num(abs($intercept) / self::ROOT_PX);
        $preferred = $vw . 'vw' . ($rem === '0' ? '' : ($intercept < 0 ? ' - ' : ' + ') . $rem . 'rem');
        $min = self::num(min($p, $d) / self::ROOT_PX) . 'rem';
        $max = self::num(max($p, $d) / self::ROOT_PX) . 'rem';
        return 'clamp(' . $min . ', ' . $preferred . ', ' . $max . ')';
    }

    private static function num(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
