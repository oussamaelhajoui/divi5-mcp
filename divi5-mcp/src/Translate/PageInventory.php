<?php
namespace Divi5Mcp\Translate;

/**
 * Pure logic of the per-page translation list (get_translation_status / set_translations).
 *
 * The strings of a page are the ones TranslatePress itself processed while rendering the translated URL (captured by
 * Wp\TranslationCapture): text nodes, existing translation blocks, attributes (alt, title, placeholder, aria-label,
 * button values), meta tags, the page title and gettext strings. This class turns that capture plus the dictionary rows
 * into the listed items, decides which inline-markup paragraphs are offered as NEW translation blocks, pages the list
 * and decides per submitted pair whether it may be written (per-string optimistic concurrency). No WordPress.
 */
final class PageInventory
{
    const BLOCK_ACTIVE = 1;
    const MANUAL = 2;
    const MAX_ITEMS = 600;

    /** TranslatePress node type => kind shown to the model. */
    const KINDS = [
        'text' => 'text',
        'block' => 'block',
        'button' => 'button',
        'option' => 'option',
        'image_alt' => 'alt',
        'title' => 'title_attribute',
        'placeholder' => 'placeholder',
        'submit' => 'button_value',
        'aria_label' => 'aria_label',
        'meta_desc' => 'meta',
        'page_title' => 'page_title',
    ];

    /** Inline tags a NEW translation block may contain (anything else stays split into strings). */
    const INLINE_TAGS = ['a', 'strong', 'b', 'em', 'i', 'u', 'span', 'br', 'sup', 'sub', 'small', 'mark', 'code', 'abbr', 's', 'del', 'ins', 'q', 'cite', 'time', 'wbr'];

    public static function kind(string $nodeType): string
    {
        return isset(self::KINDS[$nodeType]) ? self::KINDS[$nodeType] : $nodeType;
    }

    /** meta name/property values whose content the optional extra accessors translate. */
    const EXTRA_META = ['description', 'og:title', 'og:description', 'og:site_name', 'og:image:alt', 'twitter:title', 'twitter:description', 'twitter:image:alt'];

    /**
     * The image alt texts, meta description / Open Graph / Twitter texts and the page title of a rendered page: the
     * texts the optional extra accessors (translate_alt_and_meta) would hand to TranslatePress.
     *
     * @return array<int, array{original: string, kind: string}> kind alt, meta or page_title; unique per kind
     */
    public static function altAndMetaTexts(string $html, int $max = 100): array
    {
        $out = [];
        $seen = [];
        $add = static function (string $text, string $kind) use (&$out, &$seen): void {
            $t = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ($t !== '' && !isset($seen[$kind . "\0" . $t])) {
                $seen[$kind . "\0" . $t] = true;
                $out[] = ['original' => $t, 'kind' => $kind];
            }
        };
        if (preg_match('#<title\b[^>]*>(.*?)</title>#is', $html, $t)) {
            $add(strip_tags($t[1]), 'page_title');
        }
        if (preg_match_all('#<(img|meta)\b([^>]*)>#i', $html, $tags, PREG_SET_ORDER)) {
            foreach ($tags as $tag) {
                $attrs = [];
                if (preg_match_all('/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', $tag[2], $m, PREG_SET_ORDER)) {
                    foreach ($m as $a) {
                        $attrs[strtolower($a[1])] = isset($a[4]) && $a[4] !== '' ? $a[4] : (isset($a[3]) && $a[3] !== '' ? $a[3] : $a[2]);
                    }
                }
                if (strtolower($tag[1]) === 'img') {
                    if (isset($attrs['alt'])) {
                        $add($attrs['alt'], 'alt');
                    }
                    continue;
                }
                $name = strtolower(isset($attrs['name']) ? $attrs['name'] : (isset($attrs['property']) ? $attrs['property'] : ''));
                if (in_array($name, self::EXTRA_META, true) && isset($attrs['content'])) {
                    $add($attrs['content'], 'meta');
                }
            }
        }
        return array_slice($out, 0, $max);
    }

    /**
     * Whether the inner HTML of an element may become a new translation block: only text and inline markup, at least
     * two text pieces, no gettext or no-translation markers.
     */
    public static function blockCandidateHtml(string $html, int $pieces): bool
    {
        if ($pieces < 2 || trim($html) === '' || strlen($html) > 5000) {
            return false;
        }
        if (stripos($html, 'data-no-translation') !== false || stripos($html, 'trpgettextoriginal') !== false || stripos($html, 'translation-block') !== false) {
            return false;
        }
        if (preg_match_all('#<\s*/?\s*([a-zA-Z][a-zA-Z0-9:-]*)#', $html, $m)) {
            foreach ($m[1] as $tag) {
                if (!in_array(strtolower($tag), self::INLINE_TAGS, true)) {
                    return false;
                }
            }
        }
        return preg_match('#<\s*[a-zA-Z]#', $html) === 1;
    }

    public static function blockKey(string $html): string
    {
        return 'b' . substr(sha1($html), 0, 10);
    }

