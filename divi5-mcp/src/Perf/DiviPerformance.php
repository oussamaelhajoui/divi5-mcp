<?php
namespace Divi5Mcp\Perf;

/**
 * Divi's own performance switches (Divi > Theme Options > General > Performance, plus Builder > Advanced > Static CSS
 * File Generation), stored as keys of Divi's theme option array (et_divi) with "on"/"off" values.
 *
 * The option keys and defaults follow Divi 4.10+'s et_get_option() calls; they are NOT verified against the Divi 5
 * source here (the test stack has no Divi). Values are therefore read back after a write and unknown performance-like
 * keys found in et_divi are reported as they are. Pure.
 */
final class DiviPerformance
{
    /** setting => [et_divi key, type ("toggle" or "threshold"), assumed Divi default, label, what it does for a style flash/CLS] */
    const SETTINGS = [
        'dynamic_module_framework' => ['divi_dynamic_module_framework', 'toggle', 'on', 'Dynamic Module Framework', 'Loads only the PHP of the modules a page uses.'],
        'dynamic_css' => ['divi_dynamic_css', 'toggle', 'on', 'Dynamic CSS', 'Builds a per-page stylesheet with only the CSS the page uses.'],
        'dynamic_icons' => ['divi_dynamic_icons', 'toggle', 'on', 'Dynamic Icons', 'Loads only the icons used instead of the full icon font.'],
        'inline_stylesheet' => ['divi_inline_stylesheet', 'toggle', 'on', 'Load Dynamic Stylesheet In-line', 'Prints the dynamic stylesheet inline in the head: no extra request, styles present before the first paint.'],
        'critical_css' => ['divi_critical_css', 'toggle', 'on', 'Critical CSS', 'Inlines the CSS for the first screen and DEFERS the rest: content below the threshold can render unstyled first (style flash, CLS).'],
        'critical_threshold_height' => ['divi_critical_threshold_height', 'threshold', 'Medium', 'Critical Threshold Height', 'How much of the page counts as first screen for Critical CSS (Low, Medium, High). Higher = more CSS inline, less flash.'],
        'dynamic_js_libraries' => ['divi_dynamic_js_libraries', 'toggle', 'on', 'Dynamic JavaScript Libraries', 'Loads JavaScript libraries only when a module needs them.'],
        'disable_emojis' => ['divi_disable_emojis', 'toggle', 'on', 'Disable WordPress Emojis', 'Removes the WordPress emoji script.'],
        'defer_block_css' => ['divi_defer_block_css', 'toggle', 'on', 'Defer Gutenberg Block CSS', 'Moves the block library CSS to the footer.'],
        'google_fonts_inline' => ['divi_google_fonts_inline', 'toggle', 'on', 'Improve Google Fonts Loading', 'Inlines and caches the Google Fonts CSS.'],
        'limit_google_fonts_legacy' => ['divi_limit_google_fonts_support_for_legacy_browsers', 'toggle', 'off', 'Limit Google Fonts Support For Legacy Browsers', 'Serves only WOFF2 fonts.'],
        'defer_jquery' => ['divi_enable_jquery_body', 'toggle', 'on', 'Defer jQuery And jQuery Migrate', 'Loads jQuery in the footer.'],
        'jquery_compatibility' => ['divi_enable_jquery_compatibility', 'toggle', 'on', 'Enqueue jQuery Compatibility Script', 'Keeps inline jQuery code of other plugins working when jQuery is deferred.'],
        'static_css_file' => ['et_pb_static_css_file', 'toggle', 'on', 'Static CSS File Generation', 'Caches generated module CSS as static files (et-cache); clear them after changes.'],
    ];
    const THRESHOLDS = ['Low', 'Medium', 'High'];
    /** Key prefixes in et_divi that look like performance settings, for reporting keys this list does not know. */
    const PREFIXES = ['divi_dynamic', 'divi_critical', 'divi_inline', 'divi_defer', 'divi_disable_emojis', 'divi_google_fonts', 'divi_limit_google', 'divi_enable_jquery', 'et_pb_static_css', 'et_pb_css_in_footer'];

    /**
     * @param mixed $etDivi the stored et_divi option
     * @return array{settings: array<string, array<string, mixed>>, unknown_keys: array<string, mixed>}
     */
    public static function read($etDivi): array
    {
        $o = is_array($etDivi) ? $etDivi : [];
        $settings = [];
        $known = [];
        foreach (self::SETTINGS as $id => $s) {
            $known[$s[0]] = true;
            $stored = array_key_exists($s[0], $o);
            $settings[$id] = [
                'label' => $s[3],
                'option_key' => $s[0],
                'value' => $stored ? (is_scalar($o[$s[0]]) ? (string) $o[$s[0]] : null) : $s[2],
                'stored' => $stored,
                'effect' => $s[4],
            ];
        }
        $unknown = [];
        foreach ($o as $key => $value) {
            if (!is_string($key) || isset($known[$key]) || !is_scalar($value)) {
                continue;
            }
            foreach (self::PREFIXES as $p) {
                if (strpos($key, $p) === 0) {
                    $unknown[$key] = $value;
                }
            }
        }
        return ['settings' => $settings, 'unknown_keys' => $unknown];
    }

    /**
     * Validates requested changes: setting id => "on"/"off"/true/false, or Low/Medium/High for the threshold.
     *
     * @param mixed $changes
     * @return array<string, string> et_divi key => new value
     * @throws \InvalidArgumentException
     */
    public static function changes($changes): array
    {
        $changes = $changes instanceof \stdClass ? (array) $changes : $changes;
        if (!is_array($changes) || $changes === []) {
            throw new \InvalidArgumentException('"changes" must be an object of setting => value, e.g. {"critical_css": "off"}. Settings: ' . implode(', ', array_keys(self::SETTINGS)) . '.');
        }
        $out = [];
        foreach ($changes as $id => $value) {
            if (!isset(self::SETTINGS[$id])) {
                throw new \InvalidArgumentException(sprintf('Unknown setting "%s". Settings: %s.', (string) $id, implode(', ', array_keys(self::SETTINGS))));
            }
            $s = self::SETTINGS[$id];
            if ($s[1] === 'threshold') {
                $v = is_string($value) ? ucfirst(strtolower(trim($value))) : '';
                if (!in_array($v, self::THRESHOLDS, true)) {
                    throw new \InvalidArgumentException(sprintf('"%s" must be one of %s.', $id, implode(', ', self::THRESHOLDS)));
                }
            } else {
                if ($value === true || $value === 'on' || $value === 'ON' || $value === 'On') {
                    $v = 'on';
                } elseif ($value === false || $value === 'off' || $value === 'OFF' || $value === 'Off') {
                    $v = 'off';
                } else {
                    throw new \InvalidArgumentException(sprintf('"%s" must be "on" or "off".', $id));
                }
            }
            $out[$s[0]] = $v;
        }
        return $out;
    }

    /** The setting id of an et_divi key, or the key itself. */
    public static function idOf(string $key): string
    {
        foreach (self::SETTINGS as $id => $s) {
            if ($s[0] === $key) {
                return $id;
            }
        }
        return $key;
    }
}
