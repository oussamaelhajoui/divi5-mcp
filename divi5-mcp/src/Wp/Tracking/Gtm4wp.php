<?php
namespace Divi5Mcp\Wp\Tracking;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Tracking\GtmRules;
use Divi5Mcp\Wp\CacheService;

/**
 * GTM4WP (Google Tag Manager for WordPress) 2.x: status, and get / set / restore of its settings. The list of settings
 * is the plugin's own settings schema, and every write goes through its SettingsStore::save(), the code behind its
 * settings screen (its sanitizers decide what is stored). The environment parameters of a container are never shown.
 */
final class Gtm4wp
{
    const SNAPSHOTS = 'divi5_mcp_gtm4wp_snapshots';
    const NAME = 'GTM4WP (duracelltomi-google-tag-manager)';
    const SLUG = 'duracelltomi-google-tag-manager';
    const MAX_CHOICES = 40;

    public static function version(): ?string
    {
        return defined('GTM4WP_VERSION') ? (string) constant('GTM4WP_VERSION') : null;
    }

    /** The module registry of GTM4WP 2.x, or null (plugin missing, or the 1.x code base). */
    private static function registry()
    {
        try {
            if (!class_exists('GTM4WP\\Plugin') || !class_exists('GTM4WP\\Admin\\SettingsStore')) {
                return null;
            }
            $registry = \GTM4WP\Plugin::instance()->registry();
            return is_object($registry) ? $registry : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function store()
    {
        $registry = self::registry();
        return $registry === null ? null : new \GTM4WP\Admin\SettingsStore($registry);
    }

    /**
     * The plugin's settings schema as plain arrays.
     *
     * @return array<string, array{key: string, type: string, label: string, group: string, phase: string, choices: array, module: string, module_available: bool}>
     */
    private static function fields(): array
    {
        $registry = self::registry();
        $store = self::store();
        if ($registry === null || $store === null) {
            return [];
        }
        $out = [];
        foreach ($store->fields_by_module() as $moduleId => $fields) {
            $module = $registry->get((string) $moduleId);
            $available = $module === null || !method_exists($module, 'is_available') || (bool) $module->is_available();
            foreach ($fields as $field) {
                $out[(string) $field->key] = [
                    'key' => (string) $field->key,
                    'type' => (string) $field->type,
                    'label' => trim(wp_strip_all_tags((string) $field->label)),
                    'group' => (string) $field->group,
                    'phase' => (string) $field->phase,
                    'choices' => (array) $field->choices(),
                    'module' => (string) $moduleId,
                    'module_available' => $available,
                ];
            }
        }
        return $out;
    }

    /** @return array<string, mixed> raw stored values with the plugin's defaults */
    private static function values(): array
    {
        $store = self::store();
        return $store === null ? [] : (array) $store->current_values();
    }

    /**
     * @return array<string, mixed> key => comparable value, for every setting the tools may change
     */
    private static function state(?array $fields = null, ?array $values = null): array
    {
        $fields = $fields ?? self::fields();
        $values = $values ?? self::values();
        $out = [];
        foreach ($fields as $key => $field) {
            if (!isset(GtmRules::OWNER_ONLY[$key])) {
                $out[$key] = GtmRules::normalize($field, $values[$key] ?? null);
            }
        }
        return $out;
    }

    /** GTM4WP's own status report (containers, placement, whether the container code is printed), or null. */
    private static function report(): ?array
    {
        try {
            $registry = self::registry();
            if ($registry === null || !class_exists('GTM4WP\\Modules\\Container\\StatusReport')) {
                return null;
            }
            $options = new \GTM4WP\Options\Options($registry->defaults());
            return (new \GTM4WP\Modules\Container\StatusReport($options))->report();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function hardcoded(): bool
    {
        try {
            return class_exists('GTM4WP\\Modules\\Container\\HardcodedContainers') && \GTM4WP\Modules\Container\HardcodedContainers::is_active();
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function legacyNote(): string
    {
        return 'This is GTM4WP ' . self::version() . ', the 1.x code base. The settings tools need GTM4WP 2.0 or newer (PHP 8.0+): update the plugin, or change its settings in wp-admin > Settings > Google Tag Manager.';
    }

    /** get_tracking_status: the GTM4WP part. */
    public static function status(): array
    {
        $version = self::version();
        if ($version === null) {
            return ['active' => false];
        }
        if (self::registry() === null) {
            $stored = get_option('gtm4wp-options', []);
            $stored = is_array($stored) ? $stored : [];
            return [
                'active' => true,
                'version' => $version,
                'containers' => array_values(array_filter(array_map('trim', explode(',', (string) ($stored['gtm-code'] ?? ''))))),
                'placement' => GtmRules::placementName($stored[GtmRules::PLACEMENT] ?? 0),
                'data_layer_name' => trim((string) ($stored[GtmRules::DATA_LAYER] ?? '')) ?: 'dataLayer',
                'environment_parameters_configured' => !empty($stored['gtm-env-gtm-auth']) && !empty($stored['gtm-env-gtm-preview']),
                'note' => self::legacyNote(),
            ];
        }
        $fields = self::fields();
        $values = self::values();
        $state = self::state($fields, $values);
        $report = self::report();
        $modules = [];
        foreach ($fields as $key => $field) {
            if (isset(GtmRules::OWNER_ONLY[$key]) || $field['module'] === 'container') {
                continue;
            }
            $id = $field['module'];
            if (!isset($modules[$id])) {
                $modules[$id] = ['available' => $field['module_available'], 'on' => [], 'values' => []];
            }
            if ($field['type'] === 'checkbox') {
                if ($state[$key] === true) {
                    $modules[$id]['on'][] = $key;
                }
            } elseif ($state[$key] !== '' && $state[$key] !== [] && $state[$key] !== 0) {
                $modules[$id]['values'][$key] = $state[$key];
            }
        }
        foreach ($modules as $id => $module) {
            $modules[$id]['values'] = Support::map($module['values']);
        }
        $consent = [];
        foreach ($state as $key => $value) {
            if (strpos($key, GtmRules::CONSENT_MODE . '-') === 0) {
                $consent[substr($key, strlen(GtmRules::CONSENT_MODE) + 1)] = $value ? 'granted' : 'denied';
            }
        }
        $destinations = $values['gdm-destinations'] ?? [];
        return [
            'active' => true,
            'version' => $version,
            'containers' => GtmRules::publicContainers($values[GtmRules::CONTAINERS] ?? []),
            'containers_fixed_in_wp_config' => self::hardcoded(),
            'placement' => $state[GtmRules::PLACEMENT] ?? 'footer',
            'placement_note' => 'footer: head script plus noscript iframe in the footer; body_open_auto: iframe right after <body>; body_open_manual: the theme calls gtm4wp_the_gtm_tag(); off: data layer only, no container.',
            'container_code_output' => $report === null ? null : (bool) $report['container_code_output'],
            'suppressed_on_environment' => $report === null ? '' : (string) $report['suppressed_on_environment'],
            'data_layer_name' => $report === null ? 'dataLayer' : (string) $report['datalayer_name']['effective'],
            'load_early' => $state[GtmRules::LOAD_EARLY] ?? false,
            'production_only' => $state[GtmRules::PRODUCTION_ONLY] ?? false,
            'excluded_roles' => $state[GtmRules::EXCLUDED_ROLES] ?? [],
            'consent_mode' => ['enabled' => $state[GtmRules::CONSENT_MODE] ?? false, 'defaults' => Support::map($consent)],
            'modules' => Support::map($modules),
            'modules_note' => 'Per GTM4WP module: the switches that are on and the other values that are set. get_gtm_settings lists every setting with its label.',
            'google_data_manager' => ['destinations_configured' => is_array($destinations) && $destinations !== [], 'send_refunds' => !empty($values['gdm-send-refunds'])],
        ];
    }

    /** What the audit needs, or null when GTM4WP 2.x is not active. */
    public static function auditInput(): ?array
    {
        if (self::version() === null) {
            return null;
        }
        if (self::registry() === null) {
            $stored = get_option('gtm4wp-options', []);
            $stored = is_array($stored) ? $stored : [];
            $placement = GtmRules::placementName($stored[GtmRules::PLACEMENT] ?? 0);
            return [
                'containers' => array_values(array_filter(array_map('trim', explode(',', (string) ($stored['gtm-code'] ?? ''))))),
                'output' => $placement !== 'off',
                'placement' => $placement,
                'data_layer' => trim((string) ($stored[GtmRules::DATA_LAYER] ?? '')) ?: 'dataLayer',
                'consent_mode' => !empty($stored[GtmRules::CONSENT_MODE]),
                'excluded_roles' => array_values(array_filter(explode(',', (string) ($stored[GtmRules::EXCLUDED_ROLES] ?? '')))),
            ];
        }
        $state = self::state();
        $report = self::report();
        return [
            'containers' => array_column($state[GtmRules::CONTAINERS] ?? [], 'id'),
            'output' => $report !== null && $report['container_code_output'] && (bool) apply_filters('gtm4wp_output_container', true),
            'placement' => (string) ($state[GtmRules::PLACEMENT] ?? 'footer'),
            'data_layer' => $report === null ? 'dataLayer' : (string) $report['datalayer_name']['effective'],
            'consent_mode' => (bool) ($state[GtmRules::CONSENT_MODE] ?? false),
            'excluded_roles' => (array) ($state[GtmRules::EXCLUDED_ROLES] ?? []),
        ];
    }

    public static function read(array $args): array
    {
        $version = self::version();
        if ($version === null) {
            return ['active' => false, 'note' => Support::missing(self::NAME, self::SLUG)->getMessage()];
        }
        if (self::registry() === null) {
            return ['active' => true, 'version' => $version, 'settable' => false, 'note' => self::legacyNote()];
        }
        $fields = self::fields();
        $values = self::values();
        $state = self::state($fields, $values);
        $groups = [];
        foreach ($fields as $key => $field) {
            if (isset(GtmRules::OWNER_ONLY[$key]) || $key === GtmRules::CONTAINERS) {
                continue;
            }
            $entry = ['value' => $state[$key], 'type' => $field['type'], 'label' => $field['label']];
            if ($key === GtmRules::PLACEMENT) {
                $entry['choices'] = array_values(GtmRules::PLACEMENTS);
            } elseif ($field['choices'] !== []) {
                $choices = array_map('strval', array_keys($field['choices']));
                $entry['choices'] = array_slice($choices, 0, self::MAX_CHOICES);
                if (count($choices) > self::MAX_CHOICES) {
                    $entry['more_choices'] = count($choices) - self::MAX_CHOICES;
                }
            }
            if ($field['phase'] !== 'stable') {
                $entry['phase'] = $field['phase'];
            }
            if (isset(GtmRules::PERSONAL_DATA[$key])) {
                $entry['personal_data'] = GtmRules::PERSONAL_DATA[$key];
            }
            if (!$field['module_available']) {
                $entry['settable'] = false;
                $entry['why_not'] = 'The plugin this module works with is not active.';
            }
            $groups[$field['module']][$key] = $entry;
        }
        $ownerOnly = [];
        foreach (GtmRules::OWNER_ONLY as $key => $why) {
            $value = $values[$key] ?? null;
            $ownerOnly[$key] = ['configured' => !in_array($value, [null, '', [], false, 0, '0'], true), 'why' => $why];
        }
        return [
            'active' => true,
            'version' => $version,
            'settable' => true,
            'containers' => $state[GtmRules::CONTAINERS] ?? [],
            'containers_note' => self::hardcoded()
                ? 'The container list is fixed in wp-config.php (GTM4WP_HARDCODED_GTM_ID / _ENV_AUTH / _ENV_PREVIEW) and cannot be changed here.'
                : 'Change the list with set_gtm_settings {"containers": [{"id": "GTM-XXXXXXX"}]}. environment_configured says whether gtm_auth and gtm_preview are filled; their values are never shown and only the owner enters them in wp-admin.',
            'settings' => Support::map($groups),
            'owner_only' => $ownerOnly,
            'state_hash' => GtmRules::hash($state),
            'snapshots' => Support::snapshotList(self::SNAPSHOTS),
            'next_step' => 'set_gtm_settings {"changes": {key: value}, "dry_run": true} first; audit_tracking shows what the front page really loads.',
        ];
    }

    private static function requireSettable(): void
    {
        if (self::version() === null) {
            throw Support::missing(self::NAME, self::SLUG);
        }
        if (self::registry() === null) {
            throw new ToolException(self::legacyNote());
        }
    }

    /**
     * The common write path.
     *
     * @param array<string, mixed> $submit option key => value in the form GTM4WP's settings screen submits
     */
    private static function write(array $submit, bool $dryRun, $expectedHash, string $source, array $extra = []): array
    {
        $fields = self::fields();
        $before = self::state($fields);
        $expected = [];
        foreach ($submit as $key => $value) {
            $expected[$key] = GtmRules::normalize($fields[$key], $value);
        }
        $diff = [];
        foreach ($expected as $key => $value) {
            if ($before[$key] !== $value) {
                $diff[$key] = ['from' => $before[$key], 'to' => $value];
            }
        }
        $hash = GtmRules::hash($before);
        $report = [
            'dry_run' => $dryRun,
            'will_change' => Support::map($diff),
            'already_set' => array_values(array_diff(array_keys($submit), array_keys($diff))),
            'warnings' => GtmRules::warnings($diff),
        ] + $extra;
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Show this to the user; call again without dry_run and with expected_state_hash to apply.'];
        }
        Support::assertHash($expectedHash, $hash, 'get_gtm_settings');
        if ($diff === []) {
            return $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => $hash];
        }
        Support::pushSnapshot(self::SNAPSHOTS, $before, $source);
        $failed = [];
        try {
            $errors = (array) self::store()->save(array_intersect_key($submit, $diff));
            foreach ($errors as $key => $message) {
                $failed[(string) $key] = 'GTM4WP refused the value: ' . wp_strip_all_tags((string) $message);
            }
        } catch (\Throwable $e) {
            foreach (array_keys($diff) as $key) {
                $failed[$key] = 'GTM4WP raised ' . get_class($e);
            }
        }
        $purge = CacheService::purge(['everything' => true]);
        $after = self::state($fields);
        $verified = [];
        foreach ($diff as $key => $change) {
            $verified[$key] = !isset($failed[$key]) && $after[$key] === $change['to'];
        }
        return $report + [
            'verified' => $verified,
            'failed' => Support::map($failed),
            'purge' => ['purged' => $purge['purged'], 'requested' => $purge['requested'], 'skipped' => $purge['skipped']],
            'check_now' => 'audit_tracking reads the front page as a visitor and shows which containers are really loaded and where the noscript iframe sits.',
            'snapshot_index' => 0,
            'undo' => 'restore_gtm_settings {"index": 0, "expected_state_hash": ...} puts these settings back.',
            'state_hash' => GtmRules::hash($after),
        ];
    }

    /**
     * Validates {key: value} changes and an optional container list into what the settings screen would submit.
     *
     * @param mixed $changes
     * @param mixed $containers null = leave the container list alone
     * @return array<string, mixed>
     * @throws ToolException
     */
    private static function submission($changes, $containers): array
    {
        $fields = self::fields();
        if (is_object($changes)) {
            $changes = (array) $changes;
        }
        if ($changes !== null && !is_array($changes)) {
            throw new ToolException('"changes" must be an object {setting: value}; get_gtm_settings lists the settings.');
        }
        $submit = [];
        foreach ((array) $changes as $key => $value) {
            $key = (string) $key;
            if (isset(GtmRules::OWNER_ONLY[$key])) {
                throw new ToolException($key . ' is owner-only. ' . GtmRules::OWNER_ONLY[$key]);
            }
            if (in_array($key, ['gtm-env-gtm-auth', 'gtm-env-gtm-preview'], true)) {
                throw new ToolException('The environment parameters (gtm_auth, gtm_preview) are not set by this tool: the owner enters them in wp-admin > Settings > Google Tag Manager.');
            }
            if ($key === GtmRules::CONTAINERS || $key === 'gtm-code') {
                throw new ToolException('Change the container list with the "containers" argument: [{"id": "GTM-XXXXXXX"}].');
            }
            if (!isset($fields[$key])) {
                throw new ToolException(sprintf('GTM4WP %s has no setting "%s". get_gtm_settings lists every setting of the installed version.', (string) self::version(), $key));
            }
            if (!$fields[$key]['module_available']) {
                throw new ToolException(sprintf('"%s" belongs to the GTM4WP module "%s", whose plugin is not active on this site; it would have no effect.', $key, $fields[$key]['module']));
            }
            $submit[$key] = GtmRules::value($fields[$key], $value);
        }
        if ($containers !== null) {
            if (self::hardcoded()) {
                throw new ToolException('The container list is fixed in wp-config.php (GTM4WP_HARDCODED_GTM_ID / GTM4WP_HARDCODED_GTM_ENV_AUTH / GTM4WP_HARDCODED_GTM_ENV_PREVIEW); change it there.');
            }
            $submit[GtmRules::CONTAINERS] = GtmRules::containerRows($containers, self::values()[GtmRules::CONTAINERS] ?? []);
        }
        if ($submit === []) {
            throw new ToolException('Nothing to change: pass "changes" {setting: value} and/or "containers" [{"id": "GTM-XXXXXXX"}]. get_gtm_settings lists both.');
        }
        return $submit;
    }

    public static function set(array $args): array
    {
        self::requireSettable();
        Support::onlyArgs($args, ['changes', 'containers', 'dry_run', 'expected_state_hash']);
        $dryRun = Support::flag($args, 'dry_run');
        return self::write(self::submission($args['changes'] ?? null, $args['containers'] ?? null), $dryRun, $args['expected_state_hash'] ?? null, 'set_gtm_settings');
    }

    public static function restore(array $args): array
    {
        self::requireSettable();
        Support::onlyArgs($args, ['index', 'dry_run', 'expected_state_hash']);
        $dryRun = Support::flag($args, 'dry_run');
        $snapshot = Support::snapshot(self::SNAPSHOTS, $args['index'] ?? null, 'get_gtm_settings');
        $fields = self::fields();
        $current = self::state($fields);
        $submit = [];
        $skipped = [];
        foreach ($snapshot as $key => $value) {
            if (!isset($fields[$key]) || isset(GtmRules::OWNER_ONLY[$key]) || (array_key_exists($key, $current) && $current[$key] === $value)) {
                continue;
            }
            try {
                if ($key === GtmRules::CONTAINERS) {
                    if (self::hardcoded()) {
                        $skipped[] = $key . ' (fixed in wp-config.php)';
                        continue;
                    }
                    $rows = [];
                    foreach ((array) $value as $row) {
                        $rows[] = ['id' => (string) ($row['id'] ?? ''), 'domain' => (string) ($row['custom_domain'] ?? ''), 'path' => (string) ($row['custom_path'] ?? ''), 'omit_id' => !empty($row['omit_id'])];
                    }
                    $submit[$key] = GtmRules::containerRows($rows, self::values()[GtmRules::CONTAINERS] ?? []);
                } else {
                    $submit[$key] = GtmRules::value($fields[$key], $value);
                }
            } catch (ToolException $e) {
                $skipped[] = $key . ' (' . $e->getMessage() . ')';
            }
        }
        if ($submit === []) {
            return ['dry_run' => $dryRun, 'will_change' => new \stdClass(), 'restoring_index' => (int) $args['index'], 'not_restored' => $skipped, 'note' => 'Nothing to do: the settings already equal this snapshot.', 'state_hash' => GtmRules::hash($current)];
        }
        return self::write($submit, $dryRun, $args['expected_state_hash'] ?? null, 'restore_gtm_settings ' . (int) $args['index'], ['restoring_index' => (int) $args['index'], 'not_restored' => $skipped, 'environment_note' => 'Environment parameters (gtm_auth, gtm_preview) are not part of a snapshot: a container that is still listed keeps its own, a container that comes back starts without them.']);
    }
}
