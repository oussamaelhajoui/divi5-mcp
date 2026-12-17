<?php
namespace Divi5Mcp\Wp\Elho;

use Divi5Mcp\Elho\AuditRules;
use Divi5Mcp\Elho\PageRules;
use Divi5Mcp\Elho\QuoteRules;
use Divi5Mcp\Elho\SeoOwnership;
use Divi5Mcp\Elho\SiteRules;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Wp\SiteCode;
use Divi5Mcp\Wp\Tracking\TrackingAudit;

/** audit_elho: reads the plugin's settings, the pages that carry its settings, its quote forms and its request table. */
final class ElhoAudit
{
    const MAX_PAGES = 300;
    const MAX_FORM_POSTS = 100;
    const STATUSES = "'publish','draft','pending','private','future'";

    /**
     * The pages that hold any page setting of the plugin.
     *
     * @return array<int, array{id: int, title: string, status: string, state: array<string, mixed>}>
     */
    private static function pages(): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- STATUSES is a constant list
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT p.ID, p.post_title, p.post_status FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
             WHERE p.post_type = 'page' AND p.post_status IN (" . self::STATUSES . ") AND m.meta_key LIKE %s
             ORDER BY (p.post_status = 'publish') DESC, p.ID DESC LIMIT %d",
            $wpdb->esc_like('_elho_page_') . '%',
            self::MAX_PAGES
        ), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $state = Plugin::pageState((int) $row['ID']);
            if (!PageRules::isEmpty($state)) {
                $out[] = ['id' => (int) $row['ID'], 'title' => (string) $row['post_title'], 'status' => (string) $row['post_status'], 'state' => $state];
            }
        }
        return $out;
    }

    /**
     * Every quote form in the content of pages, posts and Divi layouts.
     *
     * @return array<int, array{id: int, title: string, type: string, status: string, published: bool, path: string, recipient: string, confirmation: bool, fields: int}>
     */
    public static function forms(): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- STATUSES is a constant list
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_title, post_type, post_status, post_content FROM {$wpdb->posts}
             WHERE post_status IN (" . self::STATUSES . ") AND post_type NOT IN ('revision','attachment','nav_menu_item') AND post_content LIKE %s
             ORDER BY (post_status = 'publish') DESC, ID DESC LIMIT %d",
            '%' . $wpdb->esc_like('wp:' . QuoteRules::MODULE . ' ') . '%',
            self::MAX_FORM_POSTS
        ), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            try {
                $forms = QuoteRules::forms(Layout::fromContent((string) $row['post_content'])->roots());
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($forms as $form) {
                $out[] = [
                    'id' => (int) $row['ID'],
                    'title' => (string) $row['post_title'],
                    'type' => (string) $row['post_type'],
                    'status' => (string) $row['post_status'],
                    'published' => (string) $row['post_status'] === 'publish',
                ] + $form;
            }
        }
        return $out;
    }

    public static function audit(array $args): array
    {
        $version = Plugin::version();
        if ($version === null) {
            return Plugin::inactive();
        }
        global $wpdb;
        $site = Plugin::siteState();
        $provider = Plugin::provider();
        $pages = [];
        foreach (self::pages() as $page) {
            $ownership = ElhoPages::ownership($page['id'], $page['state'], $site);
            $canonical = $ownership['tags']['canonical'];
            $pages[] = $page + [
                'elho_prints' => $ownership['elho_prints_seo_tags'],
                'canonical_twice' => $canonical['printed_by'] === SeoOwnership::ELHO_AND_WORDPRESS && (string) $canonical['elho_value'] !== ''
                    && rtrim((string) $canonical['elho_value'], '/') !== rtrim((string) get_permalink($page['id']), '/'),
                'missing_attachments' => ElhoPages::missingAttachments($page['state']),
                'site_code' => count(ElhoPages::siteCodeFor($page['id'])),
            ];
        }
        $forms = self::forms();
        $published = array_values(array_filter($forms, static function (array $form): bool {
            return $form['published'];
        }));
        $table = Plugin::tableExists();
        $total = 0;
        $old = 0;
        if ($table) {
            $name = Plugin::table();
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix plus a constant
            $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$name}");
            $old = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$name} WHERE created_at < %s", wp_date('Y-m-d H:i:s', time() - QuoteRules::OLD_DAYS * DAY_IN_SECONDS)));
            // phpcs:enable
        }
        // The front page is only read when a quote form is live: only then the event matters.
        $front = null;
        $frontError = null;
        if ($published !== []) {
            try {
                $tracking = TrackingAudit::audit([]);
                $tags = $tracking['front_page']['tags'] ?? null;
                if (is_array($tags)) {
                    $front = ['gtm' => (array) ($tags['gtm_containers'] ?? []), 'gtag' => (array) ($tags['gtag'] ?? [])];
                } else {
                    $frontError = (string) ($tracking['front_page']['error'] ?? 'the front page could not be read.');
                }
            } catch (\Throwable $e) {
                $frontError = 'the tracking audit raised ' . get_class($e) . '.';
            }
        }
        $siteWide = 0;
        foreach (SiteCode::stored() as $snippet) {
            $siteWide += !empty($snippet['enabled']) && ($snippet['scope'] ?? 'site') === 'site' ? 1 : 0;
        }
        $image = (int) $site['og_image'];
        $findings = AuditRules::findings([
            'site' => $site,
            'provider' => $provider,
            'pages' => $pages,
            'default_og_image_valid' => $image > 0 && !empty(ElhoPages::attachments([$image])[$image]['image']),
            'site_code_site_wide' => $siteWide,
            'forms' => $forms,
            'admin_email_valid' => (bool) is_email((string) get_option('admin_email', '')),
            'quote_hooks' => Plugin::quoteHooks(),
            'table' => $table,
            'requests' => ['total' => $total, 'older_than_a_year' => $old],
            'front_page' => $front,
            'front_page_error' => $frontError,
            'network_delete' => Plugin::networkDelete(),
            'version' => ['code' => $version, 'stored' => (string) get_option(SiteRules::OPTION_VERSION, '')],
        ]);
        $counts = AuditRules::counts($findings);
        $listed = [];
        foreach ($forms as $form) {
            $listed[] = [
                'post_id' => $form['id'],
                'title' => $form['title'],
                'type' => $form['type'],
                'status' => $form['status'],
                'path' => $form['path'],
                'recipient' => $form['recipient'] !== '' ? $form['recipient'] : '(empty: the WordPress admin address)',
                'confirmation_to_visitor' => $form['confirmation'],
                'field_and_step_children' => $form['fields'],
            ];
        }
        return [
            'active' => true,
            'version' => $version,
            'findings' => $findings,
            'counts' => $counts,
            'verdict' => $findings === [] ? 'Nothing needs attention.' : sprintf('%d problem(s), %d warning(s), %d note(s).', $counts['problem'], $counts['warning'], $counts['info']),
            'quote_forms' => $listed,
            'checked' => [
                'pages_with_elho_settings' => count($pages),
                'seo_plugin_found' => $provider['name'],
                'provider_mode' => $site['provider_mode'],
                'quote_forms' => count($forms),
                'quote_forms_published' => count($published),
                'request_table' => $table,
                'requests_stored' => $total,
                'front_page_read' => $published === [] ? 'not needed: no quote form is published' : $front !== null,
                'divi_5_loaded' => Plugin::diviRuntime(),
            ],
            'limits' => 'Settings, page settings (at most ' . self::MAX_PAGES . ' pages), quote forms in the content of pages, posts and Divi layouts, and the tags of the front page as a logged-out visitor. Not checked: whether mail really arrives (get_mail_settings), whether a Tag Manager container has a trigger for the event, and what the scripts in the code fields do.',
        ];
    }
}
