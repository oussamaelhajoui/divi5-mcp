<?php
namespace Divi5Mcp\Admin;

/**
 * Pure rules for search_plugins / get_plugin_info: when a WordPress.org plugin deserves a caution, star rating, and
 * HTML sections turned into short plain text. No WordPress functions.
 */
final class PluginSearchRules
{
    const STALE_DAYS = 365;
    const MIN_INSTALLS = 1000;

    /** "7.1.5" => "7.1"; "" for anything that is not a version. */
    public static function majorVersion(string $version): string
    {
        return preg_match('/^(\d+)(?:\.(\d+))?/', trim($version), $m) === 1 ? $m[1] . '.' . (isset($m[2]) ? $m[2] : '0') : '';
    }

    /**
     * Reasons to be careful with a plugin; empty when there are none.
     *
     * @param array{last_updated?: string, tested?: string, active_installs?: int, requires?: string, requires_php?: string} $p
     * @return string[]
     */
    public static function cautions(array $p, string $siteWp, string $sitePhp, int $now): array
    {
        $out = [];
        $updated = isset($p['last_updated']) ? strtotime(str_replace(['am GMT', 'pm GMT'], ['am UTC', 'pm UTC'], (string) $p['last_updated'])) : false;
        if ($updated !== false && $updated > 0 && $now - $updated > self::STALE_DAYS * 86400) {
            $out[] = sprintf('not updated for %d months', (int) floor(($now - $updated) / (30 * 86400)));
        }
        $tested = self::majorVersion((string) ($p['tested'] ?? ''));
        $siteMajor = self::majorVersion($siteWp);
        if ($tested !== '' && $siteMajor !== '' && version_compare($tested, $siteMajor, '<')) {
            $out[] = sprintf('tested up to WordPress %s, this site runs %s', (string) $p['tested'], $siteWp);
        }
        if (isset($p['active_installs']) && (int) $p['active_installs'] < self::MIN_INSTALLS) {
            $out[] = sprintf('fewer than %s active installs', number_format(self::MIN_INSTALLS));
        }
        $requires = trim((string) ($p['requires'] ?? ''));
        if ($requires !== '' && $siteWp !== '' && version_compare($requires, $siteWp, '>')) {
            $out[] = sprintf('requires WordPress %s, this site runs %s', $requires, $siteWp);
        }
        $requiresPhp = trim((string) ($p['requires_php'] ?? ''));
        if ($requiresPhp !== '' && $sitePhp !== '' && version_compare($requiresPhp, $sitePhp, '>')) {
            $out[] = sprintf('requires PHP %s, this site runs %s', $requiresPhp, $sitePhp);
        }
        return $out;
    }

    /** WordPress.org rating (0-100) as stars (0-5, one decimal). */
    public static function stars($rating): float
    {
        return round(max(0.0, min(100.0, (float) $rating)) / 20, 1);
    }

    /** HTML to plain text: tags removed, entities decoded, blank lines collapsed, cut at $max characters on a word. */
    public static function plainText(string $html, int $max): string
    {
        $text = preg_replace('#<(script|style)\b.*?</\1>#is', '', $html);
        $text = preg_replace('#<\s*(br|/p|/li|/h[1-6]|/dt|/dd)\s*/?>#i', "\n", (string) $text);
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\r]+/", ' ', $text);
        $text = trim((string) preg_replace("/\n\s*\n+/", "\n", (string) $text));
        $text = (string) preg_replace("/ ?\n ?/", "\n", $text);
        if (function_exists('mb_strlen') ? mb_strlen($text) > $max : strlen($text) > $max) {
            $cut = function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
            $space = strrpos($cut, ' ');
            $text = rtrim($space !== false && $space > $max * 0.6 ? substr($cut, 0, $space) : $cut) . ' ...';
        }
        return $text;
    }
}
