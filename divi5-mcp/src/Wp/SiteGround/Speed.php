<?php
namespace Divi5Mcp\Wp\SiteGround;

use Divi5Mcp\Wp\CacheService;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\SiteGround\SpeedRules;

/**
 * get_speed_settings, set_speed_settings, apply_speed_profile and restore_speed_settings for SiteGround Speed Optimizer.
 * Writes go through the plugin's own code where a raw option write is not enough (file cache, dynamic cache,
 * Memcached, the .htaccess rules for GZIP and browser caching); plain toggles use its Options::enable_option /
 * disable_option, which also purge its cache.
 */
final class Speed
{
    const SNAPSHOTS = 'divi5_mcp_sg_speed_snapshots';
    const OPTIONS_CLASS = 'SiteGround_Optimizer\\Options\\Options';
    const HTACCESS_RULES = ['enable_gzip_compression' => 'gzip', 'enable_browser_caching' => 'browser-caching'];

    private static function requireActive(): void
    {
        if (SiteGround::speedVersion() === null) {
            throw SiteGround::missing('SiteGround Speed Optimizer (sg-cachepress)', 'sg-cachepress');
        }
    }

    private static function onHosting(): bool
    {
        return SiteGround::onHosting() === true;
    }

    /** @return array{settings: string[], lists: string[]} what exists in the installed plugin version */
    public static function present(): array
    {
        $all = ['settings' => array_keys(SpeedRules::SETTINGS), 'lists' => array_keys(SpeedRules::LISTS)];
        try {
            if (!class_exists('SiteGround_Optimizer\\Config\\Config') || !class_exists('SiteGround_Optimizer\\Rest\\Rest')) {
                return $all;
            }
            $config = new \SiteGround_Optimizer\Config\Config();
            $known = array_merge(
                array_keys((array) $config->config_options),
                (array) \SiteGround_Optimizer\Rest\Rest::$toggle_options,
                ['database_optimization']
            );
            if (class_exists('SiteGround_Optimizer\\Heartbeat_Control\\Heartbeat_Control')) {
                $known = array_merge($known, ['heartbeat_post_interval', 'heartbeat_dashboard_interval', 'heartbeat_frontend_interval']);
            }
            if (class_exists('SiteGround_Optimizer\\Images_Optimizer\\Images_Optimizer')) {
                $known = array_merge($known, ['compression_level', 'resize_images']);
            }
            return [
                'settings' => array_values(array_intersect(array_keys(SpeedRules::SETTINGS), $known)),
                'lists' => array_values(array_intersect(array_keys(SpeedRules::LISTS), (array) \SiteGround_Optimizer\Rest\Rest::$exclude_options)),
            ];
        } catch (\Throwable $e) {
            return $all;
        }
    }

    /** @return array{values: array<string, mixed>, lists: array<string, string[]>} */
    public static function state(): array
    {
        $present = self::present();
        $values = [];
        foreach ($present['settings'] as $key) {
            $values[$key] = SpeedRules::readValue($key, get_option(SpeedRules::PREFIX . $key, false));
        }
        $lists = [];
        foreach ($present['lists'] as $list) {
            $raw = get_option(SpeedRules::PREFIX . $list, []);
            $lists[$list] = is_array($raw) ? array_values(array_map('strval', $raw)) : [];
        }
        return ['values' => $values, 'lists' => $lists];
    }

    public static function hash(?array $state = null): string
    {
        $state = $state ?? self::state();
        return SpeedRules::hash($state['values'], $state['lists']);
    }

