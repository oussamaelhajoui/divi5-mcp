<?php
namespace Divi5Mcp\Wp\Seo;

use Divi5Mcp\Seo\RankMathSettingsCatalog;
use Divi5Mcp\Seo\SettingsCatalog;

/**
 * Rank Math settings. Read through Rank Math's settings object; written with its own save function
 * (RankMathOptions::save, the code behind its settings screen) or, for a module switch, the steps of its dashboard
 * (RankMathOptions::setModule). A value Rank Math's sanitizer changes simply shows up differently in the read-back.
 */
final class RankMathSettings implements SettingsDriver
{
    /** @var string[] settings left out because their module is off */
    private $hidden = [];

    public function catalog(): array
    {
        $postTypes = [];
        foreach (array_keys((array) \RankMath\Helper::get_accessible_post_types()) as $name) {
            $pt = get_post_type_object((string) $name);
            if ($pt) {
                $postTypes[(string) $name] = [
                    'label' => (string) $pt->label,
                    'archive' => (bool) $pt->has_archive,
                    'taxonomies' => array_values(array_map('strval', get_object_taxonomies((string) $name, 'names'))),
                ];
            }
        }
        $taxonomies = [];
        foreach ((array) \RankMath\Helper::get_accessible_taxonomies() as $name => $tax) {
            $taxonomies[(string) $name] = ['label' => is_object($tax) && isset($tax->label) ? (string) $tax->label : (string) $name];
        }
        $registered = [];
        $rm = rank_math();
        if (is_object($rm) && isset($rm->manager) && is_object($rm->manager) && isset($rm->manager->modules) && is_array($rm->manager->modules)) {
            foreach ($rm->manager->modules as $id => $module) {
                // A module Rank Math shows as disabled (PRO only, or its plugin is missing) cannot be switched.
                $disabled = is_object($module) && method_exists($module, 'is_disabled') ? (bool) $module->is_disabled() : false;
                if (!$disabled) {
                    $registered[] = (string) $id;
                }
            }
        }
        $this->hidden = [];
        $out = [];
        foreach (RankMathSettingsCatalog::build($postTypes, $taxonomies) as $key => $def) {
            if (isset($def['module_id']) && !in_array($def['module_id'], $registered, true)) {
                continue;
            }
            if (isset($def['module']) && !RankMathOptions::moduleActive((string) $def['module'])) {
                $this->hidden[(string) $def['module']][] = $key;
                continue;
            }
            $out[$key] = $def;
        }
        return $out;
    }

    public function groups(): array
    {
        return RankMathSettingsCatalog::GROUPS;
    }

    public function notSettable(): array
    {
        return RankMathSettingsCatalog::notSettable();
    }

    public function notes(): array
    {
        $notes = [];
        foreach ($this->hidden as $module => $keys) {
            $notes[] = sprintf('Module %s is off, so its %d settings are not listed; switch it on with set_seo_settings {"changes": {"module_%s": true}} to see and change them.', $module, count($keys), $module);
        }
        if (defined('RANK_MATH_PRO_FILE') || defined('RANK_MATH_PRO_VERSION')) {
            $notes[] = 'Rank Math PRO is active. Its settings and features could not be tested with this plugin and are not changed; only the settings of the free plugin are listed.';
        }
        return $notes;
    }

    public function read(array $catalog): array
    {
        $stored = [];
        foreach (RankMathOptions::TYPES as $type) {
            $stored[$type] = RankMathOptions::all($type);
        }
        $out = [];
        foreach ($catalog as $key => $def) {
            if ($def['opt'] === 'module') {
                $out[$key] = RankMathOptions::moduleActive((string) $def['module_id']);
                continue;
            }
            $has = array_key_exists($key, $stored[$def['opt']]);
            $raw = $has ? $stored[$def['opt']][$key] : $def['def'];
            switch ((string) $def['type']) {
                case SettingsCatalog::BOOL:
                    $out[$key] = $raw === true || $raw === 'on' || $raw === 1 || $raw === '1';
                    break;
                case SettingsCatalog::INT:
                case SettingsCatalog::ID:
                    $out[$key] = is_numeric($raw) ? (int) $raw : 0;
                    break;
                case SettingsCatalog::LIST:
                    $out[$key] = is_array($raw) ? array_values(array_map('strval', $raw)) : [];
                    break;
                case SettingsCatalog::URL_LIST:
                    $lines = is_array($raw) ? $raw : preg_split('/[\r\n]+/', is_scalar($raw) ? (string) $raw : '');
                    $out[$key] = array_values(array_filter(array_map('trim', array_map('strval', is_array($lines) ? $lines : [])), 'strlen'));
                    break;
                case SettingsCatalog::ENUM:
                    // Rank Math's settings object turns the stored words "on"/"off" into booleans, also for a choice.
                    if (is_bool($raw)) {
                        $words = $raw ? ['on', '1'] : ['off', '0'];
                        $match = array_values(array_intersect($words, array_map('strval', (array) $def['allowed'])));
                        $raw = $match === [] ? $words[1] : $match[0];
                    }
                    $out[$key] = is_scalar($raw) ? (string) $raw : '';
                    break;
                default:
                    $out[$key] = is_bool($raw) ? ($raw ? '1' : '0') : (is_scalar($raw) ? (string) $raw : '');
            }
        }
        return $out;
    }

    public function refuse(string $key, array $def, $value): ?string
    {
        return SeoSettings::refuseKind($def, $value);
    }

    public function write(string $key, array $def, $value): void
    {
        if ($def['opt'] === 'module') {
            RankMathOptions::setModule((string) $def['module_id'], (bool) $value);
            return;
        }
        if (isset($def['pair'])) {
            // Rank Math keeps the image URL next to its ID.
            $url = (int) $value > 0 ? wp_get_attachment_url((int) $value) : '';
            RankMathOptions::save((string) $def['opt'], [(string) $def['pair'] => is_string($url) ? $url : '', $key => (int) $value], [(string) $def['pair'] => 'file', $key => 'number']);
            return;
        }
        if (!empty($def['lines'])) {
            $value = implode("\n", (array) $value);
        }
        RankMathOptions::save((string) $def['opt'], [$key => $value], [$key => (string) $def['field']]);
    }

    public function finish(array $keys): void
    {
        RankMathOptions::reset();
    }
}
