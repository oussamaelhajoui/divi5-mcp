<?php
namespace Divi5Mcp\Wp\Seo;

/**
 * Rank Math settings (checked against 1.0.283). They live in three options (general, titles, sitemap) and the list
 * of active modules. Values are read through Rank Math's settings object and written with
 * RankMath\Admin\Option_Center::save_settings(), the function behind its own settings screen: it sanitizes per
 * field type, merges with the current settings and fires Rank Math's save hooks.
 */
final class RankMathOptions
{
    const TYPES = ['general', 'titles', 'sitemap'];
    const CENTER = 'RankMath\\Admin\\Option_Center';

    public static function canSave(): bool
    {
        return class_exists(self::CENTER) && method_exists(self::CENTER, 'save_settings');
    }

    /**
     * The current value, normalized by Rank Math (on/off become true/false); null when it is not stored.
     *
     * @return mixed
     */
    public static function get(string $type, string $key)
    {
        $all = self::all($type);
        return array_key_exists($key, $all) ? $all[$key] : null;
    }

    /** @return array<string, mixed> every stored setting of one option, normalized */
    public static function all(string $type): array
    {
        $settings = \RankMath\Helper::get_settings($type, []);
        return is_array($settings) ? $settings : [];
    }

    /**
     * @param array<string, mixed> $values setting => value
     * @param array<string, string> $fieldTypes setting => Rank Math field type (text, textarea, toggle, select,
     *        checkboxlist, number, file)
     * @throws \RuntimeException when Rank Math's save function is missing
     */
    public static function save(string $type, array $values, array $fieldTypes): void
    {
        if (!in_array($type, self::TYPES, true) || !self::canSave()) {
            throw new \RuntimeException('Rank Math save_settings is not available');
        }
        call_user_func([self::CENTER, 'save_settings'], $type, $values, $fieldTypes, array_keys($values), false);
        self::reset();
    }

    /** Makes Rank Math read its options again in this request. */
    public static function reset(): void
    {
        $rm = rank_math();
        if (is_object($rm) && isset($rm->settings) && is_object($rm->settings) && method_exists($rm->settings, 'reset')) {
            $rm->settings->reset();
        }
    }

    /** @return string[] ids of the modules that are switched on */
    public static function activeModules(): array
    {
        $stored = get_option('rank_math_modules', []);
        return is_array($stored) ? array_values(array_map('strval', $stored)) : [];
    }

    public static function moduleActive(string $id): bool
    {
        return in_array($id, self::activeModules(), true);
    }

    /**
     * Switches a module on or off with the same steps as the Rank Math dashboard (REST saveModule): update the
     * module list (which creates the module's tables), drop the rewrite rules for modules with URLs of their own,
     * fire Rank Math's hook.
     */
    public static function setModule(string $id, bool $on): void
    {
        $state = $on ? 'on' : 'off';
        \RankMath\Helper::update_modules([$id => $state]);
        if (in_array($id, ['sitemap', 'llms-txt'], true)) {
            delete_option('rewrite_rules');
        }
        do_action('rank_math/module_changed', $id, $state);
    }
}
