<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Seo\Snapshots;
use Divi5Mcp\Translate\PageInventory;
use Divi5Mcp\Translate\PageStrings;

/**
 * EXPERIMENTAL. Reads and writes manual TranslatePress translations for the strings of one page.
 *
 * The strings of a page are the ones TranslatePress processes while rendering the translated URL (TranslationCapture
 * hooks its trp_translateable_strings and trp_before_translate_content filters during one anonymous request): text,
 * existing translation blocks, alt/title/placeholder/aria-label attributes, button values, meta tags, the page title and
 * gettext strings. Paragraphs split by inline markup are offered as new translation blocks. Writes go through
 * TranslatePress's own query class (TRP_Query::update_strings / insert_strings, the gettext update) as its editor does:
 * status 2 (manual), blocks with block_type 1. Concurrency is per string: a pair is refused only when that string
 * changed since it was read. These are TranslatePress internals, not a documented API.
 */
final class TranslationService
{
    const HISTORY = 'divi5_mcp_translations_history';
    const READ = 'divi5_mcp_trp_read_';
    const INVENTORY = 'divi5_mcp_trp_inv_';
    const BUDGET = 16000;
    const NOTE = 'Experimental: the strings are the ones TranslatePress processed while rendering the translated page (text, translation blocks, title/placeholder attributes, theme texts; alt texts, meta tags and the page title only with translate_alt_and_meta on). Texts that JavaScript adds later are not included. Verify on one page first (open the translated page after set_translations).';

