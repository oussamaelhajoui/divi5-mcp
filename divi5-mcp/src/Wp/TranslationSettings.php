<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Seo\Snapshots;
use Divi5Mcp\Translate\TrpSettings;

/**
 * TranslatePress configuration: read, change and restore the settings, add the language switcher to a menu.
 *
 * Every save goes through TranslatePress's own code (TRP_Settings::sanitize_settings() followed by update_option, the
 * path of TranslatePress's own add-language ability; TRP_Language_Switcher_Tab::sanitize_scope_config() for the switcher),
 * so the sanitising, the dictionary tables, the language-switcher menu posts and the rewrite flush happen as in wp-admin.
 * When those classes are missing the write is refused; the options are never written raw.
 */
final class TranslationSettings
{
    const HISTORY = 'divi5_mcp_trp_settings_history';
    const TABLES_NOTE = 'Removing a language never drops its dictionary table: the translations stay in the database and come back when the language is added again.';

    /** @throws ToolException */
    private static function trp(): object
    {
        if (!TranslationService::active()) {
            throw new ToolException('TranslatePress is not active on this site.');
        }
        try {
            $trp = call_user_func(['TRP_Translate_Press', 'get_trp_instance']);
        } catch (\Throwable $e) {
            $trp = null;
        }
        if (!is_object($trp) || !method_exists($trp, 'get_component')) {
            throw new ToolException('TranslatePress did not provide its instance; this TranslatePress version is not supported by this tool.');
        }
        return $trp;
    }

