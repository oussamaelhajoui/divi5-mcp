<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Admin\FixedLimits;
use Divi5Mcp\Admin\HardeningRules;
use Divi5Mcp\Admin\PluginProtection;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\RingBuffer;

/** WordPress side of audit_hardening, apply_hardening and restore_hardening. */
final class HardeningService
{
    const SNAPSHOTS = 'divi5_mcp_hardening_snapshots';
    const BATCH = 500;
    const AUDIT_OPTIONS = [
        'default_comment_status', 'default_ping_status', 'default_pingback_flag', 'comment_registration', 'comment_moderation',
        'close_comments_for_old_posts', 'users_can_register', 'default_role', 'home', 'siteurl',
    ];

    private static function constant(string $name): bool
    {
        return defined($name) && (bool) constant($name);
    }

    private static function openPostsWhere(): string
    {
        return "post_type IN ('post','page') AND post_status NOT IN ('auto-draft','trash','inherit') AND (comment_status = 'open' OR ping_status = 'open')";
    }

    public static function openPostCount(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE " . self::openPostsWhere());
    }

    /** Where WP_DEBUG_LOG writes, when that is inside the web root: its URL; else null. */
    private static function debugLogUrl(): ?string
    {
        if (!defined('WP_DEBUG_LOG') || !WP_DEBUG_LOG) {
            return null;
        }
        $path = is_string(WP_DEBUG_LOG) && !in_array(strtolower(WP_DEBUG_LOG), ['1', 'true'], true) ? WP_DEBUG_LOG : WP_CONTENT_DIR . '/debug.log';
        $root = wp_normalize_path(untrailingslashit(ABSPATH));
        $path = wp_normalize_path($path);
        if (strpos($path, $root . '/') !== 0) {
            return null;
        }
        return site_url(substr($path, strlen($root) + 1));
    }

