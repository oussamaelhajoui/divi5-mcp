<?php
namespace Divi5Mcp\Wp\Elho;

use Divi5Mcp\Elho\PageRules;
use Divi5Mcp\Elho\SiteRules;
use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\SiteCodeRules;
use Divi5Mcp\Wp\CacheService;
use Divi5Mcp\Wp\SiteCode;
use Divi5Mcp\Wp\Tracking\Support;

/**
 * get_elho_settings, set_elho_settings, restore_elho_settings, enable_elho_uninstall_data_removal, and set_elho_code /
 * restore_elho_code (which hand a call with post_id to ElhoPages). The SEO defaults are written through the plugin's
 * own sanitize callback and read back; the stored version is only read.
 */
final class ElhoSettings
{
    const SNAPSHOTS = 'divi5_mcp_elho_snapshots';
    const READ_TOOL = 'get_elho_settings';

    // --------------------------------------------------------------------------------------------------------- read

    public static function read(array $args): array
    {
        $version = Plugin::version();
        if ($version === null) {
            return Plugin::inactive();
        }
        $state = Plugin::siteState();
        $provider = Plugin::provider();
        $settings = [];
        foreach (SiteRules::HELP as $key => $help) {
            $settings[$key] = ['value' => $state[$key], 'default' => $key === SiteRules::UNINSTALL ? false : SiteRules::DEFAULTS[$key], 'what' => $help];
        }
        $image = (int) $state['og_image'];
        $facts = ElhoPages::attachments([$image]);
        $stored = (string) get_option(SiteRules::OPTION_VERSION, '');
        $snippets = [];
        foreach (SiteCode::stored() as $snippet) {
            if (!empty($snippet['enabled']) && ($snippet['scope'] ?? 'site') === 'site') {
                $snippets[] = (string) ($snippet['id'] ?? '');
            }
        }
        $notes = [];
        if ((string) $state['head_code'] !== '' && $snippets !== []) {
            $notes[] = 'Both the plugin\'s site-wide head code and site-wide snippets of this server (list_site_code: ' . implode(', ', $snippets) . ') print code on every page. Keep each script in one place.';
        }
        if ($image > 0 && empty($facts[$image]['image'])) {
            $notes[] = 'og_image is attachment ' . $image . ', which is not an image in the media library: nothing is printed for it.';
        }
        if ($provider['uncertain'] !== []) {
            $notes[] = implode(' and ', $provider['uncertain']) . ' is active: the plugin counts it as an SEO plugin only on requests where WordPress has its plugin functions loaded, so with provider_mode "auto" its SEO tags are not printed consistently. Choose "always" or "never".';
        }
        return [
            'active' => true,
            'version' => $version,
            'tested_with' => SiteRules::TESTED,
            'stored_version' => $stored !== '' ? $stored : null,
            'stored_version_note' => 'Written by the plugin itself when it creates or updates its request table (only while Divi 5 is loaded). Read-only.',
            'settings' => $settings,
            'head_code' => [
                'bytes' => strlen((string) $state['head_code']),
                'content' => (string) $state['head_code'],
                'what' => 'Site-wide head code: printed in the head of every page that has no head code of its own. Change it with ' . SiteRules::CODE_TOOL . ' without post_id (group site_code).',
            ],
            'seo_plugin_found' => ['active' => $provider['active'], 'name' => $provider['name'], 'only_sometimes_counted' => $provider['uncertain']],
            'who_prints_seo_tags' => $provider['active']
                ? ($state['provider_mode'] === 'always' ? 'Both: ' . $provider['name'] . ' and Elho (provider_mode always), on pages with Elho SEO values. A page can override this with seo_override.' : $provider['name'] . ' (provider_mode ' . $state['provider_mode'] . '). A page can override this with seo_override; get_elho_page_settings shows it per tag.')
                : ($state['provider_mode'] === 'never' ? 'Nobody: no SEO plugin was found and provider_mode is never.' : 'Elho: no SEO plugin was found. get_elho_page_settings shows it per tag.'),
            'uninstall' => [
                'delete_data_on_uninstall' => $state[SiteRules::UNINSTALL],
                'network_switch' => Plugin::networkDelete(),
                'when_on' => SiteRules::uninstallEffect(),
                'note' => 'Off is the safe default. Switching it on goes through ' . SiteRules::UNINSTALL_TOOL . ' and needs the user\'s confirmation; the plugin clears the switch again when it is uninstalled.',
            ],
            'screens' => ['settings' => admin_url('options-general.php?page=elho-divi5-modules'), 'quote_requests' => admin_url('admin.php?page=elho-offerte-inzendingen')],
            'notes' => $notes,
            'state_hash' => SiteRules::hash($state),
            'snapshots' => Support::snapshotList(self::SNAPSHOTS),
            'next_step' => 'set_elho_settings {changes: {setting: value}, dry_run: true} shows what would change. audit_elho lists what needs attention.',
        ];
    }