    public static function read(array $args): array
    {
        $version = SiteGround::speedVersion();
        if ($version === null) {
            return [
                'active' => false,
                'on_siteground_hosting' => SiteGround::onHosting(),
                'note' => SiteGround::missing('SiteGround Speed Optimizer (sg-cachepress)', 'sg-cachepress')->getMessage(),
            ];
        }
        $state = self::state();
        $lists = [];
        foreach ($state['lists'] as $list => $items) {
            $lists[$list] = ['items' => $items, 'what' => SpeedRules::LISTS[$list][1]];
        }
        $onHosting = self::onHosting();
        return [
            'active' => true,
            'version' => $version,
            'on_siteground_hosting' => $onHosting,
            'hosting_note' => $onHosting ? 'SiteGround hosting detected: dynamic cache, Memcached and WebP are available.' : 'SiteGround hosting NOT detected (SiteGround\'s own test; it also says no when open_basedir is set): dynamic cache, Memcached and WebP are refused here; the file cache does the page caching.',
            'settings' => SpeedRules::describe($state['values'], $onHosting),
            'excludes' => $lists === [] ? new \stdClass() : $lists,
            'profiles' => [
                'safe' => 'caching (file cache' . ($onHosting ? ' + dynamic cache' : '') . ', automatic purge), GZIP, browser caching, HTML minify, emoji script off, lazy-load images' . ($onHosting ? ', WebP' : '') . '. No CSS/JS combining.',
                'balanced' => 'safe + CSS minify, JS minify and deferred JS with jQuery excluded (each test_after).',
            ],
            'state_hash' => SpeedRules::hash($state['values'], $state['lists']),
            'snapshots' => SiteGround::snapshotList(self::SNAPSHOTS),
            'next_step' => 'Measure first (measure_performance), then apply_speed_profile {"profile": "safe", "dry_run": true}; see get_authoring_guide {"topic": "cache"}.',
        ];
    }

    // ------------------------------------------------------------------------------------------------- writing

    /** Switches one setting with the plugin's own code. Returns null on success, else the reason. */
    private static function apply(string $key, ?int $value): ?string
    {
        $options = self::OPTIONS_CLASS;
        $p = SpeedRules::PREFIX;
        if ($value === null) {
            delete_option($p . $key); // a Heartbeat interval back to "not set" (WordPress default)
            return null;
        }
        if ($key !== 'file_caching' && !class_exists($options)) {
            return 'the plugin\'s Options class is missing';
        }
        switch ($key) {
            case 'file_caching':
                if (!class_exists('SiteGround_Optimizer\\File_Cacher\\File_Cacher') || !method_exists('SiteGround_Optimizer\\File_Cacher\\File_Cacher', 'toggle_file_cache')) {
                    return 'the plugin\'s File_Cacher::toggle_file_cache() is missing';
                }
                \SiteGround_Optimizer\File_Cacher\File_Cacher::toggle_file_cache($value);
                return null;
            case 'enable_cache':
                // Same steps as the plugin's REST handler (Rest_Helper_Cache::manage_dynamic_cache).
                if ($value === 1) {
                    $options::enable_option($p . 'enable_cache');
                    $options::enable_option($p . 'autoflush_cache');
                    return null;
                }
                foreach (['enable_cache', 'autoflush_cache', 'user_agent_header', 'purge_rest_cache', 'file_caching'] as $option) {
                    $options::disable_option($p . $option);
                }
                if (method_exists('SiteGround_Optimizer\\File_Cacher\\File_Cacher', 'cleanup')) {
                    \SiteGround_Optimizer\File_Cacher\File_Cacher::cleanup();
                }
                return null;
            case 'enable_memcached':
                if (!class_exists('SiteGround_Optimizer\\Memcache\\Memcache')) {
                    return 'the plugin\'s Memcache class is missing';
                }
                $memcache = new \SiteGround_Optimizer\Memcache\Memcache();
                if ($value === 1) {
                    if (!$memcache->is_connection_working()) {
                        return 'the Memcached server is not reachable: switch Memcached on in SiteGround Site Tools > Speed > Caching first';
                    }
                    return $memcache->enable_memcache() ? null : 'the object-cache.php drop-in could not be created';
                }
                return $memcache->disable_memcache() ? null : 'the object-cache.php drop-in could not be removed';
            case 'enable_gzip_compression':
            case 'enable_browser_caching':
                if (!class_exists('SiteGround_Optimizer\\Htaccess\\Htaccess')) {
                    return 'the plugin\'s Htaccess class is missing';
                }
                $htaccess = new \SiteGround_Optimizer\Htaccess\Htaccess();
                $rule = self::HTACCESS_RULES[$key];
                $ok = $value === 1 ? $htaccess->enable($rule) : $htaccess->disable($rule);
                if ($ok === false) {
                    return '.htaccess in the WordPress folder is missing or not writable, so the rule was not changed (the setting stays as it was)';
                }
                $value === 1 ? $options::enable_option($p . $key) : $options::disable_option($p . $key);
                return null;
            case 'combine_css':
                if ($value === 1) {
                    $options::enable_option($p . 'combine_css');
                } else {
                    $options::disable_option($p . 'combine_css');
                    $options::disable_option($p . 'preload_combined_css');
                }
                return null;
            case 'heartbeat_post_interval':
            case 'heartbeat_dashboard_interval':
            case 'heartbeat_frontend_interval':
                update_option($p . $key, $value);
                return null;
            default:
                $value === 1 ? $options::enable_option($p . $key) : $options::disable_option($p . $key);
                return null;
        }
    }

