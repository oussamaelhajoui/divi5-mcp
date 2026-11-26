<?php
namespace Divi5Mcp\Perf;

/**
 * Reduces a Google PageSpeed Insights v5 response (documented shape: lighthouseResult.categories.performance,
 * lighthouseResult.audits[id], auditRefs, loadingExperience) to what a site builder needs. Pure.
 */
final class PsiParser
{
    const METRICS = [
        'first-contentful-paint' => 'fcp_ms',
        'largest-contentful-paint' => 'lcp_ms',
        'cumulative-layout-shift' => 'cls',
        'total-blocking-time' => 'tbt_ms',
        'speed-index' => 'speed_index_ms',
    ];
    const TOP = 5;

    /**
     * Audit id => [can the MCP tools fix it, hint]. Anything not listed is reported as not fixable here.
     */
    const FIXES = [
        'uses-optimized-images' => [true, 'Re-import the images with import_media (WebP conversion, max_width 1600) and swap them in with update_module.'],
        'modern-image-formats' => [true, 'import_media converts uploads to WebP; replace the listed images with update_module.'],
        'uses-responsive-images' => [true, 'Import images at the size they are shown (import_media max_width) instead of full-size photos.'],
        'unsized-images' => [true, 'Give image modules a width and height (update_module) so the layout does not shift.'],
        'offscreen-images' => [false, 'Lazy loading is handled by Divi or the cache plugin (SiteGround lazy load); check get_cache_status.'],
        'dom-size' => [true, 'Use fewer sections, rows and modules; get_performance_hints counts them.'],
        'largest-contentful-paint-element' => [true, 'The hero image or text block is the LCP element: use an optimised WebP hero (import_media) and no animation on it.'],
        'lcp-lazy-loaded' => [false, 'Exclude the first image from lazy loading in the cache plugin settings (SiteGround Speed Optimizer).'],
        'prioritize-lcp-image' => [false, 'Needs a preload of the hero image; not available through this plugin.'],
        'layout-shifts' => [true, 'Give images and embeds fixed dimensions; avoid animations that move content on load.'],
        'cumulative-layout-shift' => [true, 'Give images and embeds fixed dimensions; avoid animations that move content on load.'],
        'font-display' => [false, 'Font loading is set by Divi and the cache plugin (SiteGround web font optimisation).'],
        'render-blocking-resources' => [false, 'CSS/JS combining and deferring is a cache plugin setting (SiteGround Speed Optimizer); not changed by this plugin.'],
        'unused-css-rules' => [false, 'Mostly theme and plugin CSS; use the cache plugin CSS optimisation.'],
        'unused-javascript' => [false, 'Mostly theme and plugin scripts; use the cache plugin JS optimisation.'],
        'unminified-css' => [false, 'Enable CSS minification in the cache plugin.'],
        'unminified-javascript' => [false, 'Enable JS minification in the cache plugin.'],
        'uses-text-compression' => [false, 'Server setting (gzip/brotli) at the host.'],
        'server-response-time' => [false, 'Depends on hosting and page caching; check get_cache_status and purge_cache.'],
        'redirects' => [false, 'Remove redirect chains in the redirect/SEO plugin or the server config.'],
        'uses-long-cache-ttl' => [false, 'Browser cache lifetimes are a server/cache plugin setting.'],
        'total-byte-weight' => [true, 'Reduce page weight: fewer and smaller images (import_media), no autoplay background video.'],
        'efficient-animated-content' => [true, 'Replace animated GIFs by WebP or a video module without autoplay.'],
        'third-party-summary' => [false, 'Caused by third-party scripts (analytics, chat, embeds); remove or delay them outside this plugin.'],
        'bootup-time' => [false, 'JavaScript execution time of theme and plugins; not changed by this plugin.'],
        'mainthread-work-breakdown' => [false, 'Browser main-thread work of theme and plugins; not changed by this plugin.'],
    ];

