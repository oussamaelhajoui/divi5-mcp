<?php
namespace Divi5Mcp\Wp\Seo;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Seo\SeoPluginChoice;
use Divi5Mcp\Seo\SettingsCatalog;
use Divi5Mcp\Site\RingBuffer;

/**
 * get_seo_settings, set_seo_settings and restore_seo_settings: the settings of the active SEO plugin from a closed
 * catalogue, with state_hash, dry_run, a snapshot before every change and a read-back after it.
 */
final class SeoSettings
{
    const SNAPSHOTS = 'divi5_mcp_seo_settings_snapshots';
    const READ_TOOL = 'get_seo_settings';
    const AIOSEO_NOTE = 'All in One SEO is the active SEO plugin. Its plugin settings are not covered by get_seo_settings / set_seo_settings (those cover Yoast SEO and Rank Math); use get_site_seo / set_site_seo for the home title and description, organization, social profiles and default social image, and wp-admin > All in One SEO for the rest.';

    public static function driver(): ?SettingsDriver
    {
        switch (SeoPlugins::detect()['id']) {
            case SeoPluginChoice::YOAST:
                return new YoastSettings();
            case SeoPluginChoice::RANKMATH:
                return SeoPlugins::rankMathReady() && RankMathOptions::canSave() ? new RankMathSettings() : null;
        }
        return null;
    }

    /**
     * For settings that hold the ID of an image, page or user: the reason to refuse an ID that does not exist.
     *
     * @param array<string, mixed> $def
     * @param mixed $value
     */
    public static function refuseKind(array $def, $value): ?string
    {
        $kind = isset($def['kind']) ? (string) $def['kind'] : '';
        foreach ($kind === '' ? [] : (array) $value as $id) {
            $id = (int) $id;
            if ($id === 0) {
                continue;
            }
            if ($kind === 'image' && !wp_attachment_is_image($id)) {
                return sprintf('%d is not an image in the media library (list_media, import_media)', $id);
            }
            if ($kind === 'page' && !(get_post($id) instanceof \WP_Post && get_post_status($id) === 'publish')) {
                return sprintf('%d is not a published page or post (list_content)', $id);
            }
            if ($kind === 'user' && !get_userdata($id)) {
                return sprintf('%d is not a user of this site', $id);
            }
        }
        return null;
    }

    /** @throws ToolException when there is no plugin whose settings can be changed */
    private static function requireDriver(): SettingsDriver
    {
        $id = SeoPlugins::detect()['id'];
        if ($id === null || SeoPlugins::backend() === null) {
            throw new ToolException(SeoPlugins::missing());
        }
        $driver = self::driver();
        if ($driver === null) {
            throw new ToolException(self::AIOSEO_NOTE);
        }
        return $driver;
    }

    /** @return array<int, array{index: int, time: string, user_login: string, source: string}> */
    private static function snapshots(): array
    {
        $stored = get_option(self::SNAPSHOTS, []);
        $out = [];
        foreach (is_array($stored) ? array_values($stored) : [] as $i => $entry) {
            $out[] = [
                'index' => $i,
                'time' => gmdate('Y-m-d H:i', (int) (isset($entry['time']) ? $entry['time'] : 0)) . ' UTC',
                'user_login' => (string) (isset($entry['user_login']) ? $entry['user_login'] : ''),
                'source' => (string) (isset($entry['source']) ? $entry['source'] : ''),
                'seo_plugin' => (string) (isset($entry['state']['plugin']) ? $entry['state']['plugin'] : ''),
            ];
        }
        return $out;
    }

    /** @param array<string, mixed> $values */
    private static function pushSnapshot(string $plugin, array $values, string $source): void
    {
        $stored = get_option(self::SNAPSHOTS, []);
        $user = wp_get_current_user();
        $entry = ['state' => ['plugin' => $plugin, 'values' => $values], 'time' => time(), 'user_login' => (string) $user->user_login, 'source' => $source];
        update_option(self::SNAPSHOTS, RingBuffer::push(is_array($stored) ? array_values($stored) : [], $entry), false);
    }

