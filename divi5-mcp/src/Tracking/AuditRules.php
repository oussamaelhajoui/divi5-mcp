<?php
namespace Divi5Mcp\Tracking;

/**
 * The tracking audit (pure): combines what Site Kit, GTM4WP and the site code snippets are set to print with what the
 * rendered front page really contains, and names each problem with its origin and the tool that fixes it.
 */
final class AuditRules
{
    const PROBLEM = 'problem';
    const WARNING = 'warning';
    const INFO = 'info';

    /**
     * @param array{
     *   page: ?array, page_truncated?: bool,
     *   site_kit: ?array{ga4_id: ?string, ga4_snippet: bool, gtm_id: ?string, gtm_snippet: bool, consent_mode: bool, tracking_disabled: string[], blocked_environment: ?string},
     *   gtm4wp: ?array{containers: string[], output: bool, placement: string, data_layer: string, consent_mode: bool, excluded_roles: string[]},
     *   site_code: array<string, string[]>, consent_plugins: string[]
     * } $ctx
     * @return array<int, array{id: string, severity: string, what: string, where: string, fix: string, tool: string}>
     */
    public static function findings(array $ctx): array
    {
        $page = $ctx['page'] ?? null;
        $sk = $ctx['site_kit'] ?? null;
        $g4 = $ctx['gtm4wp'] ?? null;
        $siteCode = $ctx['site_code'] ?? [];
        $truncated = !empty($ctx['page_truncated']); // the end of the page was not read
        $out = [];

        // What the settings say should be printed: ID => list of origins.
        $configured = [];
        $skPrints = $sk !== null && $sk['blocked_environment'] === null;
        if ($skPrints && $sk['gtm_snippet'] && $sk['gtm_id']) {
            $configured[$sk['gtm_id']][] = PageTagParser::SITE_KIT;
        }
        if ($skPrints && $sk['ga4_snippet'] && $sk['ga4_id']) {
            $configured[$sk['ga4_id']][] = PageTagParser::SITE_KIT;
        }
        if ($g4 !== null && $g4['output']) {
            foreach ($g4['containers'] as $id) {
                $configured[$id][] = PageTagParser::GTM4WP;
            }
        }
        foreach ($siteCode as $id => $snippets) {
            foreach ($snippets as $snippet) {
                $configured[$id][] = 'site_code:' . $snippet;
            }
        }

        $installs = $page !== null ? PageTagParser::installs($page) : ['gtm' => [], 'gtag' => []];
        $reported = [];
        foreach (['gtm' => 'gtm', 'gtag' => 'gtag'] as $kind => $key) {
            foreach ($installs[$kind] as $id => $count) {
                if ($count < 2) {
                    continue;
                }
                $origins = self::origins(PageTagParser::sources($page[$key], (string) $id), $configured[$id] ?? [], $count);
                $out[] = self::duplicate($id, $count . ' times on the front page', $origins);
                $reported[$id] = true;
            }
        }
        foreach ($configured as $id => $origins) {
            $origins = array_values(array_unique($origins));
            if (count($origins) > 1 && !isset($reported[$id])) {
                $out[] = self::duplicate((string) $id, 'by ' . count($origins) . ' settings' . ($page === null ? ' (the front page could not be read)' : ' (the front page shows it once or not at all: a cache, a consent tool or a logged-in exclusion may hide it)'), $origins);
            }
        }

        $gtmIds = $page !== null ? array_keys($installs['gtm']) : array_values(array_filter(array_keys($configured), [TagIds::class, 'isGtm']));
        $ga4Ids = $page !== null ? array_values(array_filter(array_keys($installs['gtag']), [TagIds::class, 'isGa4'])) : array_values(array_filter(array_keys($configured), [TagIds::class, 'isGa4']));
        if ($gtmIds !== [] && $ga4Ids !== []) {
            $out[] = self::finding(
                'ga4_direct_and_gtm',
                self::WARNING,
                'Google Analytics ' . implode(', ', $ga4Ids) . ' is placed directly while the Tag Manager container ' . implode(', ', $gtmIds) . ' is also loaded. If that container has a GA4 / Google tag for the same measurement ID, every page view is counted twice. This cannot be proven from the site: the container content is only visible in Google Tag Manager.',
                'direct GA4: ' . self::originText(self::origins($page !== null ? PageTagParser::sources($page['gtag'], $ga4Ids[0]) : [], $configured[$ga4Ids[0]] ?? [])) . '; container: ' . self::originText(self::origins($page !== null ? PageTagParser::sources($page['gtm'], $gtmIds[0]) : [], $configured[$gtmIds[0]] ?? [])),
                'Ask the owner to check the container in tagmanager.google.com for a Google tag with this measurement ID. If it is there, switch the direct snippet off: set_site_kit_settings {"changes": {"analytics_use_snippet": false}} (Site Kit keeps its reports).',
                'set_site_kit_settings'
            );
        }

        if ($page !== null) {
            if ($page['gtm'] === [] && $page['gtag'] === []) {
                $why = [];
                if ($sk !== null && $sk['blocked_environment'] !== null) {
                    $why[] = 'Site Kit prints no tags because WordPress reports the environment type "' . $sk['blocked_environment'] . '" (it only prints on "production")';
                }
                if ($g4 !== null && !$g4['output']) {
                    $why[] = 'GTM4WP container output is off (placement "' . $g4['placement'] . '" or its production-only switch)';
                }
                if ($g4 !== null && $g4['output'] && $g4['containers'] === []) {
                    $why[] = 'GTM4WP has no container ID';
                }
                if ($sk !== null && !$sk['gtm_id'] && !$sk['ga4_id']) {
                    $why[] = 'Site Kit has no Analytics or Tag Manager module connected';
                }
                $out[] = self::finding(
                    'no_tag',
                    $configured === [] ? self::PROBLEM : self::WARNING,
                    'The front page carries no Google tag for a logged-out visitor: no Tag Manager container and no gtag.js.' . ($why === [] ? '' : ' ' . implode('; ', $why) . '.') . ($configured !== [] ? ' The settings do name ' . implode(', ', array_keys($configured)) . ': a page cache may serve an older copy (purge_cache), or a consent tool holds the tag back until consent.' : ''),
                    'front page',
                    'With GTM4WP: set_gtm_settings {"containers": [{"id": "GTM-..."}]} (the owner gives the container ID). With Site Kit: the owner connects Analytics or Tag Manager in wp-admin > Site Kit. Without either: set_site_code with the snippet Google gives.',
                    'set_gtm_settings'
                );
            }
            foreach (array_keys($installs['gtm']) as $id) {
                $positions = [];
                foreach ($page['gtm_noscript'] as $tag) {
                    if ($tag['id'] === $id) {
                        $positions[] = $tag['position'];
                    }
                }
                $viaGtm4wp = in_array(PageTagParser::GTM4WP, PageTagParser::sources($page['gtm'], (string) $id), true);
                if ($positions === [] && $truncated) {
                    continue; // the iframe may sit in the part that was not read
                }
                if ($positions === []) {
                    $out[] = self::finding(
                        'noscript_missing',
                        self::WARNING,
                        'Container ' . $id . ' is loaded, but its <noscript> iframe is not on the page. Visitors without JavaScript are not seen, and Search Console cannot verify the site through Tag Manager.',
                        self::originText(self::origins(PageTagParser::sources($page['gtm'], (string) $id), $configured[$id] ?? [])),
                        $viaGtm4wp ? 'set_gtm_settings {"changes": {"gtm-code-placement": "body_open_auto"}} prints it right after <body> (the theme must call wp_body_open; Divi does).' : 'Add the noscript part with set_site_code {"location": "body_open", "content": "<noscript><iframe src=\"https://www.googletagmanager.com/ns.html?id=' . $id . '\" height=\"0\" width=\"0\" style=\"display:none;visibility:hidden\"></iframe></noscript>"}, or let one plugin place the whole container.',
                        $viaGtm4wp ? 'set_gtm_settings' : 'set_site_code'
                    );
                } elseif (!in_array('body_start', $positions, true)) {
                    $out[] = self::finding(
                        'noscript_not_after_body',
                        self::INFO,
                        'The <noscript> iframe of container ' . $id . ' is on the page, but not right after <body> (' . implode(', ', array_unique($positions)) . '). It works for visitors without JavaScript; Google asks for it directly after <body>, and Search Console verification through Tag Manager needs it there.',
                        self::originText(self::origins(PageTagParser::sources($page['gtm_noscript'], (string) $id), $configured[$id] ?? [])),
                        $viaGtm4wp ? 'set_gtm_settings {"changes": {"gtm-code-placement": "body_open_auto"}}.' : 'Move the noscript snippet to the body_open location (set_site_code).',
                        $viaGtm4wp ? 'set_gtm_settings' : 'set_site_code'
                    );
                }
            }
            if (count($page['data_layers']) > 1) {
                $out[] = self::finding(
                    'multiple_data_layers',
                    self::WARNING,
                    'More than one data layer name is used on the page: ' . implode(', ', $page['data_layers']) . '. Tags that push to one name are invisible to a container that reads the other.',
                    $g4 !== null && $g4['data_layer'] !== 'dataLayer' ? 'GTM4WP is set to the name "' . $g4['data_layer'] . '"; Site Kit and hand-placed gtag snippets always use "dataLayer"' : 'front page scripts',
                    'Use one name. GTM4WP: set_gtm_settings {"changes": {"gtm-datalayer-variable-name": ""}} goes back to "dataLayer".',
                    'set_gtm_settings'
                );
            }
        }

        $placesTags = $configured !== [] || ($page !== null && ($page['gtm'] !== [] || $page['gtag'] !== []));
        $consentOn = ($sk !== null && $sk['consent_mode']) || ($g4 !== null && $g4['consent_mode']) || ($page !== null && $page['consent_default']);
        $consentPlugins = $ctx['consent_plugins'] ?? [];
        if ($consentPlugins !== [] && $placesTags && !$consentOn) {
            $fix = [];
            if ($sk !== null) {
                $fix[] = 'Site Kit: set_site_kit_settings {"changes": {"consent_mode_enabled": true}}';
            }
            if ($g4 !== null) {
                $fix[] = 'GTM4WP: set_gtm_settings {"changes": {"integrate-consent-mode": true}} (every consent type then starts as denied until the consent tool grants it)';
            }
            $out[] = self::finding(
                'consent_mode_off',
                self::WARNING,
                'A consent tool is active (' . implode(', ', $consentPlugins) . '), but Google consent mode is switched off in every tagging plugin and the page sets no consent default. Google tags then do not know the visitor\'s choice. This is a warning, not proof: the consent tool may block the tags itself, or the consent default may be set inside the Tag Manager container.',
                implode(' and ', array_filter([$sk !== null ? 'Site Kit' : '', $g4 !== null ? 'GTM4WP' : ''])) ?: 'no tagging plugin; the tags are hand-placed',
                $fix === [] ? 'Set the consent default in the consent tool or in the Tag Manager container.' : implode('; ', $fix) . '. Check the consent tool\'s own Google consent mode setting too.',
                $sk !== null ? 'set_site_kit_settings' : ($g4 !== null ? 'set_gtm_settings' : 'set_site_code')
            );
        }

        if ($skPrints && $sk['ga4_snippet'] && $sk['ga4_id'] && !in_array('loggedinUsers', $sk['tracking_disabled'], true)) {
            $partly = in_array('contentCreators', $sk['tracking_disabled'], true);
            $out[] = self::finding(
                'logged_in_tracked_site_kit',
                self::INFO,
                'Site Kit tracks logged-in users in Analytics' . ($partly ? ' (only users who can edit posts are left out)' : '') . ', so visits of the site\'s own team are counted.',
                'Site Kit > Analytics > excluded users',
                'set_site_kit_settings {"changes": {"analytics_tracking_disabled": ["loggedinUsers"]}} (leave it as it is for a shop or a membership site, where customers are logged in).',
                'set_site_kit_settings'
            );
        }
        if ($g4 !== null && $g4['output'] && $g4['containers'] !== [] && $g4['excluded_roles'] === []) {
            $out[] = self::finding(
                'logged_in_tracked_gtm4wp',
                self::INFO,
                'GTM4WP loads the container for every logged-in role, so visits of administrators and editors are counted.',
                'GTM4WP > container > user roles to exclude',
                'set_gtm_settings {"changes": {"gtm-no-gtm-for-logged-in": ["administrator", "editor"]}}.',
                'set_gtm_settings'
            );
        }
        if ($sk !== null && $sk['blocked_environment'] !== null && ($sk['gtm_id'] || $sk['ga4_id']) && !in_array('no_tag', array_column($out, 'id'), true)) {
            $out[] = self::finding(
                'site_kit_environment',
                self::INFO,
                'Site Kit prints no tags on this copy of the site: WordPress reports the environment type "' . $sk['blocked_environment'] . '" and Site Kit only prints on "production".',
                'WP_ENVIRONMENT_TYPE in wp-config.php',
                'Nothing to fix on a staging or local copy. On the live site the constant must be absent or "production".',
                'get_tracking_status'
            );
        }
        return $out;
    }

