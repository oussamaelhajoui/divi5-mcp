<?php
namespace Divi5Mcp\Wp\Tracking;

use Divi5Mcp\Site\SiteCodeRules;
use Divi5Mcp\Tracking\AuditRules;
use Divi5Mcp\Tracking\ConsentPlugins;
use Divi5Mcp\Tracking\PageTagParser;
use Divi5Mcp\Tracking\TagIds;
use Divi5Mcp\Wp\SiteCode;

/** get_tracking_status and audit_tracking: what the tagging plugins are set to do, and what the front page really loads. */
final class TrackingAudit
{
    /** Bytes read of the front page. More than Loopback::get reads: a Divi page with inline CSS is often larger, and a footer noscript iframe sits at its very end. */
    const BODY_LIMIT = 2000000;

    public static function status(array $args): array
    {
        $siteKit = SiteKit::status();
        $gtm = Gtm4wp::status();
        $out = [
            'site_kit' => $siteKit,
            'gtm4wp' => $gtm,
            'site_code_tags' => Support::map(self::siteCodeTags()),
            'consent_plugins' => self::consentPlugins(),
        ];
        if (!$siteKit['active'] && !$gtm['active']) {
            $out['note'] = 'Neither Site Kit by Google (google-site-kit) nor GTM4WP (duracelltomi-google-tag-manager) is active. Tags can still be hand-placed: audit_tracking reads the front page and finds them. To add a Tag Manager container without a plugin, use set_site_code; to get a plugin, install_plugin {"slug": "duracelltomi-google-tag-manager"}.';
        }
        $out['secrets'] = 'OAuth tokens, client secrets, API keys, verification tokens, the Site Kit proxy credentials, GTM environment parameters and the connected Google account are never returned.';
        $out['next_step'] = 'audit_tracking checks the rendered front page for double or missing tags. Settings: get_site_kit_settings / get_gtm_settings.';
        return $out;
    }

    /** @return string[] */
    private static function consentPlugins(): array
    {
        $folders = array_merge(
            ConsentPlugins::folders(get_option('active_plugins', [])),
            is_multisite() ? ConsentPlugins::folders(get_site_option('active_sitewide_plugins', [])) : []
        );
        return ConsentPlugins::detect($folders, 'defined', 'class_exists', 'function_exists');
    }