    /** @param array<string, mixed> $args */
    public static function read(array $args): array
    {
        StrictFlag::onlyArgs($args, ['group']);
        $detected = SeoPlugins::detect();
        if ($detected['id'] === null || SeoPlugins::backend() === null) {
            return ['active' => $detected['id'] !== null, 'seo_plugin' => SeoPlugins::field(), 'settings_supported' => false, 'note' => SeoPlugins::missing()];
        }
        $driver = self::driver();
        if ($driver === null) {
            return ['active' => true, 'seo_plugin' => SeoPlugins::field(), 'settings_supported' => false, 'note' => self::AIOSEO_NOTE];
        }
        $catalog = $driver->catalog();
        $values = $driver->read($catalog);
        $groups = [];
        foreach ($driver->groups() as $id => $where) {
            $count = 0;
            foreach ($catalog as $def) {
                $count += (string) $def['group'] === $id ? 1 : 0;
            }
            if ($count > 0) {
                $groups[$id] = ['where' => $where, 'settings' => $count];
            }
        }
        $group = isset($args['group']) && is_string($args['group']) ? $args['group'] : '';
        if ($group !== '' && $group !== 'all' && !isset($groups[$group])) {
            throw new ToolException(sprintf('Unknown group "%s". Groups: %s, or "all".', $group, implode(', ', array_keys($groups))));
        }
        $out = [
            'active' => true,
            'seo_plugin' => SeoPlugins::field(),
            'settings_supported' => true,
            'groups' => $groups,
        ];
        if ($group === '') {
            $out['values'] = SettingsCatalog::overview($catalog, $values);
            $out['not_as_recommended'] = (object) SettingsCatalog::notRecommended($catalog, $values);
            $out['how_to_read'] = 'values = every setting with its current value, per group. Call get_seo_settings {"group": "<group>"} (or "all") for type, allowed values, what each setting does and the recommendation with its reason. not_as_recommended lists the settings that differ from the recommendation for a local-business Divi site; a recommendation is advice, not a fault: read the reason and ask the user before changing it.';
        } else {
            $settings = [];
            foreach (array_keys($groups) as $id) {
                if ($group === 'all' || $group === $id) {
                    $settings[$id] = SettingsCatalog::group($catalog, $values, $id);
                }
            }
            $out['settings'] = $settings;
        }
        return $out + [
            'not_settable' => $driver->notSettable(),
            'notes' => $driver->notes(),
            'state_hash' => SettingsCatalog::hash((string) $detected['id'], $values),
            'snapshots' => self::snapshots(),
            'next_step' => 'Change with set_seo_settings {"changes": {setting: value}, "dry_run": true}, then again without dry_run and with expected_state_hash. Undo with restore_seo_settings.',
        ];
    }