    /**
     * Origins of one ID: the plugins the page markers name plus the settings that name the ID. "other" (a copy nobody
     * accounts for) is only added when the page holds more copies than there are known origins, so a page whose HTML
     * comments were stripped by a minifier does not invent a hand-placed copy.
     *
     * @param string[] $pageSources
     * @param string[] $configured
     * @return string[]
     */
    private static function origins(array $pageSources, array $configured, int $installs = 1): array
    {
        $known = array_values(array_unique(array_merge(array_values(array_diff($pageSources, [PageTagParser::OTHER])), $configured)));
        if (in_array(PageTagParser::OTHER, $pageSources, true) && $installs > count($known)) {
            $known[] = PageTagParser::OTHER;
        }
        return $known;
    }

    /** @param string[] $origins */
    private static function originText(array $origins): string
    {
        $names = [];
        foreach ($origins as $origin) {
            if ($origin === PageTagParser::SITE_KIT) {
                $names[] = 'Site Kit';
            } elseif ($origin === PageTagParser::GTM4WP) {
                $names[] = 'GTM4WP';
            } elseif (strpos($origin, 'site_code:') === 0) {
                $names[] = 'site code snippet "' . substr($origin, 10) . '"';
            } else {
                $names[] = 'another plugin, the theme or a Divi code field (not Site Kit, GTM4WP or a site code snippet)';
            }
        }
        return $names === [] ? 'unknown' : implode(' + ', array_unique($names));
    }

