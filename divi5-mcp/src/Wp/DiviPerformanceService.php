<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Perf\DiviPerformance;
use Divi5Mcp\Perf\StyleFlash;
use Divi5Mcp\Site\RingBuffer;

/**
 * get/set/restore_divi_performance_settings (Divi's Performance options in the et_divi option, written through Divi's
 * own et_update_option() when it exists) and diagnose_style_flash (one anonymous loopback GET, analysed by StyleFlash).
 */
final class DiviPerformanceService
{
    const OPTION = 'et_divi';
    const SNAPSHOTS = 'divi5_mcp_divi_performance_snapshots';
    const KEEP = 20;
    const FETCH_LIMIT = 2097152;

    private static function stored(): array
    {
        wp_cache_delete(self::OPTION, 'options');
        $o = get_option(self::OPTION, []);
        return is_array($o) ? $o : [];
    }

    private static function diviPresent(): bool
    {
        return defined('ET_BUILDER_VERSION') || function_exists('et_get_option') || get_option(self::OPTION, null) !== null;
    }

    public static function get(array $args): array
    {
        $read = DiviPerformance::read(self::stored());
        return [
            'divi_active' => defined('ET_BUILDER_VERSION'),
            'divi_version' => defined('ET_BUILDER_VERSION') ? (string) ET_BUILDER_VERSION : null,
            'saved_through' => function_exists('et_update_option') ? "Divi's et_update_option()" : 'the et_divi option directly (et_update_option() not available)',
            'settings' => $read['settings'],
            'unknown_performance_keys' => $read['unknown_keys'] === [] ? new \stdClass() : $read['unknown_keys'],
            'snapshots' => self::snapshotList(),
            'notes' => [
                'value is the stored value, or the assumed Divi default when stored is false.',
                'The option keys follow Divi 4.10+ and are not verified against this Divi version; unknown_performance_keys lists performance-like keys this list does not know.',
                'A flash of default styles (blue buttons, default colours) followed by the designed styles usually comes from Critical CSS deferring the stylesheet or an optimizer deferring/combining CSS: run diagnose_style_flash first.',
            ],
        ];
    }

