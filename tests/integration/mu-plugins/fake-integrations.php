<?php
/**
 * Plugin Name: Fake integrations (integration tests, scenario 23)
 * Description: Stands in for SiteGround Speed Optimizer (purge functions that record their calls), the Google PageSpeed
 * response (pre_http_request) and TranslatePress (see the section at the end), and boots divi5-mcp's FeatureBoot.
 *
 * - option it_fake_sg: "off" = the SiteGround functions do not exist.
 * - option it_sg_calls: the recorded calls [{fn, arg}].
 * - option it_psi_mode: "ok" (default) answers PageSpeed requests from the fixture, "429" with an error.
 * - option it_psi_last: what the last PageSpeed request looked like (no key value).
 */
if (!defined('ABSPATH')) {
    return;
}

// FeatureBoot is wired like divi5-mcp.php will wire it: on plugins_loaded, after the plugin's autoloader exists.
add_action('plugins_loaded', function () {
    if (class_exists('Divi5Mcp\\Wp\\FeatureBoot')) {
        \Divi5Mcp\Wp\FeatureBoot::boot();
    }
}, 20);

if (get_option('it_fake_sg', 'on') !== 'off') {
    if (!function_exists('sg_cachepress_purge_cache')) {
        function sg_cachepress_purge_cache($url = false)
        {
            $calls = get_option('it_sg_calls', []);
            $calls = is_array($calls) ? $calls : [];
            $calls[] = ['fn' => 'purge_cache', 'arg' => $url];
            update_option('it_sg_calls', $calls, false);
        }
    }
    if (!function_exists('sg_cachepress_purge_everything')) {
        function sg_cachepress_purge_everything()
        {
            $calls = get_option('it_sg_calls', []);
            $calls = is_array($calls) ? $calls : [];
            $calls[] = ['fn' => 'purge_everything', 'arg' => null];
            update_option('it_sg_calls', $calls, false);
        }
    }
}

add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos((string) $url, 'pagespeedonline.googleapis.com') === false && strpos((string) $url, 'www.googleapis.com/pagespeedonline') === false) {
        return $pre;
    }
    $parts = [];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $parts);
    update_option('it_psi_last', ['has_key' => isset($parts['key']), 'strategy' => isset($parts['strategy']) ? $parts['strategy'] : '', 'target' => isset($parts['url']) ? $parts['url'] : '', 'timeout' => isset($args['timeout']) ? $args['timeout'] : null], false);
    if (get_option('it_psi_mode', 'ok') === '429') {
        return ['headers' => [], 'body' => '{"error":{"code":429,"message":"Quota exceeded for quota metric"}}', 'response' => ['code' => 429, 'message' => 'Too Many Requests'], 'cookies' => [], 'filename' => null];
    }
    // Same file the unit tests parse (WordPress only loads *.php from this folder).
    $file = __DIR__ . '/fake-integrations.psi.json';
    $body = is_file($file) ? (string) file_get_contents($file) : '{}';
    return ['headers' => ['content-type' => 'application/json'], 'body' => $body, 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 10, 3);

