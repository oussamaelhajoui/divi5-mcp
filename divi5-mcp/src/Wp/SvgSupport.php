<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Media\SvgScan;
use Divi5Mcp\Media\SvgSupportRules;
use Divi5Mcp\Site\RingBuffer;
use Divi5Mcp\Tools\MediaTools;

/**
 * The SVG Support plugin (svg-support): its settings and an audit of the SVG files in the media library. Settings are
 * written the way its settings screen saves them: the values its form posts, through its own sanitize callback, into
 * the option bodhi_svgs_settings. Changes that make uploads less safe only go through the confirmed tool.
 */
final class SvgSupport
{
    const SNAPSHOTS = 'divi5_mcp_svg_support_snapshots';
    const READ_TOOL = 'get_svg_support_settings';
    const WEAKEN_TOOL = 'weaken_svg_support_settings';
    const SCAN_FILES = 200;
    /** Folder names of other SVG upload plugins that are recognised by name only. */
    const OTHER_PLUGINS = ['safe-svg' => 'Safe SVG', 'easy-svg' => 'Easy SVG Support'];

    /** Version of the active SVG Support plugin, or null. */
    public static function version(): ?string
    {
        return defined('BODHI_SVGS_VERSION') && function_exists('bodhi_svgs_upload_mimes') ? (string) constant('BODHI_SVGS_VERSION') : null;
    }

    public static function missingMessage(): string
    {
        return 'The plugin "SVG Support" (svg-support) is not active on this site, so it has no settings to read or change. To get it: install_plugin {"slug": "svg-support"}, then activate_plugin (plugins group, switched off by default; an administrator enables it in wp-admin > Settings > Divi 5 MCP). Or install it in wp-admin > Plugins. audit_svg works without it.';
    }

    /** @throws ToolException */
    private static function requireActive(): void
    {
        if (self::version() === null) {
            throw new ToolException(self::missingMessage());
        }
    }

    /** @return array<string, mixed> */
    private static function state(): array
    {
        return SvgSupportRules::fromOption(get_option(SvgSupportRules::OPTION, []));
    }

    /** @return string[] */
    private static function roles(): array
    {
        $roles = function_exists('wp_roles') ? array_keys((array) wp_roles()->roles) : [];
        return array_values(array_map('strval', $roles));
    }

    /** @return array<int, array<string, mixed>> */
    private static function history(): array
    {
        $stored = get_option(self::SNAPSHOTS, []);
        return is_array($stored) ? array_values($stored) : [];
    }

    private static function snapshotList(): array
    {
        $out = [];
        foreach (self::history() as $i => $entry) {
            $out[] = [
                'index' => $i,
                'time' => gmdate('Y-m-d H:i', (int) ($entry['time'] ?? 0)) . ' UTC',
                'user_login' => (string) ($entry['user_login'] ?? ''),
                'source' => (string) ($entry['source'] ?? ''),
            ];
        }
        return $out;
    }

    /** @throws ToolException */
    private static function assertHash($expected, string $actual): void
    {
        if (!is_string($expected) || $expected === '') {
            throw new ToolException(sprintf('Pass expected_state_hash (state_hash from your latest %s call), so an outdated view cannot overwrite newer settings. Current: %s.', self::READ_TOOL, $actual));
        }
        if ($expected !== $actual) {
            throw new ToolException(sprintf('The settings changed since you read them (expected %s, now %s). Call %s again and retry.', $expected, $actual, self::READ_TOOL));
        }
    }

    public static function read(array $args): array
    {
        $version = self::version();
        if ($version === null) {
            return ['active' => false, 'note' => self::missingMessage()];
        }
        $values = self::state();
        return [
            'active' => true,
            'version' => $version,
            'settings' => SvgSupportRules::describe($values),
            'weak_now' => SvgSupportRules::weakNow($values),
            'roles_on_this_site' => self::roles(),
            'svg_upload_allowed_for_connected_user' => MediaTools::svgAllowed(),
            'state_hash' => SvgSupportRules::hash($values),
            'snapshots' => self::snapshotList(),
            'next_step' => 'set_svg_support_settings {changes, dry_run: true} first. Letting a role skip sanitising, letting a non-administrator role upload, or switching front-end sanitising off only goes through ' . self::WEAKEN_TOOL . ' (two-step confirmation). audit_svg checks the files already in the media library.',
        ];
    }