    /** @param array<string, mixed> $args */
    public static function set(array $args): array
    {
        $driver = self::requireDriver();
        StrictFlag::onlyArgs($args, ['changes', 'dry_run', 'expected_state_hash', 'confirm_hides_from_search']);
        $catalog = $driver->catalog();
        try {
            $changes = SettingsCatalog::validateChanges($catalog, isset($args['changes']) ? $args['changes'] : null, self::READ_TOOL);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        return self::apply($driver, $catalog, $changes, StrictFlag::arg($args, 'dry_run'), isset($args['expected_state_hash']) ? $args['expected_state_hash'] : null, StrictFlag::arg($args, 'confirm_hides_from_search'), 'set_seo_settings', []);
    }

    /** @param array<string, mixed> $args */
    public static function restore(array $args): array
    {
        $driver = self::requireDriver();
        StrictFlag::onlyArgs($args, ['index', 'dry_run', 'expected_state_hash']);
        $index = isset($args['index']) ? $args['index'] : null;
        if (!is_int($index) || $index < 0) {
            throw new ToolException('"index" must be a snapshot number (0 = newest); get_seo_settings lists them under "snapshots".');
        }
        $stored = get_option(self::SNAPSHOTS, []);
        $entry = RingBuffer::get(is_array($stored) ? $stored : [], $index);
        if ($entry === null || !isset($entry['state']['values']) || !is_array($entry['state']['values'])) {
            throw new ToolException(sprintf('No snapshot %d; there are %d (0 = newest). get_seo_settings lists them.', $index, is_array($stored) ? count($stored) : 0));
        }
        $plugin = (string) SeoPlugins::detect()['id'];
        if ((string) (isset($entry['state']['plugin']) ? $entry['state']['plugin'] : '') !== $plugin) {
            throw new ToolException(sprintf('Snapshot %d holds settings of another SEO plugin (%s), not of %s, so it cannot be restored now.', $index, SeoPluginChoice::name((string) $entry['state']['plugin']), SeoPlugins::name()));
        }
        $catalog = $driver->catalog();
        $changes = [];
        $skipped = [];
        foreach ($entry['state']['values'] as $key => $value) {
            if (!isset($catalog[$key])) {
                $skipped[] = (string) $key . ' (no longer a setting of the installed version)';
                continue;
            }
            try {
                $changes[(string) $key] = SettingsCatalog::validate((string) $key, $catalog[$key], $value);
            } catch (\InvalidArgumentException $e) {
                $skipped[] = (string) $key . ' (the stored value is not valid any more)';
            }
        }
        // Going back to an earlier state is the user's own earlier choice: no second confirmation for noindex settings.
        return self::apply($driver, $catalog, $changes, StrictFlag::arg($args, 'dry_run'), isset($args['expected_state_hash']) ? $args['expected_state_hash'] : null, true, 'restore_seo_settings ' . $index, ['restoring_index' => $index, 'not_restored' => $skipped]);
    }

    /**
     * The common write path.
     *
     * @param array<string, array<string, mixed>> $catalog
     * @param array<string, mixed> $changes validated
     * @param mixed $expectedHash
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function apply(SettingsDriver $driver, array $catalog, array $changes, bool $dryRun, $expectedHash, bool $confirmedHiding, string $source, array $extra): array
    {
        $plugin = (string) SeoPlugins::detect()['id'];
        $name = SeoPlugins::name();
        $before = $driver->read($catalog);
        $hash = SettingsCatalog::hash($plugin, $before);
        $diff = SettingsCatalog::diff($catalog, $before, $changes);

        $refused = [];
        foreach ($diff as $key => $change) {
            $reason = $driver->refuse($key, $catalog[$key], $change['to']);
            if ($reason !== null) {
                $refused[] = $key . ': ' . $reason;
            }
        }
        if ($refused !== []) {
            throw new ToolException('Refused, nothing was changed: ' . implode('; ', $refused) . '.');
        }
        $warnings = [];
        $detected = SeoPlugins::detect();
        if ($detected['warning'] !== null) {
            $warnings[] = $detected['warning'];
        }
        foreach ($diff as $key => $change) {
            $risk = isset($catalog[$key]['risk']) ? (string) $catalog[$key]['risk'] : SettingsCatalog::RISK_SAFE;
            if ($risk === SettingsCatalog::RISK_URLS) {
                $warnings[] = $key . ': changes existing URLs. Old URLs need redirects, and internal links and the sitemap change.';
            }
        }
        $hiding = SettingsCatalog::hiding($catalog, $diff);
        foreach ($hiding as $key) {
            $warnings[] = $key . ': takes this content out of the search results (noindex).';
        }
        $report = [
            'dry_run' => $dryRun,
            'seo_plugin' => SeoPlugins::field(),
            'will_change' => $diff === [] ? new \stdClass() : $diff,
            'already_set' => array_values(array_diff(array_keys($changes), array_keys($diff))),
            'warnings' => $warnings,
        ] + $extra;
        if ($hiding !== [] && !$confirmedHiding) {
            if ($dryRun) {
                $report['needs_confirmation'] = 'These settings hide content from search engines: ' . implode(', ', $hiding) . '. Only on the user\'s explicit request: pass confirm_hides_from_search: true.';
            } else {
                throw new ToolException('Refused, nothing was changed: ' . implode(', ', $hiding) . ' would take content out of the search results. Only on the user\'s explicit request: pass confirm_hides_from_search: true.');
            }
        }
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Show this to the user; call again without dry_run and with expected_state_hash to apply.'];
        }
        if (!is_string($expectedHash) || $expectedHash === '') {
            throw new ToolException(sprintf('Pass expected_state_hash (state_hash from your latest %s call), so an outdated view cannot overwrite newer settings. Current: %s.', self::READ_TOOL, $hash));
        }
        if ($expectedHash !== $hash) {
            throw new ToolException(sprintf('The settings changed since you read them (expected %s, now %s). Call %s again and retry.', $expectedHash, $hash, self::READ_TOOL));
        }
        if ($diff === []) {
            return $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => $hash];
        }

        self::pushSnapshot($plugin, $before, $source);
        $failed = [];
        foreach ($diff as $key => $change) {
            try {
                $driver->write($key, $catalog[$key], $change['to']);
            } catch (\Throwable $e) {
                error_log('divi5-mcp SeoSettings write: ' . get_class($e));
                $failed[$key] = $name . ' raised ' . get_class($e) . ' while saving';
            }
        }
        try {
            $driver->finish(array_keys($diff));
        } catch (\Throwable $e) {
            error_log('divi5-mcp SeoSettings finish: ' . get_class($e));
        }

        $after = $driver->read($catalog);
        $verified = [];
        $notStored = [];
        foreach ($diff as $key => $change) {
            $ok = !isset($failed[$key]) && SettingsCatalog::same($catalog[$key], $change['to'], array_key_exists($key, $after) ? $after[$key] : null);
            $verified[$key] = $ok;
            if (!$ok && !isset($failed[$key])) {
                $notStored[$key] = ['sent' => $change['to'], 'stored' => array_key_exists($key, $after) ? $after[$key] : null, 'hint' => $name . ' did not keep this value: its own validation rejected or changed it. Do not retry with the same value.'];
            }
        }
        $also = [];
        foreach ($after as $key => $value) {
            if (!isset($diff[$key]) && !SettingsCatalog::same($catalog[$key], array_key_exists($key, $before) ? $before[$key] : null, $value)) {
                $also[$key] = ['from' => array_key_exists($key, $before) ? $before[$key] : null, 'to' => $value];
            }
        }
        return $report + [
            'verified' => $verified,
            'not_stored' => $notStored === [] ? new \stdClass() : $notStored,
            'failed' => $failed === [] ? new \stdClass() : $failed,
            'also_changed_by_the_plugin' => $also === [] ? new \stdClass() : $also,
            'snapshot_index' => 0,
            'undo' => 'restore_seo_settings {"index": 0, "expected_state_hash": ...} puts every setting back.',
            // A module switch changes which settings exist, so the hash is taken over the list as it is now.
            'state_hash' => SettingsCatalog::hash($plugin, $driver->read($driver->catalog())),
        ];
    }
}
