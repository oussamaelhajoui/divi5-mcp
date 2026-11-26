<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Admin\SettingsRules;
use Divi5Mcp\Mcp\ToolException;

/** Reads and writes the allow-listed site settings, with a ring buffer of the previous values. */
final class SiteSettings
{
    const HISTORY_OPTION = 'divi5_mcp_settings_history';
    const HISTORY_SIZE = 20;

    /** @return array<string, mixed> */
    public static function current(): array
    {
        $out = [];
        foreach (SettingsRules::ALLOWED as $option) {
            $out[$option] = self::read($option);
        }
        return $out;
    }

    /** @return mixed */
    private static function read(string $option)
    {
        $value = get_option($option, '');
        if (in_array($option, ['start_of_week', 'posts_per_page', 'page_on_front', 'page_for_posts', 'blog_public', 'comment_moderation'], true)) {
            return (int) $value;
        }
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Validated changes (only options whose value differs).
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public static function plan(array $args): array
    {
        if ($args === []) {
            throw new ToolException('Nothing to change: pass one or more of ' . implode(', ', SettingsRules::ALLOWED) . '.');
        }
        SettingsRules::checkKeys(array_keys($args));
        $context = ['languages' => function_exists('get_available_languages') ? array_values((array) get_available_languages()) : []];
        $changes = [];
        foreach ($args as $option => $value) {
            $new = SettingsRules::validate((string) $option, $value, $context);
            $old = self::read((string) $option);
            if ((string) $old !== (string) $new) {
                $changes[(string) $option] = ['old' => $old, 'new' => $new];
            }
        }
        foreach (['page_on_front', 'page_for_posts'] as $option) {
            if (isset($changes[$option]) && $changes[$option]['new'] > 0) {
                $id = (int) $changes[$option]['new'];
                $post = get_post($id);
                if (!$post || $post->post_type !== 'page' || $post->post_status !== 'publish') {
                    throw new ToolException(sprintf('"%s" must be the ID of a published page (post type page); %d is not. Use list_content to find page IDs.', $option, $id));
                }
                if (!current_user_can('edit_post', $id)) {
                    throw new ToolException(sprintf('You may not edit page %d, so it cannot be used as "%s".', $id, $option));
                }
            }
        }
        if (array_intersect(array_keys($changes), SettingsRules::FRONT_PAGE_OPTIONS) !== []) {
            $result = [];
            foreach (SettingsRules::FRONT_PAGE_OPTIONS as $option) {
                $result[$option] = isset($changes[$option]) ? $changes[$option]['new'] : self::read($option);
            }
            SettingsRules::frontPage($result);
        }
        if (isset($changes['home']) && defined('WP_HOME')) {
            throw new ToolException('The site address is fixed by WP_HOME in wp-config.php, so the "home" option has no effect; change it there instead.');
        }
        if ($changes === []) {
            throw new ToolException('Nothing to change: every value you passed is already set.');
        }
        return $changes;
    }

    /**
     * Writes the changes after snapshotting the old values.
     *
     * @param array<string, array{old: mixed, new: mixed}> $changes
     */
    public static function apply(array $changes, string $source): array
    {
        $front = [];
        $delegated = class_exists('Divi5Mcp\Wp\SiteIdentity') && method_exists('Divi5Mcp\Wp\SiteIdentity', 'apply');
        if ($delegated) {
            foreach (SettingsRules::FRONT_PAGE_OPTIONS as $option) {
                if (isset($changes[$option])) {
                    $front[$option] = $changes[$option]['new'];
                }
            }
        }
        $old = [];
        foreach ($changes as $option => $change) {
            if (!isset($front[$option])) {
                $old[$option] = $change['old'];
            }
        }
        if ($old !== []) {
            self::snapshot($old, $source);
            foreach ($old as $option => $unused) {
                self::write($option, $changes[$option]['new']);
            }
        }
        if ($front !== []) {
            // The same code path and history as set_front_page (restore with restore_site_identity).
            call_user_func(['Divi5Mcp\Wp\SiteIdentity', 'apply'], 'update_settings', $front);
        }
        $out = [
            'changed' => $changes,
            'snapshot_index' => $old !== [] ? 0 : null,
            'undo' => $front === []
                ? 'restore_settings {"index": 0} restores the previous values.'
                : 'Front-page settings are snapshotted with set_front_page (restore_site_identity); other settings with restore_settings {"index": 0}.',
            'current' => array_intersect_key(self::current(), $changes),
        ];
        if (isset($changes['home'])) {
            $out['warning'] = sprintf('The site address is now %s: every visitor is redirected there. If the site is unreachable, restore_settings {"index": 0} or WP_HOME in wp-config.php puts it back.', (string) $changes['home']['new']);
        }
        return $out;
    }

    /** @param mixed $value */
    private static function write(string $option, $value): void
    {
        if ($option === 'permalink_structure') {
            global $wp_rewrite;
            if ($wp_rewrite instanceof \WP_Rewrite) {
                $wp_rewrite->set_permalink_structure((string) $value);
            } else {
                update_option('permalink_structure', (string) $value);
            }
            flush_rewrite_rules(true);
            return;
        }
        update_option($option, $value);
    }

    /** @return array<int, array{time: int, user_id: int, user_login: string, source: string, values: array}> newest first */
    public static function history(): array
    {
        $history = get_option(self::HISTORY_OPTION, []);
        return is_array($history) ? array_values($history) : [];
    }

    private static function snapshot(array $values, string $source): void
    {
        $user = wp_get_current_user();
        $history = self::history();
        array_unshift($history, [
            'time' => time(),
            'user_id' => (int) $user->ID,
            'user_login' => (string) $user->user_login,
            'source' => $source,
            'values' => $values,
        ]);
        update_option(self::HISTORY_OPTION, array_slice($history, 0, self::HISTORY_SIZE), false);
    }

    /** @return array<int, array{index: int, time: string, user_login: string, source: string, options: string[]}> */
    public static function snapshotList(): array
    {
        $out = [];
        foreach (self::history() as $i => $entry) {
            $out[] = [
                'index' => $i,
                'time' => gmdate('Y-m-d\TH:i:s\Z', (int) ($entry['time'] ?? 0)),
                'user_login' => (string) ($entry['user_login'] ?? ''),
                'source' => (string) ($entry['source'] ?? ''),
                'options' => array_keys((array) ($entry['values'] ?? [])),
            ];
        }
        return $out;
    }

    /** @return array{entry: array, changes: array<string, array{current: mixed, restored: mixed}>} */
    public static function restorePlan(int $index): array
    {
        $history = self::history();
        if (!isset($history[$index])) {
            throw new ToolException(sprintf('No settings snapshot %d; there are %d (0 = newest). get_settings lists them.', $index, count($history)));
        }
        $entry = $history[$index];
        $changes = [];
        foreach ((array) ($entry['values'] ?? []) as $option => $value) {
            if (!in_array((string) $option, SettingsRules::ALLOWED, true)) {
                continue;
            }
            $current = self::read((string) $option);
            if ((string) $current !== (string) $value) {
                $changes[(string) $option] = ['current' => $current, 'restored' => $value];
            }
        }
        return ['entry' => $entry, 'changes' => $changes];
    }

    public static function restore(int $index): array
    {
        $plan = self::restorePlan($index);
        if ($plan['changes'] === []) {
            return ['restored' => new \stdClass(), 'note' => 'Nothing to restore: the current values already match the snapshot.'];
        }
        $old = [];
        foreach ($plan['changes'] as $option => $change) {
            $old[$option] = $change['current'];
        }
        self::snapshot($old, 'restore_settings ' . $index);
        foreach ($plan['changes'] as $option => $change) {
            self::write($option, $change['restored']);
        }
        return [
            'restored' => $plan['changes'],
            'snapshot_index' => 0,
            'undo' => 'The values before this restore are snapshot 0 now.',
            'current' => array_intersect_key(self::current(), $plan['changes']),
        ];
    }
}
