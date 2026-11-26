<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Translate\PageInventory;

/**
 * Records which strings TranslatePress processes while it renders a translated page, so get_translation_status lists
 * exactly what TranslatePress (and its editor) sees for that URL instead of guessing from the Divi layout.
 *
 * Front end, only for a request that carries a valid one-time token (?divi5_mcp_trp_probe=<32 hex>) created by
 * get_translation_status a moment before (transient, 2 minutes). Hooks TranslatePress's own filters:
 * - trp_translateable_strings (every string with its node type: text, block, alt, title, placeholder, meta, ...),
 *   plus the elements whose text is split by inline markup (candidates for a translation block);
 * - trp_before_translate_content (the ids of the gettext strings on the page).
 * Nothing in the page output changes. The result is stored in a transient for the waiting status call.
 *
 * Only when the owner switched it on (set_translation_settings {translate_alt_and_meta: true}; option EXTRAS_OPTION, default
 * off): adds the node types the free TranslatePress does not translate (image alt, meta description / Open Graph /
 * Twitter texts, the page title) through TranslatePress's own trp_node_accessors filter, each one only when neither
 * TranslatePress nor an add-on (SEO Pack) already has an accessor for it. Switched on, TranslatePress treats those
 * texts on EVERY page as translatable (and machine-translates them when automatic translation is on). The filter
 * divi5_mcp_trp_extra_accessors (false) keeps them off whatever the switch says.
 */
final class TranslationCapture
{
    const PARAM = 'divi5_mcp_trp_probe';
    const PENDING = 'divi5_mcp_trp_pending_';
    const RESULT = 'divi5_mcp_trp_capture_';
    const EXTRAS_OPTION = 'divi5_mcp_trp_alt_and_meta';
    const META_SELECTORS = ['meta[name="description"]', 'meta[property="og:title"]', 'meta[property="og:description"]', 'meta[property="og:site_name"]', 'meta[property="og:image:alt"]', 'meta[name="twitter:title"]', 'meta[name="twitter:description"]', 'meta[name="twitter:image:alt"]'];

    /** Whether the owner switched the extra accessors on (and no code filter keeps them off). */
    public static function extrasOn(): bool
    {
        try {
            return get_option(self::EXTRAS_OPTION, '0') === '1' && (bool) apply_filters('divi5_mcp_trp_extra_accessors', true);
        } catch (\Throwable $e) {
            return false;
        }
    }
    const TOP_PARENTS = ['p', 'div', 'li', 'ol', 'ul', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'h7', 'body', 'footer', 'article', 'main', 'iframe', 'section', 'figure', 'figcaption', 'blockquote', 'cite', 'tr', 'td', 'th', 'table', 'tbody', 'thead', 'tfoot', 'form', 'label'];

    /** @var string */
    private static $token = '';
    /** @var array<string, mixed>|null */
    private static $data = null;
    /** @var int */
    private static $postId = 0;

    public static function boot(): void
    {
        try {
            if (!class_exists('TRP_Translate_Press')) {
                return;
            }
            // The group "translations" is on by default; reading the stored switch avoids loading every tool provider.
            $groups = get_option(Settings::OPTION, []);
            $on = !is_array($groups) || !array_key_exists('translations', $groups) || !empty($groups['translations']);
            if ($on && self::extrasOn()) {
                add_filter('trp_node_accessors', [self::class, 'accessors'], 20);
            }
            add_filter('sgo_bypass_query_params', [self::class, 'bypassParams']);
            $token = isset($_GET[self::PARAM]) && is_string($_GET[self::PARAM]) ? (string) $_GET[self::PARAM] : '';
            if ($token !== '' && preg_match('/^[0-9a-f]{32}$/', $token) === 1) {
                $pending = TempStore::get(self::PENDING . $token);
                if (is_array($pending)) {
                    self::start($token, isset($pending['post_id']) ? (int) $pending['post_id'] : 0);
                }
            }
        } catch (\Throwable $e) {
            // never break a request
        }
    }