    /** @return object|null */
    private static function component(string $name)
    {
        try {
            $c = self::trp()->get_component($name);
            return is_object($c) ? $c : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @throws ToolException */
    private static function settingsComponent(): object
    {
        $s = self::component('settings');
        if ($s === null || !class_exists('TRP_Settings', false) || !method_exists($s, 'sanitize_settings')) {
            throw new ToolException('TranslatePress\'s settings code (TRP_Settings::sanitize_settings) is not available, so the settings cannot be saved the way wp-admin saves them. Nothing was changed; change the settings in Settings > TranslatePress.');
        }
        return $s;
    }

    /** @throws ToolException */
    private static function requireManage(): void
    {
        if (!current_user_can('manage_options')) {
            throw new ToolException('Changing the TranslatePress settings needs the manage_options capability (administrator). The connected user does not have it.');
        }
    }

    public static function legacySwitcher(): bool
    {
        $adv = get_option('trp_advanced_settings', []);
        return is_array($adv) && isset($adv['load_legacy_language_switcher']) && $adv['load_legacy_language_switcher'] === 'yes';
    }

    /** @return array<string, mixed> the stored switcher settings completed with TranslatePress's defaults (not saved) */
    private static function switcher(): array
    {
        $saved = get_option('trp_language_switcher_settings', []);
        $saved = is_array($saved) ? $saved : [];
        $defaults = [];
        try {
            if (class_exists('TRP_Language_Switcher_Tab', false) && method_exists('TRP_Language_Switcher_Tab', 'default_switcher_config')) {
                $d = call_user_func(['TRP_Language_Switcher_Tab', 'default_switcher_config']);
                $defaults = is_array($d) ? $d : [];
            }
        } catch (\Throwable $e) {
            $defaults = [];
        }
        return TrpSettings::fillMissing($saved, $defaults);
    }

    /** @return array{enabled: bool, engine: string} */
    private static function mt(): array
    {
        $m = get_option('trp_machine_translation_settings', []);
        $m = is_array($m) ? $m : [];
        return [
            'enabled' => isset($m['machine-translation']) && $m['machine-translation'] === 'yes',
            'engine' => isset($m['translation-engine']) && is_string($m['translation-engine']) ? $m['translation-engine'] : 'mtapi',
        ];
    }

    public static function machineTranslationOn(): bool
    {
        return self::mt()['enabled'];
    }

    const EXTRAS_NOTE = 'translate_alt_and_meta (this plugin\'s own switch, off by default): when on, TranslatePress also treats image alt texts, the meta description, Open Graph/Twitter texts and the page title of EVERY page as translatable (get_translation_status then lists them for set_translations). Never added for a text type TranslatePress or an add-on already translates.';
    const EXTRAS_MT_WARNING = 'TranslatePress automatic translation is ON: switching translate_alt_and_meta on makes it machine-translate the image alt texts, meta descriptions, Open Graph/Twitter texts and page titles of EVERY page of the site as soon as they are visited, using the engine\'s quota, and visitors see the machine text until a manual translation replaces it.';

    /** @return array<string, mixed> */
    private static function trpSettings(): array
    {
        $s = get_option('trp_settings', []);
        return is_array($s) ? $s : [];
    }

    /** @return array{trp: array<string, mixed>, switcher: array<string, mixed>, legacy: bool, mt: array{enabled: bool, engine: string}, view: array<string, mixed>, hash: string} */
    public static function state(): array
    {
        $trp = self::trpSettings();
        $switcher = self::switcher();
        $legacy = self::legacySwitcher();
        $mt = self::mt();
        $view = TrpSettings::view($trp, $switcher, $legacy, $mt);
        $view['translate_alt_and_meta'] = get_option(TranslationCapture::EXTRAS_OPTION, '0') === '1';
        return ['trp' => $trp, 'switcher' => $switcher, 'legacy' => $legacy, 'mt' => $mt, 'view' => $view, 'hash' => TrpSettings::hash($view)];
    }

    /** @return array<string, string> code => English name, as TranslatePress lists them */
    private static function knownLanguages(): array
    {
        try {
            $l = self::component('languages');
            if ($l !== null && method_exists($l, 'get_languages')) {
                $all = $l->get_languages('english_name');
                if (is_array($all)) {
                    $out = [];
                    foreach ($all as $code => $name) {
                        $out[(string) $code] = is_string($name) ? $name : (string) $code;
                    }
                    return $out;
                }
            }
        } catch (\Throwable $e) {
            // below
        }
        return [];
    }

    public static function maxAdditional(): int
    {
        try {
            return max(1, (int) apply_filters('trp_secondary_languages', 1));
        } catch (\Throwable $e) {
            return 1;
        }
    }

    /** @return array<string, mixed> */
    private static function edition(): array
    {
        $paid = null;
        try {
            if (function_exists('trp_is_paid_version')) {
                $paid = (bool) trp_is_paid_version();
            }
        } catch (\Throwable $e) {
            $paid = null;
        }
        $addons = [];
        if (class_exists('TRP_IN_Seo_Pack', false)) {
            $addons[] = 'seo_pack';
        }
        if (self::maxAdditional() > 1) {
            $addons[] = 'extra_languages';
        }
        $license = get_option('trp_license_status', '');
        return [
            'version' => defined('TRP_PLUGIN_VERSION') ? (string) constant('TRP_PLUGIN_VERSION') : 'unknown',
            'edition' => $paid === null ? 'unknown' : ($paid ? 'paid' : 'free'),
            'max_additional_languages' => self::maxAdditional(),
            'addons_detected' => $addons,
            'license_status' => is_string($license) && $license !== '' ? $license : 'none',
        ];
    }

    /**
     * Dictionary tables with their row counts.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function tables(string $currentDefault = '', array $configured = []): array
    {
        global $wpdb;
        $names = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'trp_dictionary_') . '%'));
        $known = array_keys(self::knownLanguages());
        $known = array_values(array_unique(array_merge($known, $configured)));
        $out = [];
        foreach (TrpSettings::dictionaryTables(is_array($names) ? array_map('strval', $names) : [], $wpdb->prefix, $known) as $t) {
            if (preg_match('/^[A-Za-z0-9_\-]+$/', $t['table']) !== 1) {
                continue;
            }
            $row = $wpdb->get_row("SELECT COUNT(*) AS total, SUM(CASE WHEN status <> 0 AND translated IS NOT NULL AND translated <> '' THEN 1 ELSE 0 END) AS translated, SUM(CASE WHEN status = 2 THEN 1 ELSE 0 END) AS manual, SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS machine FROM `{$t['table']}`", ARRAY_A);
            $out[] = [
                'table' => $t['table'],
                'original_language' => $t['default'],
                'language' => $t['language'],
                'in_use' => $t['default'] === $currentDefault && in_array($t['language'], $configured, true),
                'strings' => (int) (is_array($row) ? $row['total'] : 0),
                'translated' => (int) (is_array($row) ? $row['translated'] : 0),
                'manual' => (int) (is_array($row) ? $row['manual'] : 0),
                'machine' => (int) (is_array($row) ? $row['machine'] : 0),
            ];
        }
        return $out;
    }

    private static function tableExists(string $name): bool
    {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name))) === $name;
    }

    private static function tableName(string $default, string $code): string
    {
        global $wpdb;
        return $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . strtolower($code);
    }

    const URL_CHANGE_WARNING = 'EVERY PUBLIC URL OF THE DEFAULT LANGUAGE CHANGES (IT GETS ITS LANGUAGE SLUG IN FRONT, FOR EXAMPLE /NL/CONTACT/ INSTEAD OF /CONTACT/): BOOKMARKS, EXTERNAL LINKS, SEARCH-ENGINE RESULTS AND SITEMAPS POINT TO THE OLD ADDRESSES AND NEED REDIRECTS. TranslatePress redirects the old addresses only partly.';

    /** @return string[] lowercase slugs of existing top-level pages and posts (a language slug equal to one would hide it) */
    private static function topLevelSlugs(): array
    {
        global $wpdb;
        $rows = $wpdb->get_col("SELECT DISTINCT post_name FROM {$wpdb->posts} WHERE post_name <> '' AND post_status IN ('publish','future','private','draft','pending') AND ((post_type = 'page' AND post_parent = 0) OR post_type = 'post') LIMIT 5000");
        return is_array($rows) ? array_values(array_map('strtolower', array_map('strval', $rows))) : [];
    }

    /**
     * Translated strings that would stop being used when the default language changes.
     *
     * @param string[] $configured
     * @return array{count: int, tables: array<int, array<string, mixed>>, warning: ?string}
     */
    private static function existingTranslations(string $oldDefault, string $newDefault, array $configured): array
    {
        $tables = [];
        $count = 0;
        foreach (self::tables($oldDefault, $configured) as $t) {
            if ($t['original_language'] === $oldDefault && $t['translated'] > 0) {
                $tables[] = ['table' => $t['table'], 'translated_rows' => $t['translated']];
                $count += $t['translated'];
            }
        }
        $warning = $count > 0 ? sprintf(
            'CHANGING THE DEFAULT LANGUAGE FROM %s TO %s: %d EXISTING TRANSLATED STRINGS ARE STORED WITH %s AS THE ORIGINAL LANGUAGE AND WILL NO LONGER BE USED. THEY ARE NOT DELETED (THE TABLES STAY; SWITCHING BACK BRINGS THEM BACK), BUT THE SITE WILL SHOW THEM UNTRANSLATED UNTIL THEY ARE TRANSLATED AGAIN. Pass confirm_existing_translations: true only after the owner agreed.',
            $oldDefault,
            $newDefault,
            $count,
            $oldDefault
        ) : null;
        return ['count' => $count, 'tables' => $tables, 'warning' => $warning];
    }

    /** @return array<string, mixed> */
    public static function get(array $args): array
    {
        self::requireManage();
        self::trp();
        $st = self::state();
        $view = $st['view'];
        $configured = array_column($view['languages'], 'code');
        $names = self::knownLanguages();
        foreach ($view['languages'] as $i => $l) {
            $view['languages'][$i]['name'] = isset($names[$l['code']]) ? $names[$l['code']] : $l['code'];
        }
        $out = [
            'default_language' => $view['default_language'],
            'languages' => $view['languages'],
            'subdirectory_for_default_language' => $view['subdirectory_for_default_language'],
            'force_language_in_custom_links' => $view['force_language_in_custom_links'],
            'language_names' => $view['language_names'],
            'switcher' => $view['switcher'] + [
                'shortcode_tag' => '[language-switcher]',
                'menu_items' => 'add_language_switcher_to_menu adds TranslatePress\'s switcher items to a menu.',
            ],
            'translate_alt_and_meta' => ['enabled' => $view['translate_alt_and_meta'], 'note' => self::EXTRAS_NOTE] + ($view['translate_alt_and_meta'] && !TranslationCapture::extrasOn() ? ['blocked' => 'Switched on, but the code filter divi5_mcp_trp_extra_accessors keeps it off.'] : []) + (!$view['translate_alt_and_meta'] && $st['mt']['enabled'] ? ['warning' => self::EXTRAS_MT_WARNING] : []),
            'automatic_translation' => $view['automatic_translation'] + ['note' => 'API keys are never read or shown; an engine key or TranslatePress AI license is entered by the owner in Settings > TranslatePress > Automatic Translation.'],
            'edition' => self::edition(),
            'dictionary_tables' => self::tables($view['default_language'], $configured),
            'content_language' => self::contentLanguageCheck($view['default_language'], $st['hash']),
            'state_hash' => $st['hash'],
            'history' => Snapshots::summary(Snapshots::normalize(get_option(self::HISTORY, []))),
        ];
        if (StrictFlag::arg($args, 'include_available_languages')) {
            $list = [];
            foreach ($names as $code => $name) {
                $list[] = ['code' => $code, 'name' => $name];
            }
            $out['available_languages'] = $list;
        }
        return $out;
    }

    /**
     * The site language (Settings > General) against TranslatePress's default language.
     *
     * @return array<string, mixed>
     */
    public static function contentLanguageCheck(string $trpDefault, string $hash): array
    {
        $wp = get_option('WPLANG', '');
        $wp = is_string($wp) && $wp !== '' ? $wp : 'en_US';
        $out = ['site_language' => $wp, 'translatepress_default_language' => $trpDefault, 'matches' => $wp === $trpDefault];
        if ($wp !== $trpDefault && TrpSettings::validCode($wp)) {
            $call = ['default_language' => $wp, 'expected_state_hash' => $hash, 'dry_run' => true];
            $out['warning'] = sprintf(
                'The site language (Settings > General) is %1$s but TranslatePress treats the content as %2$s (its default language). If the pages are written in %1$s, TranslatePress shows the wrong language and the switcher translates in the wrong direction. Fix: set_translation_settings %3$s (dry run first, then the same call without dry_run; %2$s then stays as the additional language). Only skip this if the content really is written in %2$s.',
                $wp,
                $trpDefault,
                (string) wp_json_encode($call)
            );
            $out['fix_call'] = ['tool' => 'set_translation_settings', 'arguments' => $call];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public static function set(array $args): array
    {
        self::requireManage();
        StrictFlag::onlyArgs($args, array_merge(TrpSettings::REQUEST_KEYS, ['translate_alt_and_meta', 'confirm_existing_translations', 'confirm_url_change', 'expected_state_hash', 'dry_run']));
        $dry = StrictFlag::arg($args, 'dry_run');
        $extras = array_key_exists('translate_alt_and_meta', $args) ? StrictFlag::arg($args, 'translate_alt_and_meta') : null;
        $confirmExisting = StrictFlag::arg($args, 'confirm_existing_translations');
        $confirmUrl = StrictFlag::arg($args, 'confirm_url_change');
        $settingsC = self::settingsComponent();
        $st = self::state();
        $expected = isset($args['expected_state_hash']) && is_string($args['expected_state_hash']) ? $args['expected_state_hash'] : '';
        if (!$dry && $expected === '') {
            throw new ToolException('"expected_state_hash" is required (the state_hash from get_translation_settings). Nothing was changed.');
        }
        if ($expected !== '' && !hash_equals($st['hash'], $expected)) {
            throw new ToolException('The TranslatePress settings changed since your get_translation_settings (state_hash differs). Read them again. Nothing was changed.');
        }
        $req = [];
        foreach (TrpSettings::REQUEST_KEYS as $k) {
            if (array_key_exists($k, $args)) {
                $req[$k] = $args[$k];
            }
        }
        if (count($req) === 0 && $extras === null) {
            throw new ToolException('Nothing to change: pass at least one of ' . implode(', ', TrpSettings::REQUEST_KEYS) . ', translate_alt_and_meta.');
        }
        try {
            $plan = count($req) === 0 ? ['trp' => $st['trp'], 'switcher' => $st['switcher'], 'mt_enabled' => null, 'subdirectory_enabled' => false, 'default_changed' => false, 'old_default' => (string) ($st['trp']['default-language'] ?? ''), 'added' => [], 'removed' => []] : TrpSettings::apply($st['trp'], $st['switcher'], $st['legacy'], $req, array_keys(self::knownLanguages()), self::maxAdditional(), self::topLevelSlugs());
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $mtAfter = $plan['mt_enabled'] === null ? $st['mt'] : ['enabled' => $plan['mt_enabled'], 'engine' => $st['mt']['engine']];
        if ($plan['mt_enabled'] === true && !$st['mt']['enabled']) {
            self::checkMtAllowed($st['mt']['engine']);
        }
        $plannedView = TrpSettings::view($plan['trp'], $plan['switcher'], $st['legacy'], $mtAfter);
        $plannedView['translate_alt_and_meta'] = $extras === null ? $st['view']['translate_alt_and_meta'] : $extras;
        $changes = TrpSettings::diff($st['view'], $plannedView);

        $warnings = [];
        $notes = [];
        $existing = [];
        $existingCount = 0;
        if ($plan['default_changed']) {
            $ex = self::existingTranslations($plan['old_default'], $plan['trp']['default-language'], array_column($st['view']['languages'], 'code'));
            $existing = $ex['tables'];
            $existingCount = $ex['count'];
            if ($ex['warning'] !== null) {
                $warnings[] = $ex['warning'];
            }
            $notes[] = sprintf('The default language is the language the content is written in. TranslatePress will treat every page as %s; %s stays configured as an additional language unless you remove it.', $plan['trp']['default-language'], $plan['old_default']);
        }
        if (count($plan['removed']) > 0) {
            $notes[] = self::TABLES_NOTE;
        }
        if (count($plan['added']) > 0) {
            $notes[] = 'Saving downloads the WordPress language pack for a new language (as wp-admin does) and creates its dictionary table.';
        }
        if ($plan['subdirectory_enabled']) {
            $warnings[] = self::URL_CHANGE_WARNING;
        }
        if ($plan['mt_enabled'] === true && !$st['mt']['enabled']) {
            $warnings[] = 'Automatic translation will translate every new string when a translated page is visited, using the configured engine (' . $st['mt']['engine'] . ') and its quota.';
        }
        if ($extras === true && !$st['view']['translate_alt_and_meta']) {
            $notes[] = self::EXTRAS_NOTE;
            if ($mtAfter['enabled']) {
                $warnings[] = self::EXTRAS_MT_WARNING;
            }
        }
        $base = [
            'dry_run' => $dry,
            'changes' => self::changeList($changes),
            'existing_translations' => ['count' => $existingCount, 'tables' => $existing],
            'warnings' => $warnings,
            'notes' => $notes,
        ];
        if ($dry) {
            return $base + [
                'state_hash' => $st['hash'],
                'next_step' => count($changes) === 0 ? 'Nothing would change.' : 'Show the changes and warnings to the user, then call set_translation_settings again without dry_run, with the same arguments and expected_state_hash' . ($existingCount > 0 ? ' and confirm_existing_translations: true' : '') . ($plan['subdirectory_enabled'] ? ' and confirm_url_change: true' : '') . '.',
            ];
        }
        if ($existingCount > 0 && !$confirmExisting) {
            throw new ToolException($warnings[0] . ' Nothing was changed.');
        }
        if ($plan['subdirectory_enabled'] && !$confirmUrl) {
            throw new ToolException(self::URL_CHANGE_WARNING . ' Pass confirm_url_change: true only after the owner agreed. Nothing was changed.');
        }
        if (count($changes) === 0) {
            return $base + ['saved' => false, 'state_hash' => $st['hash'], 'next_step' => 'Nothing changed: the settings already have these values.'];
        }

        self::snapshot($st);
        if (array_diff(array_keys($changes), ['translate_alt_and_meta']) !== []) {
            self::save($settingsC, $plan['trp'], $st['trp'], $st['legacy'] ? null : $plan['switcher'], $plan['mt_enabled']);
        }
        self::saveExtras($plannedView['translate_alt_and_meta'], $st['view']['translate_alt_and_meta']);
        return $base + self::after($plannedView, array_keys($changes), $plan['trp']['default-language']);
    }

    /** Stores the translate_alt_and_meta switch; a change takes effect on the next page request. */
    private static function saveExtras(bool $on, bool $before): void
    {
        if ($on === $before) {
            return;
        }
        update_option(TranslationCapture::EXTRAS_OPTION, $on ? '1' : '0', true);
        try {
            if (class_exists('TRP_Dynamic_Cache', false) && method_exists('TRP_Dynamic_Cache', 'invalidate')) {
                call_user_func(['TRP_Dynamic_Cache', 'invalidate']);
            }
        } catch (\Throwable $e) {
            // best effort
        }
        CacheService::markSiteWide();
    }

    /** @throws ToolException */
    private static function checkMtAllowed(string $engine): void
    {
        if ($engine === 'mtapi' && get_option('trp_license_status') !== 'valid') {
            throw new ToolException('Automatic translation with the TranslatePress AI engine needs an active TranslatePress license, which the owner enters in Settings > TranslatePress > Automatic Translation (this tool never handles keys or licenses). Nothing was changed.');
        }
        $m = get_option('trp_machine_translation_settings', []);
        $m = is_array($m) ? $m : [];
        $keyField = ['google_translate_v2' => 'google-translate-key', 'deepl' => 'deepl-api-key'];
        if (isset($keyField[$engine]) && (!isset($m[$keyField[$engine]]) || !is_string($m[$keyField[$engine]]) || trim($m[$keyField[$engine]]) === '')) {
            throw new ToolException('The automatic translation engine ' . $engine . ' has no API key. The owner enters it in Settings > TranslatePress > Automatic Translation; this tool never handles keys. Nothing was changed.');
        }
    }

    /**
     * @param array<string, mixed> $trp the full new trp_settings
     * @param array<string, mixed> $before trp_settings before (to detect a refusal)
     * @param array<string, mixed>|null $switcher the new v2 switcher settings (null: leave)
     * @throws ToolException
     */
    private static function save(object $settingsC, array $trp, array $before, ?array $switcher, ?bool $mt): void
    {
        foreach (['translation-install.php', 'file.php', 'misc.php', 'template.php'] as $f) {
            if (is_file(ABSPATH . 'wp-admin/includes/' . $f)) {
                require_once ABSPATH . 'wp-admin/includes/' . $f;
            }
        }
        try {
            $clean = $settingsC->sanitize_settings($trp);
        } catch (\Throwable $e) {
            throw new ToolException('TranslatePress refused the settings while sanitising them (' . $e->getMessage() . '). The previous settings can be put back with restore_translation_settings {index: 0}.');
        }
        if (!is_array($clean) || !isset($clean['translation-languages']) || !isset($clean['default-language']) || $clean['default-language'] !== $trp['default-language']) {
            throw new ToolException('TranslatePress rejected the new settings during sanitisation (an invalid language code?). Nothing was saved.');
        }
        // Every precondition is checked before the first write, so a refusal never leaves a half-saved state.
        $scopes = [];
        $opts = get_option('trp_language_switcher_settings', []);
        $opts = is_array($opts) ? $opts : [];
        if ($switcher !== null) {
            foreach (['floater', 'shortcode', 'menu'] as $scope) {
                if (isset($switcher[$scope]) && is_array($switcher[$scope]) && (!isset($opts[$scope]) || $opts[$scope] !== $switcher[$scope])) {
                    $scopes[] = $scope;
                }
            }
        }
        $tab = null;
        if ($scopes !== []) {
            $tab = self::component('language_switcher_tab');
            if ($tab === null || !method_exists($tab, 'sanitize_scope_config')) {
                throw new ToolException('TranslatePress\'s language switcher code (TRP_Language_Switcher_Tab) is not available, so the language switcher settings cannot be saved the way wp-admin saves them. Nothing was saved.');
            }
        }
        if ($tab !== null) {
            try {
                foreach ($scopes as $scope) {
                    $opts[$scope] = $tab->sanitize_scope_config($scope, $switcher[$scope]);
                }
            } catch (\Throwable $e) {
                throw new ToolException('TranslatePress refused the language switcher settings while sanitising them (' . $e->getMessage() . '). Nothing was saved.');
            }
        }
        update_option('trp_settings', $clean);
        if ($tab !== null) {
            update_option('trp_language_switcher_settings', $opts);
        }
        if ($mt !== null) {
            $m = get_option('trp_machine_translation_settings', []);
            $m = is_array($m) ? $m : [];
            $m['machine-translation'] = $mt ? 'yes' : 'no';
            update_option('trp_machine_translation_settings', $m);
        }
        try {
            if (class_exists('TRP_Dynamic_Cache', false) && method_exists('TRP_Dynamic_Cache', 'invalidate')) {
                call_user_func(['TRP_Dynamic_Cache', 'invalidate']);
            }
        } catch (\Throwable $e) {
            // best effort
        }
        CacheService::markSiteWide();
    }

    /**
     * Read back after a save.
     *
     * @param string[] $paths
     * @return array<string, mixed>
     */
    private static function after(array $plannedView, array $paths, string $default): array
    {
        $now = self::state();
        $verified = TrpSettings::verify($plannedView, $now['view'], $paths);
        $tables = [];
        foreach ($now['view']['languages'] as $l) {
            if ($l['code'] !== $default) {
                $name = self::tableName($default, $l['code']);
                $tables[] = ['language' => $l['code'], 'table' => $name, 'exists' => self::tableExists($name)];
            }
        }
        $failed = array_keys(array_filter($verified, static function (bool $ok): bool {
            return !$ok;
        }));
        return [
            'saved' => true,
            'verified' => $verified,
            'all_verified' => count($failed) === 0,
            'dictionary_tables' => $tables,
            'state_hash' => $now['hash'],
            'snapshot_index' => 0,
            'undo' => 'restore_translation_settings {index: 0} puts the previous settings back.',
            'next_step' => (count($failed) > 0 ? 'Some fields did not take the new value (' . implode(', ', $failed) . '); read get_translation_settings and tell the user. ' : '')
                . 'Open the home page and the same page with the language slug (for example /en/) to check the switcher; page caches were asked to purge.',
        ];
    }

    /** @param array<string, array{0: mixed, 1: mixed}> $changes @return array<int, array<string, mixed>> */
    private static function changeList(array $changes): array
    {
        $out = [];
        foreach ($changes as $path => $pair) {
            $out[] = ['field' => $path, 'from' => $pair[0], 'to' => $pair[1]];
        }
        return $out;
    }

    /** @param array<string, mixed> $st */
    private static function snapshot(array $st): void
    {
        $history = Snapshots::normalize(get_option(self::HISTORY, []));
        $user = wp_get_current_user();
        $data = ['trp_settings' => $st['trp'], 'legacy' => $st['legacy'], 'mt_enabled' => $st['mt']['enabled'], 'translate_alt_and_meta' => $st['view']['translate_alt_and_meta']];
        if (!$st['legacy']) {
            $data['switcher'] = $st['switcher'];
        }
        update_option(self::HISTORY, Snapshots::push($history, $data, gmdate('Y-m-d\TH:i:s\Z'), $user && $user->exists() ? (string) $user->user_login : ''), false);
    }

    /** @return array<string, mixed> */
    public static function restore(array $args): array
    {
        self::requireManage();
        StrictFlag::onlyArgs($args, ['index', 'expected_state_hash', 'dry_run', 'confirm_existing_translations', 'confirm_url_change']);
        $dry = StrictFlag::arg($args, 'dry_run');
        $confirmExisting = StrictFlag::arg($args, 'confirm_existing_translations');
        $confirmUrl = StrictFlag::arg($args, 'confirm_url_change');
        $settingsC = self::settingsComponent();
        $index = isset($args['index']) && is_numeric($args['index']) ? (int) $args['index'] : 0;
        try {
            $entry = Snapshots::entry(Snapshots::normalize(get_option(self::HISTORY, [])), $index);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $data = $entry['data'];
        $snap = isset($data['trp_settings']) && is_array($data['trp_settings']) ? $data['trp_settings'] : [];
        if (!isset($snap['default-language']) || !is_string($snap['default-language']) || !TrpSettings::validCode($snap['default-language'])) {
            throw new ToolException('That history entry has no usable TranslatePress settings; nothing was restored.');
        }
        $st = self::state();
        $expected = isset($args['expected_state_hash']) && is_string($args['expected_state_hash']) ? $args['expected_state_hash'] : '';
        if (!$dry && $expected === '') {
            throw new ToolException('"expected_state_hash" is required (the state_hash from get_translation_settings). Nothing was restored.');
        }
        if ($expected !== '' && !hash_equals($st['hash'], $expected)) {
            throw new ToolException('The TranslatePress settings changed since your get_translation_settings (state_hash differs). Read them again. Nothing was restored.');
        }
        // Only the keys this tool manages come back; settings changed in wp-admin or by add-ons stay as they are.
        $trp = TrpSettings::mergeManaged($st['trp'], $snap);
        $differing = TrpSettings::differingManagedKeys($st['trp'], $snap);
        $switcher = !$st['legacy'] && isset($data['switcher']) && is_array($data['switcher']) ? $data['switcher'] : null;
        $mt = isset($data['mt_enabled']) && is_bool($data['mt_enabled']) && $data['mt_enabled'] !== $st['mt']['enabled'] ? $data['mt_enabled'] : null;
        $planned = TrpSettings::view($trp, $switcher !== null ? $switcher : $st['switcher'], $st['legacy'], $mt === null ? $st['mt'] : ['enabled' => $mt, 'engine' => $st['mt']['engine']]);
        $planned['translate_alt_and_meta'] = isset($data['translate_alt_and_meta']) && is_bool($data['translate_alt_and_meta']) ? $data['translate_alt_and_meta'] : $st['view']['translate_alt_and_meta'];
        $changes = TrpSettings::diff($st['view'], $planned);

        $warnings = [];
        $existingCount = 0;
        $existing = [];
        $oldDefault = (string) ($st['trp']['default-language'] ?? '');
        if ($oldDefault !== '' && $trp['default-language'] !== $oldDefault) {
            $ex = self::existingTranslations($oldDefault, (string) $trp['default-language'], array_column($st['view']['languages'], 'code'));
            $existing = $ex['tables'];
            $existingCount = $ex['count'];
            if ($ex['warning'] !== null) {
                $warnings[] = $ex['warning'];
            }
        }
        $urlOn = $planned['subdirectory_for_default_language'] === true && $st['view']['subdirectory_for_default_language'] !== true;
        if ($urlOn) {
            $warnings[] = self::URL_CHANGE_WARNING;
        }
        if ($planned['translate_alt_and_meta'] && !$st['view']['translate_alt_and_meta'] && $planned['automatic_translation']['enabled']) {
            $warnings[] = self::EXTRAS_MT_WARNING;
        }
        $base = [
            'dry_run' => $dry,
            'restored_index' => $index,
            'restored_from' => $entry['time'],
            'differing_trp_settings_keys' => $differing,
            'untouched_note' => 'Only these keys of trp_settings are restored: ' . implode(', ', TrpSettings::MANAGED_KEYS) . '. Other keys (changed in wp-admin or by add-ons) stay as they are.',
            'changes' => self::changeList($changes),
            'existing_translations' => ['count' => $existingCount, 'tables' => $existing],
            'warnings' => $warnings,
        ];
        if ($dry) {
            return $base + ['state_hash' => $st['hash'], 'next_step' => count($changes) === 0 && $differing === [] ? 'Nothing would change.' : 'Show the changes and warnings to the user, then call restore_translation_settings again without dry_run, with expected_state_hash' . ($existingCount > 0 ? ' and confirm_existing_translations: true' : '') . ($urlOn ? ' and confirm_url_change: true' : '') . '.'];
        }
        if ($existingCount > 0 && !$confirmExisting) {
            throw new ToolException($warnings[0] . ' Nothing was restored.');
        }
        if ($urlOn && !$confirmUrl) {
            throw new ToolException(self::URL_CHANGE_WARNING . ' Pass confirm_url_change: true only after the owner agreed. Nothing was restored.');
        }
        if ($mt === true) {
            self::checkMtAllowed($st['mt']['engine']);
        }
        self::snapshot($st);
        self::save($settingsC, $trp, $st['trp'], $switcher, $mt);
        self::saveExtras($planned['translate_alt_and_meta'], $st['view']['translate_alt_and_meta']);
        return $base + self::after($planned, array_keys($changes), (string) $trp['default-language']);
    }

    // ------------------------------------------------------------------------------------------ menu switcher

    const MENU_MODES = ['current_language_dropdown', 'opposite_language', 'each_language'];

    /** @return array<string, mixed> */
    public static function addSwitcherToMenu(array $args): array
    {
        if (!current_user_can('edit_theme_options')) {
            throw new ToolException('Menus need the edit_theme_options capability. The connected user does not have it.');
        }
        self::trp();
        $menuId = isset($args['menu_id']) && is_numeric($args['menu_id']) ? (int) $args['menu_id'] : 0;
        MenuStore::menu($menuId);
        $mode = isset($args['mode']) && is_string($args['mode']) ? $args['mode'] : 'current_language_dropdown';
        if (!in_array($mode, self::MENU_MODES, true)) {
            throw new ToolException('mode must be one of: ' . implode(', ', self::MENU_MODES) . '.');
        }
        $view = self::state()['view'];
        $published = array_values(array_map(static function (array $l): string {
            return $l['code'];
        }, array_filter($view['languages'], static function (array $l): bool {
            return $l['published'];
        })));
        if (count($published) < 2) {
            throw new ToolException('Only one language is published, so a switcher has nothing to switch to. Add and publish a language first (set_translation_settings).');
        }
        if ($mode === 'opposite_language' && count($published) !== 2) {
            throw new ToolException('opposite_language works only with exactly two published languages (this site has ' . count($published) . '). Use current_language_dropdown or each_language.');
        }
        $parent = isset($args['parent_item_id']) && is_numeric($args['parent_item_id']) ? (int) $args['parent_item_id'] : 0;
        $existing = MenuStore::flat($menuId);
        $ids = array_column($existing, 'id');
        if ($parent > 0 && !in_array($parent, $ids, true)) {
            throw new ToolException(sprintf('parent_item_id %d is not an item of menu %d (get_menu lists the item ids).', $parent, $menuId));
        }
        foreach ($existing as $item) {
            if ($item['db_type'] === 'post_type' && $item['object'] === 'language_switcher') {
                throw new ToolException(sprintf('Menu %d already contains a TranslatePress language switcher item (item %d). Remove it first with save_menu if you want another layout. Nothing was changed.', $menuId, $item['id']));
            }
        }
        $position = 0;
        foreach ($existing as $item) {
            $position = max($position, (int) $item['position']);
        }
        $posts = self::switcherPosts();
        $snapshotted = false;
        $needed = $mode === 'each_language' ? $published : ($mode === 'opposite_language' ? ['opposite_language'] : array_merge(['current_language'], $published));
        if (count(array_diff($needed, array_keys($posts))) > 0) {
            // TranslatePress creates these posts when its settings are saved; let its own code make them. The menu
            // is snapshotted first: nothing is created before there is a way back.
            MenuStore::snapshotBeforeWrite('add_language_switcher_to_menu', $menuId);
            $snapshotted = true;
            $s = self::component('settings');
            if ($s !== null && method_exists($s, 'create_menu_entries')) {
                try {
                    $s->create_menu_entries($published);
                } catch (\Throwable $e) {
                    // checked below
                }
            }
            $posts = self::switcherPosts();
        }
        $missing = array_values(array_diff($needed, array_keys($posts)));
        if (count($missing) > 0) {
            throw new ToolException('TranslatePress has no language-switcher menu entries for: ' . implode(', ', $missing) . '. Save the TranslatePress settings once (set_translation_settings, or Settings > TranslatePress) and try again. Nothing was changed.');
        }
        if (!$snapshotted) {
            MenuStore::snapshotBeforeWrite('add_language_switcher_to_menu', $menuId);
        }
        $created = [];
        $add = static function (int $objectId, int $parentId) use ($menuId, &$position, &$created): int {
            // An empty title lets TranslatePress label the item with the language name (wp-admin does the same: it
            // clears a title that equals the title of the switcher entry).
            $id = wp_update_nav_menu_item($menuId, 0, [
                'menu-item-type' => 'post_type',
                'menu-item-object' => 'language_switcher',
                'menu-item-object-id' => $objectId,
                'menu-item-parent-id' => $parentId,
                'menu-item-position' => ++$position,
                'menu-item-title' => '',
                'menu-item-status' => 'publish',
            ]);
            if (is_wp_error($id) || (int) $id <= 0) {
                throw new ToolException('WordPress could not add the switcher item' . (is_wp_error($id) ? ': ' . $id->get_error_message() : '') . '. restore_menu {index: 0} puts the menu back.');
            }
            $created[] = (int) $id;
            return (int) $id;
        };
        if ($mode === 'current_language_dropdown') {
            $top = $add($posts['current_language'], $parent);
            foreach ($published as $code) {
                $add($posts[$code], $top);
            }
        } elseif ($mode === 'opposite_language') {
            $add($posts['opposite_language'], $parent);
        } else {
            foreach ($published as $code) {
                $add($posts[$code], $parent);
            }
        }
        $menu = MenuStore::menu($menuId);
        $back = [];
        foreach (MenuStore::flat($menuId) as $item) {
            if ($item['db_type'] === 'post_type' && $item['object'] === 'language_switcher') {
                $back[] = (int) $item['id'];
            }
        }
        sort($back);
        $createdSorted = $created;
        sort($createdSorted);
        return [
            'menu_id' => $menuId,
            'menu_name' => (string) $menu->name,
            'mode' => $mode,
            'added_item_ids' => $created,
            'verified' => $back === $createdSorted && $created !== [],
            'verified_note' => 'The menu was read back: the switcher items found in it are ' . ($back === $createdSorted ? 'exactly the ones just added.' : 'NOT the ones just added (' . implode(', ', $back) . '); check the menu with get_menu or restore_menu {index: 0}.'),
            'locations' => MenuStore::locationsOf($menuId),
            'undo' => 'restore_menu {index: 0} puts the menu back as it was.',
            'shortcode_alternative' => '[language-switcher] in a Divi text or code module (for example in the Theme Builder header) shows the same switcher where the module is.',
            'notes' => array_merge(
                MenuStore::locationsOf($menuId) === [] ? ['This menu is not assigned to a theme location; a Divi Theme Builder header shows it only when its menu module uses this menu.'] : [],
                ['TranslatePress fills in the language names, flags and links when the page is shown; the current language item becomes a dropdown holding the other language(s).']
            ),
        ];
    }

    /** @return array<string, int> switcher token (language code, current_language, opposite_language) => post id */
    private static function switcherPosts(): array
    {
        $out = [];
        foreach (get_posts(['post_type' => 'language_switcher', 'post_status' => 'publish', 'posts_per_page' => -1, 'suppress_filters' => true]) as $p) {
            $token = (string) $p->post_content;
            if ($token !== '' && !isset($out[$token])) {
                $out[$token] = (int) $p->ID;
            }
        }
        return $out;
    }
}