    /** @return array<string, mixed> */
    public static function facts(): array
    {
        global $wpdb;
        $options = [];
        foreach (self::AUDIT_OPTIONS as $name) {
            $options[$name] = get_option($name);
        }
        $switches = Hardening::switches();

        $admins = [];
        $appPasswords = [];
        foreach ((array) get_users(['role' => 'administrator', 'number' => 100, 'orderby' => 'login']) as $admin) {
            if (!$admin instanceof \WP_User) {
                continue;
            }
            $admins[] = (string) $admin->user_login;
            if (class_exists('WP_Application_Passwords')) {
                $appPasswords[(string) $admin->user_login] = count((array) \WP_Application_Passwords::get_user_application_passwords((int) $admin->ID));
            }
        }
        $named = get_user_by('login', 'admin');
        $adminRole = $named instanceof \WP_User ? (in_array('administrator', (array) $named->roles, true) ? 'administrator' : (string) (reset($named->roles) ?: 'none')) : '';

        $updates = ['core' => false, 'plugins' => 0, 'themes' => 0];
        $core = get_site_transient('update_core');
        if (is_object($core) && !empty($core->updates)) {
            foreach ((array) $core->updates as $offer) {
                if (is_object($offer) && ($offer->response ?? '') === 'upgrade') {
                    $updates['core'] = (string) ($offer->current ?? $offer->version ?? 'yes');
                    break;
                }
            }
        }
        foreach (['plugins' => 'update_plugins', 'themes' => 'update_themes'] as $key => $transient) {
            $value = get_site_transient($transient);
            $updates[$key] = is_object($value) && isset($value->response) ? count((array) $value->response) : 0;
        }
        $coreAuto = 'minor';
        if (self::constant('AUTOMATIC_UPDATER_DISABLED') || (defined('WP_AUTO_UPDATE_CORE') && WP_AUTO_UPDATE_CORE === false)) {
            $coreAuto = 'off';
        } elseif (defined('WP_AUTO_UPDATE_CORE') && WP_AUTO_UPDATE_CORE === true) {
            $coreAuto = 'all';
        }
        $active = (array) get_option('active_plugins', []);
        $auto = array_intersect($active, (array) get_site_option('auto_update_plugins', []));

        $security = [];
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all = (array) get_plugins();
        $extra = array_map('strval', (array) apply_filters('divi5_mcp_protected_plugins', []));
        foreach ($active as $file) {
            $slug = PluginProtection::slugOf((string) $file);
            if (in_array($slug, PluginProtection::SECURITY_SLUGS, true) || in_array($slug, $extra, true)) {
                $security[] = wp_strip_all_tags((string) ($all[$file]['Name'] ?? $slug));
            }
        }

        $logUrl = self::debugLogUrl();
        $loop = [];
        $sgEnforced = SiteGround\Security::enforcedHardening();
        $planSwitches = $switches + ['siteground_disable_xmlrpc' => !empty($sgEnforced['disable_xmlrpc']), 'siteground_hide_version' => !empty($sgEnforced['hide_version'])];
        foreach (HardeningRules::loopbackPlan($planSwitches, $logUrl !== null) as $check) {
            switch ($check) {
                case 'generator':
                    $page = Loopback::get(home_url('/'), 5);
                    $loop[$check] = self::slim($page) + (isset($page['status']) ? ['emitted' => preg_match('/<meta[^>]+name=["\']generator["\']/i', (string) ($page['body'] ?? '')) === 1] : []);
                    break;
                case 'xmlrpc':
                    $loop[$check] = self::slim(Loopback::get(site_url('xmlrpc.php'), 5));
                    break;
                case 'rest_users':
                    $loop[$check] = self::slim(Loopback::get(rest_url('wp/v2/users'), 5));
                    break;
                case 'debug_log':
                    $loop[$check] = self::slim(Loopback::get((string) $logUrl, 5));
                    break;
                case 'author':
                    $loop[$check] = self::slim(Loopback::get(add_query_arg('author', '1', home_url('/')), 5));
                    break;
                case 'readme':
                    $loop[$check] = self::slim(Loopback::get(site_url('readme.html'), 5));
                    break;
            }
        }

        return [
            'options' => $options,
            'switches' => $switches,
            'open_posts' => self::openPostCount(),
            'admins' => $admins,
            'admin_login_role' => $adminRole,
            'app_passwords' => $appPasswords,
            'xmlrpc_enabled' => (bool) apply_filters('xmlrpc_enabled', true),
            'constants' => [
                'DISALLOW_FILE_EDIT' => self::constant('DISALLOW_FILE_EDIT'),
                'DISALLOW_FILE_MODS' => self::constant('DISALLOW_FILE_MODS'),
                'WP_DEBUG' => self::constant('WP_DEBUG'),
                'WP_DEBUG_DISPLAY' => defined('WP_DEBUG_DISPLAY') ? (bool) WP_DEBUG_DISPLAY : true,
                'WP_DEBUG_LOG' => self::constant('WP_DEBUG_LOG'),
                'FORCE_SSL_ADMIN' => self::constant('FORCE_SSL_ADMIN'),
            ],
            'loopback' => $loop,
            'updates' => $updates,
            'auto_updates' => ['core' => $coreAuto, 'plugins_with_auto_update' => count($auto), 'active_plugins' => count($active)],
            // What the page really emits: another plugin may blank the tag with the "the_generator" filter instead of removing the action.
            'generator' => has_action('wp_head', 'wp_generator') !== false && (!function_exists('get_the_generator') || trim((string) get_the_generator('html')) !== ''),
            'user_sitemap' => self::userSitemap(),
            'security_plugins' => $security,
            'table_prefix' => (string) $wpdb->base_prefix,
            'siteground_security' => $sgEnforced,
        ];
    }