    /**
     * @param string[] $params
     * @return string[]
     */
    public static function bypassParams($params): array
    {
        $params = is_array($params) ? $params : [];
        $params[] = self::PARAM;
        return $params;
    }

    /** Starts recording for this request (also called directly by test doubles of TranslatePress). */
    public static function start(string $token, int $postId): void
    {
        self::$token = $token;
        self::$postId = $postId;
        self::$data = ['entries' => [], 'candidates' => [], 'gettext' => [], 'language' => '', 'calls' => 0];
        add_filter('trp_before_translate_content', [self::class, 'gettext'], PHP_INT_MAX);
        add_filter('trp_translateable_strings', [self::class, 'strings'], PHP_INT_MAX, 6);
    }

    /**
     * @param array<string, mixed> $accessors
     * @return array<string, mixed>
     */
    public static function accessors($accessors)
    {
        if (!is_array($accessors)) {
            return $accessors;
        }
        // Every selector (and the alt accessor) TranslatePress or an add-on already has: never added a second time.
        $have = [];
        $hasAlt = false;
        foreach ($accessors as $a) {
            if (!is_array($a)) {
                continue;
            }
            $hasAlt = $hasAlt || (isset($a['accessor']) && $a['accessor'] === 'alt');
            foreach (explode(',', isset($a['selector']) && is_string($a['selector']) ? $a['selector'] : '') as $sel) {
                $have[self::normSelector($sel)] = true;
            }
        }
        if (!$hasAlt && !isset($have['img[alt]']) && !isset($accessors['image_alt'])) {
            $accessors['image_alt'] = ['selector' => 'img[alt]', 'accessor' => 'alt', 'attribute' => true];
        }
        $meta = array_values(array_filter(self::META_SELECTORS, static function ($sel) use ($have) {
            return !isset($have[self::normSelector($sel)]);
        }));
        if ($meta !== [] && !isset($accessors['meta_desc'])) {
            $accessors['meta_desc'] = ['selector' => implode(',', $meta), 'accessor' => 'content', 'attribute' => true];
        }
        if (!isset($have['title']) && !isset($accessors['page_title'])) {
            $accessors['page_title'] = ['selector' => 'title', 'accessor' => 'innertext', 'attribute' => false];
        }
        return $accessors;
    }

    private static function normSelector(string $sel): string
    {
        return str_replace(["'", ' '], ['"', ''], strtolower(trim($sel)));
    }

    /**
     * @param mixed $output
     * @return mixed
     */
    public static function gettext($output)
    {
        try {
            if (self::$data !== null && is_string($output) && preg_match_all('/data-trpgettextoriginal=["\']?(\d+)/', $output, $m)) {
                foreach ($m[1] as $id) {
                    self::$data['gettext'][] = (int) $id;
                }
                self::save();
            }
        } catch (\Throwable $e) {
            // recording only
        }
        return $output;
    }

