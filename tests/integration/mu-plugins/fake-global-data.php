<?php
/**
 * Plugin Name: Fake Divi global data (integration tests)
 * Description: Stands in for Divi's GlobalData (design variables, global colours) and GlobalPreset classes with the
 *              behaviour the source findings describe: set_global_variables replaces the whole catalogue, refuses a save
 *              that leaves out an existing id (WP_Error global_variable_ids_missing), and silently does nothing without
 *              edit_theme_options (or while the option it_fake_gd_silent is set, standing in for Divi's role editor);
 *              set_global_colors routes Customizer colours to theme options and merges when its second argument is
 *              true; GlobalPreset::save_data replaces the whole preset option without validation.
 */
namespace ET\Builder\Packages\GlobalData {
    if (!class_exists(__NAMESPACE__ . '\\GlobalData')) {
        class GlobalData
        {
            const VARIABLES_OPTION = 'et_divi_global_variables';
            const THEME_OPTION = 'et_divi';
            const TYPES = ['numbers', 'strings', 'images', 'links', 'fonts', 'gradients'];
            const CUSTOMIZER = [
                'gcid-primary-color' => ['Primary Color', 'accent_color', '#2ea3f2'],
                'gcid-secondary-color' => ['Secondary Color', 'secondary_accent_color', '#2ea3f2'],
                'gcid-heading-color' => ['Heading Text Color', 'header_color', '#666666'],
                'gcid-body-color' => ['Body Text Color', 'font_color', '#666666'],
                'gcid-link-color' => ['Link Color', 'link_color', '#2ea3f2'],
            ];

            private static function theme(): array
            {
                $o = get_option(self::THEME_OPTION, []);
                return is_array($o) ? $o : [];
            }

            public static function get_global_variables(): array
            {
                $stored = get_option(self::VARIABLES_OPTION, []);
                $stored = is_array($stored) ? $stored : [];
                $out = [];
                foreach (['numbers', 'strings', 'images', 'links', 'colors', 'fonts', 'gradients'] as $type) {
                    $items = [];
                    foreach ((array) ($stored[$type] ?? []) as $id => $item) {
                        $items[$id] = $item + ['allowedActions' => ['editLabel' => true, 'editValue' => true, 'reorder' => true, 'remove' => true]];
                    }
                    if ($type === 'fonts') {
                        $items = ['--et_global_heading_font' => ['id' => '--et_global_heading_font', 'label' => 'Heading', 'value' => 'Open Sans', 'status' => 'active', 'order' => 1],
                            '--et_global_body_font' => ['id' => '--et_global_body_font', 'label' => 'Body', 'value' => 'Open Sans', 'status' => 'active', 'order' => 2]] + $items;
                    }
                    $out[$type] = (object) $items;
                }
                return $out;
            }

            public static function sanitize_global_variables_data(array $data): array
            {
                $clean = [];
                foreach ($data as $type => $items) {
                    if (!in_array($type, self::TYPES, true) || empty($items)) {
                        continue;
                    }
                    foreach ((array) $items as $id => $item) {
                        $item = (array) $item;
                        if (strpos((string) $id, 'gvid-') !== 0 || empty($item['label'])) {
                            continue;
                        }
                        unset($item['allowedActions']);
                        foreach ($item as $k => $v) {
                            $item[$k] = sanitize_text_field((string) $v);
                        }
                        $clean[$type][$id] = $item;
                    }
                }
                return $clean;
            }

            /** @return \WP_Error|null */
            public static function set_global_variables(array $data, ?array $expected = null)
            {
                if (!current_user_can('edit_theme_options') || get_option('it_fake_gd_silent')) {
                    return null; // silent, like Divi
                }
                $current = self::sanitize_global_variables_data((array) get_option(self::VARIABLES_OPTION, []));
                if ($expected !== null && self::sanitize_global_variables_data($expected) != $current) {
                    return new \WP_Error('global_variables_stale', 'Global variables changed since they were loaded.');
                }
                if (get_option('it_fake_gd_locked')) {
                    return new \WP_Error('global_variables_locked', 'Global variables are being saved by another request.');
                }
                $data = self::sanitize_global_variables_data($data);
                foreach ($current as $type => $items) {
                    $missing = array_diff(array_keys($items), array_keys($data[$type] ?? []));
                    if ($missing) {
                        return new \WP_Error('global_variable_ids_missing', 'CRITICAL: Global variable IDs are missing during sync! Type: ' . $type . '.');
                    }
                }
                foreach ($data as $type => $items) {
                    foreach ($items as $item) {
                        $status = $item['status'] ?? '';
                        if (!in_array($status, ['active', 'archived'], true)) {
                            return new \WP_Error('global_variable_invalid_status', 'invalid status');
                        }
                        if ($status === 'active' && ($item['value'] ?? '') === '') {
                            return new \WP_Error('global_variable_active_value_empty', 'empty');
                        }
                    }
                }
                update_option(self::VARIABLES_OPTION, $data, false);
                return null;
            }

            public static function get_global_colors(): array
            {
                $theme = self::theme();
                $stored = (array) ($theme['et_global_data']['global_colors'] ?? []);
                $out = [];
                foreach (self::CUSTOMIZER as $id => [$label, $option, $default]) {
                    unset($stored[$id]);
                    $out[$id] = ['color' => (string) ($theme[$option] ?? $default), 'folder' => 'customizer', 'label' => $label, 'lastUpdated' => gmdate('Y-m-d\TH:i:s.000\Z'), 'status' => 'active', 'usedInPosts' => []];
                }
                return $out + $stored;
            }

            public static function sanitize_global_colors_data(array $data): array
            {
                $clean = [];
                foreach ($data as $id => $item) {
                    if ($id === 'undefined' || empty($item) || empty($item['color']) || substr((string) $id, 0, 5) !== 'gcid-') {
                        continue;
                    }
                    foreach ($item as $k => $v) {
                        $item[$k] = $k === 'usedInPosts' ? array_map('sanitize_text_field', (array) $v) : sanitize_text_field((string) $v);
                    }
                    $clean[$id] = $item;
                }
                return $clean;
            }

            public static function set_global_colors(array $data, $already_sanitized = false): void
            {
                if (!$already_sanitized) {
                    $data = self::sanitize_global_colors_data($data);
                }
                $theme = self::theme();
                foreach (self::CUSTOMIZER as $id => [$label, $option, $default]) {
                    if (isset($data[$id]['color'])) {
                        $theme[$option] = $data[$id]['color'];
                    }
                    unset($data[$id]);
                }
                $existing = (array) ($theme['et_global_data']['global_colors'] ?? []);
                $theme['et_global_data']['global_colors'] = $already_sanitized && $existing ? array_merge($existing, $data) : $data;
                update_option(self::THEME_OPTION, $theme);
            }
        }
    }

    if (!class_exists(__NAMESPACE__ . '\\GlobalPreset')) {
        class GlobalPreset
        {
            public static function option_name(): string
            {
                return 'builder_global_presets_d5';
            }

            public static function get_data(): array
            {
                $data = get_option(self::option_name(), []);
                return is_array($data) ? $data : [];
            }

            public static function save_data(array $data, bool $skip_external_cache = false): array
            {
                update_option(self::option_name(), $data, false);
                return self::get_data();
            }
        }
    }
}

namespace ET\Builder\VisualBuilder\Saving {
    if (!class_exists(__NAMESPACE__ . '\\SavingUtility')) {
        /** Divi's attribute sanitiser for presets: passes attributes through; the option it_fake_no_sanitizer makes it fail. */
        class SavingUtility
        {
            public static function sanitize_block_attrs(array $attrs, ?string $block_name): array
            {
                if (get_option('it_fake_no_sanitizer')) {
                    throw new \RuntimeException('sanitiser unavailable (test)');
                }
                return $attrs;
            }

            public static function sanitize_group_attrs(array $attrs, ?string $group_name): array
            {
                return self::sanitize_block_attrs($attrs, $group_name);
            }
        }
    }
}