    /**
     * Saves the merged values like the plugin's settings screen and reads them back.
     *
     * @param array<string, mixed> $changes validated values
     */
    private static function write(array $changes, bool $dryRun, $expectedHash, string $source, array $extra = []): array
    {
        $before = self::state();
        $diff = SvgSupportRules::diff($before, $changes);
        $report = [
            'dry_run' => $dryRun,
            'will_change' => $diff === [] ? new \stdClass() : $diff,
            'already_set' => array_values(array_diff(array_keys($changes), array_keys($diff))),
        ] + $extra;
        if ($dryRun) {
            return $report + ['state_hash' => SvgSupportRules::hash($before), 'next_step' => 'Nothing was changed. Show this to the user; call again without dry_run and with expected_state_hash to apply.'];
        }
        self::assertHash($expectedHash, SvgSupportRules::hash($before));
        if ($diff === []) {
            return $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => SvgSupportRules::hash($before)];
        }
        $user = wp_get_current_user();
        update_option(self::SNAPSHOTS, RingBuffer::push(self::history(), ['state' => $before, 'time' => time(), 'user_login' => (string) $user->user_login, 'source' => $source]), false);

        $post = SvgSupportRules::formPost(array_merge($before, $changes));
        // The same two steps as the plugin's own save (bodhi_svgs_autosave_settings).
        $clean = function_exists('bodhi_svgs_settings_sanitize')
            ? call_user_func('bodhi_svgs_settings_sanitize', map_deep($post, 'sanitize_text_field'))
            : SvgSupportRules::sanitizeLikePlugin($post);
        update_option(SvgSupportRules::OPTION, $clean);
        // The plugin reads its settings into this global when WordPress starts; keep the rest of this request in step.
        $GLOBALS['bodhi_svgs_options'] = $clean;

