<?php
namespace Divi5Mcp\Wp\Tracking;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Tracking\SiteKitRules;
use Divi5Mcp\Wp\CacheService;

/**
 * Site Kit by Google: status, and get / set / restore of the settings that need no Google authorisation. Options are
 * read and written through Site Kit's own storage classes (so its sanitizers, defaults and network mode apply);
 * credentials, tokens and the Google profile are only ever asked "is there one", never read into an answer.
 */
final class SiteKit
{
    const SNAPSHOTS = 'divi5_mcp_sitekit_snapshots';
    const NAME = 'Site Kit by Google (google-site-kit)';
    const SLUG = 'google-site-kit';

    public static function version(): ?string
    {
        return defined('GOOGLESITEKIT_VERSION') && class_exists('Google\\Site_Kit\\Plugin') ? (string) constant('GOOGLESITEKIT_VERSION') : null;
    }

    /** Site Kit's Context object, or null when its classes are not as expected. */
    private static function context()
    {
        try {
            $plugin = \Google\Site_Kit\Plugin::instance();
            return is_object($plugin) && method_exists($plugin, 'context') ? $plugin->context() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Site Kit's Options storage (site options in network mode), or null. */
    private static function storage()
    {
        $context = self::context();
        try {
            return $context !== null && class_exists('Google\\Site_Kit\\Core\\Storage\\Options') ? new \Google\Site_Kit\Core\Storage\Options($context) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function option(string $name)
    {
        $storage = self::storage();
        return $storage !== null ? $storage->get($name) : get_option($name);
    }

    private static function setOption(string $name, $value): void
    {
        $storage = self::storage();
        if ($storage !== null) {
            $storage->set($name, $value);
        } else {
            update_option($name, $value);
        }
    }

    private static function userStorage(int $userId)
    {
        $context = self::context();
        try {
            return $context !== null && class_exists('Google\\Site_Kit\\Core\\Storage\\User_Options') ? new \Google\Site_Kit\Core\Storage\User_Options($context, $userId) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return string[] */
    public static function activeModules(): array
    {
        return SiteKitRules::activeModules(self::option(SiteKitRules::ACTIVE_MODULES_OPTION), self::option(SiteKitRules::LEGACY_ACTIVE_MODULES_OPTION));
    }

    public static function moduleSettings(string $slug): array
    {
        $option = SiteKitRules::MODULES[$slug][1] ?? null;
        $stored = $option === null ? [] : self::option($option);
        return is_array($stored) ? $stored : [];
    }

    /** Whether Site Kit holds site credentials (its "setup complete"); the credentials themselves are not read here. */
    private static function setupComplete(): bool
    {
        try {
            $storage = self::storage();
            if ($storage !== null && class_exists('Google\\Site_Kit\\Core\\Authentication\\Credentials') && class_exists('Google\\Site_Kit\\Core\\Storage\\Encrypted_Options')) {
                $credentials = new \Google\Site_Kit\Core\Authentication\Credentials(new \Google\Site_Kit\Core\Storage\Encrypted_Options($storage));
                return $credentials->has() && (bool) apply_filters('googlesitekit_setup_complete', true);
            }
        } catch (\Throwable $e) {
            // fall through
        }
        return !empty(get_option('googlesitekit_credentials'));
    }

    /** Whether this WordPress user has connected a Google account in Site Kit (a stored token exists). */
    private static function userConnected(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        try {
            $storage = self::userStorage($userId);
            if ($storage !== null && class_exists('Google\\Site_Kit\\Core\\Authentication\\Token')) {
                return (new \Google\Site_Kit\Core\Authentication\Token($storage))->has();
            }
        } catch (\Throwable $e) {
            // fall through
        }
        return !empty(get_user_option('googlesitekit_access_token', $userId));
    }

    /** The environment type that makes Site Kit print no tags, or null when it prints. */
    public static function blockedEnvironment(): ?string
    {
        if (!function_exists('wp_get_environment_type')) {
            return null;
        }
        $allowed = apply_filters('googlesitekit_allowed_tag_environment_types', ['production']);
        $type = (string) wp_get_environment_type();
        return in_array($type, is_array($allowed) ? $allowed : ['production'], true) ? null : $type;
    }

    private static function consentMode(): array
    {
        $stored = self::option('googlesitekit_consent_mode');
        $stored = is_array($stored) ? $stored : [];
        return ['enabled' => !empty($stored['enabled']), 'regions' => array_values(array_map('strval', (array) ($stored['regions'] ?? [])))];
    }

    /** get_tracking_status: the Site Kit part. */
    public static function status(): array
    {
        $version = self::version();
        if ($version === null) {
            return ['active' => false];
        }
        $active = self::activeModules();
        $modules = [];
        foreach (SiteKitRules::MODULES as $slug => $def) {
            $isActive = in_array($slug, $active, true);
            $entry = ['name' => $def[0], 'active' => $isActive];
            if ($isActive) {
                $settings = self::moduleSettings($slug);
                $entry['connected'] = SiteKitRules::connected($slug, $settings);
                if ($def[4] !== []) {
                    $entry['settings'] = Support::map(SiteKitRules::publicSettings($slug, $settings));
                }
            }
            $modules[$slug] = $entry;
        }
        foreach (array_diff($active, array_keys(SiteKitRules::MODULES)) as $slug) {
            $modules[$slug] = ['name' => $slug, 'active' => true, 'note' => 'A module this version of the tools does not know; its settings are not shown.'];
        }
        $conversion = self::option('googlesitekit_conversion_tracking');
        $blocked = self::blockedEnvironment();
        return [
            'active' => true,
            'version' => $version,
            'setup_complete' => self::setupComplete(),
            'connected_account' => self::userConnected(get_current_user_id()),
            'connected_account_note' => 'true = the WordPress user these tools run as has signed in to Google in Site Kit. The Google account itself is never shown.',
            'any_administrator_connected' => (bool) self::option('googlesitekit_has_connected_admins'),
            'prints_tags_here' => $blocked === null,
            'prints_tags_note' => $blocked === null ? 'Site Kit prints its tags on this site (environment type "production" or allowed by a filter).' : 'Site Kit prints NO tags here: WordPress reports the environment type "' . $blocked . '" and Site Kit only prints on "production".',
            'modules' => $modules,
            'consent_mode' => self::consentMode(),
            'conversion_tracking' => ['enabled' => is_array($conversion) && !empty($conversion['enabled'])],
            'admin_bar_menu_enabled' => (bool) self::option('googlesitekit_admin_bar_menu_enabled'),
            'enhanced_measurement' => 'Not stored on the site: Site Kit reads it from Google when the owner opens its settings.',
        ];
    }

    /** What the audit needs, or null when Site Kit is not active. */
    public static function auditInput(): ?array
    {
        if (self::version() === null) {
            return null;
        }
        $active = self::activeModules();
        $ga = in_array('analytics-4', $active, true) ? self::moduleSettings('analytics-4') : [];
        $gtm = in_array('tagmanager', $active, true) ? self::moduleSettings('tagmanager') : [];
        return [
            'ga4_id' => !empty($ga['measurementID']) ? (string) $ga['measurementID'] : null,
            'ga4_snippet' => !empty($ga['useSnippet']),
            'gtm_id' => !empty($gtm['containerID']) ? (string) $gtm['containerID'] : null,
            'gtm_snippet' => !empty($gtm['useSnippet']),
            'consent_mode' => self::consentMode()['enabled'],
            'tracking_disabled' => array_values(array_map('strval', (array) ($ga['trackingDisabled'] ?? []))),
            'blocked_environment' => self::blockedEnvironment(),
        ];
    }

    // ------------------------------------------------------------------------------------------- settable settings

    /**
     * @return array{values: array<string, mixed>, unavailable: array<string, string>} values of the settable settings;
     *         a setting of a module that is not active is listed under unavailable with the reason
     */
    public static function state(): array
    {
        $active = self::activeModules();
        $values = [];
        $unavailable = [];
        foreach (SiteKitRules::SETTABLE as $key => $def) {
            $parts = explode(':', $def[1]);
            if ($parts[0] === 'module') {
                if (!in_array($parts[1], $active, true)) {
                    $unavailable[$key] = 'The ' . SiteKitRules::MODULES[$parts[1]][0] . ' module is not active in Site Kit; the owner connects it in wp-admin > Site Kit > Settings > Connect More Services.';
                    continue;
                }
                $raw = self::moduleSettings($parts[1])[$parts[2]] ?? null;
            } elseif ($parts[0] === 'option') {
                $stored = self::option($parts[1]);
                $raw = $parts[2] === '' ? $stored : (is_array($stored) ? ($stored[$parts[2]] ?? null) : null);
            } else {
                $storage = self::userStorage(get_current_user_id());
                $raw = $storage !== null ? $storage->get($parts[1]) : get_user_option($parts[1], get_current_user_id());
            }
            $values[$key] = SiteKitRules::normalize($key, $raw);
        }
        return ['values' => $values, 'unavailable' => $unavailable];
    }

    private static function apply(string $key, $value): void
    {
        $parts = explode(':', SiteKitRules::SETTABLE[$key][1]);
        if ($parts[0] === 'module') {
            // The same as Site Kit's Module_Settings::merge(): the full stored settings with one key replaced.
            $option = SiteKitRules::MODULES[$parts[1]][1];
            $settings = self::option($option);
            $settings = is_array($settings) ? $settings : [];
            $settings[$parts[2]] = $value;
            self::setOption($option, $settings);
        } elseif ($parts[0] === 'option') {
            if ($parts[2] === '') {
                self::setOption($parts[1], $value);
                return;
            }
            $stored = self::option($parts[1]);
            $stored = is_array($stored) ? $stored : [];
            $stored[$parts[2]] = $value;
            self::setOption($parts[1], $stored);
        } else {
            $storage = self::userStorage(get_current_user_id());
            if ($storage !== null) {
                $storage->set($parts[1], $value);
            } else {
                update_user_option(get_current_user_id(), $parts[1], $value);
            }
        }
    }

    public static function read(array $args): array
    {
        $version = self::version();
        if ($version === null) {
            return ['active' => false, 'note' => Support::missing(self::NAME, self::SLUG)->getMessage()];
        }
        $state = self::state();
        $settings = [];
        foreach (SiteKitRules::SETTABLE as $key => $def) {
            $settings[$key] = isset($state['unavailable'][$key])
                ? ['available' => false, 'why_not' => $state['unavailable'][$key], 'what' => $def[2]]
                : ['available' => true, 'value' => $state['values'][$key], 'what' => $def[2]];
        }
        return [
            'active' => true,
            'version' => $version,
            'setup_complete' => self::setupComplete(),
            'settings' => $settings,
            'not_settable' => SiteKitRules::NOT_SETTABLE,
            'state_hash' => SiteKitRules::hash($state['values']),
            'snapshots' => Support::snapshotList(self::SNAPSHOTS),
            'next_step' => 'get_tracking_status shows the modules and IDs; audit_tracking finds double tags. Change with set_site_kit_settings {"changes": {...}, "dry_run": true} first.',
        ];
    }

    /** @param array<string, mixed> $changes validated */
    private static function write(array $changes, bool $dryRun, $expectedHash, string $source, array $extra = []): array
    {
        $before = self::state();
        $refused = [];
        foreach (array_keys($changes) as $key) {
            if (isset($before['unavailable'][$key])) {
                $refused[] = $key . ': ' . $before['unavailable'][$key];
            }
        }
        if ($refused !== []) {
            throw new ToolException('Refused, nothing was changed. ' . implode(' ', $refused));
        }
        $diff = SiteKitRules::diff($before['values'], $changes);
        $warnings = [];
        if (isset($diff['analytics_use_snippet']) && $diff['analytics_use_snippet']['to'] === false) {
            $warnings[] = 'analytics_use_snippet: Site Kit stops printing the Google tag. Analytics only keeps receiving data if Tag Manager or another snippet sends to the same measurement ID.';
        }
        if (isset($diff['tagmanager_use_snippet']) && $diff['tagmanager_use_snippet']['to'] === false) {
            $warnings[] = 'tagmanager_use_snippet: Site Kit stops printing the container. Make sure something else loads it (GTM4WP or a site code snippet), or every tag in it stops.';
        }
        if (isset($diff['consent_mode_enabled']) && $diff['consent_mode_enabled']['to'] === true) {
            $warnings[] = 'consent_mode_enabled: in the listed regions Google tags start with every consent type denied. Without a consent tool that reports the choice (through the WP Consent API), Analytics there only gets modelled, cookieless data.';
        }
        $hash = SiteKitRules::hash($before['values']);
        $report = [
            'dry_run' => $dryRun,
            'will_change' => Support::map($diff),
            'already_set' => array_values(array_diff(array_keys($changes), array_keys($diff))),
            'warnings' => $warnings,
        ] + $extra;
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Show this to the user; call again without dry_run and with expected_state_hash to apply.'];
        }
        Support::assertHash($expectedHash, $hash, 'get_site_kit_settings');
        if ($diff === []) {
            return $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => $hash];
        }
        Support::pushSnapshot(self::SNAPSHOTS, $before['values'], $source);
        $failed = [];
        foreach ($diff as $key => $change) {
            try {
                self::apply($key, $change['to']);
            } catch (\Throwable $e) {
                $failed[$key] = 'Site Kit raised ' . get_class($e);
            }
        }
        $purge = CacheService::purge(['everything' => true]);
        $after = self::state();
        $verified = [];
        foreach ($diff as $key => $change) {
            $verified[$key] = !isset($failed[$key]) && array_key_exists($key, $after['values']) && $after['values'][$key] === SiteKitRules::normalize($key, $change['to']);
        }
        return $report + [
            'verified' => $verified,
            'failed' => Support::map($failed),
            'purge' => ['purged' => $purge['purged'], 'requested' => $purge['requested'], 'skipped' => $purge['skipped']],
            'check_now' => 'audit_tracking: it reads the front page as a visitor and shows which tags are really there.',
            'snapshot_index' => 0,
            'undo' => 'restore_site_kit_settings {"index": 0, "expected_state_hash": ...} puts these settings back.',
            'state_hash' => SiteKitRules::hash($after['values']),
        ];
    }

    private static function requireActive(): void
    {
        if (self::version() === null) {
            throw Support::missing(self::NAME, self::SLUG);
        }
    }

    public static function set(array $args): array
    {
        self::requireActive();
        Support::onlyArgs($args, ['changes', 'dry_run', 'expected_state_hash']);
        return self::write(SiteKitRules::validateChanges($args['changes'] ?? null), Support::flag($args, 'dry_run'), $args['expected_state_hash'] ?? null, 'set_site_kit_settings');
    }

    public static function restore(array $args): array
    {
        self::requireActive();
        Support::onlyArgs($args, ['index', 'dry_run', 'expected_state_hash']);
        $snapshot = Support::snapshot(self::SNAPSHOTS, $args['index'] ?? null, 'get_site_kit_settings');
        $state = self::state();
        $changes = [];
        $skipped = [];
        foreach ($snapshot as $key => $value) {
            if (!isset(SiteKitRules::SETTABLE[$key])) {
                continue;
            }
            if (isset($state['unavailable'][$key])) {
                $skipped[] = $key . ' (' . $state['unavailable'][$key] . ')';
                continue;
            }
            if ($key === 'consent_mode_regions' && $value === []) {
                continue; // Site Kit does not store an empty region list
            }
            $changes[$key] = $value;
        }
        return self::write($changes, Support::flag($args, 'dry_run'), $args['expected_state_hash'] ?? null, 'restore_site_kit_settings ' . (int) $args['index'], ['restoring_index' => (int) $args['index'], 'not_restored' => $skipped]);
    }
}