    public static function set(array $args): array
    {
        foreach (array_keys($args) as $key) {
            if (!in_array($key, ['changes', 'dry_run'], true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Allowed: changes, dry_run.', (string) $key));
            }
        }
        if (!self::diviPresent()) {
            throw new ToolException('Divi is not active on this site, so there are no Divi performance settings.');
        }
        try {
            $changes = DiviPerformance::changes($args['changes'] ?? null);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $before = self::stored();
        $current = DiviPerformance::read($before)['settings'];
        $plan = [];
        foreach ($changes as $key => $value) {
            $id = DiviPerformance::idOf($key);
            $plan[$id] = ['from' => $current[$id]['value'], 'to' => $value, 'changes' => $current[$id]['value'] !== $value || !$current[$id]['stored']];
        }
        $dry = !empty($args['dry_run']) && filter_var($args['dry_run'], FILTER_VALIDATE_BOOLEAN);
        if ($dry) {
            return ['dry_run' => true, 'plan' => $plan, 'note' => 'Nothing was changed. After a real change the Divi static CSS and the page caches are cleared site-wide.'];
        }
        $snapshot = [];
        foreach (array_keys($changes) as $key) {
            $snapshot[$key] = array_key_exists($key, $before) ? ['stored' => true, 'value' => $before[$key]] : ['stored' => false];
        }
        $user = wp_get_current_user();
        update_option(self::SNAPSHOTS, RingBuffer::push(self::history(), ['values' => $snapshot, 'time' => time(), 'user_login' => (string) $user->user_login, 'source' => 'set_divi_performance_settings'], self::KEEP), false);

        self::write($changes);
        $after = self::stored();
        $verified = [];
        foreach ($changes as $key => $value) {
            $verified[DiviPerformance::idOf($key)] = isset($after[$key]) && (string) $after[$key] === $value;
        }
        $purge = CacheService::purge(['everything' => true]);
        $known = array_intersect(array_column(DiviPerformance::SETTINGS, 0), array_keys($before));
        return [
            'dry_run' => false,
            'plan' => $plan,
            // Read back from et_divi: proves the value is stored, not that this Divi version reads that key.
            'stored' => $verified,
            'stored_note' => 'stored: the value is in Divi\'s option et_divi. Confirm the effect on the page with diagnose_style_flash (or a throttled reload).'
                . (defined('ET_BUILDER_VERSION') && version_compare((string) constant('ET_BUILDER_VERSION'), '5.0', '>=') && $known === []
                    ? ' None of these keys existed in et_divi before: they follow Divi 4 and are UNVERIFIED for this Divi ' . (string) constant('ET_BUILDER_VERSION') . '.'
                    : ''),
            'cache' => ['purged' => $purge['purged'], 'requested' => $purge['requested']],
            'snapshot_index' => 0,
            'undo' => 'restore_divi_performance_settings {index: 0} puts the previous values back.',
            'next_step' => 'Check a page logged out (diagnose_style_flash, and a throttled reload in your browser) and measure again (get_lighthouse_report).',
        ];
    }

    /** @param array<string, mixed> $values et_divi key => value (null = remove the key) */
    private static function write(array $values): void
    {
        $viaDivi = function_exists('et_update_option');
        if ($viaDivi) {
            try {
                foreach ($values as $key => $value) {
                    if ($value === null) {
                        if (function_exists('et_delete_option')) {
                            et_delete_option($key);
                            continue;
                        }
                        $viaDivi = false;
                        break;
                    }
                    et_update_option($key, $value);
                }
            } catch (\Throwable $e) {
                $viaDivi = false;
            }
        }
        if (!$viaDivi) {
            $o = self::stored();
            foreach ($values as $key => $value) {
                if ($value === null) {
                    unset($o[$key]);
                } else {
                    $o[$key] = $value;
                }
            }
            update_option(self::OPTION, $o);
        }
        wp_cache_delete(self::OPTION, 'options');
    }

    public static function restore(array $args): array
    {
        $index = $args['index'] ?? null;
        if (!is_int($index) || $index < 0) {
            throw new ToolException('"index" must be a snapshot number (0 = newest); get_divi_performance_settings lists them.');
        }
        $entry = RingBuffer::get(self::history(), $index);
        if ($entry === null) {
            throw new ToolException(sprintf('No Divi performance snapshot %d; there are %d.', $index, count(self::history())));
        }
        $before = self::stored();
        $current = [];
        $values = [];
        foreach ((array) ($entry['values'] ?? []) as $key => $v) {
            $current[$key] = array_key_exists($key, $before) ? ['stored' => true, 'value' => $before[$key]] : ['stored' => false];
            $values[$key] = !empty($v['stored']) ? $v['value'] : null;
        }
        $user = wp_get_current_user();
        update_option(self::SNAPSHOTS, RingBuffer::push(self::history(), ['values' => $current, 'time' => time(), 'user_login' => (string) $user->user_login, 'source' => 'restore_divi_performance_settings ' . $index], self::KEEP), false);
        self::write($values);
        $purge = CacheService::purge(['everything' => true]);
        $restored = [];
        foreach ($values as $key => $v) {
            $restored[DiviPerformance::idOf($key)] = $v === null ? '(Divi default)' : $v;
        }
        return ['restored_index' => $index, 'values' => $restored, 'cache' => ['purged' => $purge['purged'], 'requested' => $purge['requested']], 'undo' => 'The state before this restore is snapshot 0 now.'];
    }

    private static function history(): array
    {
        $h = get_option(self::SNAPSHOTS, []);
        return is_array($h) ? array_values($h) : [];
    }

    private static function snapshotList(): array
    {
        $out = [];
        foreach (self::history() as $i => $e) {
            $out[] = ['index' => $i, 'time' => gmdate('Y-m-d H:i', (int) ($e['time'] ?? 0)) . ' UTC', 'user_login' => (string) ($e['user_login'] ?? ''), 'source' => (string) ($e['source'] ?? ''), 'settings' => array_map([DiviPerformance::class, 'idOf'], array_keys((array) ($e['values'] ?? [])))];
        }
        return $out;
    }

    // ------------------------------------------------------------------ diagnosis

    public static function diagnose(array $args): array
    {
        $postId = isset($args['post_id']) && is_numeric($args['post_id']) ? (int) $args['post_id'] : 0;
        $url = isset($args['url']) && is_string($args['url']) ? trim($args['url']) : '';
        if (($postId > 0) === ($url !== '')) {
            throw new ToolException('Pass exactly one of post_id (a published page) or url (a URL on this site).');
        }
        if ($postId > 0) {
            $post = get_post($postId);
            if (!$post || !current_user_can('edit_post', $postId)) {
                throw new ToolException(sprintf('No post %d that you can edit.', $postId));
            }
            if ((string) $post->post_status !== 'publish' || (string) $post->post_password !== '') {
                throw new ToolException('The page must be published and without a password: the check loads it as an anonymous visitor (that is where caches and optimizers act).');
            }
            $url = (string) get_permalink($postId);
        } else {
            $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
            if (!CacheService::isSameSite($url, $host)) {
                throw new ToolException('"url" must be a full http(s) URL on this site (' . $host . ').');
            }
            if (stripos($url, PreviewLink::QUERY_VAR) !== false) {
                throw new ToolException('Pass the public URL, not a preview link.');
            }
        }
        $mapped = (array) apply_filters('divi5_mcp_loopback_urls', [$url]);
        $target = isset($mapped[0]) ? (string) $mapped[0] : $url;
        $p = wp_parse_url($url);
        $hostHeader = is_array($p) && isset($p['host']) ? $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') : '';
        $response = wp_remote_get($target, [
            'timeout' => 20,
            'redirection' => 0,
            'sslverify' => (bool) apply_filters('https_local_ssl_verify', false),
            'headers' => ['Cache-Control' => 'no-cache'] + ($hostHeader !== '' ? ['Host' => $hostHeader] : []),
            'limit_response_size' => self::FETCH_LIMIT,
            'cookies' => [],
        ]);
        if (is_wp_error($response)) {
            throw new ToolException('The page could not be loaded: ' . $response->get_error_message());
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $html = (string) wp_remote_retrieve_body($response);
        if ($status !== 200) {
            throw new ToolException(sprintf('The page answered HTTP %d to an anonymous request; it must answer 200.', $status));
        }
        $result = StyleFlash::analyze($html);
        $divi = DiviPerformance::read(self::stored())['settings'];
        $result = ['url' => $url, 'bytes' => strlen($html), 'truncated' => strlen($html) >= self::FETCH_LIMIT] + $result + [
            'divi_settings' => [
                'critical_css' => $divi['critical_css']['value'],
                'critical_threshold_height' => $divi['critical_threshold_height']['value'],
                'inline_stylesheet' => $divi['inline_stylesheet']['value'],
                'dynamic_css' => $divi['dynamic_css']['value'],
                'static_css_file' => $divi['static_css_file']['value'],
            ],
            'verify' => 'Confirm in your own browser: open the page logged out with network throttling (e.g. "Slow 4G") and cache disabled, and watch the first paint; or measure CLS with get_lighthouse_report.',
        ];
        return $result;
    }
}