    /** Whether WordPress generates the users sitemap (wp-sitemap-users-*.xml) right now. */
    private static function userSitemap(): bool
    {
        try {
            if (!function_exists('wp_sitemaps_get_server')) {
                return false;
            }
            $server = wp_sitemaps_get_server();
            return $server->sitemaps_enabled() && $server->registry->get_provider('users') !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Status and Location only; the body is not kept. */
    private static function slim(array $result): array
    {
        unset($result['body']);
        return $result;
    }

    public static function audit(): array
    {
        $items = HardeningRules::evaluate(self::facts());
        return [
            'summary' => HardeningRules::counts($items),
            'items' => $items,
            'next_step' => 'Explain the warn/fail items to the user. Items with can_fix: true can be fixed with apply_hardening {"items": [...], "dry_run": true} first; the others need the steps in "how".',
            'note' => 'At most 3 anonymous loopback requests were made; "unknown" means it could not be checked from inside the site.',
        ];
    }

    /** @return array{items: string[], plan: array, dry_run: bool} */
    private static function plan(array $args): array
    {
        foreach (array_keys($args) as $key) {
            if (!in_array($key, ['items', 'dry_run', 'confirm_irreversible'], true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Allowed: items, dry_run, confirm_irreversible.', (string) $key));
            }
        }
        $items = HardeningRules::validateItems($args['items'] ?? null);
        $options = [];
        foreach (HardeningRules::OPTION_FIXES as $fix) {
            foreach (array_keys($fix) as $option) {
                $options[$option] = get_option($option);
            }
        }
        $open = in_array(HardeningRules::POSTS_FIX, $items, true) ? self::openPostCount() : 0;
        return ['items' => $items, 'plan' => HardeningRules::plan($items, $options, Hardening::switches(), $open), 'dry_run' => !empty($args['dry_run'])];
    }

    public static function apply(array $args): array
    {
        $p = self::plan($args);
        $plan = $p['plan'];
        $report = [
            'dry_run' => $p['dry_run'],
            'will_change' => $plan['changed_items'],
            'already_done' => $plan['unchanged'],
            'options' => $plan['options'] === [] ? new \stdClass() : $plan['options'],
            'switches_on' => array_keys($plan['switches']),
            'posts_to_close' => $plan['close_posts'],
            'warnings' => $plan['warnings'],
        ];
        if ($p['dry_run']) {
            return $report + ['next_step' => 'Nothing was changed. Show the warnings to the user; call again without dry_run to apply.'];
        }
        if ($plan['changed_items'] === []) {
            return $report + ['note' => 'Nothing to do: every requested item is already in place.'];
        }
        if ($plan['irreversible'] && empty($args['confirm_irreversible'])) {
            throw new ToolException(end($plan['warnings']));
        }

        $switches = Hardening::switches();
        $snapshot = ['options' => [], 'switches' => $switches, 'posts' => null];
        foreach (array_keys($plan['options']) as $option) {
            $snapshot['options'][$option] = get_option($option);
        }
        $closed = 0;
        if ($plan['close_posts'] > 0) {
            global $wpdb;
            $rows = (array) $wpdb->get_results("SELECT ID AS id, comment_status, ping_status FROM {$wpdb->posts} WHERE " . self::openPostsWhere() . ' ORDER BY ID', ARRAY_A);
            $snapshot['posts'] = HardeningRules::postState($rows);
        }
        self::pushSnapshot($snapshot, 'apply_hardening: ' . implode(', ', $plan['changed_items']));

        foreach ($plan['options'] as $option => $change) {
            update_option($option, $change['new']);
        }
        if ($plan['switches'] !== []) {
            update_option(Hardening::OPTION, array_merge($switches, $plan['switches']), true);
        }
        if (isset($rows)) {
            $closed = self::setPostStatuses(array_map('intval', array_column($rows, 'id')), [], []);
        }
        return array_merge($report, [
            'applied' => $plan['changed_items'],
            'posts_closed' => $closed,
            'snapshot_index' => 0,
            'undo' => 'restore_hardening {"index": 0} puts everything back' . ($plan['irreversible'] ? ' except the comment status of posts beyond the first ' . HardeningRules::MAX_STORED_IDS : '') . '.',
        ]);
    }

    /**
     * Sets comment and ping status of the given posts in batches: open for IDs in the open lists, closed otherwise.
     * Core has no bulk API for this; prepared statements plus clean_post_cache().
     *
     * @param int[] $ids
     * @param int[] $commentOpen
     * @param int[] $pingOpen
     */
    private static function setPostStatuses(array $ids, array $commentOpen, array $pingOpen): int
    {
        global $wpdb;
        $done = 0;
        foreach (array_chunk($ids, self::BATCH) as $chunk) {
            foreach (['comment_status' => $commentOpen, 'ping_status' => $pingOpen] as $column => $open) {
                $openHere = array_values(array_intersect($chunk, $open));
                $closedHere = array_values(array_diff($chunk, $open));
                foreach (['open' => $openHere, 'closed' => $closedHere] as $status => $list) {
                    if ($list === []) {
                        continue;
                    }
                    $placeholders = implode(',', array_fill(0, count($list), '%d'));
                    $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET {$column} = %s WHERE ID IN ($placeholders)", array_merge([$status], $list)));
                }
            }
            foreach ($chunk as $id) {
                clean_post_cache((int) $id);
            }
            $done += count($chunk);
        }
        return $done;
    }

    /** @return array<int, array> newest first */
    private static function history(): array
    {
        $stored = get_option(self::SNAPSHOTS, []);
        return is_array($stored) ? array_values($stored) : [];
    }

    private static function pushSnapshot(array $snapshot, string $source): void
    {
        $user = wp_get_current_user();
        $snapshot += ['time' => time(), 'user_login' => (string) $user->user_login, 'source' => $source];
        update_option(self::SNAPSHOTS, RingBuffer::push(self::history(), $snapshot), false);
    }

    public static function snapshotList(): array
    {
        $out = [];
        foreach (self::history() as $i => $entry) {
            $out[] = [
                'index' => $i,
                'time' => gmdate('Y-m-d H:i', (int) ($entry['time'] ?? 0)) . ' UTC',
                'user_login' => (string) ($entry['user_login'] ?? ''),
                'source' => (string) ($entry['source'] ?? ''),
                'options' => array_keys((array) ($entry['options'] ?? [])),
                'posts' => is_array($entry['posts'] ?? null) ? count((array) $entry['posts']['ids']) : 0,
            ];
        }
        return $out;
    }

    public static function restore(array $args): array
    {
        foreach (array_keys($args) as $key) {
            if (!in_array($key, ['index', 'allow_registration_on'], true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Allowed: index, allow_registration_on.', (string) $key));
            }
        }
        $allowOn = $args['allow_registration_on'] ?? false;
        if (!is_bool($allowOn)) {
            throw new ToolException('"allow_registration_on" must be true or false.');
        }
        $index = $args['index'] ?? null;
        if (!is_int($index) || $index < 0) {
            throw new ToolException('"index" must be a snapshot number (0 = newest); audit_hardening lists them under "snapshots".');
        }
        $entry = RingBuffer::get(self::history(), $index);
        if ($entry === null) {
            throw new ToolException(sprintf('No hardening snapshot %d; there are %d (0 = newest).', $index, count(self::history())));
        }
        $options = (array) ($entry['options'] ?? []);
        $privileged = static function (string $role): bool {
            $object = get_role($role);
            return $object ? FixedLimits::privilegedRole((array) $object->capabilities) : false;
        };
        $currentRole = (string) get_option('default_role', 'subscriber');
        $problem = HardeningRules::restoreProblem($options, $allowOn, $currentRole, $privileged($currentRole), array_key_exists('default_role', $options) ? $privileged((string) $options['default_role']) : null);
        if ($problem !== null) {
            throw new ToolException($problem);
        }
        // The current state of everything this snapshot touches becomes a new snapshot first.
        $current = ['options' => [], 'switches' => Hardening::switches(), 'posts' => null];
        foreach (array_keys((array) ($entry['options'] ?? [])) as $option) {
            $current['options'][$option] = get_option($option);
        }
        $posts = is_array($entry['posts'] ?? null) ? $entry['posts'] : null;
        if ($posts !== null && $posts['ids'] !== []) {
            global $wpdb;
            $ids = array_map('intval', $posts['ids']);
            $state = [];
            foreach (array_chunk($ids, self::BATCH) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
                $state = array_merge($state, (array) $wpdb->get_results($wpdb->prepare("SELECT ID AS id, comment_status, ping_status FROM {$wpdb->posts} WHERE ID IN ($placeholders)", $chunk), ARRAY_A));
            }
            $current['posts'] = HardeningRules::postState($state);
        }
        self::pushSnapshot($current, 'restore_hardening ' . $index);

        foreach ((array) ($entry['options'] ?? []) as $option => $value) {
            if ($value === false) {
                delete_option($option);
            } else {
                update_option($option, $value);
            }
        }
        update_option(Hardening::OPTION, HardeningRules::normaliseSwitches($entry['switches'] ?? []), true);
        $reopened = 0;
        if ($posts !== null && $posts['ids'] !== []) {
            $existing = $current['posts'] !== null ? $current['posts']['ids'] : [];
            $reopened = self::setPostStatuses($existing, array_map('intval', $posts['comment_open']), array_map('intval', $posts['ping_open']));
        }
        return [
            'restored_index' => $index,
            'options' => array_keys((array) ($entry['options'] ?? [])),
            'switches' => HardeningRules::normaliseSwitches($entry['switches'] ?? []),
            'posts_restored' => $reopened,
            'complete' => $posts === null || !empty($posts['complete']),
            'undo' => 'The state before this restore is snapshot 0 now.',
        ];
    }
}