        $after = self::state();
        $verified = [];
        foreach ($diff as $key => $change) {
            $verified[$key] = ($after[$key] ?? null) === $change['to'];
        }
        return $report + [
            'verified' => $verified,
            'takes_effect' => 'From the next request (the plugin reads its settings when WordPress starts).',
            'snapshot_index' => 0,
            'undo' => 'restore_svg_support_settings {"index": 0, "expected_state_hash": ...} puts the settings back.',
            'state_hash' => SvgSupportRules::hash($after),
        ];
    }

    public static function set(array $args): array
    {
        self::requireActive();
        StrictFlag::onlyArgs($args, ['changes', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $changes = SvgSupportRules::validate($args['changes'] ?? null, self::roles());
        $weak = SvgSupportRules::weakening(self::state(), $changes);
        if ($weak !== []) {
            throw new ToolException('Refused, nothing was changed: ' . implode(' ', $weak) . ' ' . SvgSupportRules::WHY_DANGEROUS . ' If the site owner really wants this, use ' . self::WEAKEN_TOOL . ' with only these settings (it shows a preview and needs their go-ahead); send the other changes here without them.');
        }
        return self::write($changes, $dryRun, $args['expected_state_hash'] ?? null, 'set_svg_support_settings');
    }

    /**
     * Arguments of the confirmed tool: only the three settings that can weaken upload safety, and only when they do.
     *
     * @return array{changes: array<string, mixed>, weak: array<string, string>, before: array<string, mixed>}
     * @throws ToolException
     */
    private static function weakenInput(array $args): array
    {
        self::requireActive();
        StrictFlag::onlyArgs($args, ['changes', 'expected_state_hash']);
        $changes = SvgSupportRules::validate($args['changes'] ?? null, self::roles());
        $allowed = ['upload_roles', 'unsanitized_upload_roles', 'sanitize_front_end'];
        $other = array_values(array_diff(array_keys($changes), $allowed));
        if ($other !== []) {
            throw new ToolException(sprintf('%s only takes %s; change %s with set_svg_support_settings.', self::WEAKEN_TOOL, implode(', ', $allowed), implode(', ', $other)));
        }
        $before = self::state();
        self::assertHash($args['expected_state_hash'] ?? null, SvgSupportRules::hash($before));
        $weak = SvgSupportRules::weakening($before, $changes);
        if ($weak === []) {
            throw new ToolException('These changes do not make SVG uploads less safe, so they need no confirmation: use set_svg_support_settings.');
        }
        return ['changes' => $changes, 'weak' => $weak, 'before' => $before];
    }

    /** Preview of the confirmed tool: what gets weaker and why that is dangerous. */
    public static function weakenPreview(array $args): array
    {
        $input = self::weakenInput($args);
        return [
            'summary' => 'Make SVG uploads LESS SAFE on this site: ' . implode(' ', $input['weak']),
            'why_dangerous' => SvgSupportRules::WHY_DANGEROUS,
            'will_change' => SvgSupportRules::diff($input['before'], $input['changes']),
            'safer_alternative' => 'Keep these settings as they are; let an administrator upload the SVG, or import it with import_media (it only accepts plain SVG graphics).',
            'undo' => 'restore_svg_support_settings {"index": 0} after the change.',
        ];
    }

    public static function weaken(array $args): array
    {
        $input = self::weakenInput($args);
        return self::write($input['changes'], false, $args['expected_state_hash'] ?? null, self::WEAKEN_TOOL, [
            'weakened' => $input['weak'],
            'warning' => SvgSupportRules::WHY_DANGEROUS . ' Run audit_svg after SVG files were uploaded under these settings.',
        ]);
    }

    public static function restore(array $args): array
    {
        self::requireActive();
        StrictFlag::onlyArgs($args, ['index', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $index = $args['index'] ?? null;
        if (!is_int($index) || $index < 0) {
            throw new ToolException('"index" must be a snapshot number (0 = newest); ' . self::READ_TOOL . ' lists them under "snapshots".');
        }
        $entry = RingBuffer::get(self::history(), $index);
        if ($entry === null || !is_array($entry['state'] ?? null)) {
            throw new ToolException(sprintf('No snapshot %d; there are %d (0 = newest). %s lists them.', $index, count(self::history()), self::READ_TOOL));
        }
        $roles = self::roles();
        $changes = [];
        foreach (SvgSupportRules::fromOption(SvgSupportRules::sanitizeLikePlugin(SvgSupportRules::formPost($entry['state']))) as $key => $value) {
            // A role that no longer exists is not brought back.
            $changes[$key] = is_array($value) ? array_values(array_intersect($value, $roles)) : $value;
        }
        $extra = ['restoring_index' => $index];
        $weak = SvgSupportRules::weakening(self::state(), $changes);
        if ($weak !== []) {
            foreach (array_keys($weak) as $key) {
                unset($changes[$key]);
            }
            $extra['not_restored'] = $weak;
            $extra['not_restored_note'] = 'That snapshot is less safe than the current settings on these points; a restore never weakens upload safety. ' . self::WEAKEN_TOOL . ' can set them after the owner confirmed.';
        }
        return self::write($changes, $dryRun, $args['expected_state_hash'] ?? null, 'restore_svg_support_settings ' . $index, $extra);
    }

    // ---------------------------------------------------------------- audit

    /** @return array<string, string> folder => name of the other SVG plugins that are active */
    private static function otherPlugins(): array
    {
        $active = (array) get_option('active_plugins', []);
        if (is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        $found = [];
        foreach ($active as $file) {
            $folder = is_string($file) && strpos($file, '/') !== false ? substr($file, 0, (int) strpos($file, '/')) : '';
            if (isset(self::OTHER_PLUGINS[$folder])) {
                $found[$folder] = self::OTHER_PLUGINS[$folder];
            }
        }
        return $found;
    }

    public static function audit(array $args): array
    {
        StrictFlag::onlyArgs($args, []);
        $version = self::version();
        $others = self::otherPlugins();
        $allowed = MediaTools::svgAllowed();
        $plugin = [
            'svg_support' => $version !== null ? ['active' => true, 'version' => $version] : ['active' => false],
            'other_svg_plugins_active' => array_values($others),
            'svg_upload_allowed_for_connected_user' => $allowed,
        ];
        $advice = [];
        if ($version !== null) {
            $values = self::state();
            $plugin['who_may_upload'] = $values['upload_roles'] === [] ? 'nobody' : 'roles: ' . implode(', ', $values['upload_roles']) . ' (with the upload_files capability)';
            $plugin['sanitize_on_upload'] = $values['unsanitized_upload_roles'] === [] ? 'every upload is sanitised' : 'NOT sanitised for roles: ' . implode(', ', $values['unsanitized_upload_roles']);
            $plugin['sanitize_front_end'] = $values['sanitize_front_end'];
            $plugin['inline_rendering'] = $values['advanced_mode'];
            foreach (SvgSupportRules::weakNow($values) as $weak) {
                $advice[] = $weak . ' Fix with set_svg_support_settings.';
            }
        } elseif ($others !== []) {
            $plugin['note'] = 'Sanitising and upload roles are only read for SVG Support; for ' . implode(', ', $others) . ' check its own settings in wp-admin.';
        } elseif ($allowed) {
            $plugin['note'] = 'WordPress allows SVG uploads for the connected user, but no SVG plugin this tool knows is active: a theme, a snippet or another plugin allows them. Whether uploads are sanitised is unknown.';
            $advice[] = 'Find out what allows SVG uploads and whether it sanitises them; an SVG plugin that sanitises (SVG Support, Safe SVG) is the safer way.';
        } else {
            $plugin['note'] = 'SVG uploads are not allowed on this site (no SVG plugin is active). import_media refuses SVG files until one is.';
        }

        $ids = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/svg+xml', 'numberposts' => self::SCAN_FILES + 1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'DESC', 'suppress_filters' => true]);
        $ids = array_map('intval', (array) $ids);
        $more = count($ids) > self::SCAN_FILES;
        $ids = array_slice($ids, 0, self::SCAN_FILES);
        $totals = ['clean' => 0, 'review' => 0, 'dangerous' => 0, 'not_scanned' => 0];
        $files = [];
        foreach ($ids as $id) {
            $path = get_attached_file($id);
            $name = is_string($path) && $path !== '' ? basename($path) : '(no file)';
            if (!is_string($path) || !is_file($path) || !is_readable($path)) {
                $totals['not_scanned']++;
                $files[] = ['attachment_id' => $id, 'file' => $name, 'verdict' => 'not_scanned', 'reason' => 'The file is missing or not readable.'];
                continue;
            }
            $size = (int) filesize($path);
            // One byte over the cap is enough to know the file is too large; a gzip file is known by its first bytes.
            $bytes = (string) file_get_contents($path, false, null, 0, SvgScan::MAX_BYTES + 1);
            $result = SvgScan::scan($bytes);
            if (!$result['scanned']) {
                $totals['not_scanned']++;
                $files[] = ['attachment_id' => $id, 'file' => $name, 'bytes' => $size, 'verdict' => 'not_scanned', 'reason' => $result['reason']];
                continue;
            }
            $totals[$result['verdict']]++;
            if ($result['verdict'] !== 'clean' || !$result['well_formed']) {
                $files[] = ['attachment_id' => $id, 'file' => $name, 'bytes' => $size, 'verdict' => $result['verdict'], 'well_formed_xml' => $result['well_formed'], 'findings' => $result['findings']];
            }
        }
        if ($totals['dangerous'] > 0) {
            $advice[] = 'Files with verdict "dangerous" can run script or load HTML when opened: show the list to the owner; replace each with a plain export (import_media only accepts plain SVG graphics) and remove the old one with trash_media once nothing uses it.';
        }
        if ($totals['not_scanned'] > 0) {
            $advice[] = 'Files that were not scanned (gzip .svgz, larger than 1 MB, unreadable) are unknown, not safe: replace them with a plain .svg.';
        }
        return [
            'svg_plugin' => $plugin,
            'media_library' => [
                'svg_files_scanned' => count($ids),
                'more_files_not_scanned' => $more,
                'clean' => $totals['clean'],
                'review' => $totals['review'],
                'dangerous' => $totals['dangerous'],
                'not_scanned' => $totals['not_scanned'],
                'files_with_findings' => $files,
            ],
            'advice' => $advice,
            'notes' => [
                'Only file names, sizes and what kind of thing was found are reported, never file content. The scan is on the suspicious side: "review" (links or references to other addresses) is often harmless.',
                'At most ' . self::SCAN_FILES . ' files (newest first), each up to 1 MB. Files are read, never executed or fetched.',
            ],
        ];
    }
}
