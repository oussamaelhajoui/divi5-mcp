<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\Settings;
use Divi5Mcp\Wp\TranslationService;
use Divi5Mcp\Wp\TranslationSettings;

/**
 * Translation tools (group "translations"), only while TranslatePress is active. EXPERIMENTAL.
 * The tools check the capability TranslatePress uses for translating (manage_options by default) themselves, so a
 * translator role without edit_posts still works; hence the declared capability is the plain "read".
 */
final class TranslationTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['translations' => true];
    }

    public static function supportedPlugins(): array
    {
        return [[
            'name' => 'TranslatePress',
            'slug' => 'translatepress-multilingual',
            'tested' => '3.4.1',
            'summary' => 'Sets up languages and the language switcher, lists the texts of a page with their translations, writes and restores translations.',
        ]];
    }

    public static function available(): bool
    {
        return TranslationService::active();
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled('translations') || !TranslationService::active()) {
            return [];
        }
        return [[
            'id' => 'translations',
            'title' => 'Translations (TranslatePress, experimental)',
            'order' => 1230,
            'text' => "Setting up TranslatePress and translating pages: settings, language switcher, strings.\n"
                . "1. Settings first: get_translation_settings. The DEFAULT language is the language the content is WRITTEN in (Dutch pages: nl_NL), not the visitor's language; if content_language has a warning, fix that first. Then set_translation_settings {default_language, add_languages: [the other language], expected_state_hash, dry_run: true}, show the changes and warnings, repeat without dry_run. The old default stays as additional language. Changing the default while translations exist is refused without confirm_existing_translations (they stay in the database but are no longer used). subdirectory_for_default_language: true changes EVERY default-language URL and needs confirm_url_change. Language slugs may not be reserved words (wp-admin, feed, page, ...) or equal to an existing top-level page slug. Flags (dry_run, confirm_*) must be real booleans. Undo: restore_translation_settings {index: 0, expected_state_hash, dry_run: true first}; it restores only the keys this tool manages.\n"
                . "2. Switcher: one of floater (set_translation_settings {floater: {enabled: true, position: \"bottom-right\"}}), add_language_switcher_to_menu {menu_id} for a menu, or the shortcode [language-switcher] in a text/code module of the Theme Builder header. Use one, not all three.\n"
                . "3. Pages must be PUBLISHED. get_translation_status {post_id, language} lets TranslatePress render the translated page once and lists every string it processed (text, kind block_new = a paragraph with bold/links to translate as ONE HTML fragment with the same tags, title attributes, header/footer, theme texts as kind gettext), paged (offset; only: untranslated) with a strings_hash. Then set_translations {post_id, language, expected_strings_hash, translations: [{key, translated}]} in batches of up to 100 with the same strings_hash; each pair answers written / unchanged / conflict (someone else changed it: current value given). Repeat until only: untranslated lists nothing, then open the translated page. Undo: restore_translations.\n"
                . "4. Image alt texts, meta description/Open Graph and page titles are listed under needs_translate_alt_and_meta until the owner agrees to set_translation_settings {translate_alt_and_meta: true} (dry run first; it applies to every page, and with automatic translation on it machine-translates them site-wide and uses quota).\n"
                . "- Free edition limits: ONE additional language; no translated URL slugs (paid SEO Pack); automatic translation needs the owner's API key or TranslatePress AI license, entered in wp-admin (this plugin never handles keys) and uses quota. Texts that JavaScript adds after loading are not listed; use the TranslatePress editor for those.\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $post = ['type' => 'integer', 'description' => 'ID of a published page or post.'];
        $lang = ['type' => 'string', 'description' => 'Translation language: locale (nl_NL) or URL slug (nl). Not the default language. May be left out when the site has exactly one translation language.'];
        $registry->register(new Tool(
            'list_languages',
            'EXPERIMENTAL (TranslatePress). Lists the default language and the additional languages with their URL slugs, whether the free edition limit (one additional language) probably applies, and whether translated slugs and SEO meta are available (they need the paid SEO Pack). Gives a warning with the exact set_translation_settings call when TranslatePress\'s default language differs from the site language (Settings > General) or when no additional language exists. Needs the TranslatePress translating capability (manage_options by default).',
            [],
            [],
            'translations',
            Tool::RISK_READ,
            'read',
            [TranslationService::class, 'listLanguages']
        ));
        $registry->register(new Tool(
            'get_translation_status',
            'EXPERIMENTAL - verify on one page first. Without post_id: a site-level summary (languages, strings and translated strings per TranslatePress dictionary table). For a PUBLISHED page and one language: makes ONE request to the translated URL so TranslatePress renders it (this may use machine-translation quota if automatic translation is on) and lists every string TranslatePress processed there, as its editor would show them: text, translation blocks, block_new (a paragraph with inline markup to translate as one HTML fragment), title/placeholder attributes, header and footer, gettext (theme/plugin texts); alt texts, meta description/Open Graph texts and the page title only while translate_alt_and_meta is on (otherwise listed under needs_translate_alt_and_meta). Each string has key, original, translated, status (untranslated, machine, manual) and kind. Paged: offset/limit (the answer stays small); next_offset when there is more. strings_hash is for set_translations and stays valid for every batch. not_settable lists the few strings that cannot be written, with the reason. Drafts cannot be handled.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'ID of a published page or post. Leave out for the site-level summary (languages and string counts per dictionary table).'],
                'language' => $lang,
                'offset' => ['type' => 'integer', 'description' => 'Start of the page of strings (next_offset of the previous call). Default 0.'],
                'limit' => ['type' => 'integer', 'description' => 'Strings per answer, 1-150 (default 60; fewer when they are long).'],
                'only' => ['type' => 'string', 'enum' => ['all', 'untranslated', 'not_manual', 'gettext'], 'description' => 'all (default), untranslated, not_manual (untranslated + machine), gettext (theme/plugin texts, left out of the other filters).'],
                'refresh' => ['type' => 'boolean', 'description' => 'Render the translated page again (default: true at offset 0, false otherwise).'],
            ],
            [],
            'translations',
            Tool::RISK_WRITE,
            'read',
            [TranslationService::class, 'status']
        ));
        $registry->register(new Tool(
            'set_translations',
            'EXPERIMENTAL - verify on one page first. Writes manual translations (status manual) for strings of a published page the way the TranslatePress editor does (block_new strings become translation blocks). Identify each string by "key" (or the exact "original") from get_translation_status and pass its strings_hash. Per pair: written, unchanged, or conflict (the string changed after your get_translation_status; its current value is returned and nothing is written for it); other pages and other strings never block a write. Every written string is read back (verified, not_verified), the previous values are kept (restore_translations) and the TranslatePress and page caches are cleared. Needs the TranslatePress translating capability.',
            [
                'post_id' => $post,
                'language' => $lang,
                'translations' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => ['type' => 'string'], 'original' => ['type' => 'string'], 'translated' => ['type' => 'string']], 'required' => ['translated']], 'description' => 'Up to 100 pairs {key or original, translated}. For kind block_new keep the HTML tags and link targets.'],
                'expected_strings_hash' => ['type' => 'string', 'description' => 'strings_hash from get_translation_status of this page and language (valid for 12 hours, for every batch).'],
            ],
            ['post_id', 'translations', 'expected_strings_hash'],
            'translations',
            Tool::RISK_WRITE,
            'read',
            [TranslationService::class, 'set']
        ));
        $codes = ['type' => 'array', 'items' => ['type' => 'string']];
        $registry->register(new Tool(
            'get_translation_settings',
            'TranslatePress configuration: default language (= the language the content is written in), translation languages with URL slug and published state, the language switcher (floater on/off, position and style; shortcode and menu options; legacy or current switcher), subdirectory for the default language, automatic translation on/off and engine (never API keys), edition (free allows one additional language) and add-ons, the dictionary tables with string counts, a check of the site language against the default language, the history, and state_hash for set_translation_settings. Call it before set_translation_settings. Needs manage_options.',
            ['include_available_languages' => ['type' => 'boolean', 'description' => 'Also list every language code TranslatePress knows (long).']],
            [],
            'translations',
            Tool::RISK_READ,
            'manage_options',
            [TranslationSettings::class, 'get']
        ));
        $registry->register(new Tool(
            'set_translation_settings',
            'Changes the TranslatePress settings through TranslatePress\'s own save code (sanitising, dictionary tables, menu switcher entries and rewrite flush as in wp-admin), then reads them back (verified per field) and reports whether the dictionary table of each language exists. Pass only what changes: default_language (the language the content is WRITTEN in; the old default stays as additional language), add_languages / remove_languages (the free edition allows ONE additional language; removing never drops the dictionary table), published, url_slugs, subdirectory_for_default_language, language_names, floater (the floating switcher), automatic_translation (on/off only; keys stay in wp-admin), translate_alt_and_meta (this plugin\'s switch, off by default: also translate image alt texts, meta description/Open Graph/Twitter texts and page titles on every page). Always dry_run: true first and show the changes and warnings. Changing the default language while translations exist needs confirm_existing_translations: true. The previous settings are kept (restore_translation_settings). Needs manage_options.',
            [
                'default_language' => ['type' => 'string', 'description' => 'Locale of the language the content is written in, e.g. nl_NL.'],
                'add_languages' => $codes + ['description' => 'Locales to add as translation languages (published at once), e.g. ["en_US"].'],
                'remove_languages' => $codes + ['description' => 'Locales to remove (their translations stay in the database).'],
                'published' => ['type' => 'object', 'description' => 'Locale => true/false: show the language on the site (unpublished languages are only visible to administrators).', 'additionalProperties' => ['type' => 'boolean']],
                'url_slugs' => ['type' => 'object', 'description' => 'Locale => URL slug, e.g. {"en_US": "en"}.', 'additionalProperties' => ['type' => 'string']],
                'subdirectory_for_default_language' => ['type' => 'boolean', 'description' => 'true: the default language also gets its slug in the URL (/nl/...). Default false.'],
                'language_names' => ['type' => 'string', 'enum' => ['english', 'native'], 'description' => 'Language names in the switcher: English ("Dutch") or native ("Nederlands").'],
                'floater' => ['type' => 'object', 'description' => 'Floating language switcher. Current switcher: {enabled, position (bottom-right, bottom-left, top-right, top-left), type (dropdown, side-by-side), language_names (full, short, none), opposite_language, show_powered_by}. Legacy switcher (switcher.mode legacy in get_translation_settings): {enabled, position, style (full-names, short-names, flags-full-names, flags-short-names, only-flags), color (dark, light), show_powered_by}.'],
                'automatic_translation' => ['type' => 'boolean', 'description' => 'Turn automatic (machine) translation on or off. On needs the engine key or license that the owner entered in wp-admin; it uses quota.'],
                'translate_alt_and_meta' => ['type' => 'boolean', 'description' => 'true: TranslatePress also treats image alt texts, the meta description, Open Graph/Twitter texts and the page title of EVERY page as translatable (with automatic translation on they are machine-translated site-wide and use quota). Default off. Only with the owner\'s agreement.'],
                'confirm_existing_translations' => ['type' => 'boolean', 'description' => 'Required (true) to change the default language when translated strings exist; see the dry run.'],
                'confirm_url_change' => ['type' => 'boolean', 'description' => 'Required (true) to switch subdirectory_for_default_language on: every public URL of the default language changes; see the dry run.'],
                'expected_state_hash' => ['type' => 'string', 'description' => 'state_hash from get_translation_settings (required unless dry_run).'],
                'dry_run' => ['type' => 'boolean', 'description' => 'true: report the changes and warnings, change nothing.'],
            ],
            [],
            'translations',
            Tool::RISK_WRITE,
            'manage_options',
            [TranslationSettings::class, 'set']
        ));
        $registry->register(new Tool(
            'restore_translation_settings',
            'Puts earlier TranslatePress settings back (languages, slugs, switcher, automatic translation on/off), saved through TranslatePress\'s own code. Only the keys set_translation_settings manages come back; other TranslatePress settings changed in wp-admin stay. History of 10, index 0 = the state before the most recent change; the current state is kept first, so a restore can be undone. Call with dry_run: true first (lists the differing keys and warnings); restoring a different default language while translations exist needs confirm_existing_translations: true. Needs manage_options.',
            [
                'index' => ['type' => 'integer', 'description' => 'History index (get_translation_settings history), default 0.'],
                'expected_state_hash' => ['type' => 'string', 'description' => 'state_hash from get_translation_settings (required unless dry_run).'],
                'dry_run' => ['type' => 'boolean', 'description' => 'true: report what would change, change nothing.'],
                'confirm_existing_translations' => ['type' => 'boolean', 'description' => 'Required (true) when the restore changes the default language and translated strings exist.'],
                'confirm_url_change' => ['type' => 'boolean', 'description' => 'Required (true) when the restore switches subdirectory_for_default_language on (every default-language URL changes).'],
            ],
            [],
            'translations',
            Tool::RISK_WRITE,
            'manage_options',
            [TranslationSettings::class, 'restore']
        ));
        $registry->register(new Tool(
            'add_language_switcher_to_menu',
            'Adds TranslatePress\'s language switcher to a classic menu, the way Appearance > Menus does (its "Language Switcher" entries). mode: current_language_dropdown (default: the current language with the other languages below it), opposite_language (one link to the other language; exactly two languages), each_language (one link per language). The menu is snapshotted first (restore_menu {index: 0}). Also returns the [language-switcher] shortcode, the alternative for a Divi Theme Builder header. Needs edit_theme_options.',
            [
                'menu_id' => ['type' => 'integer', 'description' => 'Menu ID (list_menus).'],
                'mode' => ['type' => 'string', 'enum' => TranslationSettings::MENU_MODES],
                'parent_item_id' => ['type' => 'integer', 'description' => 'Optional: put the switcher under this menu item.'],
            ],
            ['menu_id'],
            'translations',
            Tool::RISK_WRITE,
            'edit_theme_options',
            [TranslationSettings::class, 'addSwitcherToMenu']
        ));
        $registry->register(new Tool(
            'restore_translations',
            'EXPERIMENTAL. Puts the strings touched by an earlier set_translations back to their previous translation and status (history of 10; index 0 = the most recent change). Strings whose original no longer exists are skipped. The state before the restore is kept too. Needs the TranslatePress translating capability.',
            ['index' => ['type' => 'integer', 'description' => 'History index, default 0.']],
            [],
            'translations',
            Tool::RISK_WRITE,
            'read',
            [TranslationService::class, 'restore']
        ));
    }
}
