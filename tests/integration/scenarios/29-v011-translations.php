<?php
// 0.11.0 A1/A2: the strings of a page come from TranslatePress's own render pass (text, inline-markup paragraphs as
// translation blocks, alt texts, lists, buttons, page title, header/footer), and the write concurrency is per string.
// Runs against the REAL TranslatePress (phase "translatepress"); uses the helpers of 27-translatepress-settings.php.

/** Every string of a page (all pages of the paged answer). */
function it29_all_strings(int $postId, array $extra = []): array
{
    $all = [];
    $offset = 0;
    $hash = '';
    $first = null;
    for ($guard = 0; $guard < 20; $guard++) {
        $out = ok_call('admin', 'get_translation_status', ['post_id' => $postId, 'language' => 'en', 'offset' => $offset] + $extra);
        ok(strlen($out->text) < 25000, 'a status answer stays under 25 KB, got ' . strlen($out->text));
        $s = $out->data;
        if ($first === null) {
            $first = $s;
            $hash = $s['strings_hash'];
        }
        foreach ($s['strings'] as $item) {
            $all[] = $item;
        }
        if ($s['next_offset'] === null) {
            break;
        }
        $offset = $s['next_offset'];
    }
    return ['strings' => $all, 'hash' => $hash, 'first' => $first];
}