    // -------------------------------------------------------------------------------------------------------- write

    /**
     * The common write path for the site-wide settings.
     *
     * @param array<string, mixed> $changes typed
     */
    private static function write(array $changes, bool $dryRun, $expectedHash, string $source, array $extra = []): array
    {
        $before = Plugin::siteState();
        $after = array_merge($before, $changes);
        $form = SiteRules::form($after);
        try {
            $clean = Plugin::sanitizeDefaults($form);
        } catch (ToolException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ToolException(SiteRules::NAME . '\'s own settings check raised ' . get_class($e) . '; nothing was changed.');
        }
        $effective = SiteRules::state($clean, $after[SiteRules::UNINSTALL] ? 'yes' : 'no');
        $diff = PageRules::diff($before, $changes);
        if (isset($diff['head_code']) && (string) $effective['head_code'] !== (string) $changes['head_code']) {
            throw new ToolException('Nothing was changed: the plugin\'s own check for its site-wide head code is stricter than the site code rules. It keeps only meta, link and script tags with a few attributes and would store: ' . ((string) $effective['head_code'] === '' ? '(nothing)' : (string) $effective['head_code']) . ' Use set_site_code for this snippet instead; it prints on every page too.');
        }
        if (isset($diff['og_image']) && (int) $changes['og_image'] > 0 && empty(ElhoPages::attachments([(int) $changes['og_image']])[(int) $changes['og_image']]['image'])) {
            throw new ToolException('Nothing was changed: attachment ' . (int) $changes['og_image'] . ' is not an image in the media library. Use list_media to find the ID of the image.');
        }
        $provider = Plugin::provider();
        $warnings = [];
        if (isset($diff['provider_mode']) && $changes['provider_mode'] === 'always' && $provider['active']) {
            $warnings[] = 'provider_mode "always" with ' . $provider['name'] . ' active: Elho and ' . $provider['name'] . ' both print description, canonical and Open Graph tags on pages with Elho SEO values.';
        }
        if (isset($diff['provider_mode']) && $changes['provider_mode'] === 'never' && !$provider['active']) {
            $warnings[] = 'provider_mode "never" while no SEO plugin was found: nobody prints a meta description or Open Graph tags.';
        }
        if (isset($diff['canonical']) && (string) $changes['canonical'] !== '') {
            $warnings[] = 'A site-wide default canonical makes every page without its own Elho canonical point search engines to this one address when Elho prints the SEO tags. That is almost never right.';
        }
        if (isset($diff['robots']) && $changes['robots'] !== 'default') {
            $warnings[] = 'The plugin stores the site-wide robots value but never prints it as a robots tag; set robots per page (set_elho_page_settings) or in the SEO plugin.';
        }
        if ($provider['active'] && $after['provider_mode'] !== 'always' && array_intersect(array_keys($diff), ['meta_description', 'og_title', 'og_description', 'og_image', 'canonical']) !== []) {
            $warnings[] = $provider['name'] . ' prints the SEO tags (provider_mode ' . $after['provider_mode'] . '): these defaults are stored but at most used as a fallback for what ' . $provider['name'] . ' leaves empty. Site-wide SEO values of ' . $provider['name'] . ' are set with set_seo_settings.';
        }
        $hash = SiteRules::hash($before);
        $report = [
            'dry_run' => $dryRun,
            'will_change' => Support::map($diff),
            'already_set' => array_values(array_diff(array_keys($changes), array_keys($diff))),
            'warnings' => $warnings,
        ] + $extra;
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Show this to the user; call again without dry_run and with expected_state_hash to apply.'];
        }
        Support::assertHash($expectedHash, $hash, self::READ_TOOL);
        if ($diff === []) {
            return $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => $hash];
        }
        Support::pushSnapshot(self::SNAPSHOTS, $before, $source);
        try {
            if (array_diff(array_keys($diff), [SiteRules::UNINSTALL]) !== []) {
                Plugin::storeDefaults($form);
            }
            if (isset($diff[SiteRules::UNINSTALL])) {
                Plugin::storeDeletePreference((bool) $changes[SiteRules::UNINSTALL]);
            }
        } catch (ToolException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ToolException(SiteRules::NAME . ' raised ' . get_class($e) . ' while saving. Read the settings again (' . self::READ_TOOL . ') to see what is stored; restore_elho_settings {index: 0} puts the previous values back.');
        }
        CacheService::markSiteWide();
        $now = Plugin::siteState();
        $stored = [];
        $failed = [];
        foreach ($diff as $key => $change) {
            $stored[$key] = ['asked' => $change['to'], 'stored' => $now[$key], 'verified' => $now[$key] === $change['to']];
            if ($now[$key] !== $change['to']) {
                $failed[$key] = 'The plugin\'s own check stored another value than asked.';
            }
        }
        return $report + [
            'stored' => $stored,
            'verified' => $failed === [],
            'failed' => Support::map($failed),
            'snapshot_index' => 0,
            'undo' => 'restore_elho_settings {"index": 0, "expected_state_hash": ...} puts these settings back' . (isset($diff['head_code']) ? '; the head code is put back with restore_elho_code {index: 0}.' : '.'),
            'check_now' => 'audit_elho lists what needs attention.',
            'state_hash' => SiteRules::hash($now),
        ];
    }

    public static function set(array $args): array
    {
        Plugin::requireActive();
        StrictFlag::onlyArgs($args, ['changes', 'dry_run', 'expected_state_hash']);
        return self::write(SiteRules::changes($args['changes'] ?? null), StrictFlag::arg($args, 'dry_run'), $args['expected_state_hash'] ?? null, 'set_elho_settings');
    }

    public static function restore(array $args): array
    {
        Plugin::requireActive();
        StrictFlag::onlyArgs($args, ['index', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $snapshot = Support::snapshot(self::SNAPSHOTS, $args['index'] ?? null, self::READ_TOOL);
        $state = Plugin::siteState();
        $candidate = [];
        $skipped = [];
        foreach (SiteRules::settableKeys() as $key) {
            if (!array_key_exists($key, $snapshot) || $snapshot[$key] === $state[$key]) {
                continue;
            }
            if ($key === SiteRules::UNINSTALL && $snapshot[$key] === true) {
                $skipped[] = 'delete_data_on_uninstall (the snapshot has it on; switching it on is only done with ' . SiteRules::UNINSTALL_TOOL . ', which asks the user to confirm)';
                continue;
            }
            $candidate[$key] = $snapshot[$key];
        }
        if (array_key_exists('head_code', $snapshot) && $snapshot['head_code'] !== $state['head_code']) {
            $skipped[] = 'head code (it differs from the snapshot; put it back with restore_elho_code, group site_code)';
        }
        $extra = ['restoring_index' => (int) $args['index'], 'not_restored' => $skipped];
        if ($candidate === []) {
            return ['dry_run' => $dryRun, 'will_change' => new \stdClass()] + $extra + ['note' => 'Nothing to do: the settings already equal this snapshot.', 'state_hash' => SiteRules::hash($state)];
        }
        try {
            $changes = SiteRules::changes($candidate);
        } catch (ToolException $e) {
            throw new ToolException('This snapshot cannot be put back as it is: ' . $e->getMessage());
        }
        return self::write($changes, $dryRun, $args['expected_state_hash'] ?? null, 'restore_elho_settings ' . (int) $args['index'], $extra);
    }

    // ---------------------------------------------------------------------------------------------------- uninstall

    /** @return array{state: array<string, mixed>, requests: int, pages: int} @throws ToolException */
    private static function uninstallPlan(array $args): array
    {
        Plugin::requireActive();
        StrictFlag::onlyArgs($args, ['expected_state_hash']);
        $state = Plugin::siteState();
        if ($state[SiteRules::UNINSTALL]) {
            throw new ToolException('delete_data_on_uninstall is already on; nothing to do. Switch it off with set_elho_settings {changes: {delete_data_on_uninstall: false}}.');
        }
        Support::assertHash($args['expected_state_hash'] ?? null, SiteRules::hash($state), self::READ_TOOL);
        global $wpdb;
        $requests = Plugin::tableExists() ? (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Plugin::table()) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name is the prefix plus a constant
        $pages = (int) $wpdb->get_var("SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_elho\\_page\\_%'");
        return ['state' => $state, 'requests' => $requests, 'pages' => $pages];
    }

    public static function previewUninstall(array $args): array
    {
        $plan = self::uninstallPlan($args);
        $effect = SiteRules::uninstallEffect();
        return [
            'summary' => sprintf(
                'After this, deleting the plugin "%s" in wp-admin > Plugins permanently removes its data: %d stored quote request(s) with the visitors\' names, e-mail addresses and answers, and the Elho page settings of %d page(s). There is no undo; only a database backup brings it back. Nothing is deleted by this call itself.',
                SiteRules::NAME,
                $plan['requests'],
                $plan['pages']
            ),
            'deleted_at_uninstall' => $effect['deleted'],
            'kept_at_uninstall' => $effect['kept'],
            'switch_off_again' => 'set_elho_settings {changes: {delete_data_on_uninstall: false}} (no confirmation needed).',
        ];
    }

    public static function enableUninstall(array $args): array
    {
        $plan = self::uninstallPlan($args);
        Support::pushSnapshot(self::SNAPSHOTS, $plan['state'], SiteRules::UNINSTALL_TOOL);
        Plugin::storeDeletePreference(true);
        $now = Plugin::siteState();
        return [
            'delete_data_on_uninstall' => $now[SiteRules::UNINSTALL],
            'verified' => $now[SiteRules::UNINSTALL] === true,
            'note' => 'Uninstalling the plugin now deletes its data. Nothing was deleted by this call.',
            'switch_off_again' => 'set_elho_settings {changes: {delete_data_on_uninstall: false}}.',
            'state_hash' => SiteRules::hash($now),
        ];
    }

    // --------------------------------------------------------------------------------------------------------- code

    /** @throws ToolException */
    private static function needAdmin(): void
    {
        if (!current_user_can('manage_options') || !current_user_can('unfiltered_html')) {
            throw new ToolException('Code that runs on the front end needs both the manage_options and the unfiltered_html capability, like set_site_code.');
        }
    }

    /** set_elho_code: with post_id the code fields of a page, without it the plugin's site-wide head code. */
    public static function setCode(array $args): array
    {
        Plugin::requireActive();
        self::needAdmin();
        StrictFlag::onlyArgs($args, ['post_id', 'head', 'body_open', 'footer', 'dry_run', 'expected_state_hash']);
        if (isset($args['post_id'])) {
            return ElhoPages::setCode($args);
        }
        foreach (['body_open', 'footer'] as $argument) {
            if (array_key_exists($argument, $args) && $args[$argument] !== null) {
                throw new ToolException('Without post_id only "head" can be set: the plugin has site-wide code for the head only. For site-wide code after <body> or before </body> use set_site_code.');
            }
        }
        $changes = ElhoPages::codeChanges($args, ['head']);
        $extra = ['prints_on' => 'every page that has no Elho head code of its own'];
        $snippets = [];
        foreach (SiteCode::stored() as $snippet) {
            if (!empty($snippet['enabled']) && ($snippet['scope'] ?? 'site') === 'site') {
                $snippets[] = (string) ($snippet['id'] ?? '');
            }
        }
        $report = self::write($changes, StrictFlag::arg($args, 'dry_run'), $args['expected_state_hash'] ?? null, 'set_elho_code', $extra);
        if ((string) $changes['head_code'] !== '' && $snippets !== []) {
            $report['warnings'][] = 'Site-wide site code snippets of this server already print on every page (' . implode(', ', $snippets) . '): make sure the same script is not in both places.';
        }
        return $report;
    }

    /** restore_elho_code: with post_id the code fields of a page snapshot, without it the head code of a settings snapshot. */
    public static function restoreCode(array $args): array
    {
        Plugin::requireActive();
        self::needAdmin();
        StrictFlag::onlyArgs($args, ['post_id', 'index', 'dry_run', 'expected_state_hash']);
        if (isset($args['post_id'])) {
            return ElhoPages::restoreCode($args);
        }
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $snapshot = Support::snapshot(self::SNAPSHOTS, $args['index'] ?? null, self::READ_TOOL);
        $state = Plugin::siteState();
        $code = isset($snapshot['head_code']) && is_string($snapshot['head_code']) ? $snapshot['head_code'] : '';
        $extra = ['restoring_index' => (int) $args['index']];
        if ($code === (string) $state['head_code']) {
            return ['dry_run' => $dryRun, 'will_change' => new \stdClass()] + $extra + ['note' => 'Nothing to do: the head code already equals this snapshot.', 'state_hash' => SiteRules::hash($state)];
        }
        if ($code !== '') {
            try {
                SiteCodeRules::checkContent($code);
            } catch (\InvalidArgumentException $e) {
                throw new ToolException('This snapshot cannot be put back: its head code is not accepted by the site code rules (' . $e->getMessage() . ').');
            }
        }
        return self::write(['head_code' => $code], $dryRun, $args['expected_state_hash'] ?? null, 'restore_elho_code ' . (int) $args['index'], $extra);
    }
}
