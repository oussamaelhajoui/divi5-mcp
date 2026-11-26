<?php
namespace Divi5Mcp\Perf;

/**
 * Looks at the HTML of a page for the causes of a "flash of default styles" (the page first paints with Divi's default
 * blue buttons and colours, then switches): which stylesheets block rendering in the head, which are deferred, whether
 * the page's module/preset CSS and the global colour/variable CSS arrive BEFORE the first module markup, and whether a
 * known optimizer rewrote them. Pure; works on whatever HTML it gets.
 */
final class StyleFlash
{
    /** Optimizer signature => [name, what to switch off]. */
    const OPTIMIZERS = [
        'siteground-optimizer-combined-css' => ['SiteGround Speed Optimizer (Combine CSS)', 'SiteGround Speed Optimizer > Frontend > CSS > Combine CSS Files: off (set_speed_settings)'],
        'siteground-optimizer-assets' => ['SiteGround Speed Optimizer (minified/combined assets)', 'SiteGround Speed Optimizer > Frontend > CSS: check Minify/Combine/Preload Combined CSS'],
        'sg-defer' => ['SiteGround Speed Optimizer (defer)', 'SiteGround Speed Optimizer > Frontend > JavaScript defer settings'],
        '/cache/autoptimize/' => ['Autoptimize', 'Autoptimize > CSS Options: switch off "Inline and Defer CSS" / aggregation'],
        'data-rocket-' => ['WP Rocket', 'WP Rocket > File Optimization: switch off "Optimize CSS delivery" / "Remove unused CSS"'],
        '/wp-rocket/' => ['WP Rocket', 'WP Rocket > File Optimization'],
        '/litespeed/' => ['LiteSpeed Cache', 'LiteSpeed Cache > Page Optimization: CSS combine / "Load CSS Asynchronously"'],
        '/cache/minify/' => ['W3 Total Cache', 'W3 Total Cache > Minify: CSS'],
        'data-pmdelayedstyle' => ['Perfmatters', 'Perfmatters > Assets: "Remove Unused CSS" / delayed styles'],
        'jetpack-boost-critical-css' => ['Jetpack Boost (Critical CSS)', 'Jetpack Boost: Optimize CSS Loading'],
        'wpo-minify' => ['WP-Optimize (minify)', 'WP-Optimize > Minify: CSS'],
    ];

