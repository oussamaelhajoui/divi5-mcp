<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\Seo\SeoSettings;
use Divi5Mcp\Wp\Settings;

/**
 * The plugin settings of the active SEO plugin (group "seo"): Yoast SEO and Rank Math, from a closed list per
 * plugin. Every tool works without an SEO plugin: it then names the supported plugins.
 */
final class SeoSettingsTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['seo' => true];
    }

    /**
     * What this plugin can do with which SEO plugin, for the README and the plugin details window.
     *
     * @return array<int, array{name: string, slug: string, tested: string, summary: string}>
     */
    public static function supportedPlugins(): array
    {
        return [
            ['name' => 'All in One SEO', 'slug' => 'all-in-one-seo-pack', 'tested' => '5.0.6.1', 'summary' => 'Per-page SEO fields (title, description, focus and additional keyphrases, canonical, social fields, noindex/nofollow), the SEO audit, and the site-wide basics (home title and description, organization, social profiles, default social image).'],
            ['name' => 'Yoast SEO', 'slug' => 'wordpress-seo', 'tested' => '28.9', 'summary' => 'Per-page SEO fields (one focus keyphrase; additional keyphrases are a Premium feature and are reported as not supported), the SEO audit, the site-wide basics and the settings of the free plugin (site features, site basics, site representation, verification codes, content types, taxonomies, archives, RSS, breadcrumbs, crawl optimization, llms.txt) with snapshots and restore. Yoast SEO Premium features are not changed and were not tested.'],
        ];
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled('seo')) {
            return [];
        }
        return [[
            'id' => 'seo_settings',
            'title' => 'SEO plugin settings',
            'order' => 1130,
            'text' => "The settings of the active SEO plugin (Yoast SEO or Rank Math) with get_seo_settings, set_seo_settings and restore_seo_settings.\n"
                . "- First call get_seo_settings: it names the active SEO plugin, lists the groups (named after the plugin's own screens) with every setting and its current value, and not_as_recommended (settings that differ from the advice for a local-business Divi site). get_seo_settings {group: \"<group>\"} (or \"all\") adds per setting: type, allowed values, what it does and the recommendation with its reason.\n"
                . "- A recommendation is advice. Tell the user what you would change and why, and change only what they agree to.\n"
                . "- Change with set_seo_settings {changes: {setting: value}, dry_run: true}; show will_change and warnings; then call again without dry_run and with expected_state_hash (state_hash from get_seo_settings or the dry run). Check verified and not_stored: the plugin's own validation can reject a value.\n"
                . "- Settings that take content out of the search results (noindex of a content type or taxonomy) are refused without confirm_hides_from_search: true, and only on the user's explicit request. Settings marked risk changes_urls need redirects for the old URLs.\n"
                . "- Every change keeps a snapshot: restore_seo_settings {index: 0}.\n"
                . "- not_settable lists what stays in wp-admin and why: licence keys, account connections, API keys, wizard state and paid features that could not be tested.\n"
                . "- The home title and description, organization name and logo, social profiles and default social image are also in get_site_seo / set_site_seo, which works the same for every SEO plugin; per-page fields are get_seo / set_seo.\n"
                . "- All in One SEO: its plugin settings are not covered here; use get_site_seo / set_site_seo.\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $hash = ['type' => 'string', 'description' => 'state_hash from your latest get_seo_settings call or dry run (required unless dry_run).'];
        $dry = ['type' => 'boolean', 'description' => 'true: report what would change, change nothing.'];

        $registry->register(new Tool(
            'get_seo_settings',
            'Reads the plugin settings of the active SEO plugin (Yoast SEO or Rank Math) from a closed list, grouped like the plugin\'s own screens. Without arguments: the groups, every setting with its current value, the settings that differ from the recommendation for a local-business Divi site (not_as_recommended), what stays in wp-admin and why (not_settable), state_hash and the snapshots. With group: "<group>" or "all": per setting also type, allowed values, what it does and the recommendation with its reason. Changes nothing. Call it before set_seo_settings. Secrets (licence keys, API keys, tokens) are never returned.',
            ['group' => ['type' => 'string', 'description' => 'A group id from the "groups" of the answer, or "all": return the full description of those settings.']],
            [],
            'seo',
            Tool::RISK_READ,
            'manage_options',
            [SeoSettings::class, 'read']
        ));

        $registry->register(new Tool(
            'set_seo_settings',
            'Changes plugin settings of the active SEO plugin (Yoast SEO or Rank Math) from the closed list of get_seo_settings, with the plugin\'s own save code and validation. Snapshots the previous state, reads every value back (verified; not_stored = the plugin rejected the value), and lists what the plugin changed along with it. Settings that hide content from search engines need confirm_hides_from_search. Anything not in the list (licence, account connections, API keys, paid features) is refused: the owner sets it in wp-admin. Call with dry_run: true first.',
            [
                'changes' => ['type' => 'object', 'description' => '{setting: value}; keys, types and allowed values come from get_seo_settings {group: ...}.'],
                'confirm_hides_from_search' => ['type' => 'boolean', 'description' => 'true allows switching on a setting that takes content out of the search results (noindex of a content type, taxonomy or archive); only on the user\'s explicit request.'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['changes'],
            'seo',
            Tool::RISK_WRITE,
            'manage_options',
            [SeoSettings::class, 'set']
        ));

        $registry->register(new Tool(
            'restore_seo_settings',
            'Puts the SEO plugin settings back to a snapshot taken before an earlier set_seo_settings or restore (index 0 = newest; get_seo_settings lists them), through the same write path. The current state becomes a new snapshot first. A snapshot of another SEO plugin is refused.',
            [
                'index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['index'],
            'seo',
            Tool::RISK_WRITE,
            'manage_options',
            [SeoSettings::class, 'restore']
        ));
    }
}