    /**
     * @param array<string, mixed> $json decoded PSI response
     * @return array<string, mixed>
     * @throws \InvalidArgumentException when the response holds no Lighthouse performance result
     */
    public static function parse(array $json): array
    {
        $lh = isset($json['lighthouseResult']) && is_array($json['lighthouseResult']) ? $json['lighthouseResult'] : null;
        if ($lh === null || !isset($lh['categories']['performance']) || !is_array($lh['categories']['performance'])) {
            $msg = $lh !== null && isset($lh['runtimeError']['message']) ? ' Lighthouse said: ' . self::str($lh['runtimeError']['message']) : '';
            throw new \InvalidArgumentException('The PageSpeed answer has no performance result.' . $msg);
        }
        $perf = $lh['categories']['performance'];
        $audits = isset($lh['audits']) && is_array($lh['audits']) ? $lh['audits'] : [];

        $metrics = [];
        foreach (self::METRICS as $id => $key) {
            if (isset($audits[$id]) && is_array($audits[$id]) && isset($audits[$id]['numericValue']) && is_numeric($audits[$id]['numericValue'])) {
                $v = (float) $audits[$id]['numericValue'];
                $metrics[$key] = $key === 'cls' ? round($v, 3) : (int) round($v);
                $metrics[$key . '_display'] = isset($audits[$id]['displayValue']) ? self::str($audits[$id]['displayValue']) : '';
            } else {
                $metrics[$key] = null;
                $metrics[$key . '_display'] = '';
            }
        }

        $opportunities = [];
        $isOpportunity = [];
        foreach ($audits as $id => $a) {
            if (!is_array($a) || !isset($a['details']['type']) || $a['details']['type'] !== 'opportunity') {
                continue;
            }
            $ms = isset($a['details']['overallSavingsMs']) && is_numeric($a['details']['overallSavingsMs']) ? (int) round((float) $a['details']['overallSavingsMs']) : 0;
            $bytes = isset($a['details']['overallSavingsBytes']) && is_numeric($a['details']['overallSavingsBytes']) ? (int) round((float) $a['details']['overallSavingsBytes']) : 0;
            $isOpportunity[(string) $id] = true;
            if ($ms <= 0 && $bytes <= 0) {
                continue;
            }
            $opportunities[] = self::item((string) $id, $a) + ['savings_ms' => $ms, 'savings_bytes' => $bytes];
        }
        usort($opportunities, static function (array $a, array $b): int {
            return [$b['savings_ms'], $b['savings_bytes']] <=> [$a['savings_ms'], $a['savings_bytes']];
        });

        $diagnostics = [];
        $refs = isset($perf['auditRefs']) && is_array($perf['auditRefs']) ? $perf['auditRefs'] : [];
        foreach ($refs as $ref) {
            if (!is_array($ref) || !isset($ref['id']) || !isset($ref['group']) || $ref['group'] !== 'diagnostics' || isset($isOpportunity[(string) $ref['id']])) {
                continue;
            }
            $a = isset($audits[$ref['id']]) && is_array($audits[$ref['id']]) ? $audits[$ref['id']] : null;
            if ($a === null || !isset($a['score']) || !is_numeric($a['score']) || (float) $a['score'] >= 0.9) {
                continue;
            }
            if (isset($a['scoreDisplayMode']) && in_array($a['scoreDisplayMode'], ['notApplicable', 'informative', 'manual', 'error'], true)) {
                continue;
            }
            $diagnostics[] = self::item((string) $ref['id'], $a) + ['score' => round((float) $a['score'], 2)];
        }
        usort($diagnostics, static function (array $a, array $b): int {
            return $a['score'] <=> $b['score'];
        });

        $score = isset($perf['score']) && is_numeric($perf['score']) ? (int) round((float) $perf['score'] * 100) : null;
        $out = [
            'score' => $score,
            'metrics' => $metrics,
            'opportunities' => array_slice($opportunities, 0, self::TOP),
            'diagnostics' => array_slice($diagnostics, 0, self::TOP),
            'final_url' => isset($lh['finalUrl']) ? self::str($lh['finalUrl']) : '',
            'form_factor' => isset($lh['configSettings']['formFactor']) ? self::str($lh['configSettings']['formFactor']) : '',
            'run_warnings' => isset($lh['runWarnings']) && is_array($lh['runWarnings']) ? array_values(array_map([self::class, 'str'], $lh['runWarnings'])) : [],
            'field_data_category' => isset($json['loadingExperience']['overall_category']) ? self::str($json['loadingExperience']['overall_category']) : null,
        ];
        return $out;
    }

    /**
     * @param array<string, mixed> $audit
     * @return array<string, mixed>
     */
    private static function item(string $id, array $audit): array
    {
        $fix = isset(self::FIXES[$id]) ? self::FIXES[$id] : [false, 'Not something the MCP tools change; see the audit description on web.dev/' . $id . '.'];
        return [
            'id' => $id,
            'title' => isset($audit['title']) ? self::str($audit['title']) : $id,
            'display_value' => isset($audit['displayValue']) ? self::str($audit['displayValue']) : '',
            'can_fix_with_mcp' => $fix[0],
            'hint' => $fix[1],
        ];
    }

    /** @param mixed $v */
    private static function str($v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }
}