    /**
     * Google tag IDs in the site code snippets that print on the front page.
     *
     * @return array<string, string[]> tag ID => snippet ids
     */
    private static function siteCodeTags(): array
    {
        $out = [];
        try {
            $front = get_option('show_on_front') === 'page' ? (int) get_option('page_on_front') : 0;
            foreach (SiteCode::stored() as $snippet) {
                if (!SiteCodeRules::appliesTo($snippet, $front)) {
                    continue;
                }
                // Only snippets that load a tag count; a noscript iframe names the same ID but is not a second copy.
                $tags = PageTagParser::parse((string) ($snippet['content'] ?? ''));
                foreach (array_unique(array_merge(array_column($tags['gtm'], 'id'), array_column($tags['gtag'], 'id'))) as $id) {
                    $out[$id][] = (string) ($snippet['id'] ?? '');
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /** The front page as a logged-out visitor sees it (one redirect on the same host is followed). */
    private static function frontPage(): array
    {
        $url = home_url('/');
        $response = self::fetch($url);
        if (isset($response['location'], $response['status']) && $response['status'] >= 300 && $response['status'] < 400) {
            $target = $response['location'];
            if (strpos($target, '/') === 0) {
                $target = untrailingslashit(home_url()) . $target;
            }
            if ($target !== $url && wp_parse_url($target, PHP_URL_HOST) === wp_parse_url($url, PHP_URL_HOST)) {
                $url = $target;
                $response = self::fetch($url);
            }
        }
        return ['url' => $url] + $response;
    }

    /**
     * One anonymous GET (no cookies, no credentials) with the URL's own Host header, so the site answers as itself
     * when the divi5_mcp_loopback_urls filter reroutes the request (test stacks reach the site under another name).
     *
     * @return array{status?: int, error?: string, body?: string, location?: string}
     */
    private static function fetch(string $url): array
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        $port = wp_parse_url($url, PHP_URL_PORT);
        $mapped = (array) apply_filters('divi5_mcp_loopback_urls', [$url]);
        try {
            $response = wp_remote_get(isset($mapped[0]) ? (string) $mapped[0] : $url, [
                'timeout' => 20,
                'redirection' => 0,
                'sslverify' => (bool) apply_filters('https_local_ssl_verify', false),
                'headers' => ['Cache-Control' => 'no-cache'] + ($host === '' ? [] : ['Host' => $host . (is_int($port) ? ':' . $port : '')]),
                'limit_response_size' => self::BODY_LIMIT,
            ]);
        } catch (\Throwable $e) {
            return ['error' => get_class($e)];
        }
        if (is_wp_error($response)) {
            return ['error' => $response->get_error_message()];
        }
        $out = ['status' => (int) wp_remote_retrieve_response_code($response), 'body' => (string) wp_remote_retrieve_body($response)];
        $location = wp_remote_retrieve_header($response, 'location');
        if (is_string($location) && $location !== '') {
            $out['location'] = $location;
        }
        return $out;
    }

    public static function audit(array $args): array
    {
        $response = self::frontPage();
        $page = null;
        $truncated = false;
        $front = ['url' => $response['url']];
        if (isset($response['error'])) {
            $front['error'] = 'The site could not fetch its own front page: ' . $response['error'];
        } elseif (($response['status'] ?? 0) !== 200) {
            $front['status'] = (int) ($response['status'] ?? 0);
            $front['error'] = 'The front page answered HTTP ' . $front['status'] . ' to a logged-out visitor (a maintenance mode, a login wall or a redirect to another host); the page check was skipped.';
        } else {
            $body = (string) ($response['body'] ?? '');
            $page = PageTagParser::parse($body);
            $front['status'] = 200;
            $front['bytes_read'] = strlen($body);
            $truncated = strlen($body) >= self::BODY_LIMIT;
            if ($truncated) {
                $front['truncated'] = 'Only the first ' . self::BODY_LIMIT . ' bytes were read; a tag or noscript iframe near the end of a larger page is not seen.';
            }
            $front['tags'] = [
                'gtm_containers' => $page['gtm'],
                'gtm_noscript_iframes' => $page['gtm_noscript'],
                'gtag' => array_map(function (array $tag): array {
                    return ['id' => $tag['id'], 'kind' => TagIds::kind($tag['id'])] + $tag;
                }, $page['gtag']),
                'adsense_clients' => $page['adsense'],
                'data_layer_names' => $page['data_layers'],
                'consent_default_set' => $page['consent_default'],
            ];
        }
        $siteCode = self::siteCodeTags();
        $consent = self::consentPlugins();
        $siteKit = SiteKit::auditInput();
        $gtm = Gtm4wp::auditInput();
        $findings = AuditRules::findings([
            'page' => $page,
            'page_truncated' => $truncated,
            'site_kit' => $siteKit,
            'gtm4wp' => $gtm,
            'site_code' => $siteCode,
            'consent_plugins' => $consent,
        ]);
        $counts = AuditRules::counts($findings);
        return [
            'front_page' => $front,
            'settings' => [
                'site_kit' => $siteKit === null ? ['active' => false] : ['active' => true] + $siteKit,
                'gtm4wp' => $gtm === null ? ['active' => false] : ['active' => true] + $gtm,
                'site_code_tags' => Support::map($siteCode),
            ],
            'consent_plugins' => $consent,
            'findings' => $findings,
            'counts' => $counts,
            'verdict' => $findings === [] ? ($page === null ? 'The front page could not be read, and the settings alone show no problem.' : 'No problem found on the front page.') : sprintf('%d problem(s), %d warning(s), %d note(s).', $counts['problem'], $counts['warning'], $counts['info']),
            'limits' => 'Checks the front page only, as a logged-out visitor without consent, from the server (a CDN or edge cache in front of the site is not passed). Tags that fire inside a Tag Manager container are not visible from the site. "source" says which plugin printed a tag when its HTML comment markers are present; "other" is a hand-placed copy (site code, Divi integration code, the theme or another plugin).',
        ];
    }
}