// ------------------------------------------------------------------------------------------------ fake TranslatePress
// Active while the option it_fake_trp is "on". Minimal classes with the method names the plugin uses,
// backed by a real dictionary table with the documented
// columns: {prefix}trp_dictionary_{default}_{language} (id, original, translated, status, block_type, original_id).
// A "page render" is faked in pre_http_request: a request for the translated URL registers the text nodes of the page.
// The scenario sets trp_settings itself (default en_US, additional nl_NL with slug nl).
if (get_option('it_fake_trp', 'off') === 'on') {
    class TRP_Query
    {
        public function get_table_name($lang)
        {
            global $wpdb;
            $s = get_option('trp_settings', []);
            $default = isset($s['default-language']) ? $s['default-language'] : 'en_US';
            $langs = isset($s['translation-languages']) ? (array) $s['translation-languages'] : [];
            if ($lang === $default || !in_array($lang, $langs, true)) {
                return 'trp_language_code_is_invalid_error';
            }
            return $wpdb->prefix . 'trp_dictionary_' . strtolower($default) . '_' . strtolower($lang);
        }

        public function get_constant_human_reviewed()
        {
            return 2;
        }

        public function get_constant_block_type_regular_string()
        {
            return 0;
        }

        public function insert_strings($originals, $lang)
        {
            global $wpdb;
            foreach ($originals as $o) {
                $wpdb->insert($this->get_table_name($lang), ['original' => $o, 'translated' => null, 'status' => 0, 'block_type' => 0]);
            }
        }

        public function update_strings($strings, $lang, $columns)
        {
            global $wpdb;
            foreach ($strings as $s) {
                $data = [];
                foreach ($columns as $c) {
                    if ($c !== 'id' && isset($s[$c])) {
                        $data[$c] = $s[$c];
                    }
                }
                $wpdb->update($this->get_table_name($lang), $data, ['id' => (int) $s['id']]);
            }
            TRP_Dynamic_Cache::invalidate();
        }
    }

    class TRP_Url_Converter
    {
        public function get_url_for_language($lang, $url, $abs)
        {
            $s = get_option('trp_settings', []);
            $slug = isset($s['url-slugs'][$lang]) ? $s['url-slugs'][$lang] : $lang;
            $home = home_url('/');
            return strpos($url, $home) === 0 ? $home . $slug . '/' . substr($url, strlen($home)) : $url;
        }
    }

    class TRP_Languages
    {
        public function get_language_names($codes)
        {
            $names = ['en_US' => 'English (US)', 'nl_NL' => 'Dutch'];
            $out = [];
            foreach ($codes as $c) {
                $out[$c] = isset($names[$c]) ? $names[$c] : $c;
            }
            return $out;
        }
    }

    class TRP_Dynamic_Cache
    {
        public static function invalidate()
        {
            update_option('it_trp_invalidations', (int) get_option('it_trp_invalidations', 0) + 1, false);
        }
    }

    class TRP_Translate_Press
    {
        public static function get_trp_instance()
        {
            return new self();
        }

        public function get_component($name)
        {
            $map = ['query' => 'TRP_Query', 'url_converter' => 'TRP_Url_Converter', 'languages' => 'TRP_Languages'];
            return isset($map[$name]) ? new $map[$name]() : null;
        }
    }

    function trp_sanitize_string($s)
    {
        return trim(preg_replace('#<script\b.*?</script>#is', '', (string) $s));
    }

    // Registers the text nodes of the page behind a translated URL, like TranslatePress does while rendering it.
    add_filter('pre_http_request', function ($pre, $args, $url) {
        $s = get_option('trp_settings', []);
        $slug = isset($s['url-slugs']['nl_NL']) ? $s['url-slugs']['nl_NL'] : 'nl';
        $prefix = home_url('/') . $slug . '/';
        // The plugin's loopback requests reach the site as http://localhost (see fake-admin.php).
        $url = str_replace('://localhost/', '://localhost:8089/', (string) $url);
        if (strpos((string) $url, $prefix) !== 0) {
            return $pre;
        }
        update_option('it_trp_probe_count', (int) get_option('it_trp_probe_count', 0) + 1, false);
        $path = substr(strtok((string) $url, '?'), strlen($prefix));
        $post = get_page_by_path(trim($path, '/'), OBJECT, ['page', 'post']);
        if ($post) {
            global $wpdb;
            $table = (new TRP_Query())->get_table_name('nl_NL');
            $GLOBALS['post'] = $post;
            $html = do_blocks($post->post_content) . '<h1>' . $post->post_title . '</h1>';
            $seen = [];
            if (preg_match_all('/>([^<>]+)</', $html, $m)) {
                foreach (array_unique(array_map('trim', $m[1])) as $text) {
                    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if ($text !== '' && preg_match('/\p{L}/u', $text)) {
                        $seen[] = $text;
                        if (!$wpdb->get_var($wpdb->prepare("SELECT id FROM `{$table}` WHERE BINARY original = %s", $text))) {
                            (new TRP_Query())->insert_strings([$text], 'nl_NL');
                        }
                    }
                }
            }
            // Like the real TranslatePress: the strings of the render pass go through its trp_translateable_strings
            // filter, which the plugin's capture listens to while the probe token is in the URL.
            $q = [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            if (isset($q['divi5_mcp_trp_probe']) && class_exists('Divi5Mcp\\Wp\\TranslationCapture')) {
                \Divi5Mcp\Wp\TranslationCapture::start((string) $q['divi5_mcp_trp_probe'], (int) $post->ID);
                apply_filters('trp_translateable_strings', ['translateable_strings' => $seen, 'nodes' => array_fill(0, count($seen), ['type' => 'text'])], null, 'data-no-translation', 'nl_NL', 'nl_NL', null);
            }
        }
        return ['headers' => [], 'body' => '<html><body>translated</body></html>', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
    }, 5, 3);
}