    /**
     * Whether a setting really is in the wanted state (options and, for .htaccess settings, the rule itself), and for
     * settings whose effect needs files (file cache, Memcached) whether those exist.
     *
     * @return array{ok: bool, unverified: ?string} ok = option (and rule) as wanted; unverified = reason the effect is not proven
     */
    private static function verify(string $key, ?int $value, array $after): array
    {
        if (($after['values'][$key] ?? null) !== $value) {
            return ['ok' => false, 'unverified' => null];
        }
        if (isset(self::HTACCESS_RULES[$key])) {
            try {
                $htaccess = new \SiteGround_Optimizer\Htaccess\Htaccess();
                return ['ok' => (bool) $htaccess->is_enabled(self::HTACCESS_RULES[$key]) === ($value === 1), 'unverified' => null];
            } catch (\Throwable $e) {
                return ['ok' => false, 'unverified' => null];
            }
        }
        $reasons = [];
        if ($value === 1 && isset(SpeedRules::EFFECT_NEEDS[$key])) {
            clearstatcache();
            foreach (SpeedRules::EFFECT_NEEDS[$key] as $need) {
                if ($need === 'WP_CACHE') {
                    $config = ABSPATH . 'wp-config.php';
                    if (!is_file($config)) {
                        $config = dirname(rtrim(ABSPATH, '/\\')) . '/wp-config.php';
                    }
                    $text = is_file($config) && is_readable($config) ? (string) file_get_contents($config) : '';
                    if (!(defined('WP_CACHE') && WP_CACHE) && !SpeedRules::wpCacheEnabledInConfig($text)) {
                        $reasons[] = 'WP_CACHE is not true in wp-config.php (the plugin could not write it)';
                    }
                } elseif (!is_file(trailingslashit(WP_CONTENT_DIR) . $need)) {
                    $reasons[] = 'wp-content/' . $need . ' does not exist';
                }
            }
        }
        return ['ok' => true, 'unverified' => $reasons === [] ? null : implode('; ', $reasons)];
    }