    /**
     * @param mixed $info
     * @param mixed $html
     * @param mixed $noTranslate
     * @param mixed $trpLanguage
     * @param mixed $language
     * @param mixed $render
     * @return mixed
     */
    public static function strings($info, $html = null, $noTranslate = null, $trpLanguage = null, $language = null, $render = null)
    {
        try {
            if (self::$data === null || !is_array($info) || !isset($info['translateable_strings'], $info['nodes']) || !is_array($info['nodes'])) {
                return $info;
            }
            self::$data['calls']++;
            if (is_string($language)) {
                self::$data['language'] = $language;
            }
            $groups = [];
            foreach ($info['nodes'] as $i => $node) {
                if (!isset($info['translateable_strings'][$i]) || !is_array($node)) {
                    continue;
                }
                $s = (string) $info['translateable_strings'][$i];
                $type = isset($node['type']) ? (string) $node['type'] : 'text';
                $entry = ['s' => $s, 't' => $type];
                if (!empty($node['post_id']) && (int) $node['post_id'] === self::$postId) {
                    $entry['p'] = true;
                }
                self::$data['entries'][] = $entry;
                if ($type === 'text' && isset($node['node']) && is_object($node['node'])) {
                    $parent = self::topParent($node['node'], $render);
                    if ($parent !== null) {
                        $id = spl_object_hash($parent);
                        if (!isset($groups[$id])) {
                            $groups[$id] = ['node' => $parent, 'pieces' => []];
                        }
                        $groups[$id]['pieces'][] = $s;
                    }
                }
            }
            foreach ($groups as $g) {
                $inner = '';
                try {
                    $inner = (string) $g['node']->innertext;
                } catch (\Throwable $e) {
                    $inner = '';
                }
                $inner = function_exists('trp_full_trim') ? (string) trp_full_trim($inner) : trim($inner);
                if (PageInventory::blockCandidateHtml($inner, count($g['pieces']))) {
                    self::$data['candidates'][] = ['html' => $inner, 'pieces' => $g['pieces']];
                }
            }
            self::save();
        } catch (\Throwable $e) {
            // recording only
        }
        return $info;
    }

    /**
     * The closest ancestor TranslatePress could turn into a translation block: a "top parent" element without top-parent
     * elements inside it.
     *
     * @param object $node
     * @param mixed $render
     * @return object|null
     */
    private static function topParent($node, $render)
    {
        $tops = self::TOP_PARENTS;
        try {
            $trp = call_user_func(['TRP_Translate_Press', 'get_trp_instance']);
            $manager = is_object($trp) ? $trp->get_component('translation_manager') : null;
            if (is_object($manager) && method_exists($manager, 'get_merge_rules')) {
                $rules = $manager->get_merge_rules();
                if (isset($rules['top_parents']) && is_array($rules['top_parents'])) {
                    $tops = $rules['top_parents'];
                }
            }
        } catch (\Throwable $e) {
            $tops = self::TOP_PARENTS;
        }
        $n = method_exists($node, 'parent') ? $node->parent() : null;
        $depth = 0;
        while (is_object($n) && $depth < 30) {
            $tag = isset($n->tag) ? (string) $n->tag : '';
            if ($tag === 'root' || $tag === 'html' || $tag === 'body') {
                return null;
            }
            if (in_array($tag, $tops, true)) {
                if (is_object($render) && method_exists($render, 'check_children_for_tags') && $render->check_children_for_tags($n, $tops)) {
                    return null;
                }
                return $n;
            }
            $n = method_exists($n, 'parent') ? $n->parent() : null;
            $depth++;
        }
        return null;
    }

    private static function save(): void
    {
        if (self::$token === '' || self::$data === null) {
            return;
        }
        $data = self::$data;
        $data['entries'] = array_slice($data['entries'], 0, 3000);
        $data['candidates'] = array_slice($data['candidates'], 0, 300);
        $data['gettext'] = array_slice(array_values(array_unique($data['gettext'])), 0, 1000);
        TempStore::set(self::RESULT . self::$token, $data, 300);
    }

    /**
     * Called by get_translation_status: a fresh token for one probe request.
     */
    public static function prepare(int $postId, string $language): string
    {
        $token = bin2hex(random_bytes(16));
        TempStore::set(self::PENDING . $token, ['post_id' => $postId, 'language' => $language], 120);
        return $token;
    }

    /**
     * The capture of a finished probe (null when the page was not rendered by TranslatePress with this token).
     *
     * @return array<string, mixed>|null
     */
    public static function result(string $token): ?array
    {
        TempStore::delete(self::PENDING . $token);
        $data = TempStore::get(self::RESULT . $token);
        TempStore::delete(self::RESULT . $token);
        return is_array($data) && isset($data['entries']) ? $data : null;
    }
}
