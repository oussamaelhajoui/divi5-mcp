<?php
namespace Divi5Mcp\Wp\Offerte;

use Divi5Mcp\Offerte\AuditRules;
use Divi5Mcp\Offerte\Placement;
use Divi5Mcp\Offerte\SettingsRules;
use Divi5Mcp\Wp\Tracking\TrackingAudit;

/** find_offerte_wizard (where the wizard is placed) and audit_offerte (what needs attention). Both only read. */
final class OfferteAudit
{
    const MAX_PLACES = 100;
    /** Post types that are never a place for the wizard. */
    const SKIPPED_TYPES = ['revision', 'attachment', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles', 'wp_font_family', 'wp_font_face'];

    /**
     * Every post, page and layout whose content holds the wizard, published ones first.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function places(array $settings): array
    {
        global $wpdb;
        $skip = array_merge(self::SKIPPED_TYPES, [Wizard::requestPostType()]);
        $marks = implode(',', array_fill(0, count($skip), '%s'));
        $params = array_merge($skip, ['%' . $wpdb->esc_like('[' . Placement::SHORTCODE) . '%', '%' . $wpdb->esc_like(Placement::ELEMENT_MARKER) . '%', self::MAX_PLACES]);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $marks holds only %s placeholders
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_title, post_type, post_status, post_content FROM {$wpdb->posts}
             WHERE post_status IN ('publish','draft','pending','private','future') AND post_type NOT IN ({$marks})
             AND (post_content LIKE %s OR post_content LIKE %s)
             ORDER BY (post_status = 'publish') DESC, ID DESC LIMIT %d",
            $params
        ), ARRAY_A);
        $modes = SettingsRules::choices('mode', Wizard::live());
        $everywhere = !empty($settings['load_everywhere']);
        $front = get_option('show_on_front') === 'page' ? (int) get_option('page_on_front') : 0;
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $found = Placement::find((string) $row['post_content'], $modes);
            if ($found === []) {
                continue;
            }
            $id = (int) $row['ID'];
            $type = (string) $row['post_type'];
            $viewable = is_post_type_viewable($type);
            $published = (string) $row['post_status'] === 'publish';
            foreach ($found as $i => $placement) {
                // Shortcode::render() loads the script itself; the bare element relies on Shortcode::maybeEnqueue().
                $found[$i]['script_loads'] = $placement['kind'] === 'shortcode' || $everywhere || $viewable;
            }
            $out[] = [
                'id' => $id,
                'title' => (string) $row['post_title'],
                'type' => $type,
                'status' => (string) $row['post_status'],
                'url' => $viewable && $published ? (string) get_permalink($id) : null,
                'is_front_page' => $front !== 0 && $front === $id,
                'placements' => $found,
            ];
        }
        return $out;
    }

    public static function find(array $args): array
    {
        $version = Wizard::version();
        if ($version === null) {
            return ['active' => false, 'note' => Wizard::missingNote()];
        }
        $settings = Wizard::settings();
        $places = self::places($settings);
        $published = count(array_filter($places, function (array $place): bool {
            return $place['status'] === 'publish';
        }));
        $attributes = [];
        foreach (Placement::ATTRIBUTES as $name => $def) {
            $attributes[$name] = ['default' => $def[0], 'what' => $def[1]];
        }
        return [
            'active' => true,
            'version' => $version,
            'shortcode' => Placement::SHORTCODE,
            'attributes' => $attributes,
            'snippets' => Placement::snippets(),
            'site_default_mode' => (string) ($settings['mode'] ?? ''),
            'load_everywhere' => !empty($settings['load_everywhere']),
            'published_places' => $published,
            'other_places' => count($places) - $published,
            'places' => $places,
            'notes' => array_values(array_filter([
                $places === [] ? 'The wizard is on no page yet. get_authoring_guide {topic: "offerte"} explains how to place it on a Divi page.' : null,
                count($places) >= self::MAX_PLACES ? 'Only the first ' . self::MAX_PLACES . ' places are listed.' : null,
                'Searched: the content of pages, posts, other post types and Divi layouts (published, draft, pending, private, scheduled). A wizard printed by a PHP theme template is not found.',
                'script_loads false: a bare <offerte-wizard> element outside a single page or post gets no script unless load_everywhere is on; use the shortcode there.',
            ])),
        ];
    }

    /** @return array{0: int, 1: int} total requests and those older than the limit */
    private static function requestCounts(): array
    {
        $type = Wizard::requestPostType();
        $counts = wp_count_posts($type);
        $total = isset($counts->private) ? (int) $counts->private : 0;
        $old = new \WP_Query([
            'post_type' => $type,
            'post_status' => 'private',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'date_query' => [['before' => gmdate('Y-m-d H:i:s', time() - AuditRules::OLD_REQUEST_DAYS * DAY_IN_SECONDS), 'column' => 'post_date_gmt']],
        ]);
        return [$total, (int) $old->found_posts];
    }

    public static function audit(array $args): array
    {
        $version = Wizard::version();
        if ($version === null) {
            return ['active' => false, 'note' => Wizard::missingNote()];
        }
        $settings = Wizard::settings();
        $state = SettingsRules::state($settings);
        $defaults = SettingsRules::state(Wizard::defaults());
        $places = self::places($settings);
        $placements = ['published' => 0, 'other' => 0, 'unloaded' => [], 'ai_without_key' => []];
        foreach ($places as $place) {
            if ($place['status'] !== 'publish') {
                $placements['other']++;
                continue;
            }
            $placements['published']++;
            $title = $place['title'] !== '' ? $place['title'] : $place['type'] . ' ' . $place['id'];
            foreach ($place['placements'] as $placement) {
                if (!$placement['script_loads']) {
                    $placements['unloaded'][] = $title;
                }
                if ($placement['mode'] === 'ai' && empty($state['ai_key_configured'])) {
                    $placements['ai_without_key'][] = $title;
                }
            }
        }
        $placements['unloaded'] = array_values(array_unique($placements['unloaded']));
        $placements['ai_without_key'] = array_values(array_unique($placements['ai_without_key']));

        // The front page and the tagging plugins are only looked at when the wizard sends an event.
        $page = null;
        $pageError = null;
        $siteKit = null;
        $gtm = null;
        $consent = [];
        $on = (string) ($state['tracking'] ?? 'uit') !== 'uit';
        if ($on) {
            try {
                $tracking = TrackingAudit::audit([]);
                $tags = $tracking['front_page']['tags'] ?? null;
                if (is_array($tags)) {
                    $page = ['gtm' => (array) ($tags['gtm_containers'] ?? []), 'gtag' => (array) ($tags['gtag'] ?? []), 'consent_default' => !empty($tags['consent_default_set'])];
                } else {
                    $pageError = (string) ($tracking['front_page']['error'] ?? 'the front page could not be read.');
                }
                $siteKit = !empty($tracking['settings']['site_kit']['active']) ? $tracking['settings']['site_kit'] : null;
                $gtm = !empty($tracking['settings']['gtm4wp']['active']) ? $tracking['settings']['gtm4wp'] : null;
                $consent = (array) ($tracking['consent_plugins'] ?? []);
            } catch (\Throwable $e) {
                $pageError = 'the tracking audit raised ' . get_class($e) . '.';
            }
        }
        [$total, $old] = self::requestCounts();
        $personal = OfferteSettings::personalParameters($settings);
        $findings = AuditRules::findings([
            'state' => $state,
            'defaults' => $defaults,
            'default_update_url' => Wizard::defaultUpdateUrl(),
            'admin_email_valid' => (bool) is_email((string) get_option('admin_email', '')),
            'personal_parameters' => $personal,
            'placements' => $placements,
            'page' => $page,
            'page_error' => $pageError,
            'site_kit' => $siteKit,
            'gtm4wp' => $gtm,
            'consent_plugins' => $consent,
            'cleanup_scheduled' => wp_next_scheduled('ow_cleanup') !== false,
            'requests' => ['total' => $total, 'older_than_limit' => $old],
        ]);
        $counts = AuditRules::counts($findings);
        return [
            'active' => true,
            'version' => $version,
            'findings' => $findings,
            'counts' => $counts,
            'verdict' => $findings === [] ? 'Nothing needs attention.' : sprintf('%d problem(s), %d warning(s), %d note(s).', $counts['problem'], $counts['warning'], $counts['info']),
            'checked' => [
                'published_places' => $placements['published'],
                'tracking' => (string) ($state['tracking'] ?? 'uit'),
                'personal_parameters' => $personal,
                'front_page_read' => $on ? $page !== null : 'not needed: tracking is off',
                'consent_plugins' => $consent,
                'requests_stored' => $total,
            ],
            'limits' => 'Settings, placement and (with tracking on) the tags of the front page as a logged-out visitor. Not checked: whether mail really arrives (get_mail_settings), whether a Tag Manager container has a tag that uses the event, and the wizard\'s texts and steps, which are fixed in the plugin.',
        ];
    }
}