    /**
     * @return array<string, mixed>
     */
    public static function analyze(string $html): array
    {
        $headEnd = stripos($html, '</head>');
        $headEnd = $headEnd === false ? strlen($html) : $headEnd;
        $firstModule = self::firstModule($html);

        $sheets = [];
        if (preg_match_all('/<link\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $match) {
                list($tag, $pos) = $match;
                $rel = strtolower(self::attr($tag, 'rel'));
                $as = strtolower(self::attr($tag, 'as'));
                if ($rel !== 'stylesheet' && !($rel === 'preload' && $as === 'style')) {
                    continue;
                }
                $media = strtolower(self::attr($tag, 'media'));
                $onload = self::attr($tag, 'onload');
                $inHead = $pos < $headEnd;
                if ($rel === 'preload') {
                    $mode = 'deferred (preload + onload)';
                } elseif ($media === 'print' && $onload !== '') {
                    $mode = 'deferred (media swap)';
                } elseif (!$inHead) {
                    $mode = 'late (in the body)';
                } elseif ($media !== '' && !in_array($media, ['all', 'screen'], true) && strpos($media, 'screen') === false) {
                    $mode = 'non-blocking (media ' . $media . ')';
                } else {
                    $mode = 'render-blocking';
                }
                $sheets[] = ['id' => self::attr($tag, 'id'), 'href' => self::shortUrl(self::attr($tag, 'href')), 'mode' => $mode, 'before_first_module' => $firstModule === null || $pos < $firstModule, 'divi' => self::isDivi($tag)];
            }
        }

        $styles = [];
        if (preg_match_all('/<style\b([^>]*)>(.*?)<\/style>/is', $html, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($m as $match) {
                $attrs = $match[1][0];
                $css = $match[2][0];
                $pos = $match[0][1];
                $id = self::attr('<x ' . $attrs . '>', 'id');
                $styles[] = [
                    'id' => $id,
                    'bytes' => strlen($css),
                    'in_head' => $pos < $headEnd,
                    'before_first_module' => $firstModule === null || $pos < $firstModule,
                    'global_variables' => self::hasGlobals($css),
                    'module_styles' => self::hasModuleCss($css),
                    'divi_critical' => stripos($id, 'critical') !== false,
                    'media_print' => stripos($attrs, 'media="print"') !== false || stripos($attrs, "media='print'") !== false,
                ];
            }
        }

        $optimizers = [];
        foreach (self::OPTIMIZERS as $needle => $info) {
            if (stripos($html, $needle) !== false) {
                $optimizers[$info[0]] = $info[1];
            }
        }

        $globalsEarly = false;
        $globalsLate = false;
        $moduleEarly = false;
        $moduleLate = false;
        foreach ($styles as $s) {
            $early = $s['before_first_module'] && !$s['media_print'];
            if ($s['global_variables']) {
                if ($early) {
                    $globalsEarly = true;
                } else {
                    $globalsLate = true;
                }
            }
            if ($s['module_styles']) {
                if ($early) {
                    $moduleEarly = true;
                } else {
                    $moduleLate = true;
                }
            }
        }
        $deferredDivi = array_values(array_filter($sheets, static function ($s) {
            return $s['divi'] && ($s['mode'] !== 'render-blocking' || !$s['before_first_module']);
        }));
        $blocking = array_values(array_filter($sheets, static function ($s) {
            return $s['mode'] === 'render-blocking';
        }));
        $deferred = array_values(array_filter($sheets, static function ($s) {
            return $s['mode'] !== 'render-blocking';
        }));
        $critical = false;
        foreach ($styles as $s) {
            $critical = $critical || $s['divi_critical'];
        }

        $causes = [];
        if ($deferredDivi !== []) {
            $causes[] = ['id' => 'divi_stylesheet_deferred', 'detail' => 'Divi stylesheet(s) load after the first paint: ' . implode(', ', array_map(static function ($s) {
                return ($s['id'] !== '' ? $s['id'] : $s['href']) . ' [' . $s['mode'] . ']';
            }, $deferredDivi)) . '.', 'fix' => $critical
                ? 'Divi Critical CSS is on and defers the rest of the CSS: set_divi_performance_settings {changes: {critical_css: "off"}} (or critical_threshold_height: "High"), then clear the cache.'
                : 'Turn on "Load Dynamic Stylesheet In-line" (inline_stylesheet: "on") or switch off the optimizer that defers it.'];
        }
        if ($moduleLate && !$moduleEarly) {
            $causes[] = ['id' => 'module_styles_late', 'detail' => 'The module/preset CSS of the page appears only after the first module markup (or is media-swapped), so modules first render with default styles.', 'fix' => 'Keep module styles in the head: critical_css "off" or inline_stylesheet "on"; check that "Output Styles Inline" / footer CSS of an optimizer is off.'];
        }
        if ($globalsLate && !$globalsEarly) {
            $causes[] = ['id' => 'global_variables_late', 'detail' => 'The global colour/variable CSS (:root custom properties, --gcid-) comes after the first module, so buttons and colours fall back to Divi defaults first.', 'fix' => 'Make sure the global colour CSS is printed in the head: switch off CSS deferral in the optimizer and Divi Critical CSS.'];
        }
        if ($optimizers !== [] && ($deferred !== [] || $moduleLate || $globalsLate)) {
            $causes[] = ['id' => 'optimizer_rewrites_css', 'detail' => 'An optimizer rewrote or deferred CSS: ' . implode(', ', array_keys($optimizers)) . '.', 'fix' => implode(' | ', array_values($optimizers))];
        }
        $verdict = $causes === []
            ? 'No style-flash pattern found in the HTML: the page and global styles arrive before the first module. If you still see a flash, reload with a throttled network in a browser and compare.'
            : 'Likely style flash: ' . $causes[0]['detail'] . ' Fix: ' . $causes[0]['fix'];

        return [
            'first_module_found' => $firstModule !== null,
            'stylesheets' => array_slice($sheets, 0, 40),
            'render_blocking_stylesheets' => count($blocking),
            'deferred_stylesheets' => count($deferred),
            'inline_styles' => array_slice($styles, 0, 40),
            'divi_critical_css_present' => $critical,
            'global_variables_before_first_module' => $globalsEarly,
            'module_styles_before_first_module' => $moduleEarly,
            'optimizers_detected' => array_keys($optimizers),
            'causes' => $causes,
            'verdict' => $verdict,
        ];
    }

    /** Offset of the first Divi module/section markup in the body, or null. */
    public static function firstModule(string $html): ?int
    {
        $body = stripos($html, '<body');
        $from = $body === false ? 0 : $body;
        if (preg_match('/<(?:div|section)\b[^>]*class=["\'][^"\']*\bet_pb_(?:section|row|module|text|button|image|blurb)\b/i', $html, $m, PREG_OFFSET_CAPTURE, $from) === 1) {
            return (int) $m[0][1];
        }
        return null;
    }

    private static function hasGlobals(string $css): bool
    {
        // Divi's global colours (--gcid-*) and design variables (--gvid-*); WordPress's own --wp--preset-- variables are not Divi's.
        return stripos($css, '--gcid-') !== false || stripos($css, '--gvid-') !== false;
    }

    private static function hasModuleCss(string $css): bool
    {
        return preg_match('/\.et_pb_[a-z_]+_\d+|\.preset--|\.et_pb_section_\d|\.et_pb_button_\d/i', $css) === 1;
    }

    private static function isDivi(string $tag): bool
    {
        return preg_match('/\b(divi|et-divi|et-builder|et-core|et_pb|et-cache)/i', $tag) === 1;
    }

    private static function attr(string $tag, string $name): string
    {
        if (preg_match('/\s' . preg_quote($name, '/') . '\s*=\s*(["\'])(.*?)\1/is', $tag, $m) === 1) {
            return html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
        }
        if (preg_match('/\s' . preg_quote($name, '/') . '\s*=\s*([^\s>]+)/i', $tag, $m) === 1) {
            return $m[1];
        }
        return '';
    }

    private static function shortUrl(string $url): string
    {
        $url = (string) preg_replace('/\?.*$/', '', $url);
        return strlen($url) > 160 ? substr($url, 0, 160) . '...' : $url;
    }
}
