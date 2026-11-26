<?php
namespace Divi5Mcp\Wp\Forms;

use Divi5Mcp\Forms\PluginSettingsRules;
use Divi5Mcp\Forms\Secrets;
use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;

/**
 * get_gravityforms_settings, set_gravityforms_settings and restore_gravityforms_settings: the plugin settings of
 * Forms > Settings from a closed list, stored the way that screen stores them (one WordPress option each). Keys are
 * only reported as configured true/false.
 */
final class PluginSettings
{
    const SNAPSHOTS = 'divi5_mcp_gf_settings_snapshots';
    const LICENSE_OPTION = 'rg_gforms_key';

    /** @return array<string, bool|string|null> setting => value (null: never saved) */
    public static function state(): array
    {
        $out = [];
        foreach (PluginSettingsRules::SETTINGS as $key => $spec) {
            $missing = new \stdClass();
            $raw = get_option($spec[0], $missing);
            $out[$key] = PluginSettingsRules::read($key, $raw === $missing ? null : $raw);
        }
        return $out;
    }

    /** @return string[] currency codes Gravity Forms knows, [] when it does not say */
    private static function currencies(): array
    {
        try {
            if (class_exists('RGCurrency') && method_exists('RGCurrency', 'get_currencies')) {
                $list = \RGCurrency::get_currencies();
                return is_array($list) ? array_map('strval', array_keys($list)) : [];
            }
        } catch (\Throwable $e) {
            return [];
        }
        return [];
    }

    public static function read(array $args): array
    {
        if (!GravityForms::active()) {
            return ['active' => false, 'note' => GravityForms::missingNote()];
        }
        $state = self::state();
        $settings = [];
        foreach (PluginSettingsRules::SETTINGS as $key => $spec) {
            $settings[$key] = ['value' => $state[$key], 'what' => $spec[2]] + ($state[$key] === null ? ['note' => 'never saved: Gravity Forms uses its own default'] : []) + (isset($spec[3]) ? ['values' => $spec[3]] : []);
        }
        return [
            'active' => true,
            'version' => GravityForms::version(),
            'settings' => $settings,
            'configured' => GravityForms::captchaConfigured() + [
                'license_key_configured' => Secrets::configured(get_option(self::LICENSE_OPTION, '')) || (defined('GF_LICENSE_KEY') && Secrets::configured(constant('GF_LICENSE_KEY'))),
            ],
            'owner_only' => 'The licence key and the reCAPTCHA / Turnstile keys are never shown or set here: the site owner enters them in wp-admin > Forms > Settings.',
            'state_hash' => PluginSettingsRules::hash($state),
            'snapshots' => GravityForms::snapshotList(self::SNAPSHOTS, 0),
        ];
    }

    /** @param array<string, bool|string|null> $target setting => value (null: remove the option) */
    private static function write(array $target, bool $dryRun, $expectedHash, string $source, array $extra = []): array
    {
        $before = self::state();
        $diff = [];
        foreach ($target as $key => $value) {
            if ($before[$key] !== $value) {
                $diff[$key] = ['from' => $before[$key], 'to' => $value];
            }
        }
        $warnings = [];
        if (($diff['logging']['to'] ?? null) === true) {
            $warnings[] = 'logging: Gravity Forms log files can hold submitted form data; switch logging off again when the problem is found.';
        }
        if (($diff['output_css']['to'] ?? null) === false) {
            $warnings[] = 'output_css off: the forms lose Gravity Forms\' styling everywhere; look at a page with a form afterwards.';
        }
        if (($diff['no_conflict_mode']['to'] ?? null) === true) {
            $warnings[] = 'no_conflict_mode: other plugins\' scripts are kept off the Gravity Forms admin pages; add-ons that are not built for it may lose features there.';
        }
        $report = ['dry_run' => $dryRun, 'will_change' => $diff === [] ? new \stdClass() : $diff, 'already_set' => array_values(array_diff(array_keys($target), array_keys($diff))), 'warnings' => $warnings] + $extra;
        $hash = PluginSettingsRules::hash($before);
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Call again without dry_run and with expected_state_hash to apply.'];
        }
        GravityForms::assertHash($expectedHash, $hash, 'expected_state_hash', 'get_gravityforms_settings');
        if ($diff === []) {
            return $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => $hash];
        }
        GravityForms::pushSnapshot(self::SNAPSHOTS, 0, $before, $source);
        foreach ($diff as $key => $change) {
            $option = PluginSettingsRules::SETTINGS[$key][0];
            if ($change['to'] === null) {
                delete_option($option);
            } else {
                update_option($option, PluginSettingsRules::store($key, $change['to']));
            }
        }
        wp_cache_delete('alloptions', 'options');
        $after = self::state();
        $verified = [];
        $unverified = [];
        foreach ($diff as $key => $change) {
            $verified[$key] = $after[$key] === $change['to'];
            if ($change['from'] === null) {
                $unverified[] = $key;
            }
        }
        return $report + [
            'verified' => $verified,
            'stored_but_effect_unverified' => $unverified,
            'note' => $unverified === [] ? 'The options are stored as the Gravity Forms settings screen stores them.' : 'The listed settings had never been saved on this site, so this Gravity Forms version may keep them under another name: check wp-admin > Forms > Settings shows the new value.',
            'snapshot_index' => 0,
            'undo' => 'restore_gravityforms_settings {"index": 0, "expected_state_hash": ...}',
            'state_hash' => PluginSettingsRules::hash($after),
        ];
    }

    public static function set(array $args): array
    {
        GravityForms::requireActive();
        StrictFlag::onlyArgs($args, ['changes', 'dry_run', 'expected_state_hash']);
        $changes = PluginSettingsRules::validate($args['changes'] ?? null, self::currencies());
        return self::write($changes, StrictFlag::arg($args, 'dry_run'), $args['expected_state_hash'] ?? null, 'set_gravityforms_settings');
    }

    public static function restore(array $args): array
    {
        GravityForms::requireActive();
        StrictFlag::onlyArgs($args, ['index', 'dry_run', 'expected_state_hash']);
        $snapshot = GravityForms::snapshot(self::SNAPSHOTS, 0, $args['index'] ?? null, 'get_gravityforms_settings');
        $target = [];
        foreach (PluginSettingsRules::keys() as $key) {
            if (array_key_exists($key, $snapshot)) {
                $target[$key] = $snapshot[$key];
            }
        }
        return self::write($target, StrictFlag::arg($args, 'dry_run'), $args['expected_state_hash'] ?? null, 'restore_gravityforms_settings ' . (int) $args['index'], ['restoring_index' => (int) $args['index']]);
    }
}