    /** @param string[] $origins */
    private static function duplicate(string $id, string $how, array $origins): array
    {
        $fixes = [];
        $tools = [];
        $setting = TagIds::isGtm($id) ? 'tagmanager_use_snippet' : 'analytics_use_snippet';
        foreach ($origins as $origin) {
            if (strpos($origin, 'site_code:') === 0) {
                $fixes[] = 'remove_site_code {"id": "' . substr($origin, 10) . '"}';
                $tools[] = 'remove_site_code';
            }
        }
        if (in_array(PageTagParser::SITE_KIT, $origins, true)) {
            $fixes[] = 'set_site_kit_settings {"changes": {"' . $setting . '": false}}';
            $tools[] = 'set_site_kit_settings';
        }
        if (in_array(PageTagParser::GTM4WP, $origins, true)) {
            $fixes[] = 'set_gtm_settings {"containers": [...]} without ' . $id . ' (or {"changes": {"gtm-code-placement": "off"}} to keep only its data layer)';
            $tools[] = 'set_gtm_settings';
        }
        if (in_array(PageTagParser::OTHER, $origins, true) || $fixes === []) {
            $fixes[] = 'find the hand-placed copy (Divi > Theme Options > Integration, a header/footer plugin, the child theme) and remove it there';
            $tools[] = 'list_site_code';
        }
        $tool = $tools[0];
        return self::finding(
            TagIds::isGtm($id) ? 'duplicate_gtm_container' : 'duplicate_gtag',
            self::PROBLEM,
            (TagIds::isGtm($id) ? 'Tag Manager container ' : 'Google tag ') . $id . ' is loaded ' . $how . '. Every page view, event and conversion is then sent more than once.',
            self::originText($origins),
            'Keep exactly one of them: ' . implode('; or ', $fixes) . '. Then purge_cache and run audit_tracking again.',
            $tool
        );
    }

    private static function finding(string $id, string $severity, string $what, string $where, string $fix, string $tool): array
    {
        return ['id' => $id, 'severity' => $severity, 'what' => $what, 'where' => $where, 'fix' => $fix, 'tool' => $tool];
    }

    /** @return array{problem: int, warning: int, info: int} */
    public static function counts(array $findings): array
    {
        $out = [self::PROBLEM => 0, self::WARNING => 0, self::INFO => 0];
        foreach ($findings as $finding) {
            $out[$finding['severity']]++;
        }
        return $out;
    }
}