    /**
     * Version of a set of rows: changes when a translation, status or block type changes. "absent" when no row exists.
     *
     * @param array<int, array{id: int, translated: string, status: int, block_type?: int}> $rows
     */
    public static function sig(array $rows): string
    {
        if (count($rows) === 0) {
            return 'absent';
        }
        $parts = [];
        foreach ($rows as $r) {
            $parts[] = [(int) $r['id'], (string) $r['translated'], (int) $r['status'], isset($r['block_type']) ? (int) $r['block_type'] : 0];
        }
        usort($parts, static function (array $a, array $b): int {
            return $a[0] <=> $b[0];
        });
        return substr(sha1((string) json_encode($parts, JSON_UNESCAPED_UNICODE)), 0, 12);
    }

    /**
     * The row TranslatePress serves for an original with several exact duplicates: the first with a translation.
     *
     * @param array<int, array{id: int, translated: string, status: int}> $rows
     * @return array{id: int, translated: string, status: int}
     */
    public static function served(array $rows): array
    {
        foreach ($rows as $r) {
            if ((int) $r['status'] !== 0 && (string) $r['translated'] !== '') {
                return $r;
            }
        }
        return $rows[0];
    }

    /**
     * @param array<int, array{s: string, t: string, p?: bool}> $entries strings in render order (repeats allowed)
     * @param array<int, array{html: string, pieces: string[]}> $candidates inline-markup elements (render order)
     * @param int[] $gettextIds gettext row ids seen on the page (0 = not stored yet)
     * @param array<string, array<int, array<string, mixed>>> $rowsByOriginal dictionary rows, exact original => rows
     * @param array<int, array<string, mixed>> $gettextRows gettext rows by id
     * @return array{items: array<int, array<string, mixed>>, not_settable: array<int, array{original: string, reason: string}>}
     */
    public static function build(array $entries, array $candidates, array $gettextIds, array $rowsByOriginal, array $gettextRows): array
    {
        $items = [];
        $notSettable = [];
        $seen = [];
        $covered = [];

        // New translation blocks first: they replace their pieces when nothing of them is translated by hand yet.
        $chosen = [];
        foreach ($candidates as $c) {
            $html = (string) $c['html'];
            if (isset($seen['h:' . $html])) {
                foreach ($c['pieces'] as $p) {
                    $covered[$p] = (isset($covered[$p]) ? $covered[$p] : 0) + 1;
                }
                continue;
            }
            $rows = isset($rowsByOriginal[$html]) ? $rowsByOriginal[$html] : [];
            $active = array_values(array_filter($rows, static function ($r) {
                return isset($r['block_type']) && (int) $r['block_type'] === self::BLOCK_ACTIVE;
            }));
            $manualPiece = false;
            foreach ($c['pieces'] as $p) {
                foreach (isset($rowsByOriginal[$p]) ? $rowsByOriginal[$p] : [] as $r) {
                    if ((int) $r['status'] === self::MANUAL && (string) $r['translated'] !== '') {
                        $manualPiece = true;
                    }
                }
            }
            if (count($active) === 0 && $manualPiece) {
                continue; // keep the hand-made translations of the pieces
            }
            $seen['h:' . $html] = true;
            foreach ($c['pieces'] as $p) {
                $covered[$p] = (isset($covered[$p]) ? $covered[$p] : 0) + 1;
            }
            $chosen[] = [$html, $rows, $active];
        }

        $occurrences = [];
        $firstType = [];
        $inPost = [];
        foreach ($entries as $e) {
            $s = (string) $e['s'];
            $occurrences[$s] = (isset($occurrences[$s]) ? $occurrences[$s] : 0) + 1;
            if (!isset($firstType[$s])) {
                $firstType[$s] = (string) $e['t'];
            }
            if (!empty($e['p'])) {
                $inPost[$s] = true;
            }
        }

        $blockItems = [];
        foreach ($chosen as $c) {
            list($html, $rows, $active) = $c;
            if (count($active) > 0) {
                $blockItems[$html] = self::item('r' . $active[0]['id'], $html, 'block', 'dictionary', $active, false);
            } else {
                $blockItems[$html] = self::item(self::blockKey($html), $html, 'block_new', 'dictionary', [], false);
            }
        }

        $placedBlocks = [];
        foreach ($entries as $e) {
            $s = (string) $e['s'];
            if (isset($seen['s:' . $s])) {
                continue;
            }
            // a new block is listed where its first piece is
            foreach ($candidates as $c) {
                if (isset($blockItems[$c['html']]) && !isset($placedBlocks[$c['html']]) && in_array($s, $c['pieces'], true)) {
                    $placedBlocks[$c['html']] = true;
                    $items[] = $blockItems[$c['html']];
                }
            }
            if (isset($covered[$s]) && $covered[$s] >= $occurrences[$s]) {
                continue;
            }
            $seen['s:' . $s] = true;
            $rows = isset($rowsByOriginal[$s]) ? $rowsByOriginal[$s] : [];
            if (count($rows) === 0) {
                $notSettable[] = ['original' => $s, 'reason' => 'TranslatePress showed this text but did not store it in its dictionary (manual-only string saving, a database error, or a block that changed); open the translated page once more and call get_translation_status again.'];
                continue;
            }
            $kind = self::kind($firstType[$s]);
            $served = self::served($rows);
            $items[] = self::item('r' . $served['id'], $s, $kind, 'dictionary', $rows, isset($inPost[$s]));
        }
        foreach ($blockItems as $html => $item) {
            if (!isset($placedBlocks[$html])) {
                $items[] = $item;
            }
        }

        $gettextSeen = [];
        $pending = 0;
        foreach ($gettextIds as $id) {
            $id = (int) $id;
            if ($id <= 0) {
                $pending++;
                continue;
            }
            if (isset($gettextSeen[$id])) {
                continue;
            }
            $gettextSeen[$id] = true;
            if (!isset($gettextRows[$id])) {
                continue;
            }
            $r = $gettextRows[$id];
            if (isset($seen['g:' . $r['original']])) {
                continue;
            }
            $seen['g:' . $r['original']] = true;
            $items[] = self::item('g' . $id, (string) $r['original'], 'gettext', 'gettext', [$r], false);
        }
        if ($pending > 0) {
            $notSettable[] = ['original' => '(' . $pending . ' theme/plugin texts)', 'reason' => 'gettext strings TranslatePress first saw during this request; it stores them at the end of the request. Call get_translation_status again to list them.'];
        }
        return ['items' => array_slice($items, 0, self::MAX_ITEMS), 'not_settable' => $notSettable];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private static function item(string $key, string $original, string $kind, string $table, array $rows, bool $inPost): array
    {
        $served = count($rows) > 0 ? self::served($rows) : ['translated' => '', 'status' => 0];
        $label = PageStrings::label((int) $served['status'], (string) $served['translated']);
        if ($kind === 'block_new') {
            $label = 'untranslated';
        }
        return [
            'key' => $key,
            'original' => $original,
            'kind' => $kind,
            'table' => $table,
            'translated' => (string) $served['translated'],
            'status' => $label,
            'ids' => array_values(array_map(static function ($r) {
                return (int) $r['id'];
            }, $rows)),
            'sig' => self::sig($rows),
            'in_post' => $inPost,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    public static function filter(array $items, string $only): array
    {
        if ($only === '' || $only === 'all') {
            return $items;
        }
        return array_values(array_filter($items, static function ($i) use ($only) {
            if ($only === 'gettext') {
                return $i['kind'] === 'gettext';
            }
            if ($i['kind'] === 'gettext') {
                return false; // theme/plugin text shown as is when untranslated; ask for it with only: gettext
            }
            if ($only === 'untranslated') {
                return $i['status'] === 'untranslated';
            }
            if ($only === 'not_manual') {
                return $i['status'] !== 'manual';
            }
            return true;
        }));
    }

    /**
     * A slice of the list that stays under a byte budget (JSON of the public fields).
     *
     * @param array<int, array<string, mixed>> $items
     * @return array{page: array<int, array<string, mixed>>, next_offset: int|null}
     */
    public static function page(array $items, int $offset, int $limit, int $budget): array
    {
        $offset = max(0, $offset);
        $limit = max(1, $limit);
        $page = [];
        $bytes = 0;
        $i = $offset;
        for (; $i < count($items) && count($page) < $limit; $i++) {
            $public = self::publicItem($items[$i]);
            $size = strlen((string) json_encode($public, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) + 1;
            if (count($page) > 0 && $bytes + $size > $budget) {
                break;
            }
            $page[] = $public;
            $bytes += $size;
        }
        return ['page' => $page, 'next_offset' => $i < count($items) ? $i : null];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public static function publicItem(array $item): array
    {
        $out = ['key' => $item['key'], 'original' => $item['original'], 'translated' => $item['translated'], 'status' => $item['status'], 'kind' => $item['kind']];
        if (!empty($item['in_post'])) {
            $out['in_page_content'] = true;
        }
        return $out;
    }

    /**
     * Per-pair decision. unchanged: every row already holds this translation as manual. write: nobody changed the
     * rows since the caller read them. conflict: someone did; the caller must look at the current value first.
     *
     * @param array<int, array{translated: string, status: int}> $currentRows
     */
    public static function decide(string $readSig, string $currentSig, array $currentRows, string $wanted): string
    {
        if (count($currentRows) > 0) {
            $same = true;
            foreach ($currentRows as $r) {
                if ((string) $r['translated'] !== $wanted || (int) $r['status'] !== self::MANUAL) {
                    $same = false;
                }
            }
            if ($same) {
                return 'unchanged';
            }
        }
        return hash_equals($readSig, $currentSig) ? 'write' : 'conflict';
    }

    /** Tag names of an HTML fragment in order (to warn when a block translation drops or adds markup). */
    public static function tags(string $html): array
    {
        if (!preg_match_all('#<\s*([a-zA-Z][a-zA-Z0-9:-]*)#', $html, $m)) {
            return [];
        }
        $tags = array_map('strtolower', $m[1]);
        sort($tags);
        return $tags;
    }
}