    /**
     * The common write path.
     *
     * @param array<string, int|null> $changes validated (null: a Heartbeat interval back to "not set")
     * @param array<string, string[]> $lists exclude list => its complete new content
     */
    private static function write(array $changes, array $lists, bool $dryRun, $expectedHash, string $source, array $extra = [], ?array $htaccessRestore = null): array
    {
        $present = self::present();
        $before = self::state();
        $onHosting = self::onHosting();

        $refused = [];
        foreach (array_keys($changes) as $key) {
            if (!in_array($key, $present['settings'], true)) {
                $refused[] = $key . ' (does not exist in the installed Speed Optimizer version)';
            } elseif (SpeedRules::SETTINGS[$key][3] && !$onHosting && $changes[$key] === 1) {
                $refused[] = $key . ' (needs SiteGround hosting, which is not detected on this server)';
            }
        }
        foreach (array_keys($lists) as $list) {
            if (!in_array($list, $present['lists'], true)) {
                $refused[] = $list . ' (exclude list does not exist in the installed version)';
            }
        }
        if ($refused !== []) {
            throw new ToolException('Refused, nothing was changed: ' . implode('; ', array_unique($refused)) . '.');
        }

        $diff = SpeedRules::diff($before['values'], $changes);
        $newLists = [];
        foreach ($lists as $list => $items) {
            if ($items !== ($before['lists'][$list] ?? [])) {
                $newLists[$list] = ['from' => $before['lists'][$list] ?? [], 'to' => $items];
            }
        }
        $warnings = [];
        foreach (array_keys($diff) as $key) {
            if (SpeedRules::SETTINGS[$key][7] === SpeedRules::CAN_BREAK && $changes[$key] === 1) {
                $warnings[] = $key . ': ' . SpeedRules::SETTINGS[$key][6];
            }
            if (isset(self::HTACCESS_RULES[$key]) && $changes[$key] === 1) {
                $warnings[] = $key . ': rewrites .htaccess; the plugin removes other <IfModule mod_' . ($key === 'enable_gzip_compression' ? 'deflate' : 'expires') . '.c> blocks there; a copy of .htaccess is kept in the snapshot and restore_speed_settings {restore_htaccess: true} can write it back.';
            }
            if ($key === 'file_caching') {
                $warnings[] = 'file_caching: the plugin writes wp-content/advanced-cache.php and define(\'WP_CACHE\', ...) in wp-config.php.';
            }
        }
        $report = [
            'dry_run' => $dryRun,
            'will_change' => $diff === [] ? new \stdClass() : $diff,
            'already_set' => array_values(array_diff(array_keys($changes), array_keys($diff))),
            'lists' => $newLists === [] ? new \stdClass() : $newLists,
            'warnings' => $warnings,
        ] + $extra;
        if ($dryRun) {
            return $report + ['state_hash' => SpeedRules::hash($before['values'], $before['lists']), 'next_step' => 'Nothing was changed. Show this to the user; call again without dry_run and with expected_state_hash to apply.'];
        }
        SiteGround::assertHash($expectedHash, SpeedRules::hash($before['values'], $before['lists']), 'get_speed_settings');
        if ($diff === [] && $newLists === []) {
            $same = $htaccessRestore !== null ? ['htaccess_restore' => HtaccessCopy::apply($htaccessRestore['saved'], $htaccessRestore['plan'])] : [];
            return $same + $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => SpeedRules::hash($before['values'], $before['lists'])];
        }

        $htaccessCopy = array_intersect(array_keys($diff), SpeedRules::HTACCESS_SETTINGS) !== [] ? HtaccessCopy::capture(['root']) : [];
        SiteGround::pushSnapshot(self::SNAPSHOTS, $htaccessCopy === [] ? $before : $before + ['htaccess' => $htaccessCopy], $source);
        $failed = [];
        foreach ($diff as $key => $change) {
            try {
                $error = self::apply($key, $change['to']);
            } catch (\Throwable $e) {
                $error = 'the plugin raised ' . get_class($e);
            }
            if ($error !== null) {
                $failed[$key] = $error;
            }
        }
        foreach ($newLists as $list => $change) {
            update_option(SpeedRules::PREFIX . $list, $change['to']);
        }
        try {
            if ($newLists !== [] && class_exists(self::OPTIONS_CLASS) && call_user_func([self::OPTIONS_CLASS, 'is_enabled'], SpeedRules::PREFIX . 'file_caching')) {
                \SiteGround_Optimizer\File_Cacher\File_Cacher::get_instance()->purge_everything();
            }
        } catch (\Throwable $e) {
            // the purge below covers it
        }
        $purge = CacheService::purge(['everything' => true]);