/** A neutral English stand-in that keeps the HTML tags of a block. */
function it29_translate(array $item, int $n): string
{
    $known = [
        'Onze werkwijze' => 'Our way of working',
        'Een tegelvloer in de woonkamer' => 'A tiled floor in the living room',
        'Eerst meten we de ruimte op.' => 'First we measure the room.',
        'Daarna leggen we de tegels.' => 'Then we lay the tiles.',
        'Vraag een offerte aan' => 'Request a quote',
    ];
    if (isset($known[$item['original']])) {
        return $known[$item['original']];
    }
    if ($item['kind'] === 'block_new' || $item['kind'] === 'block') {
        // replace every text piece between tags, keep the tags
        $parts = preg_split('/(<[^>]*>)/', $item['original'], -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = '';
        foreach ($parts as $i => $p) {
            $out .= ($p !== '' && $p[0] !== '<' && trim($p) !== '') ? ' English part ' . $i . ' ' : $p;
        }
        return trim($out);
    }
    return 'English text ' . $n;
}

scenario('trp.v011_page_strings_from_translatepress', function () {
    $original = it_trp_option('trp_settings');
    $originalWplang = get_option('WPLANG', '');
    $ids = [];
    try {
        it_trp_wplang('nl_NL');
        it_trp_set(['default_language' => 'nl_NL']);
        $body = [
            '<h2>Onze werkwijze</h2>',
            '<p>Wij leggen <strong>vloertegels</strong> in heel <a href="/contact/">Brabant</a> met zorg.</p>',
            '<p><img src="/wp-content/uploads/it-fixtures/testfoto.jpg" alt="Een tegelvloer in de woonkamer" width="160" height="70"></p>',
            '<ol><li>Eerst meten we de ruimte op.</li><li>Daarna leggen we de tegels.</li></ol>',
            '<p><a class="et_pb_button" href="/offerte/">Vraag een offerte aan</a></p>',
        ];
        $id = make_post(['content' => divi_content($body), 'meta' => builder_meta(), 'status' => 'publish', 'name' => 'it29-werkwijze', 'title' => 'Werkwijze tegelzetter']);
        $ids[] = $id;

        // Alt texts, meta and the page title are opt-in: while the switch is off they are listed apart, with the reason.
        delete_option('divi5_mcp_trp_alt_and_meta');
        $off = ok_call('admin', 'get_translation_status', ['post_id' => $id, 'language' => 'en'])->data;
        ok(!in_array('Een tegelvloer in de woonkamer', array_column($off['strings'], 'original'), true), 'the alt text is not a TranslatePress string while the switch is off');
        $waiting = array_column($off['needs_translate_alt_and_meta']['texts'] ?? [], null, 'original');
        eq('alt', $waiting['Een tegelvloer in de woonkamer']['kind'] ?? null, 'the alt text is listed apart: ' . json_encode($off['needs_translate_alt_and_meta']));
        eq('switch translate_alt_and_meta on', $waiting['Een tegelvloer in de woonkamer']['reason']);
        ok(isset($waiting['Werkwijze tegelzetter']) || strpos(json_encode($waiting), 'Werkwijze tegelzetter') !== false, 'the page title is listed apart too');
        $dry = it_trp_set(['translate_alt_and_meta' => true, 'dry_run' => true]);
        eq([['field' => 'translate_alt_and_meta', 'from' => false, 'to' => true]], $dry['changes']);
        eq(false, get_option('divi5_mcp_trp_alt_and_meta', false) === '1', 'the dry run stores nothing');
        $on = it_trp_set(['translate_alt_and_meta' => true]);
        eq(true, $on['all_verified'], json_encode($on));
        eq(true, ok_call('admin', 'get_translation_settings')->data['translate_alt_and_meta']['enabled']);

        $r = it29_all_strings($id);
        eq(null, $r['first']['needs_translate_alt_and_meta'], 'nothing waits for the switch once it is on');
        $first = $r['first'];
        eq('translatepress_render', $first['source'], 'strings from the TranslatePress render pass: ' . json_encode($first['notes']));
        $byOriginal = array_column($r['strings'], null, 'original');
        $kinds = array_count_values(array_column($r['strings'], 'kind'));
        echo '         (info) kinds: ' . json_encode($kinds) . ' not_settable: ' . json_encode($first['not_settable']) . "\n";
        ok(isset($byOriginal['Onze werkwijze']), 'heading listed');
        eq('alt', $byOriginal['Een tegelvloer in de woonkamer']['kind'] ?? null, 'the alt text is listed as kind alt: ' . json_encode(array_keys($byOriginal)));
        ok(isset($byOriginal['Eerst meten we de ruimte op.'], $byOriginal['Daarna leggen we de tegels.']), 'numbered list items listed');
        ok(isset($byOriginal['Vraag een offerte aan']), 'button text listed');
        $blockHtml = 'Wij leggen <strong>vloertegels</strong> in heel <a href="/contact/">Brabant</a> met zorg.';
        ok(isset($byOriginal[$blockHtml]) && $byOriginal[$blockHtml]['kind'] === 'block_new', 'the inline-markup paragraph is offered as ONE new block: ' . json_encode(array_values(array_filter(array_keys($byOriginal), function ($o) { return strpos($o, 'leggen') !== false || strpos($o, 'tegels') !== false; }))));
        ok(!isset($byOriginal['vloertegels']), 'its pieces are not listed separately');
        ok(isset($byOriginal['Werkwijze tegelzetter']), 'the page title is listed');
        ok($first['not_settable_count'] <= 3, 'few strings cannot be set: ' . json_encode($first['not_settable']));

        // Translate everything that is listed (theme gettext texts are English source texts already).
        $pairs = [];
        $n = 0;
        foreach ($r['strings'] as $item) {
            if ($item['kind'] === 'gettext') {
                continue;
            }
            $n++;
            $t = $item['original'] === $blockHtml ? 'We lay <strong>floor tiles</strong> all over <a href="/contact/">the region</a> with care.' : it29_translate($item, $n);
            $pairs[] = ['key' => $item['key'], 'translated' => $t];
        }
        foreach (array_chunk($pairs, 100) as $chunk) {
            $w = ok_call('admin', 'set_translations', ['post_id' => $id, 'language' => 'en', 'translations' => $chunk, 'expected_strings_hash' => $r['hash']])->data;
            eq(0, $w['counts']['conflict'], json_encode($w['results']));
            eq([], $w['not_verified'], 'every pair read back');
        }
        $page = it_http('GET', '/en/it29-werkwijze/');
        eq(200, $page->status);
        $html = $page->raw;
        foreach (['Onze werkwijze', 'Wij leggen', 'vloertegels', 'met zorg', 'Eerst meten', 'Daarna leggen', 'Vraag een offerte', 'Een tegelvloer', 'Werkwijze tegelzetter'] as $dutch) {
            lacks($html, $dutch, 'no Dutch text left on the /en/ page');
        }
        has($html, 'alt="A tiled floor in the living room"', 'the alt attribute is translated');
        has($html, 'We lay <strong>floor tiles</strong>', 'the paragraph is translated as a block');
        has($html, 'Then we lay the tiles.');
        has(it_http('GET', '/it29-werkwijze/')->raw, 'Wij leggen <strong>vloertegels</strong>', 'the Dutch page is unchanged');
        $left = ok_call('admin', 'get_translation_status', ['post_id' => $id, 'language' => 'en', 'only' => 'untranslated'])->data;
        eq(0, $left['total'], 'nothing untranslated is left: ' . json_encode($left['strings']));

        // A2: two pages share a string. Status A, status B, write B, then write A with A's (older) token.
        $shared = 'Gedeelde zin over tegels.';
        $a = make_post(['content' => divi_content(['<p>' . $shared . '</p>', '<p>Alleen op pagina A.</p>']), 'meta' => builder_meta(), 'status' => 'publish', 'name' => 'it29-a', 'title' => 'Pagina A']);
        $b = make_post(['content' => divi_content(['<p>' . $shared . '</p>', '<p>Alleen op pagina B.</p>']), 'meta' => builder_meta(), 'status' => 'publish', 'name' => 'it29-b', 'title' => 'Pagina B']);
        $ids[] = $a;
        $ids[] = $b;
        $sa = it29_all_strings($a);
        $sb = it29_all_strings($b);
        $ka = array_column($sa['strings'], 'key', 'original');
        $kb = array_column($sb['strings'], 'key', 'original');
        ok(isset($ka[$shared], $kb[$shared], $ka['Alleen op pagina A.'], $kb['Alleen op pagina B.']), 'both pages list their strings');
        $wb = ok_call('admin', 'set_translations', ['post_id' => $b, 'language' => 'en', 'expected_strings_hash' => $sb['hash'], 'translations' => [['key' => $kb[$shared], 'translated' => 'Shared sentence (B).'], ['key' => $kb['Alleen op pagina B.'], 'translated' => 'Only on page B.']]])->data;
        eq(2, $wb['counts']['written']);
        $wa = ok_call('admin', 'set_translations', ['post_id' => $a, 'language' => 'en', 'expected_strings_hash' => $sa['hash'], 'translations' => [['key' => $ka[$shared], 'translated' => 'Shared sentence (A).'], ['key' => $ka['Alleen op pagina A.'], 'translated' => 'Only on page A.'], ['key' => $ka['Pagina A'] ?? 'x', 'translated' => 'Page A']]])->data;
        $res = array_column($wa['results'], null, 'key');
        eq('conflict', $res[$ka[$shared]]['result'], 'the shared string changed after A was read');
        eq('Shared sentence (B).', $res[$ka[$shared]]['current']['translated'], 'with the current value');
        eq('written', $res[$ka['Alleen op pagina A.']]['result'], 'the rest of A is written');
        eq('Shared sentence (B).', (string) it_wpdb()->get_var(it_wpdb()->prepare('SELECT translated FROM `' . it_wpdb()->prefix . 'trp_dictionary_nl_nl_en_us` WHERE BINARY original = %s', $shared)), 'B\'s translation is not overwritten');
        // a status call on page A does not invalidate a pending write on page B
        $sb2 = ok_call('admin', 'get_translation_status', ['post_id' => $b, 'language' => 'en'])->data;
        ok_call('admin', 'get_translation_status', ['post_id' => $a, 'language' => 'en']);
        $wb2 = ok_call('admin', 'set_translations', ['post_id' => $b, 'language' => 'en', 'expected_strings_hash' => $sb2['strings_hash'], 'translations' => [['key' => $kb['Alleen op pagina B.'], 'translated' => 'Only on page B, revised.']]])->data;
        eq('written', $wb2['results'][0]['result']);
        // A whole-site cache purge (which flushes a persistent object cache) does not invalidate the strings_hash; the
        // language may be left out with one translation language; the original may carry the page source's markup.
        ok_call('admin', 'purge_cache', ['everything' => true]);
        wp_cache_flush();
        $wb3 = ok_call('admin', 'set_translations', ['post_id' => $b, 'expected_strings_hash' => $sb2['strings_hash'], 'translations' => [['original' => "<p>Alleen op  pagina B.</p>\n", 'translated' => 'Only on page B, third.']]])->data;
        eq('written', $wb3['results'][0]['result']);
        eq($b, (int) ok_call('admin', 'get_translation_status', ['post_id' => $b, 'limit' => 1])->data['post_id'], 'status without a language');

        // Undo the last write (index 0) and a new block (it becomes a deprecated block, TranslatePress's own "split").
        ok_call('admin', 'restore_translations', ['index' => 0]);
        eq('Only on page B, revised.', (string) it_wpdb()->get_var(it_wpdb()->prepare('SELECT translated FROM `' . it_wpdb()->prefix . 'trp_dictionary_nl_nl_en_us` WHERE BINARY original = %s', 'Alleen op pagina B.')));
    } finally {
        foreach ($ids as $pid) {
            wp_delete_post($pid, true);
        }
        update_option('trp_settings', $original);
        delete_option('divi5_mcp_trp_alt_and_meta');
        it_trp_wplang((string) $originalWplang);
        delete_option('divi5_mcp_trp_settings_history');
        delete_option('divi5_mcp_translations_history');
    }
}, ['phase' => 'translatepress']);