    public static function active(): bool
    {
        try {
            return class_exists('TRP_Translate_Press') && method_exists('TRP_Translate_Press', 'get_trp_instance')
                && class_exists('TRP_Query') && method_exists('TRP_Query', 'update_strings');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @throws ToolException */
    private static function component(string $name): object
    {
        try {
            $trp = call_user_func(['TRP_Translate_Press', 'get_trp_instance']);
            $c = is_object($trp) && method_exists($trp, 'get_component') ? $trp->get_component($name) : null;
        } catch (\Throwable $e) {
            $c = null;
        }
        if (!is_object($c)) {
            throw new ToolException('TranslatePress did not provide its "' . $name . '" component; this TranslatePress version is not supported by this tool.');
        }
        return $c;
    }

    /** @throws ToolException */
    private static function requireAccess(): void
    {
        if (!self::active()) {
            throw new ToolException('TranslatePress is not active on this site.');
        }
        $cap = apply_filters('trp_translating_capability', 'manage_options');
        if (!is_string($cap) || !current_user_can($cap)) {
            throw new ToolException('Translations need the capability TranslatePress uses for translating (manage_options by default). The connected user does not have it.');
        }
    }

    /** @return array<string, mixed> */
    private static function settings(): array
    {
        $s = get_option('trp_settings', []);
        return is_array($s) ? $s : [];
    }

    /** @return array<string, mixed> */
    public static function listLanguages(array $args = []): array
    {
        self::requireAccess();
        $s = self::settings();
        $default = isset($s['default-language']) && is_string($s['default-language']) ? $s['default-language'] : (string) get_locale();
        $codes = isset($s['translation-languages']) && is_array($s['translation-languages']) ? array_values(array_map('strval', $s['translation-languages'])) : [$default];
        $published = isset($s['publish-languages']) && is_array($s['publish-languages']) ? array_map('strval', $s['publish-languages']) : $codes;
        $slugs = isset($s['url-slugs']) && is_array($s['url-slugs']) ? $s['url-slugs'] : [];
        $names = [];
        try {
            $langs = self::component('languages');
            if (method_exists($langs, 'get_language_names')) {
                $n = $langs->get_language_names($codes);
                $names = is_array($n) ? $n : [];
            }
        } catch (\Throwable $e) {
            $names = [];
        }
        $list = [];
        foreach ($codes as $code) {
            $list[] = [
                'code' => $code,
                'name' => isset($names[$code]) && is_string($names[$code]) ? $names[$code] : $code,
                'slug' => isset($slugs[$code]) && is_string($slugs[$code]) ? $slugs[$code] : $code,
                'published' => in_array($code, $published, true),
                'is_default' => $code === $default,
            ];
        }
        $free = null;
        try {
            if (function_exists('trp_is_paid_version')) {
                $free = !trp_is_paid_version();
            }
        } catch (\Throwable $e) {
            $free = null;
        }
        $seo = class_exists('TRP_IN_Seo_Pack', false);
        $check = [];
        try {
            $check = TranslationSettings::contentLanguageCheck($default, TranslationSettings::state()['hash']);
        } catch (\Throwable $e) {
            $check = [];
        }
        $out = [
            'default_language' => $default,
            'languages' => $list,
            'additional_language_count' => max(0, count($codes) - 1),
            'free_edition_one_additional_language' => $free === null ? 'unknown' : $free,
            'seo_pack_active' => $seo,
            'translated_slugs_and_seo_meta' => $seo ? 'The paid SEO Pack is active, but this plugin does not read or write its slug storage (unconfirmed); use the TranslatePress editor for slugs.' : 'Translated URL slugs are unavailable: they need the paid TranslatePress SEO Pack. The meta description, Open Graph texts, page title and image alt texts can be translated once the owner switches translate_alt_and_meta on (set_translation_settings; off by default, applies to every page).',
            'note' => self::NOTE,
            'settings' => 'get_translation_settings / set_translation_settings change the languages and the switcher (manage_options).',
        ];
        if (isset($check['site_language'])) {
            $out['site_language'] = $check['site_language'];
        }
        if (isset($check['warning'])) {
            $out['warning'] = $check['warning'];
            $out['fix_call'] = $check['fix_call'];
        } elseif (count($codes) < 2) {
            $out['warning'] = 'TranslatePress has no additional language yet, so there is nothing to switch to. Add one with set_translation_settings {add_languages: ["xx_XX"], expected_state_hash, dry_run: true} (get_translation_settings gives the state_hash).';
        }
        return $out;
    }

    /**
     * @return array{code: string, slug: string}
     * @throws ToolException
     */
    private static function language(string $input): array
    {
        $s = self::settings();
        $default = isset($s['default-language']) ? (string) $s['default-language'] : '';
        $codes = isset($s['translation-languages']) && is_array($s['translation-languages']) ? array_map('strval', $s['translation-languages']) : [];
        $slugs = isset($s['url-slugs']) && is_array($s['url-slugs']) ? $s['url-slugs'] : [];
        $valid = [];
        $others = array_values(array_diff($codes, [$default]));
        if (trim($input) === '' && count($others) === 1) {
            $input = $others[0]; // one translation language: it is the only possible answer
        }
        foreach ($codes as $code) {
            if ($code === $default) {
                continue;
            }
            $slug = isset($slugs[$code]) && is_string($slugs[$code]) ? $slugs[$code] : $code;
            $valid[] = $code . ' (' . $slug . ')';
            if (strtolower(str_replace('-', '_', trim($input))) === strtolower($code) || strtolower(trim($input)) === strtolower($slug)) {
                return ['code' => $code, 'slug' => $slug];
            }
        }
        throw new ToolException(sprintf('"%s" is not a translation language of this site. Valid (not the default language): %s. Use list_languages.', $input, count($valid) > 0 ? implode(', ', $valid) : 'none configured'));
    }

    /** @throws ToolException */
    private static function table(string $code): string
    {
        $q = self::component('query');
        $table = method_exists($q, 'get_table_name') ? (string) $q->get_table_name($code) : '';
        global $wpdb;
        if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1 || strpos($table, $wpdb->prefix . 'trp_dictionary_') !== 0 || $table === 'trp_language_code_is_invalid_error') {
            throw new ToolException('The TranslatePress dictionary table for this language could not be determined.');
        }
        return $table;
    }

    /** The gettext table of a language, or '' when TranslatePress has none (yet). */
    private static function gettextTable(string $code): string
    {
        try {
            $q = self::component('query');
            $table = method_exists($q, 'get_gettext_table_name') ? (string) $q->get_gettext_table_name($code) : '';
        } catch (\Throwable $e) {
            return '';
        }
        global $wpdb;
        if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1 || strpos($table, $wpdb->prefix . 'trp_gettext_') !== 0) {
            return '';
        }
        $exists = (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        return $exists === $table ? $table : '';
    }

    /**
     * Dictionary rows whose original equals one of the strings EXACTLY (the SQL IN only preselects; MySQL compares
     * case- and accent-insensitively).
     *
     * @param string[] $originals
     * @return array<string, array<int, array{id: int, original: string, translated: string, status: int, block_type: int}>>
     */
    private static function rowsByOriginal(string $table, array $originals): array
    {
        global $wpdb;
        $out = [];
        $originals = array_values(array_unique(array_map('strval', $originals)));
        $wanted = array_flip($originals);
        foreach (array_chunk($originals, 40) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '%s'));
            $found = $wpdb->get_results($wpdb->prepare("SELECT id, original, translated, status, block_type FROM `{$table}` WHERE original IN ({$marks}) ORDER BY id", $chunk), ARRAY_A);
            foreach (is_array($found) ? $found : [] as $r) {
                $row = self::row($r);
                if (isset($wanted[$row['original']])) {
                    $out[$row['original']][$row['id']] = $row;
                }
            }
        }
        foreach ($out as $k => $rows) {
            $out[$k] = array_values($rows);
        }
        return $out;
    }

    /**
     * @param int[] $ids
     * @return array<int, array{id: int, original: string, translated: string, status: int, block_type: int}>
     */
    private static function rowsById(string $table, array $ids, bool $gettext = false): array
    {
        global $wpdb;
        $out = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (count($ids) === 0 || $table === '') {
            return $out;
        }
        $cols = $gettext ? 'id, original, translated, status, 0 AS block_type' : 'id, original, translated, status, block_type';
        foreach (array_chunk($ids, 100) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '%d'));
            $found = $wpdb->get_results($wpdb->prepare("SELECT {$cols} FROM `{$table}` WHERE id IN ({$marks})", $chunk), ARRAY_A);
            foreach (is_array($found) ? $found : [] as $r) {
                $out[(int) $r['id']] = self::row($r);
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $r
     * @return array{id: int, original: string, translated: string, status: int, block_type: int}
     */
    private static function row(array $r): array
    {
        return ['id' => (int) $r['id'], 'original' => (string) $r['original'], 'translated' => $r['translated'] === null ? '' : (string) $r['translated'], 'status' => (int) $r['status'], 'block_type' => isset($r['block_type']) ? (int) $r['block_type'] : 0];
    }

    /**
     * @return array{post: \WP_Post, segments: string[]}
     * @throws ToolException
     */
    private static function page(int $postId): array
    {
        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post || !PageStore::isAllowedType((string) $post->post_type)) {
            throw new ToolException(sprintf('No page or post with ID %d. Use list_content to find valid IDs.', $postId));
        }
        if (!current_user_can('read_post', $postId)) {
            throw new ToolException(sprintf('You may not read post %d.', $postId));
        }
        if ((string) $post->post_status !== 'publish') {
            throw new ToolException(sprintf('Post %d is "%s". TranslatePress registers the strings of a page only when the translated page is visited, so translations need the page to be published first (set_page_meta with post_status publish).', $postId, (string) $post->post_status));
        }
        $segments = [];
        try {
            $segments = PageStrings::segments(Layout::fromContent((string) $post->post_content)->roots());
        } catch (\Throwable $e) {
            $segments = [];
        }
        $title = PageStrings::plain((string) $post->post_title);
        if ($title !== '' && !in_array($title, $segments, true)) {
            $segments[] = $title;
        }
        return ['post' => $post, 'segments' => $segments];
    }

    private static function translatedUrl(int $postId, string $code): string
    {
        try {
            $conv = self::component('url_converter');
            $link = get_permalink($postId);
            $translated = is_string($link) && method_exists($conv, 'get_url_for_language') ? (string) $conv->get_url_for_language($code, $link, '') : '';
            $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
            if ($translated !== '' && is_string($host) && CacheService::isSameSite($translated, $host)) {
                return $translated;
            }
        } catch (\Throwable $e) {
            return '';
        }
        return '';
    }

    /**
     * ONE anonymous loopback request to the translated URL: TranslatePress renders it (registering new strings) and
     * TranslationCapture records what it processed.
     *
     * @param string[] $notes
     * @return array<string, mixed>|null
     */
    private static function probe(int $postId, string $code, string $url, array &$notes): ?array
    {
        if ($url === '') {
            $notes[] = 'The translated URL could not be determined, so TranslatePress could not be asked for the strings of the page.';
            return null;
        }
        try {
            $token = TranslationCapture::prepare($postId, $code);
            $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
            $port = wp_parse_url($url, PHP_URL_PORT);
            $r = Loopback::request('GET', add_query_arg(TranslationCapture::PARAM, $token, $url), 20, ['Host' => $host . (is_int($port) ? ':' . $port : '')]);
            if (isset($r['error'])) {
                $notes[] = 'The request that lets TranslatePress render the page failed (' . $r['error'] . ').';
            } elseif ((int) $r['status'] >= 400) {
                $notes[] = 'The translated page answered HTTP ' . (int) $r['status'] . '. Is the language published?';
            } elseif ((int) $r['status'] >= 300) {
                $notes[] = 'The translated page answered with a redirect (HTTP ' . (int) $r['status'] . (isset($r['location']) ? ' to ' . $r['location'] : '') . ').';
            }
            $capture = TranslationCapture::result($token);
            if ($capture === null && !isset($r['error'])) {
                $notes[] = 'TranslatePress did not report the strings of the page (a page cache may have answered, or TranslatePress did not translate this URL).';
            }
            if ($capture !== null && !TranslationCapture::extrasOn() && isset($r['body'])) {
                // The alt/meta/title texts TranslatePress does not see while translate_alt_and_meta is off.
                $capture['extra_texts'] = PageInventory::altAndMetaTexts((string) $r['body']);
            }
            return $capture;
        } catch (\Throwable $e) {
            $notes[] = 'The request that lets TranslatePress render the page could not be made.';
            return null;
        }
    }

    /**
     * The full list of a page: items with their rows, plus where it came from.
     *
     * @param string[] $notes
     * @return array{items: array<int, array<string, mixed>>, not_settable: array<int, array<string, string>>, source: string}
     */
    private static function inventory(array $page, array $lang, string $table, bool $refresh, string $url, array &$notes): array
    {
        $postId = (int) $page['post']->ID;
        $key = self::INVENTORY . $postId . '_' . strtolower($lang['code']);
        $capture = null;
        if (!$refresh) {
            $stored = get_transient($key);
            $capture = is_array($stored) ? $stored : null;
        }
        if ($capture === null) {
            $capture = self::probe($postId, $lang['code'], $url, $notes);
            if ($capture !== null) {
                set_transient($key, $capture, 6 * HOUR_IN_SECONDS);
            }
        }
        $source = 'translatepress_render';
        if ($capture === null) {
            $source = 'layout_fallback';
            $notes[] = 'Fallback: the strings below come from the Divi layout and are matched to the dictionary text by text; attributes, header/footer and inline-markup paragraphs are missing. Open the translated page once in a browser and call get_translation_status again.';
            $capture = ['entries' => array_map(static function ($s) {
                return ['s' => $s, 't' => 'text'];
            }, $page['segments']), 'candidates' => [], 'gettext' => []];
        }
        $entries = isset($capture['entries']) && is_array($capture['entries']) ? $capture['entries'] : [];
        $candidates = isset($capture['candidates']) && is_array($capture['candidates']) ? $capture['candidates'] : [];
        $gettext = isset($capture['gettext']) && is_array($capture['gettext']) ? array_map('intval', $capture['gettext']) : [];
        $originals = array_column($entries, 's');
        foreach ($candidates as $c) {
            $originals[] = (string) $c['html'];
            foreach ($c['pieces'] as $p) {
                $originals[] = (string) $p;
            }
        }
        $rows = self::rowsByOriginal($table, $originals);
        if ($source === 'layout_fallback') {
            $entries = array_values(array_filter($entries, static function ($e) use ($rows) {
                return isset($rows[$e['s']]); // layout texts that are not in the dictionary are guesses, not strings
            }));
        }
        $gettextRows = self::rowsById(self::gettextTable($lang['code']), $gettext, true);
        $built = PageInventory::build($entries, $candidates, $gettext, $rows, $gettextRows);
        // Texts only the switch translate_alt_and_meta would hand to TranslatePress: left out when TranslatePress or
        // an add-on already processes that kind, or the same text is listed anyway.
        $extra = [];
        if (!TranslationCapture::extrasOn() && isset($capture['extra_texts']) && is_array($capture['extra_texts'])) {
            $seenKinds = [];
            foreach ($entries as $e) {
                $seenKinds[PageInventory::kind((string) ($e['t'] ?? ''))] = true;
            }
            $listed = array_flip(array_map('strval', $originals));
            foreach ($capture['extra_texts'] as $x) {
                if (is_array($x) && !isset($seenKinds[$x['kind']]) && !isset($listed[$x['original']])) {
                    $extra[] = $x;
                }
            }
        }
        return ['items' => $built['items'], 'not_settable' => $built['not_settable'], 'needs_switch' => $extra, 'source' => $source];
    }

    /** @return array<string, mixed> */
    public static function status(array $args): array
    {
        self::requireAccess();
        $postId = isset($args['post_id']) && is_numeric($args['post_id']) ? (int) $args['post_id'] : 0;
        if ($postId <= 0) {
            return self::siteStatus(isset($args['language']) && is_string($args['language']) ? $args['language'] : '');
        }
        $page = self::page($postId);
        $lang = self::language(isset($args['language']) && is_string($args['language']) ? $args['language'] : '');
        $table = self::table($lang['code']);
        $offset = isset($args['offset']) && is_numeric($args['offset']) ? max(0, (int) $args['offset']) : 0;
        $limit = isset($args['limit']) && is_numeric($args['limit']) ? min(150, max(1, (int) $args['limit'])) : 60;
        $only = isset($args['only']) && is_string($args['only']) ? $args['only'] : 'all';
        if (!in_array($only, ['all', 'untranslated', 'not_manual', 'gettext'], true)) {
            throw new ToolException('"only" must be one of: all, untranslated, not_manual, gettext.');
        }
        $refresh = array_key_exists('refresh', $args) ? $args['refresh'] === true : $offset === 0;

        $notes = [self::NOTE];
        $url = self::translatedUrl((int) $page['post']->ID, $lang['code']);
        $inv = self::inventory($page, $lang, $table, $refresh, $url, $notes);
        $token = self::remember((int) $page['post']->ID, $lang['code'], $inv['items']);

        $counts = ['untranslated' => 0, 'machine' => 0, 'manual' => 0, 'similar' => 0, 'other' => 0, 'gettext' => 0];
        foreach ($inv['items'] as $i) {
            if ($i['kind'] === 'gettext') {
                $counts['gettext']++;
                continue;
            }
            $counts[isset($counts[$i['status']]) ? $i['status'] : 'other']++;
        }
        $filtered = PageInventory::filter($inv['items'], $only);
        $paged = PageInventory::page($filtered, $offset, $limit, self::BUDGET);
        $notSettable = array_map(static function ($n) {
            return ['original' => mb_substr($n['original'], 0, 120, 'UTF-8'), 'reason' => $n['reason']];
        }, array_slice($inv['not_settable'], 0, 15));
        $hasNew = count(array_filter($inv['items'], static function ($i) {
            return $i['kind'] === 'block_new';
        })) > 0;
        if ($hasNew) {
            $notes[] = 'kind block_new: a paragraph whose text is split by inline markup (bold, links). Translate it as ONE HTML fragment with the same tags and link targets; it becomes a TranslatePress translation block (as the editor\'s merge does) and replaces its separate pieces.';
        }
        $switch = [];
        if ($inv['needs_switch'] !== []) {
            $switch = [
                'count' => count($inv['needs_switch']),
                'texts' => array_map(static function ($x) {
                    return ['original' => mb_substr($x['original'], 0, 120, 'UTF-8'), 'kind' => $x['kind'], 'reason' => 'switch translate_alt_and_meta on'];
                }, array_slice($inv['needs_switch'], 0, 15)),
                'how' => 'Image alt texts, meta description / Open Graph / Twitter texts and the page title are not handed to TranslatePress (free) until the owner agrees: set_translation_settings {translate_alt_and_meta: true, dry_run: true} with expected_state_hash from get_translation_settings, show the warnings, then without dry_run. It applies to EVERY page of the site. Then call get_translation_status again.',
            ];
            if (TranslationSettings::machineTranslationOn()) {
                $switch['warning'] = 'TranslatePress automatic translation is ON: switching translate_alt_and_meta on lets it machine-translate these texts on every page of the site when they are visited, using the engine\'s quota.';
            }
        }
        return [
            'post_id' => (int) $page['post']->ID,
            'language' => $lang['code'],
            'translated_url' => $url,
            'source' => $inv['source'],
            'strings' => $paged['page'],
            'total' => count($filtered),
            'offset' => $offset,
            'next_offset' => $paged['next_offset'],
            'counts' => $counts,
            'strings_hash' => $token,
            'not_settable' => $notSettable,
            'not_settable_count' => count($inv['not_settable']),
            'needs_translate_alt_and_meta' => $switch === [] ? null : $switch,
            'notes' => $notes,
            'next_step' => 'set_translations {post_id, language, expected_strings_hash: strings_hash, translations: [{key or original, translated}]} (up to 100 per call; the same strings_hash stays valid for the next batches). '
                . ($paged['next_offset'] !== null ? 'More strings: get_translation_status with offset ' . $paged['next_offset'] . ' (refresh false by default). ' : '')
                . 'kind gettext = theme/plugin text, left out of only: untranslated.',
        ];
    }

    /**
     * Stores what the caller has seen (per string: rows and their version) under a new token.
     *
     * @param array<int, array<string, mixed>> $items
     */
    private static function remember(int $postId, string $code, array $items): string
    {
        $token = bin2hex(random_bytes(8));
        $seen = [];
        foreach ($items as $i) {
            $seen[$i['key']] = ['o' => $i['original'], 'k' => $i['kind'], 't' => $i['table'], 'ids' => $i['ids'], 'sig' => $i['sig']];
        }
        TempStore::set(self::READ . $token, ['post_id' => $postId, 'language' => $code, 'user' => get_current_user_id(), 'items' => $seen], 12 * HOUR_IN_SECONDS);
        return $token;
    }

    /** Site level: the languages and the strings per dictionary table (get_translation_status without post_id). */
    private static function siteStatus(string $language): array
    {
        $s = self::settings();
        $default = isset($s['default-language']) && is_string($s['default-language']) ? $s['default-language'] : '';
        $codes = isset($s['translation-languages']) && is_array($s['translation-languages']) ? array_values(array_map('strval', $s['translation-languages'])) : [];
        $only = '';
        if ($language !== '') {
            $only = self::language($language)['code'];
        }
        $tables = [];
        foreach (TranslationSettings::tables($default, $codes) as $t) {
            if ($only === '' || $t['language'] === $only) {
                $tables[] = $t;
            }
        }
        return [
            'scope' => 'site',
            'default_language' => $default,
            'translation_languages' => array_values(array_diff($codes, [$default])),
            'dictionary_tables' => $tables,
            'notes' => [
                'Counts are TranslatePress dictionary rows (strings TranslatePress has seen on visited pages); in_use marks the tables of the current default language. Tables of an earlier default language are kept but not used.',
                'For one page pass post_id and language: that lists the page\'s strings and gives the strings_hash for set_translations.',
            ],
        ];
    }

    /**
     * Current rows of one listed string.
     *
     * @param array<string, mixed> $seen
     * @return array<int, array{id: int, original: string, translated: string, status: int, block_type: int}>
     */
    private static function currentRows(array $seen, string $table, string $gettextTable): array
    {
        if ($seen['t'] === 'gettext') {
            $rows = self::rowsById($gettextTable, $seen['ids'], true);
            return array_values(array_filter($rows, static function ($r) use ($seen) {
                return $r['original'] === $seen['o'];
            }));
        }
        $byOriginal = self::rowsByOriginal($table, [$seen['o']]);
        $rows = isset($byOriginal[$seen['o']]) ? $byOriginal[$seen['o']] : [];
        if ($seen['k'] === 'block' || $seen['k'] === 'block_new') {
            $active = array_values(array_filter($rows, static function ($r) {
                return $r['block_type'] === PageInventory::BLOCK_ACTIVE;
            }));
            return $seen['k'] === 'block' ? $active : (count($active) > 0 ? $active : $rows);
        }
        return $rows;
    }

    /** Text without tags, entities decoded, whitespace collapsed: to recognise a string sent with other markup. */
    private static function plainText(string $s): string
    {
        $s = html_entity_decode(wp_strip_all_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', $s)));
    }

    /** @return array<string, mixed> */
    public static function set(array $args): array
    {
        self::requireAccess();
        $page = self::page(isset($args['post_id']) && is_numeric($args['post_id']) ? (int) $args['post_id'] : 0);
        $postId = (int) $page['post']->ID;
        $lang = self::language(isset($args['language']) && is_string($args['language']) ? $args['language'] : '');
        $table = self::table($lang['code']);
        $gettextTable = self::gettextTable($lang['code']);

        $list = isset($args['translations']) ? $args['translations'] : null;
        if (!is_array($list) || count($list) === 0 || array_keys($list) !== range(0, count($list) - 1)) {
            throw new ToolException('"translations" must be a non-empty list of {key or original, translated} pairs, as listed by get_translation_status.');
        }
        if (count($list) > 100) {
            throw new ToolException('At most 100 translations per call.');
        }
        $token = isset($args['expected_strings_hash']) && is_string($args['expected_strings_hash']) ? $args['expected_strings_hash'] : '';
        if ($token === '') {
            throw new ToolException('"expected_strings_hash" is required: pass the strings_hash from your latest get_translation_status call for this page and language.');
        }
        $read = preg_match('/^[0-9a-f]{16}$/', $token) === 1 ? TempStore::get(self::READ . $token) : false;
        if (!is_array($read) || (int) $read['post_id'] !== $postId || (string) $read['language'] !== $lang['code'] || !isset($read['items']) || !is_array($read['items']) || (int) ($read['user'] ?? 0) !== get_current_user_id()) {
            throw new ToolException('Unknown or expired strings_hash for this page, language and user (the strings may have changed since; a strings_hash read by another user is not accepted). Call get_translation_status {post_id, language} again and use its strings_hash. Nothing was changed.');
        }
        $byOriginal = [];
        $byPlain = []; // plain text (no tags, entities decoded, single spaces) => key, or '' when two strings share it
        foreach ($read['items'] as $key => $seen) {
            $byOriginal[$seen['o']] = (string) $key;
            $plain = self::plainText((string) $seen['o']);
            if ($plain !== '') {
                $byPlain[$plain] = isset($byPlain[$plain]) ? '' : (string) $key;
            }
        }

        $wanted = [];
        $bad = [];
        foreach ($list as $item) {
            if (is_object($item)) {
                $item = get_object_vars($item);
            }
            if (!is_array($item) || !isset($item['translated']) || !is_string($item['translated']) || (!isset($item['original']) && !isset($item['key']))) {
                throw new ToolException('Every translation needs "translated" (text) and "key" or "original" (from get_translation_status).');
            }
            $key = '';
            if (isset($item['key']) && is_string($item['key']) && isset($read['items'][$item['key']])) {
                $key = $item['key'];
            } elseif (isset($item['original']) && is_string($item['original']) && isset($byOriginal[$item['original']])) {
                $key = $byOriginal[$item['original']];
            } elseif (isset($item['original']) && is_string($item['original'])) {
                // The same text with other markup around it (the page source's <p>, entities, line breaks).
                $plain = self::plainText($item['original']);
                $key = $plain !== '' && isset($byPlain[$plain]) ? $byPlain[$plain] : '';
            }
            if ($key === '') {
                $bad[] = mb_substr(isset($item['original']) && is_string($item['original']) ? $item['original'] : (isset($item['key']) && is_string($item['key']) ? $item['key'] : '?'), 0, 60, 'UTF-8');
                continue;
            }
            $seen = $read['items'][$key];
            $t = function_exists('trp_sanitize_string') ? (string) trp_sanitize_string($item['translated']) : wp_kses_post($item['translated']);
            $t = trim($t);
            if ($t === '') {
                throw new ToolException('A translation may not be empty: ' . mb_substr($seen['o'], 0, 60, 'UTF-8') . '. Use restore_translations to go back to an earlier state.');
            }
            if (mb_strlen($t, 'UTF-8') > 10000) {
                throw new ToolException('A translation is longer than 10000 characters.');
            }
            if (isset($wanted[$key])) {
                throw new ToolException('The same string appears twice in "translations": ' . mb_substr($seen['o'], 0, 60, 'UTF-8') . '.');
            }
            $wanted[$key] = $t;
        }
        if (count($bad) > 0) {
            throw new ToolException('These are not strings of this page for this language (use "key" or the exact "original" as listed by the get_translation_status call that gave this strings_hash): "' . implode('", "', $bad) . '". Nothing was changed.');
        }

        $q = self::component('query');
        $reviewed = method_exists($q, 'get_constant_human_reviewed') ? (int) $q->get_constant_human_reviewed() : PageInventory::MANUAL;
        $results = [];
        $before = [];
        $plan = [];
        $warnings = [];
        foreach ($wanted as $key => $t) {
            $seen = $read['items'][$key];
            $rows = self::currentRows($seen, $table, $gettextTable);
            $decision = PageInventory::decide((string) $seen['sig'], PageInventory::sig($rows), $rows, $t);
            $short = mb_substr($seen['o'], 0, 80, 'UTF-8');
            if ($decision === 'conflict') {
                $served = count($rows) > 0 ? PageInventory::served($rows) : ['translated' => '', 'status' => 0];
                $results[] = ['key' => $key, 'original' => $short, 'result' => 'conflict', 'current' => ['translated' => (string) $served['translated'], 'status' => PageStrings::label((int) $served['status'], (string) $served['translated'])]];
                continue;
            }
            if ($decision === 'unchanged') {
                $results[] = ['key' => $key, 'original' => $short, 'result' => 'unchanged'];
                continue;
            }
            if (($seen['k'] === 'block' || $seen['k'] === 'block_new') && PageInventory::tags($seen['o']) !== PageInventory::tags($t)) {
                $warnings[] = 'The translation of block ' . $key . ' has other HTML tags than the original; check the links and formatting on the page.';
            }
            if ($seen['k'] === 'gettext' && $gettextTable === '') {
                $results[] = ['key' => $key, 'original' => $short, 'result' => 'failed', 'reason' => 'The TranslatePress gettext table for this language does not exist.'];
                continue;
            }
            foreach ($rows as $r) {
                $before[] = $r + ['table' => $seen['t']];
            }
            $plan[] = ['key' => $key, 'seen' => $seen, 'rows' => $rows, 'translated' => $t];
        }

        $failed = false;
        $created = [];
        if (count($plan) > 0) {
            // Translation blocks that do not exist yet are inserted the way TranslatePress's editor merge creates
            // them: insert_strings with block_type 1 (active). Their "before" state is a deprecated, untranslated block.
            foreach ($plan as $n => $p) {
                if ($p['seen']['k'] !== 'block_new' || count($p['rows']) > 0) {
                    continue;
                }
                try {
                    $blockType = method_exists($q, 'get_constant_block_type_active') ? (int) $q->get_constant_block_type_active() : PageInventory::BLOCK_ACTIVE;
                    $q->insert_strings([$p['seen']['o']], $lang['code'], $blockType);
                } catch (\Throwable $e) {
                    $failed = true;
                }
                $rows = self::currentRows($p['seen'], $table, $gettextTable);
                $plan[$n]['rows'] = $rows;
                foreach ($rows as $r) {
                    $created[] = $r['id'];
                    $before[] = ['id' => $r['id'], 'original' => $r['original'], 'translated' => '', 'status' => 0, 'block_type' => 2, 'table' => 'dictionary'];
                }
            }
            self::snapshot(['post_id' => $postId, 'language' => $lang['code'], 'rows' => $before]);
            $dictionary = [];
            $gettext = [];
            foreach ($plan as $p) {
                foreach ($p['rows'] as $r) {
                    if ($p['seen']['t'] === 'gettext') {
                        $gettext[] = ['id' => $r['id'], 'original' => $r['original'], 'translated' => $p['translated'], 'status' => $reviewed];
                    } else {
                        $blockType = $p['seen']['k'] === 'block_new' ? PageInventory::BLOCK_ACTIVE : $r['block_type'];
                        $dictionary[] = ['id' => $r['id'], 'original' => $r['original'], 'translated' => $p['translated'], 'status' => $reviewed, 'block_type' => $blockType];
                    }
                }
            }
            try {
                if (count($dictionary) > 0) {
                    $q->update_strings($dictionary, $lang['code'], ['id', 'translated', 'status', 'block_type']);
                }
                if (count($gettext) > 0) {
                    $g = method_exists($q, 'get_query_component') ? $q->get_query_component('gettext_insert_update') : null;
                    if (is_object($g) && method_exists($g, 'update_gettext_strings')) {
                        $g->update_gettext_strings($gettext, $lang['code'], ['id', 'translated', 'status']);
                    } else {
                        $failed = true;
                    }
                }
            } catch (\Throwable $e) {
                $failed = true;
            }
        }

        $saved = [];
        $verified = [];
        $notVerified = [];
        foreach ($plan as $p) {
            $after = self::currentRows($p['seen'], $table, $gettextTable);
            $ok = count($after) > 0;
            foreach ($after as $r) {
                if ($r['translated'] !== $p['translated'] || $r['status'] !== $reviewed || ($p['seen']['k'] === 'block_new' && $r['block_type'] !== PageInventory::BLOCK_ACTIVE)) {
                    $ok = false;
                }
            }
            $short = mb_substr($p['seen']['o'], 0, 80, 'UTF-8');
            if ($ok) {
                $saved[] = $p['seen']['o'];
                $verified[] = $p['seen']['o'];
                $results[] = ['key' => $p['key'], 'original' => $short, 'result' => 'written'];
            } else {
                $notVerified[] = ['key' => $p['key'], 'original' => $short, 'sent' => $p['translated'], 'stored' => count($after) > 0 ? $after[0]['translated'] : null];
                $results[] = ['key' => $p['key'], 'original' => $short, 'result' => 'failed'];
            }
            // the caller has now seen this state: the same strings_hash keeps working for this string
            $read['items'][$p['key']]['sig'] = PageInventory::sig($after);
            $read['items'][$p['key']]['ids'] = array_column($after, 'id');
            if ($p['seen']['k'] === 'block_new' && count($after) > 0) {
                $read['items'][$p['key']]['k'] = 'block';
            }
        }
        if (count($plan) > 0) {
            TempStore::set(self::READ . $token, $read, 12 * HOUR_IN_SECONDS);
            delete_transient(self::INVENTORY . $postId . '_' . strtolower($lang['code']));
        }
        $tally = ['written' => 0, 'unchanged' => 0, 'conflict' => 0, 'failed' => 0];
        foreach ($results as $r) {
            $tally[$r['result']]++;
        }
        $caches = count($plan) > 0 ? self::clearCaches($postId, $lang['code']) : ['translatepress' => 'not needed', 'page_cache' => 'not needed'];
        $notes = [self::NOTE];
        if (count($plan) > 0) {
            $notes[] = 'Written as manual translations (status 2), new blocks as active translation blocks. Undo with restore_translations {index: 0}. Open the translated page to check it.';
        }
        if ($tally['conflict'] > 0) {
            $notes[] = 'conflict: someone changed that string after your get_translation_status (current value given). Nothing was written for it; send it again only if your translation should replace the current one: call get_translation_status for a new strings_hash first.';
        }
        return [
            'post_id' => $postId,
            'language' => $lang['code'],
            'results' => $results,
            'counts' => $tally,
            'saved' => $saved,
            'verified' => $verified,
            'not_verified' => $notVerified,
            'snapshot_index' => count($plan) > 0 ? 0 : null,
            'strings_hash' => $token,
            'caches' => $caches,
            'failed_call' => $failed,
            'warnings' => $warnings,
            'notes' => $notes,
        ];
    }

    /** @return array<string, mixed> */
    public static function restore(array $args): array
    {
        self::requireAccess();
        $index = isset($args['index']) && is_numeric($args['index']) ? (int) $args['index'] : 0;
        try {
            $entry = Snapshots::entry(Snapshots::normalize(get_option(self::HISTORY, [])), $index);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $data = $entry['data'];
        $code = isset($data['language']) && is_string($data['language']) ? $data['language'] : '';
        $rows = isset($data['rows']) && is_array($data['rows']) ? $data['rows'] : [];
        self::language($code);
        $tables = ['dictionary' => self::table($code), 'gettext' => self::gettextTable($code)];
        $current = [];
        foreach ($tables as $kind => $table) {
            $ids = [];
            foreach ($rows as $r) {
                if ((isset($r['table']) ? $r['table'] : 'dictionary') === $kind) {
                    $ids[] = (int) $r['id'];
                }
            }
            $current[$kind] = self::rowsById($table, $ids, $kind === 'gettext');
        }
        $update = ['dictionary' => [], 'gettext' => []];
        $before = [];
        $skipped = [];
        foreach ($rows as $r) {
            $kind = isset($r['table']) && $r['table'] === 'gettext' ? 'gettext' : 'dictionary';
            $id = (int) $r['id'];
            if (!isset($current[$kind][$id]) || $current[$kind][$id]['original'] !== (string) $r['original']) {
                $skipped[] = (string) $r['original'];
                continue;
            }
            $before[] = $current[$kind][$id] + ['table' => $kind];
            $u = ['id' => $id, 'original' => (string) $r['original'], 'translated' => (string) $r['translated'], 'status' => (int) $r['status'], 'block_type' => (int) (isset($r['block_type']) ? $r['block_type'] : 0)];
            if ($kind === 'gettext') {
                unset($u['block_type']);
            }
            $update[$kind][] = $u;
        }
        if (count($before) > 0) {
            self::snapshot(['post_id' => (int) (isset($data['post_id']) ? $data['post_id'] : 0), 'language' => $code, 'rows' => $before]);
            try {
                $q = self::component('query');
                if (count($update['dictionary']) > 0) {
                    $q->update_strings($update['dictionary'], $code, ['id', 'translated', 'status', 'block_type']);
                }
                if (count($update['gettext']) > 0 && method_exists($q, 'get_query_component')) {
                    $g = $q->get_query_component('gettext_insert_update');
                    if (is_object($g) && method_exists($g, 'update_gettext_strings')) {
                        $g->update_gettext_strings($update['gettext'], $code, ['id', 'translated', 'status']);
                    }
                }
            } catch (\Throwable $e) {
                // verified below
            }
        }
        $verified = [];
        $unverified = [];
        foreach ($update as $kind => $list) {
            $after = self::rowsById($tables[$kind], array_column($list, 'id'), $kind === 'gettext');
            foreach ($list as $u) {
                $a = isset($after[$u['id']]) ? $after[$u['id']] : null;
                if ($a !== null && $a['translated'] === $u['translated'] && $a['status'] === $u['status'] && ($kind === 'gettext' || $a['block_type'] === $u['block_type'])) {
                    $verified[] = $u['original'];
                } else {
                    $unverified[] = $u['original'];
                }
            }
        }
        $postId = (int) (isset($data['post_id']) ? $data['post_id'] : 0);
        if ($postId > 0) {
            delete_transient(self::INVENTORY . $postId . '_' . strtolower($code));
        }
        $caches = self::clearCaches($postId, $code);
        return ['restored_index' => $index, 'restored_from' => $entry['time'], 'restored' => count($verified), 'verified' => $verified, 'not_verified' => $unverified, 'skipped_changed_or_missing' => $skipped, 'caches' => $caches];
    }

    /** @param array<string, mixed> $state */
    private static function snapshot(array $state): void
    {
        $history = Snapshots::normalize(get_option(self::HISTORY, []));
        $user = wp_get_current_user();
        update_option(self::HISTORY, Snapshots::push($history, $state, gmdate('Y-m-d\TH:i:s\Z'), $user && $user->exists() ? (string) $user->user_login : ''), false);
    }

    /** @return array<string, string> */
    private static function clearCaches(int $postId, string $code): array
    {
        $out = ['translatepress' => 'unavailable', 'page_cache' => 'unavailable'];
        try {
            if (class_exists('TRP_Dynamic_Cache') && method_exists('TRP_Dynamic_Cache', 'invalidate')) {
                call_user_func(['TRP_Dynamic_Cache', 'invalidate']);
                $out['translatepress'] = 'purged';
            }
            wp_cache_delete('get_all_translation_blocks_' . md5($code), 'trp');
        } catch (\Throwable $e) {
            $out['translatepress'] = 'failed';
        }
        try {
            if ($postId > 0) {
                $link = (string) get_permalink($postId);
                $urls = [$link];
                $conv = self::component('url_converter');
                if (method_exists($conv, 'get_url_for_language')) {
                    $urls[] = (string) $conv->get_url_for_language($code, $link, '');
                }
                foreach (array_unique(array_filter($urls)) as $u) {
                    CacheService::purgePost($postId, $u);
                }
                $out['page_cache'] = 'purge requested for the original and the translated URL (per layer outcome: see purge_cache)';
            }
        } catch (\Throwable $e) {
            $out['page_cache'] = 'failed';
        }
        return $out;
    }
}