        $after = self::state();
        $verified = [];
        $unverified = [];
        $checks = [];
        foreach ($diff as $key => $change) {
            $result = isset($failed[$key]) ? ['ok' => false, 'unverified' => null] : self::verify($key, $change['to'], $after);
            if ($result['ok'] && $result['unverified'] !== null) {
                $unverified[$key] = 'the option is set, but ' . $result['unverified'] . ' (it may only appear on the next request); the effect is not proven';
            } else {
                $verified[$key] = $result['ok'];
            }
            if (SpeedRules::SETTINGS[$key][8] !== '') {
                $checks[] = SpeedRules::SETTINGS[$key][8];
            }
        }
        foreach (array_keys($newLists) as $list) {
            $verified[$list] = ($after['lists'][$list] ?? null) === $newLists[$list]['to'];
        }
        $also = [];
        foreach ($after['values'] as $key => $value) {
            if (!isset($diff[$key]) && ($before['values'][$key] ?? null) !== $value) {
                $also[$key] = ['from' => $before['values'][$key] ?? null, 'to' => $value];
            }
        }
        $more = [];
        if ($htaccessCopy !== []) {
            $ht = HtaccessCopy::afterChange(self::SNAPSHOTS, $htaccessCopy);
            $more['htaccess_blocks_removed_by_plugin'] = $ht['blocks_removed'] === [] ? new \stdClass() : $ht['blocks_removed'];
            $more['htaccess_copy'] = $ht['notes'] === [] ? 'A copy of .htaccess from before the change is in snapshot 0; restore_speed_settings {index: 0, restore_htaccess: true} writes it back when the file is unchanged since.' : implode(' ', $ht['notes']);
        }
        if ($htaccessRestore !== null) {
            $more['htaccess_restore'] = HtaccessCopy::apply($htaccessRestore['saved'], $htaccessRestore['plan']);
        }
        return array_merge($report, $more, [
            'verified' => $verified,
            'set_but_effect_unverified' => $unverified === [] ? new \stdClass() : $unverified,
            'failed' => $failed === [] ? new \stdClass() : $failed,
            'also_changed_by_the_plugin' => $also === [] ? new \stdClass() : $also,
            'purge' => ['purged' => $purge['purged'], 'requested' => $purge['requested'], 'skipped' => $purge['skipped']],
            'check_now' => array_values(array_unique($checks)),
            'snapshot_index' => 0,
            'undo' => 'restore_speed_settings {"index": 0, "expected_state_hash": ...} puts every setting and exclude list back.',
            'state_hash' => SpeedRules::hash($after['values'], $after['lists']),
        ]);
    }

    public static function set(array $args): array
    {
        self::requireActive();
        SiteGround::onlyArgs($args, ['changes', 'exclude_add', 'exclude_remove', 'dry_run', 'expected_state_hash', 'confirm_disable_heartbeat', 'confirm_can_break_layout']);
        $dryRun = SiteGround::boolArg($args, 'dry_run');
        $changes = SpeedRules::validateChanges($args['changes'] ?? null, SiteGround::boolArg($args, 'confirm_disable_heartbeat'), SiteGround::boolArg($args, 'confirm_can_break_layout'));
        $home = home_url('/');
        $add = SpeedRules::validateListEdits($args['exclude_add'] ?? null, 'exclude_add', $home);
        $remove = SpeedRules::validateListEdits($args['exclude_remove'] ?? null, 'exclude_remove', $home);
        if ($changes === [] && $add === [] && $remove === []) {
            throw new ToolException('Nothing to change: pass "changes" {setting: value} and/or "exclude_add" / "exclude_remove" {list: [items]}. get_speed_settings lists both.');
        }
        return self::write($changes, self::editedLists($add, $remove), $dryRun, $args['expected_state_hash'] ?? null, 'set_speed_settings');
    }

    /**
     * @param array<string, string[]> $add
     * @param array<string, string[]> $remove
     * @return array<string, string[]> list => full new content
     */
    private static function editedLists(array $add, array $remove): array
    {
        $current = self::state()['lists'];
        $out = [];
        foreach (array_unique(array_merge(array_keys($add), array_keys($remove))) as $list) {
            $out[$list] = SpeedRules::editList($current[$list] ?? [], $add[$list] ?? [], $remove[$list] ?? []);
        }
        return $out;
    }

    public static function applyProfile(array $args): array
    {
        self::requireActive();
        SiteGround::onlyArgs($args, ['profile', 'lazy_load_exclude_classes', 'dry_run', 'expected_state_hash']);
        $dryRun = SiteGround::boolArg($args, 'dry_run');
        $classes = [];
        if (isset($args['lazy_load_exclude_classes'])) {
            $classes = SpeedRules::lazyClasses($args['lazy_load_exclude_classes'], '');
        }
        $profile = SpeedRules::profile(is_string($args['profile'] ?? null) ? $args['profile'] : '', self::onHosting(), self::present()['settings'], $classes);
        $extra = [
            'profile' => $args['profile'],
            'skipped' => $profile['skipped'],
            'test_after' => $profile['test_after'],
            'manual_optional' => $profile['manual'],
        ];
        if ($classes === []) {
            $extra['hero_image'] = 'The plugin has no "skip the first image" switch: it excludes images by CSS class. Pass lazy_load_exclude_classes with the class of the hero <img> (Divi image modules usually carry wp-image-<attachment id>); section background images are never lazy-loaded.';
        }
        return self::write($profile['changes'], self::editedLists($profile['list_add'], []), $dryRun, $args['expected_state_hash'] ?? null, 'apply_speed_profile ' . $args['profile'], $extra);
    }

    public static function restore(array $args): array
    {
        self::requireActive();
        SiteGround::onlyArgs($args, ['index', 'dry_run', 'expected_state_hash', 'restore_htaccess']);
        $dryRun = SiteGround::boolArg($args, 'dry_run');
        $restoreHtaccess = SiteGround::boolArg($args, 'restore_htaccess');
        $snapshot = SiteGround::snapshot(self::SNAPSHOTS, $args['index'] ?? null, 'get_speed_settings');
        $present = self::present();
        $onHosting = self::onHosting();
        $changes = [];
        $skipped = [];
        foreach (SpeedRules::settableKeys() as $key) {
            if (!in_array($key, $present['settings'], true) || !array_key_exists($key, (array) ($snapshot['values'] ?? []))) {
                continue;
            }
            $value = $snapshot['values'][$key];
            $unsafe = SpeedRules::unsafeToRestore($key, $value);
            if ($unsafe !== null) {
                $skipped[] = $key . ' (' . $unsafe . '; left as it is now)';
                continue;
            }
            if (SpeedRules::SETTINGS[$key][3] && !$onHosting && $value === 1) {
                $skipped[] = $key . ' (needs SiteGround hosting, not detected)';
                continue;
            }
            $changes[$key] = $value === null ? null : (int) $value;
        }
        $lists = [];
        foreach ((array) ($snapshot['lists'] ?? []) as $list => $items) {
            if (in_array($list, $present['lists'], true)) {
                $lists[$list] = array_values(array_map('strval', (array) $items));
            }
        }
        $extra = ['restoring_index' => (int) $args['index'], 'not_restored' => $skipped];
        $htRestore = null;
        if (is_array($snapshot['htaccess'] ?? null)) {
            $extra['htaccess_copy_in_snapshot'] = true;
            if ($restoreHtaccess) {
                $plan = HtaccessCopy::plan($snapshot['htaccess']);
                $extra['htaccess_restore'] = $plan;
                $htRestore = ['saved' => $snapshot['htaccess'], 'plan' => $plan];
            } else {
                $extra['htaccess_note'] = 'This snapshot holds a copy of .htaccess from before the change; pass restore_htaccess: true to write it back (only when the file is unchanged since).';
            }
        } elseif ($restoreHtaccess) {
            $extra['htaccess_restore'] = 'This snapshot holds no .htaccess copy (only changes to enable_gzip_compression or enable_browser_caching store one), so nothing was written to .htaccess.';
        }
        return self::write($changes, $lists, $dryRun, $args['expected_state_hash'] ?? null, 'restore_speed_settings ' . (int) $args['index'], $extra, $dryRun ? null : $htRestore);
    }
}
